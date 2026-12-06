<?php

namespace App\Services;

use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\InvoiceOccurrence;
use App\Models\InvoiceSchedule;
use App\Models\User;
use Carbon\CarbonImmutable;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecurringInvoiceService
{
    public const SOURCE_STATES = ['approved', 'posted', 'paid'];

    public function __construct(private DocumentService $documents, private AuditService $audit) {}

    public function canPrepare(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'billing.view')
            && $actor->hasPermission($company->id, 'billing.prepare')
            && $actor->hasPermission($company->id, 'documents.view')
            && $actor->hasPermission($company->id, 'documents.create');
    }

    public function canReview(Company $company, User $actor): bool
    {
        return $actor->hasPermission($company->id, 'billing.view')
            && $actor->hasPermission($company->id, 'billing.review')
            && $actor->hasPermission($company->id, 'documents.view')
            && $actor->hasPermission($company->id, 'documents.approve');
    }

    public function prepare(Company $company, User $actor, array $input): InvoiceSchedule
    {
        abort_unless($this->canPrepare($company, $actor), 403);

        return DB::transaction(function () use ($company, $actor, $input) {
            CompanyLock::acquire($company->id);
            $source = $this->source($company, (int) $input['source_document_id']);
            $date = CarbonImmutable::parse($input['starts_on']);
            $reference = mb_strtolower($input['reference']);
            if ($input['starts_on'] <= $source->issue_date->toDateString() || $input['starts_on'] < $company->localNow()->toDateString()) {
                throw new DomainException('Choose a first recurring date from today onward and after the original invoice date.');
            }
            if (($input['month_end'] ?? false) && $date->day !== $date->daysInMonth) {
                throw new DomainException('Choose a month-end date for month-end billing.');
            }
            if (InvoiceSchedule::where('company_id', $company->id)
                ->where(fn ($query) => $query->where('claimed_reference', $reference)->orWhere('claimed_source_id', $source->id))
                ->lockForUpdate()->first(['id'])) {
                throw new DomainException('There is already an open schedule for this invoice or billing reference.');
            }
            $previous = InvoiceSchedule::where('company_id', $company->id)
                ->where(fn ($query) => $query->where('reference_key', $reference)->orWhere('source_document_id', $source->id));
            if (InvoiceOccurrence::whereIn('invoice_schedule_id', $previous->select('id'))->where('scheduled_on', '>=', $input['starts_on'])
                ->sharedLock()->first(['id'])) {
                throw new DomainException('Choose a first date after every occurrence already recorded for this invoice or billing reference.');
            }
            $schedule = InvoiceSchedule::create(['company_id' => $company->id, 'source_document_id' => $source->id,
                'claimed_source_id' => $source->id, 'claimed_reference' => $reference, 'reference_key' => $reference, 'status' => 'pending',
                'prepared_by' => $actor->id, 'reference' => $input['reference'], 'source_digest' => $this->sourceDigest($source),
                'starts_on' => $input['starts_on'], 'ends_on' => $input['ends_on'] ?? null, 'next_on' => $input['starts_on'],
                'month_end' => $input['month_end'] ?? false, 'interval_months' => $input['interval_months'], 'due_days' => $input['due_days']]);
            $this->event($schedule, 'submitted', $actor->id);

            return $schedule;
        }, 3);
    }

    public function decide(Company $company, InvoiceSchedule $schedule, User $actor, string $decision, ?string $note): void
    {
        abort_unless($this->canReview($company, $actor), 403);
        DB::transaction(function () use ($company, $schedule, $actor, $decision, $note) {
            $schedule = $this->lock($company, $schedule->id);
            abort_if($schedule->prepared_by === $actor->id, 403, 'Another authorized user must review this schedule.');
            $newStatus = match ($decision) {
                'approve' => $schedule->status === 'pending' ? 'active' : null,
                'decline' => $schedule->status === 'pending' ? 'declined' : null,
                'pause' => $schedule->status === 'active' ? 'paused' : null,
                'resume' => $schedule->status === 'paused' ? 'active' : null,
                'end' => in_array($schedule->status, ['paused', 'active'], true) ? 'ended' : null,
            };
            if (! $newStatus) {
                throw new DomainException('This schedule has already changed. Reload to see the available actions.');
            }
            if ($newStatus === 'active') {
                $this->requirePreparer($company, $schedule);
                $this->reviewedSource($company, $schedule);
                if ($decision === 'approve' && $schedule->starts_on->toDateString() < $company->localNow()->toDateString()) {
                    throw new DomainException('The intended start date has passed. Decline and submit a schedule with a current start date.');
                }
            }
            $changes = ['status' => $newStatus, 'retry_after' => null, 'last_error' => null];
            if ($schedule->status === 'pending') {
                $changes += ['reviewed_by' => $actor->id, 'reviewed_at' => now(), 'review_note' => $note];
            }
            if (in_array($newStatus, ['declined', 'ended'], true)) {
                $changes += ['claimed_source_id' => null, 'claimed_reference' => null, 'next_on' => null];
            }
            $schedule->update($changes);
            $this->event($schedule, $newStatus, $actor->id, $note);
        }, 3);
    }

    public function generate(Company $company, InvoiceSchedule $schedule, string $scheduledOn, ?User $actor): ?BusinessDocument
    {
        if ($actor) {
            abort_unless($schedule->company_id === $company->id && $schedule->prepared_by === $actor->id && $this->canPrepare($company, $actor), 403);
        }
        try {
            return DB::transaction(function () use ($company, $schedule, $scheduledOn, $actor) {
                $schedule = $this->lock($company, $schedule->id);
                $today = $company->localNow();
                if ($schedule->status !== 'active' || ! $schedule->reviewed_at
                    || $schedule->next_on?->toDateString() !== $scheduledOn || $scheduledOn > $today->toDateString()) {
                    return null;
                }
                $preparer = $this->requirePreparer($company, $schedule);
                $source = $this->reviewedSource($company, $schedule);
                $draft = $this->documents->copyScheduledInvoice($source, $preparer->id, $today->toDateString(), $today->addDays($schedule->due_days)->toDateString());
                $schedule->occurrences()->create(['business_document_id' => $draft->id, 'scheduled_on' => $scheduledOn,
                    'kind' => 'generated', 'actor_id' => $actor?->id]);
                $this->advance($schedule);
                $this->event($schedule, 'generated', $actor?->id, scheduledOn: $scheduledOn, documentId: $draft->id);

                return $draft;
            }, 3);
        } catch (DomainException|ValidationException|ModelNotFoundException $error) {
            $note = $error instanceof DomainException ? mb_substr($error->getMessage(), 0, 240)
                : 'Review the invoice source, company settings and selected accounts before retrying.';
            InvoiceSchedule::where('company_id', $company->id)->whereKey($schedule->id)->where('status', 'active')->where('next_on', $scheduledOn)
                ->update(['last_error' => $note, 'retry_after' => now()->addHours(6)]);
            throw new DomainException($note, 0, $error);
        }
    }

    public function skip(Company $company, InvoiceSchedule $schedule, User $actor, string $scheduledOn, string $note): void
    {
        abort_unless($this->canReview($company, $actor), 403);
        DB::transaction(function () use ($company, $schedule, $actor, $scheduledOn, $note) {
            $schedule = $this->lock($company, $schedule->id);
            abort_if($schedule->prepared_by === $actor->id, 403, 'Another authorized user must review this schedule.');
            if (! in_array($schedule->status, ['active', 'paused'], true) || $schedule->next_on?->toDateString() !== $scheduledOn
                || $scheduledOn > $company->localNow()->toDateString()) {
                throw new DomainException('Only the current due occurrence may be skipped.');
            }
            $schedule->occurrences()->create(['scheduled_on' => $scheduledOn, 'kind' => 'skipped', 'actor_id' => $actor->id, 'note' => $note]);
            $this->advance($schedule);
            $this->event($schedule, 'skipped', $actor->id, $note, $scheduledOn);
        }, 3);
    }

    public function due(int $limit, ?int $companyId = null): iterable
    {
        $lastLocalDate = now('UTC')->addDay()->toDateString();
        $schedules = InvoiceSchedule::where('status', 'active')->whereNotNull('reviewed_at')->where('next_on', '<=', $lastLocalDate)
            ->where(fn ($query) => $query->whereNull('retry_after')->orWhere('retry_after', '<=', now()))
            ->when($companyId, fn ($query) => $query->where('company_id', $companyId));
        $processed = 0;
        foreach ($schedules->lazyById(100) as $schedule) {
            $company = Company::where('active', true)->find($schedule->company_id);
            if (! $company || $schedule->next_on->toDateString() > $company->localNow()->toDateString()) {
                continue;
            }
            yield [$company, $schedule];
            if (++$processed >= $limit) {
                break;
            }
        }
    }

    private function advance(InvoiceSchedule $schedule): void
    {
        $first = $schedule->starts_on;
        $current = $schedule->next_on;
        $months = ($current->year - $first->year) * 12 + $current->month - $first->month + $schedule->interval_months;
        $next = $first->addMonthsNoOverflow($months);
        if ($schedule->month_end) {
            $next = $next->endOfMonth()->startOfDay();
        }
        if ($next->year > 9999 || ($schedule->ends_on && $next->greaterThan($schedule->ends_on))) {
            $schedule->update(['status' => 'completed', 'next_on' => null, 'claimed_source_id' => null, 'claimed_reference' => null,
                'last_error' => null, 'retry_after' => null]);

            return;
        }
        $schedule->update(['next_on' => $next->toDateString(), 'last_error' => null, 'retry_after' => null]);
    }

    private function lock(Company $company, int $scheduleId): InvoiceSchedule
    {
        return InvoiceSchedule::where('company_id', $company->id)->lockForUpdate()->findOrFail($scheduleId);
    }

    private function source(Company $company, int $id): BusinessDocument
    {
        $source = BusinessDocument::where('company_id', $company->id)->where('type', 'invoice')->lockForUpdate()->findOrFail($id);
        if (! in_array($source->status, self::SOURCE_STATES, true) || ! $source->contact_id
            || ! $source->contact()->where('company_id', $company->id)->whereIn('type', ['customer', 'both'])->exists()
            || ($source->metadata['recurring_invoice'] ?? false)) {
            throw new DomainException('Choose an approved or posted original invoice linked to a customer.');
        }

        return $source;
    }

    public function sourceDigest(BusinessDocument $source, ?Collection $items = null): string
    {
        $fields = $source->only(['contact_id', 'project_id', 'type', 'issue_date', 'due_date', 'currency', 'subtotal_minor', 'tax_minor', 'total_minor',
            'reference', 'notes', 'terms', 'presentation', ...FinancialDimensions::FIELDS]);
        if ($source->service_contract_id) {
            $fields['service_contract_id'] = $source->service_contract_id;
        }
        $fields['issue_date'] = $source->issue_date->toDateString();
        $fields['due_date'] = $source->due_date?->toDateString();
        $fields['accounting'] = $source->metadata['document_adjustments']['input'] ?? null;
        $lines = ($items ?? $source->lines()->get())->map(fn ($line) => $line->only(['account_id', 'tax_code_id', 'description', 'uom', 'brand',
            'quantity', 'unit_price_minor', 'discount_rate']) + ['custom_values' => $line->metadata['custom_values'] ?? []])->all();

        $canonical = function (mixed $value) use (&$canonical): mixed {
            if (! is_array($value)) {
                return $value;
            }
            if (! array_is_list($value)) {
                ksort($value);
            }
            foreach ($value as $k => $v) {
                $value[$k] = $canonical($v);
            }

            return $value;
        };

        return hash('sha256', json_encode($canonical([$fields, $lines]), JSON_THROW_ON_ERROR));
    }

    private function reviewedSource(Company $company, InvoiceSchedule $schedule): BusinessDocument
    {
        $source = $this->source($company, $schedule->source_document_id);
        if (! hash_equals($schedule->source_digest, $this->sourceDigest($source))) {
            throw new DomainException('The original invoice terms changed. Review the agreement and submit a replacement schedule.');
        }

        return $source;
    }

    private function requirePreparer(Company $company, InvoiceSchedule $schedule): User
    {
        $preparer = User::where('status', 'active')->find($schedule->prepared_by);
        if (! $company->active || ! $preparer || ! $this->canPrepare($company, $preparer)) {
            throw new DomainException('The schedule preparer no longer has access. An authorized preparer can submit a replacement schedule.');
        }

        return $preparer;
    }

    private function event(InvoiceSchedule $schedule, string $event, ?int $actor, ?string $note = null, ?string $scheduledOn = null, ?int $documentId = null): void
    {
        $this->audit->record('invoice_schedule.'.$event, $schedule,
            after: ['reference' => $schedule->reference, 'status' => $schedule->status, 'next_on' => $schedule->next_on?->toDateString(),
                'scheduled_on' => $scheduledOn, 'business_document_id' => $documentId, 'note' => $note],
            companyId: $schedule->company_id, userId: $actor);
    }
}
