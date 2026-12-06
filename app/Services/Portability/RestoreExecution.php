<?php

namespace App\Services\Portability;

use App\Models\Company;
use App\Models\PortabilityArtifact;
use App\Models\User;
use App\Services\AuditService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Reviewed units are atomic; completed units and source identities make interruption/retry explicit. */
final class RestoreExecution
{
    public function __construct(private RestoreMapping $mapping, private PackageInspector $inspector, private PrivateArtifacts $files) {}

    private function permission(Company $company, User $actor, string $mode): void
    {
        $permissions = match ($mode) {
            'master' => ['portability.execute', 'contacts.manage', 'projects.manage', 'accounting.manage', 'banking.manage', 'assets.manage', 'tax.manage', 'settings.manage'],
            'drafts' => ['portability.execute', 'documents.create', 'contacts.manage', 'projects.manage', 'accounting.manage', 'banking.manage', 'assets.manage', 'tax.manage', 'settings.manage'],
            'historical' => ['portability.execute', 'portability.historical', 'migration.post', 'journals.post', 'documents.post', 'payments.post', 'transactions.post', 'accounting.manage', 'contacts.manage', 'projects.manage', 'banking.manage', 'assets.manage', 'tax.manage', 'settings.manage'],
            default => throw new DomainException('Choose master data, unposted document drafts or historical migration.'),
        };
        foreach ($permissions as $permission) {
            abort_unless($actor->hasPermission($company->id, $permission), 403);
        }
    }

    public function data(PortabilityArtifact $artifact): array
    {
        $path = $this->files->absolute($artifact);
        $verified = $this->inspector->inspect($path);
        app(FinancialHistoryValidator::class)->check($path, $verified['manifest']);
        $rows = [];
        $bytes = 0;
        foreach ($this->inspector->rows($path, $verified['manifest']) as $item) {
            $row = $item['record'];
            $bytes += strlen(json_encode($row, JSON_THROW_ON_ERROR));
            if ($bytes > 25 * 1024 * 1024) {
                throw new DomainException('Recorded restore data exceeds the 25 MiB execution workspace limit. Export narrower scopes.');
            }
            $rows[$row['ref']] = ['entity' => $item['entity'], 'record' => $row];
        }

        return [$verified['manifest'], $rows];
    }

