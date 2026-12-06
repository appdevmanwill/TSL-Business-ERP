<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Company;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

final class CashForecast
{
    public const WEEKS = 13;

    private const FLOWS = ['receipts' => 0, 'payments' => 0, 'posted_in' => 0, 'posted_out' => 0, 'planned_in' => 0, 'planned_out' => 0];

    private const EXPOSURE = ['receipts' => 0, 'payments' => 0, 'count' => 0];

    public function __construct(
        private FinancialStatementService $statements,
        private BusinessAnalysisService $analysis,
        private DocumentSettingsService $settings,
    ) {}

    public function projection(Company $company, CarbonImmutable $start, ?array $assumptions = null): array
    {
        $today = $start->toDateString();
        $last = $start->addDays(self::WEEKS * 7 - 1)->toDateString();
        $opening = $this->statements->cashBalance($company->id, $today);
        $baseline = $scenario = $rates = $unpriced = [];
        $undated = $baselineBeyond = $scenarioBeyond = self::EXPOSURE;
        $fallback = 0;
        foreach (['invoice' => 'receipts', 'bill' => 'payments'] as $type => $direction) {
            // The current plan uses all committed settlements, including any already-posted future payment.
            $documents = $this->analysis->outstandingDocuments($company->id, null, $type)->orderBy('d.id')
                ->select('d.issue_date', 'd.due_date', 'd.currency', 'd.exchange_rate', 'd.total_minor', 'settlements.settled', 'credits.credited')
                ->cursor();
            foreach ($documents as $document) {
                $open = SupportedMinor::difference($document->total_minor, SupportedMinor::sum([$document->settled ?? 0, $document->credited ?? 0]));
                if ($open <= 0) {
                    continue;
                }
                $currency = $document->currency;
                if (! array_key_exists($currency, $rates)) {
                    $rates[$currency] = $this->settings->resolveRate($company->id, $currency, $today);
                }
                $rate = $rates[$currency] ?? $document->exchange_rate;
                if (! $rate || $rate <= 0) {
                    $unpriced[$currency] ??= self::EXPOSURE + ['currency' => $currency];
                    $this->addExposure($unpriced[$currency], $direction, $open);

                    continue;
                }
                $fallback += (int) ($rates[$currency] === null);
                $minor = Money::baseAmount($open, $rate);
                if (! $document->due_date) {
                    $this->addExposure($undated, $direction, $minor);

                    continue;
                }
                $date = max($today, $document->due_date, $document->issue_date);
                $this->placeDocument($baseline, $baselineBeyond, $date, $last, $direction, $minor);
                if ($assumptions !== null) {
                    $delay = $direction === 'receipts' && $date <= $last ? $assumptions['receipt_delay_days'] : 0;
                    $expected = $delay ? CarbonImmutable::parse($date)->addDays($delay)->toDateString() : $date;
                    $this->placeDocument($scenario, $scenarioBeyond, $expected, $last, $direction, $minor);
                }
            }
        }

        $leases = DB::table('lease_periods as period')->join('company_leases as lease', 'lease.id', '=', 'period.company_lease_id')
            ->where('lease.company_id', $company->id)->where('lease.status', 'active')->where('lease.currency', $company->base_currency)
            ->whereColumn('period.paid_minor', '<', 'period.payment_minor')->orderBy('period.id')
            ->cursor(['period.due_on', 'period.payment_minor', 'period.paid_minor']);
        foreach ($leases as $period) {
            $minor = SupportedMinor::difference($period->payment_minor, $period->paid_minor);
            $date = max($today, $period->due_on);
            $this->placeDocument($baseline, $baselineBeyond, $date, $last, 'payments', $minor);
            if ($assumptions !== null) {
                $this->placeDocument($scenario, $scenarioBeyond, $date, $last, 'payments', $minor);
            }
        }

        foreach ($this->futureCash($company->id, $today, $last) as $row) {
            foreach (['posted_in', 'posted_out'] as $field) {
                $minor = SupportedMinor::amount($row->$field);
                $this->addFlow($baseline, $row->entry_date, $field, $minor);
                if ($assumptions !== null) {
                    $this->addFlow($scenario, $row->entry_date, $field, $minor);
                }
            }
        }
        foreach ($assumptions['entries'] ?? [] as $entry) {
            $this->addFlow($scenario, $entry['on'], $entry['direction'] === 'in' ? 'planned_in' : 'planned_out', $entry['amount_minor']);
        }

        return [
            'from' => $today, 'through' => $last, 'currency' => $company->base_currency, 'opening_minor' => $opening,
            'baseline' => $this->weeks($start, $opening, $baseline, $baselineBeyond),
            'scenario' => $assumptions !== null ? $this->weeks($start, $opening, $scenario, $scenarioBeyond) : null,
            'undated' => $undated, 'unpriced' => array_values($unpriced), 'original_rate_count' => $fallback,
        ];
    }

