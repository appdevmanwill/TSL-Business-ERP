<?php

namespace App\Services\Portability;

use App\Models\Company;
use App\Models\PortabilityArtifact;
use App\Models\User;
use App\Services\AuditService;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Stores review evidence only. No create/post/update service for business records is called here. */
final class RestoreInspection
{
    public function __construct(private PackageInspector $inspector, private CompanyGraph $graph, private PrivateArtifacts $files, private PortabilityAccess $access) {}

    public function inspect(Company $company, User $actor, UploadedFile $upload): PortabilityArtifact
    {
        abort_unless($actor->hasPermission($company->id, 'portability.inspect') && $actor->hasPermission($company->id, 'portability.view_report'), 403);
        $id = (string) Str::uuid();
        $directory = $this->files->directory($company->id, $id);
        $path = $upload->storeAs($directory, 'upload.zip', 'local');
        if (! $path) {
            throw new DomainException('The upload could not be stored privately.');
        }
        $absolute = Storage::disk('local')->path($path);
        app(AuditService::class)->record('portability.package.uploaded', null, [], [], ['bytes' => filesize($absolute), 'purpose' => 'non_destructive_inspection'], $company->id, $actor->id);
        $report = ['manifest' => null, 'errors' => [], 'warnings' => [], 'counts' => [], 'attachments' => [], 'entities' => [], 'candidates' => [],
            'external_dependencies' => [], 'plan' => null, 'execution_available' => false,
            'accounting_impact' => '0 journals, payments, allocations, contacts or documents created. Inspection only.'];
        $status = 'blocked';
        $completeCandidates = [];
        try {
            $verified = $this->inspector->inspect($absolute);
            app(FinancialHistoryValidator::class)->check($absolute, $verified['manifest']);
            $report['manifest'] = $verified['manifest'];
            $report['counts'] = $verified['counts'];
            $report['attachments'] = $verified['attachment_inventory'];
            $report['warnings'] = $verified['warnings'];
            $report['external_dependencies'] = $verified['manifest']['excluded_sections'];
            $foreign = $verified['manifest']['source_company']['ref'] !== CompanyGraph::companyRef($company);
            if ($foreign) {
                $report['warnings'][] = 'This archive describes a different source company or installation. Its identifiers never select local records or grant authority. Controlled execution requires explicit target mapping.';
            }
            $report['foreign_company'] = $foreign;
            [$index, $digest] = $this->targetState($company, array_keys($verified['counts']));
            $report['target_fingerprint'] = $digest;
            $summaries = [];
            $hasProjectChanges = false;
            $hasBankCutovers = false;
            foreach ($this->inspector->rows($absolute, $verified['manifest']) as $item) {
                $entity = $item['entity'];
                $row = $item['record'];
                $projectHasChanges = $entity === 'projects' && (! empty($row['has_project_changes']) || ! empty($row['has_service_contract']));
                $isRecurringInvoice = $entity === 'business_documents' && ! empty($row['metadata']['recurring_invoice']);
                $isContractDocument = $entity === 'business_documents' && (! empty($row['metadata']['contract_billing']) || isset($row['service_contract_id']));
                $hasProjectChanges = $hasProjectChanges || $projectHasChanges;
                $hasBankCutovers = $hasBankCutovers || ($entity === 'bank_accounts' && isset($row['ledger_opened_on']))
                    || $entity === 'bank_ledger_cutovers' || ($entity === 'journal_entries' && ($row['source_type'] ?? null) === \App\Services\BankLedgerCutovers::SOURCE);
                $summaries[$entity] ??= ['entity' => $entity, 'count' => 0, 'new' => 0, 'exact' => 0, 'likely_duplicate' => 0, 'conflict' => 0];
                $classification = $this->classify($entity, $row, $index[$entity] ?? [], ! $foreign);
                $summaries[$entity]['count']++;
                $summaries[$entity][$classification['classification']]++;
                $candidate = ['source_ref' => $row['ref'], 'entity' => $entity, 'label' => $this->label($row),
                    'source_summary' => array_intersect_key($row, array_flip(['name', 'code', 'number', 'type', 'status', 'currency', 'issue_date', 'due_date', 'transaction_date', 'payment_date', 'entry_date', 'exchange_rate', 'subtotal_minor', 'tax_minor', 'total_minor', 'balance_minor', 'amount_minor', 'description', 'reference', 'quantity', 'unit_price_minor', 'debit_minor', 'credit_minor', 'account_id', 'source_document_id', 'project_id', 'contact_id', 'has_project_changes', 'source_type', 'has_labour_allocation', 'has_service_contract']))
                        + ($isContractDocument ? ['contract_billing' => true] : [])
                        + ($isRecurringInvoice ? ['recurring_invoice' => true] : []),
                    'classification' => $classification['classification'], 'local_candidates' => $classification['matches'],
                    // Planning never offers new posted history, restored credentials,
                    // signing delegation, historical rates, or sequence overwrites.
                    'allowed_choices' => ['skip', ...(in_array($entity, ['contacts', 'projects'], true) && ! $projectHasChanges
                        || ($entity === 'business_documents' && $row['status'] === 'draft' && ! $isRecurringInvoice && ! $isContractDocument) ? ['new'] : []), ...array_column($classification['matches'], 'ref')]];
                if (count($report['candidates']) < 200) {
                    $report['candidates'][] = $candidate;
                }
                $completeCandidates[] = $candidate;
            }
            $report['entities'] = array_values($summaries);
            if ($hasProjectChanges) {
                $report['warnings'][] = 'Use a managed backup to restore a project with its change order or service contract history.';
            }
            if ($hasBankCutovers) {
                $report['warnings'][] = 'Use a managed backup to recover reviewed bank openings with their original ledger history.';
            }
            if (array_sum($verified['counts']) > 200) {
                $report['warnings'][] = 'The overview shows 200 mapping candidates. Complete paginated mapping review is available for every record; controlled execution needs a separate supported-mode plan and confirmation.';
            }
            $report['warnings'][] = 'Inspection creates no business records. Separate controlled execution may create selected supported masters, drafts or validated historical records after complete mapping and confirmation. Existing financial history, sequence history and active signing authority are never overwritten.';
            $status = 'reviewed';
        } catch (DomainException $failure) {
            $report['errors'][] = $failure->getMessage();
        } catch (\Throwable $failure) {
            // Do not put filenames, server paths, credentials or stack traces in a user-downloadable report.
            $report['errors'][] = 'The package could not be reviewed within the supported contract. No business records were changed.';
        }

        return DB::transaction(function () use ($id, $company, $actor, $status, $path, $absolute, $report, $completeCandidates) {
            $artifact = PortabilityArtifact::create(['id' => $id, 'company_id' => $company->id, 'user_id' => $actor->id, 'kind' => 'inspection', 'status' => $status,
                'path' => $path, 'sha256' => hash_file('sha256', $absolute), 'bytes' => filesize($absolute), 'summary' => ['counts' => $report['counts']],
                'report' => $report, 'expires_at' => now()->addHours(config('portability.retention_hours'))]);
            if ($status === 'reviewed') {
                foreach (array_chunk($completeCandidates, 100) as $offset => $chunk) {
                    DB::table('portability_review_records')->insert(array_map(fn ($candidate, $index) => [
                        'artifact_id' => $artifact->id, 'company_id' => $company->id, 'ordinal' => $offset * 100 + $index,
                        'entity' => $candidate['entity'], 'source_ref' => $candidate['source_ref'], 'classification' => $candidate['classification'],
                        'source_summary' => json_encode($candidate['source_summary'], JSON_THROW_ON_ERROR),
                        'label' => $candidate['label'], 'local_candidates' => json_encode($candidate['local_candidates'], JSON_THROW_ON_ERROR),
                        'allowed_choices' => json_encode($candidate['allowed_choices'], JSON_THROW_ON_ERROR), 'selected_choice' => 'skip',
                        'created_at' => now(), 'updated_at' => now(),
                    ], $chunk, array_keys($chunk)));
                }
            }
            app(AuditService::class)->record('portability.inspection.completed', null, [], ['status' => $status, 'counts' => $report['counts'], 'blocking_errors' => count($report['errors']), 'journals_posted' => 0], ['artifact_id' => $artifact->id], $company->id, $actor->id);

            return $artifact;
        });
    }

