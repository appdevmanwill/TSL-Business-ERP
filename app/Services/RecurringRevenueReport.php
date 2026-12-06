<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Company;
use App\Models\InvoiceSchedule;

final class RecurringRevenueReport
{
    public function __construct(private RecurringInvoiceService $billing) {}

    public function current(Company $company, string $today): array
    {
        $totals = $rows = [];
        $schedules = InvoiceSchedule::where('company_id', $company->id)->whereIn('status', ['active', 'paused'])
            ->whereNotNull('reviewed_at')->with(['source' => fn ($query) => $query->where('company_id', $company->id)->with([
                'lines', 'contact' => fn ($contacts) => $contacts->where('company_id', $company->id)->whereIn('type', ['customer', 'both']),
            ])]);
        foreach ($schedules->lazyById(100) as $schedule) {
            $status = $this->coverage($schedule, $today);
            $source = $schedule->source;
            $yearly = null;
            if ($status === 'included') {
                // All supported billing intervals divide evenly into one year.
                $yearly = SupportedMinor::amount($source->subtotal_minor * intdiv(12, $schedule->interval_months));
                $currency = $source->currency;
                $totals[$currency] ??= ['currency' => $currency, 'arr_minor' => 0, 'schedule_count' => 0];
                $totals[$currency]['arr_minor'] = SupportedMinor::sum([$totals[$currency]['arr_minor'], $yearly]);
                $totals[$currency]['schedule_count']++;
            }
            $rows[] = [
                'id' => $schedule->id, 'reference' => $schedule->reference, 'customer' => $source?->contact?->name,
                'currency' => $source?->currency, 'net_minor' => $status === 'review' ? null : SupportedMinor::amount($source->subtotal_minor),
                'interval_months' => $schedule->interval_months, 'status' => $status,
                'starts_on' => $schedule->starts_on->toDateString(), 'ends_on' => $schedule->ends_on?->toDateString(),
                'next_on' => $schedule->next_on?->toDateString(), 'retry_needed' => $schedule->last_error !== null,
                'arr_minor' => $yearly,
            ];
        }
        ksort($totals);
        foreach ($totals as &$total) {
            $total['mrr_minor'] = Money::proportion($total['arr_minor'], 1, 12);
        }
        unset($total);

        return ['totals' => array_values($totals), 'schedules' => $rows];
    }

    private function coverage(InvoiceSchedule $schedule, string $today): string
    {
        $source = $schedule->source;
        if (! $source || $source->type !== 'invoice' || ! $source->contact || ($source->metadata['recurring_invoice'] ?? false)
            || ! in_array($source->status, RecurringInvoiceService::SOURCE_STATES, true) || $source->subtotal_minor < 0
            || ! in_array($schedule->interval_months, [1, 3, 12], true)
            || ! hash_equals($schedule->source_digest, $this->billing->sourceDigest($source, $source->lines))) {
            return 'review';
        }
        if ($schedule->ends_on && $schedule->ends_on->toDateString() < $today) {
            return 'term_ended';
        }
        if ($schedule->status === 'paused') {
            return 'paused';
        }
        if ($schedule->starts_on->toDateString() > $today) {
            return 'upcoming';
        }

        return $schedule->next_on && $schedule->next_on >= $schedule->starts_on
            && (! $schedule->ends_on || $schedule->next_on <= $schedule->ends_on) ? 'included' : 'review';
    }
}
