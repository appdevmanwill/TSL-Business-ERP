<?php

namespace App\Services\Portability;

use App\Models\Company;
use App\Models\PortabilityArtifact;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

/** Complete mapping review is separate from the retained M3 inspection-only overview. */
final class RestoreMapping
{
    public const MASTER_ENTITIES = ['accounts', 'contacts', 'projects', 'asset_policies', 'tax_codes', 'bank_accounts', 'products', 'warehouses', 'branches', 'departments', 'cost_centres'];

    public const HISTORY_ENTITIES = ['business_documents', 'business_document_lines', 'journal_entries', 'journal_lines', 'payments', 'payment_allocations', 'quick_transactions', 'attachments', 'fixed_assets'];

    public function authorize(Company $company, User $actor, PortabilityArtifact $artifact): void
    {
        app(PortabilityAccess::class)->artifact($actor, $company->id, $artifact, true);
        if ($artifact->kind !== 'inspection' || $artifact->status !== 'reviewed' || $artifact->expires_at->isPast()) {
            throw new DomainException('Use an unexpired, successfully reviewed package. Re-upload older packages to enable complete mapping review.');
        }
        $path = app(PrivateArtifacts::class)->absolute($artifact);
        if (! hash_equals((string) $artifact->sha256, hash_file('sha256', $path))) {
            throw new DomainException('The package changed. Re-upload and review it.');
        }
    }

    public function page(Company $company, User $actor, PortabilityArtifact $artifact, int $page): array
    {
        $this->authorize($company, $actor, $artifact);
        $query = DB::table('portability_review_records')->where('company_id', $company->id)->where('artifact_id', $artifact->id);
        $rows = $query->orderBy('ordinal')->paginate(50, ['*'], 'page', max(1, $page));
        $rows->through(function ($row) use ($company) {
            $row->source_summary = json_decode($row->source_summary, true, flags: JSON_THROW_ON_ERROR);
            $row->local_candidates = json_decode($row->local_candidates, true, flags: JSON_THROW_ON_ERROR);
            $row->allowed_choices = json_decode($row->allowed_choices, true, flags: JSON_THROW_ON_ERROR);
            if ($this->supportsNew($row->entity, $row->source_summary) && ! in_array('new', $row->allowed_choices, true)) {
                $row->allowed_choices[] = 'new';
            }
            if ($row->entity === 'actors') {
                $row->local_candidates = DB::table('company_user')->join('users', 'users.id', '=', 'company_user.user_id')
                    ->where('company_user.company_id', $company->id)->where('company_user.status', 'active')->where('users.status', 'active')
                    ->get(['users.id', 'users.name'])->map(fn ($user) => ['ref' => 'actors:'.$user->id, 'label' => $user->name])->all();
                $row->allowed_choices = ['skip', ...array_column($row->local_candidates, 'ref')];
            }
            unset($row->company_id, $row->created_at, $row->updated_at);

            return $row;
        });

        return $rows->toArray();
    }

    public function save(Company $company, User $actor, PortabilityArtifact $artifact, array $choices): void
    {
        $this->authorize($company, $actor, $artifact);
        abort_unless($actor->hasPermission($company->id, 'portability.execute'), 403);
        if (count($choices) > 50) {
            throw new DomainException('Save at most one 50-record review page at a time.');
        }
        DB::transaction(function () use ($company, $artifact, $choices) {
            PortabilityArtifact::whereKey($artifact->id)->lockForUpdate()->firstOrFail();
            foreach ($choices as $source => $choice) {
                $row = DB::table('portability_review_records')->where('artifact_id', $artifact->id)->where('company_id', $company->id)->where('source_ref', $source)->first();
                if (! $row || ! is_string($choice)) {
                    throw new DomainException('The mapping source is unavailable.');
                }
                $allowed = json_decode($row->allowed_choices, true, flags: JSON_THROW_ON_ERROR);
                if ($this->supportsNew($row->entity, json_decode($row->source_summary, true, flags: JSON_THROW_ON_ERROR))) {
                    $allowed[] = 'new';
                }
                if ($row->entity === 'actors') {
                    $allowed = ['skip'];
                    if (preg_match('/\Aactors:([1-9][0-9]*)\z/D', $choice, $match) && User::find($match[1])?->isCompanyMember($company->id)) {
                        $allowed[] = $choice;
                    }
                }
                if (! in_array($choice, $allowed, true)) {
                    throw new DomainException('Choose a supported current-company target or an explicitly supported new record.');
                }
                DB::table('portability_review_records')->where('id', $row->id)->update(['selected_choice' => $choice, 'updated_at' => now()]);
            }
            $report = $artifact->fresh()->report;
            unset($report['execution_plan']);
            $artifact->update(['report' => $report]);
        });
    }

    public function state(Company $company, PortabilityArtifact $artifact): string
    {
        return app(RestoreInspection::class)->targetState($company, array_keys($artifact->report['counts']))[1];
    }

    private function supportsNew(string $entity, array $source): bool
    {
        return in_array($entity, [...self::MASTER_ENTITIES, ...self::HISTORY_ENTITIES], true)
            && ($entity !== 'projects' || (empty($source['has_project_changes']) && empty($source['has_service_contract'])))
            && ($entity !== 'business_documents' || (empty($source['contract_billing']) && empty($source['recurring_invoice'])))
            && ($entity !== 'journal_entries' || (empty($source['has_labour_allocation'])
                && ! in_array($source['source_type'] ?? null, ['labour_allocation', 'labour_allocation_reversal', 'contract_recognition', 'payroll_run', 'payroll_reversal', 'payroll_settlement', 'payroll_settlement_return'], true)));
    }

    public function choices(Company $company, PortabilityArtifact $artifact): array
    {
        return DB::table('portability_review_records')->where('company_id', $company->id)->where('artifact_id', $artifact->id)->orderBy('ordinal')->pluck('selected_choice', 'source_ref')->all();
    }
}