    public function savePlan(Company $company, User $actor, PortabilityArtifact $artifact, array $choices, bool $acknowledged): void
    {
        $this->access->artifact($actor, $company->id, $artifact, true);
        if (! $acknowledged) {
            throw new DomainException('Acknowledge the target-company mapping and inspection-only policy.');
        }
        DB::transaction(function () use ($company, $actor, $artifact, $choices) {
            $artifact = PortabilityArtifact::whereKey($artifact->id)->lockForUpdate()->firstOrFail();
            $this->assertCurrentPackage($artifact);
            $report = $artifact->report;
            if ($artifact->status !== 'reviewed' || $report['errors'] !== []) {
                throw new DomainException('Resolve the blocking inspection errors before planning.');
            }
            [, $digest] = $this->targetState($company, array_keys($report['counts']));
            if (! hash_equals($report['target_fingerprint'], $digest)) {
                throw new DomainException('Company records changed after inspection. Upload the package again to refresh duplicates and mappings.');
            }
            $allowed = array_column($report['candidates'], 'allowed_choices', 'source_ref');
            if (array_diff(array_keys($choices), array_keys($allowed)) !== []) {
                throw new DomainException('A mapping refers to an unavailable source record.');
            }
            $summary = ['created' => 0, 'mapped' => 0, 'skipped' => 0, 'proposed_new' => 0, 'journals_posted' => 0];
            foreach ($allowed as $source => $options) {
                $choice = $choices[$source] ?? 'skip';
                if (! is_string($choice) || ! in_array($choice, $options, true)) {
                    throw new DomainException('Choose only the proposed target-company mappings.');
                }
                $summary[$choice === 'skip' ? 'skipped' : ($choice === 'new' ? 'proposed_new' : 'mapped')]++;
                $choices[$source] = $choice;
            }
            ksort($choices);
            $expires = now()->addMinutes(config('portability.plan_minutes'))->toIso8601String();
            $fingerprint = hash('sha256', json_encode([$artifact->sha256, $company->id, $actor->id, $digest, $choices, $expires, (string) Str::uuid()], JSON_THROW_ON_ERROR));
            $report['plan'] = ['fingerprint' => $fingerprint, 'expires_at' => $expires, 'summary' => $summary, 'choices' => $choices, 'status' => 'current',
                'actor_id' => $actor->id, 'company_id' => $company->id, 'target_fingerprint' => $digest, 'package_sha256' => $artifact->sha256, 'execution_available' => false];
            $artifact->update(['report' => $report]);
            app(AuditService::class)->record('portability.plan.saved', null, [], ['summary' => $summary, 'choices_count' => count($choices), 'fingerprint' => $fingerprint], ['artifact_id' => $artifact->id], $company->id, $actor->id);
        });
    }