    private function placeDocument(array &$days, array &$beyond, string $date, string $last, string $direction, int $minor): void
    {
        if ($date > $last) {
            $this->addExposure($beyond, $direction, $minor);
        } else {
            $this->addFlow($days, $date, $direction, $minor);
        }
    }

    private function addExposure(array &$totals, string $direction, int $minor): void
    {
        $totals[$direction] = SupportedMinor::sum([$totals[$direction], $minor]);
        $totals['count']++;
    }

    private function addFlow(array &$days, string $date, string $direction, int $minor): void
    {
        $days[$date] ??= self::FLOWS;
        $days[$date][$direction] = SupportedMinor::sum([$days[$date][$direction], $minor]);
    }

    private function futureCash(int $company, string $today, string $last): iterable
    {
        $journals = DB::table('journal_lines as line')->join('journal_entries as journal', 'journal.id', '=', 'line.journal_entry_id')
            ->join('accounts as account', 'account.id', '=', 'line.account_id')
            ->where('journal.company_id', $company)->where('account.company_id', $company)
            ->where('journal.status', 'posted')->where('journal.entry_date', '>', $today)->where('journal.entry_date', '<=', $last)
            ->where(fn ($query) => $query->whereNull('journal.source_type')->orWhereNotIn('journal.source_type', ['bank_transfer', 'bank_transfer_reversal', 'bank_revaluation', BankCarryingReplay::ADJUSTMENT]))
            ->where('account.type', 'asset')->whereIn('account.subtype', ['cash', 'bank'])
            ->groupBy('journal.id', 'journal.entry_date')->selectRaw('journal.entry_date, SUM(line.debit_minor - line.credit_minor) as movement');

        return DB::query()->fromSub($journals, 'cash_postings')->groupBy('entry_date')->orderBy('entry_date')
            ->selectRaw('entry_date, SUM(CASE WHEN movement > 0 THEN movement ELSE 0 END) as posted_in,
                SUM(CASE WHEN movement < 0 THEN -movement ELSE 0 END) as posted_out')->get();
    }

    private function weeks(CarbonImmutable $date, int $cash, array $days, array $beyond): array
    {
        $lowest = $cash;
        $firstDeficit = $cash < 0 ? $date->toDateString() : null;
        $weeks = [];
        for ($week = 1; $week <= self::WEEKS; $week++) {
            $opening = $minimum = $cash;
            $from = $date->toDateString();
            $totals = self::FLOWS;
            for ($day = 0; $day < 7; $day++, $date = $date->addDay()) {
                $on = $date->toDateString();
                $flows = $days[$on] ?? self::FLOWS;
                foreach ($flows as $kind => $minor) {
                    $totals[$kind] = SupportedMinor::sum([$totals[$kind], $minor]);
                }
                $in = SupportedMinor::sum([$flows['receipts'], $flows['posted_in'], $flows['planned_in']]);
                $out = SupportedMinor::sum([$flows['payments'], $flows['posted_out'], $flows['planned_out']]);
                $cash = SupportedMinor::sum([$cash, SupportedMinor::difference($in, $out)]);
                $minimum = min($minimum, $cash);
                if ($cash < 0) {
                    $firstDeficit ??= $on;
                }
            }
            $lowest = min($lowest, $minimum);
            $weeks[] = $totals + ['week' => $week, 'from' => $from, 'through' => $date->subDay()->toDateString(),
                'opening_minor' => $opening, 'closing_minor' => $cash, 'lowest_minor' => $minimum];
        }

        return ['weeks' => $weeks, 'lowest_minor' => $lowest, 'first_deficit_on' => $firstDeficit, 'closing_minor' => $cash, 'beyond' => $beyond];
    }
}