    public function prepare(Company $company, User $actor, PortabilityArtifact $artifact, string $mode): array
    {
        $this->mapping->authorize($company, $actor, $artifact);
        $this->permission($company, $actor, $mode);

        return DB::transaction(function () use ($company, $actor, $artifact, $mode) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $artifact = PortabilityArtifact::whereKey($artifact->id)->lockForUpdate()->firstOrFail();
            [$manifest, $rows] = $this->data($artifact);
            if ($mode !== 'master' && $manifest['source_company']['base_currency'] !== $company->base_currency) {
                throw new DomainException('Recorded financial rates require the same functional currency. Use master-data mode or an explicitly designed currency-conversion migration.');
            }
            $choices = $this->mapping->choices($company, $artifact);
            if (count($choices) !== count($rows)) {
                throw new DomainException('Complete mapping is unavailable for this older inspection. Upload the archive again.');
            }
            $adapter = app(RestoreRecords::class);
            $units = $adapter->units($company, $actor, $mode, $manifest, $rows, $choices);
            $selected = count(array_filter($choices, fn ($value) => $value !== 'skip'));
            $state = $this->mapping->state($company, $artifact);
            $expires = now()->addMinutes(config('portability.plan_minutes'))->toIso8601String();
            $plan = ['fingerprint' => hash('sha256', json_encode([$artifact->sha256, $actor->id, $company->id, $mode, $choices, $state, $expires, Str::uuid()->toString()], JSON_THROW_ON_ERROR)),
                'package_sha256' => $artifact->sha256, 'mode' => $mode, 'actor_id' => $actor->id, 'company_id' => $company->id,
                'target_fingerprint' => $state, 'expires_at' => $expires, 'selected' => $selected, 'skipped' => count($choices) - $selected,
                'units' => $units, 'choices' => $choices, 'business_records_created_now' => 0, 'journals_posted_now' => 0];
            $report = $artifact->report;
            $report['execution_plan'] = $plan;
            $artifact->update(['report' => $report]);
            app(AuditService::class)->record('portability.execution.dry_run', null, [], ['mode' => $mode, 'selected' => $selected, 'units' => count($units)], ['artifact_id' => $artifact->id], $company->id, $actor->id);

            return $plan;
        });
    }

    public function step(Company $company, User $actor, PortabilityArtifact $artifact, string $fingerprint, string $confirmation): array
    {
        $this->mapping->authorize($company, $actor, $artifact);
        $plan = $artifact->report['execution_plan'] ?? null;
        if (! is_array($plan) || ! hash_equals($plan['fingerprint'], $fingerprint) || $plan['actor_id'] !== $actor->id || $plan['company_id'] !== $company->id) {
            throw new DomainException('Prepare a current reviewed execution plan for this actor and company.');
        }
        $this->permission($company, $actor, $plan['mode']);
        if ($confirmation !== $company->name || now()->greaterThanOrEqualTo($plan['expires_at'])) {
            throw new DomainException('Type the target company name exactly and use a plan that has not expired.');
        }
        $written = [];
        try {
            return DB::transaction(function () use ($company, $actor, $artifact, $plan, &$written) {
                Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
                $artifact = PortabilityArtifact::whereKey($artifact->id)->lockForUpdate()->firstOrFail();
                $current = $artifact->report['execution_plan'] ?? null;
                if (! is_array($current) || ! hash_equals($current['fingerprint'], $plan['fingerprint'])) {
                    throw new DomainException('Mapping changed after confirmation. Prepare another dry run.');
                }
                $run = DB::table('portability_import_runs')->where('artifact_id', $artifact->id)->where('fingerprint', $plan['fingerprint'])->lockForUpdate()->first();
                if ($run && $run->status === 'completed') {
                    return json_decode($run->report, true, flags: JSON_THROW_ON_ERROR);
                }
                $report = $run ? json_decode($run->report, true, flags: JSON_THROW_ON_ERROR) : ['id' => (string) Str::uuid(), 'status' => 'running', 'mode' => $plan['mode'],
                    'completed_units' => 0, 'total_units' => count($plan['units']), 'created' => 0, 'reused' => 0, 'journals' => 0, 'files' => 0, 'maps' => [],
                    'target_fingerprint' => $plan['target_fingerprint'], 'warnings' => [], 'skipped' => $plan['skipped']];
                $currentChoices = $this->mapping->choices($company, $artifact);
                $reviewedChoices = $plan['choices'];
                ksort($currentChoices);
                ksort($reviewedChoices);
                if (! hash_equals($report['target_fingerprint'], $this->mapping->state($company, $artifact))
                    || $currentChoices !== $reviewedChoices || ! hash_equals($artifact->sha256, $plan['package_sha256'])) {
                    throw new DomainException('Package, mappings or target records changed. Completed units remain recorded; reinspect and dry-run before continuing.');
                }
                if (! $run) {
                    DB::table('portability_import_runs')->insert(['id' => $report['id'], 'artifact_id' => $artifact->id, 'company_id' => $company->id, 'user_id' => $actor->id,
                        'mode' => $plan['mode'], 'status' => 'running', 'fingerprint' => $plan['fingerprint'], 'package_sha256' => $artifact->sha256,
                        'report' => json_encode($report, JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
                }
                [$manifest, $rows] = $this->data($artifact);
                $unit = $plan['units'][$report['completed_units']] ?? [];
                app(RestoreRecords::class)->execute($company, $actor, $artifact, $plan['mode'], $manifest, $rows, $plan['choices'], $unit, $report, $written);
                $report['completed_units'] += $unit !== [] ? 1 : 0;
                $report['status'] = $report['completed_units'] >= count($plan['units']) ? 'completed' : 'running';
                $report['target_fingerprint'] = $this->mapping->state($company, $artifact);
                DB::table('portability_import_runs')->where('id', $report['id'])->update(['status' => $report['status'], 'report' => json_encode($report, JSON_THROW_ON_ERROR), 'updated_at' => now()]);
                app(AuditService::class)->record('portability.execution.'.$report['status'], null, [], ['mode' => $plan['mode'], 'completed_units' => $report['completed_units'],
                    'created' => $report['created'], 'reused' => $report['reused'], 'journals' => $report['journals']], ['artifact_id' => $artifact->id, 'run_id' => $report['id']], $company->id, $actor->id);

                // Read the durable JSON representation so replay and first response agree on both supported databases.
                return json_decode(DB::table('portability_import_runs')->where('id', $report['id'])->value('report'), true, flags: JSON_THROW_ON_ERROR);
            });
        } catch (\Throwable $failure) {
            foreach ($written as $path) {
                if (is_file($path) && ! is_link($path)) {
                    unlink($path);
                }
            }
            throw $failure;
        }
    }
}