    public function checkPlan(Company $company, User $actor, PortabilityArtifact $artifact, string $fingerprint): void
    {
        $this->access->artifact($actor, $company->id, $artifact, true);
        $this->assertCurrentPackage($artifact);
        $plan = $artifact->report['plan'] ?? null;
        if (! is_array($plan) || ! hash_equals($plan['fingerprint'], $fingerprint) || $plan['actor_id'] !== $actor->id || $plan['company_id'] !== $company->id
            || now()->greaterThanOrEqualTo($plan['expires_at'])) {
            throw new DomainException('This plan is unavailable or expired. Inspect and save a new plan.');
        }
        [, $digest] = $this->targetState($company, array_keys($artifact->report['counts']));
        if (! hash_equals($plan['target_fingerprint'], $digest) || ! hash_equals($plan['package_sha256'], $artifact->sha256)) {
            throw new DomainException('The target company or package changed. Reinspect before planning again.');
        }
        app(AuditService::class)->record('portability.plan.rechecked', null, [], ['current' => true, 'journals_posted' => 0], ['artifact_id' => $artifact->id], $company->id, $actor->id);
    }

    private function assertCurrentPackage(PortabilityArtifact $artifact): void
    {
        if ($artifact->expires_at->isPast()) {
            throw new DomainException('The temporary package has expired. Upload it again for a fresh inspection.');
        }
        if (! hash_equals((string) $artifact->sha256, hash_file('sha256', $this->files->absolute($artifact)))) {
            throw new DomainException('The package changed after inspection. Upload it again.');
        }
    }

    public function targetState(Company $company, array $entities): array
    {
        $index = [];
        $hash = hash_init('sha256');
        $count = 0;
        sort($entities);
        foreach ($entities as $entity) {
            if (in_array($entity, ['audit_events', 'actors'], true)) {
                continue;
            }
            $this->graph->query($entity, $company->id)->orderBy($entity.'.id')->chunkById($entity === 'business_documents' ? 1 : 100,
                function ($rows) use ($company, $entity, &$index, $hash, &$count) {
                    foreach ($rows as $raw) {
                        $row = $this->graph->portable($entity, (array) $raw, $company);
                        if ($row === []) {
                            continue;
                        }
                        if (++$count > config('portability.max_records')) {
                            throw new DomainException('The target company is too large for this synchronous inspection. Ask your operator for a controlled migration review.');
                        }
                        $fingerprint = self::fingerprint($row);
                        hash_update($hash, $row['ref'].'|'.$fingerprint."\n");
                        $key = $this->identity($entity, $row);
                        $local = ['ref' => $row['ref'], 'label' => $this->label($row), 'key' => $key, 'fingerprint' => $fingerprint];
                        $index[$entity]['refs'][$row['ref']] = $local;
                        if ($key !== '' && count($index[$entity]['keys'][$key] ?? []) < 5) {
                            $index[$entity]['keys'][$key][] = $local;
                        }
                    }
                }, $entity.'.id', 'id');
        }

        return [$index, hash_final($hash)];
    }

    private function classify(string $entity, array $row, array $locals, bool $sameSource): array
    {
        $fingerprint = self::fingerprint($row);
        $identity = $this->identity($entity, $row);
        $matches = [];
        $kind = 'new';
        if ($sameSource && isset($locals['refs'][$row['ref']])) {
            $local = $locals['refs'][$row['ref']];
            $kind = hash_equals($fingerprint, $local['fingerprint']) ? 'exact' : 'conflict';
            $matches = [['ref' => $local['ref'], 'label' => $local['label']]];
        } elseif ($identity !== '' && isset($locals['keys'][$identity])) {
            $kind = 'likely_duplicate';
            $matches = array_map(fn ($local) => ['ref' => $local['ref'], 'label' => $local['label']], $locals['keys'][$identity]);
        }

        return ['classification' => $kind, 'matches' => $matches];
    }

    private function identity(string $entity, array $row): string
    {
        $fields = match ($entity) {
            'business_documents' => ['type', 'number', 'issue_date', 'currency'], 'quick_transactions' => ['transaction_no', 'transaction_date', 'currency'],
            'payments' => ['payment_no', 'payment_date', 'currency'], 'journal_entries' => ['entry_no', 'entry_date'], 'contacts' => ! empty($row['tax_id']) ? ['tax_id'] : (! empty($row['email']) ? ['email'] : ['type', 'name']),
            'accounts', 'tax_codes', 'projects' => ['code'], 'number_sequences', 'settings' => ['key'], 'bank_accounts' => ['bank_name', 'account_number', 'currency'],
            'attachments' => ['sha256'], 'currency_rates' => ['base_currency', 'currency', 'effective_date', 'rate'], 'document_templates' => ['name', 'version'],
            'migration_jobs', 'migration_imports' => ['source_sha256'], default => [],
        };
        if ($fields === []) {
            return '';
        }

        return mb_strtolower(implode('|', array_map(fn ($field) => (string) ($row[$field] ?? ''), $fields)));
    }

    private function label(array $row): string
    {
        return mb_substr((string) ($row['number'] ?? $row['transaction_no'] ?? $row['payment_no'] ?? $row['entry_no'] ?? $row['name'] ?? $row['code'] ?? $row['original_name'] ?? $row['key'] ?? $row['ref']), 0, 160);
    }

    public static function fingerprint(array $row): string
    {
        unset($row['ref'], $row['company_ref'], $row['created_at'], $row['updated_at']);
        $sort = function (mixed $value) use (&$sort): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value);
            }

            return array_map($sort, $value);
        };

        return hash('sha256', json_encode($sort($row), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }
}
