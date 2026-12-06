<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Project;
use App\Models\QuickTransaction;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/** Read-only transaction register exports. Stored financial values remain authoritative. */
final class TransactionExportService
{
    public const XLSX_LIMIT = 5000;

    public const PDF_LIMIT = 500;

    public const RANGES = ['all', 'today', '7days', 'month', 'quarter', 'year', 'custom'];

    public function filters(Company $company, array $input): array
    {
        $validated = validator($input, [
            'range' => ['nullable', Rule::in(self::RANGES)],
            'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
            'q' => 'nullable|string|max:120', 'type' => 'nullable|in:income,expense', 'status' => 'nullable|in:draft,posted',
            // Historical transactions may use a currency disabled for new entries.
            'currency' => ['nullable', Rule::in(DocumentSettingsService::CURRENCIES)],
            'account_id' => ['nullable', 'integer', Rule::exists('accounts', 'id')->where('company_id', $company->id)],
            'contact_id' => ['nullable', 'integer', Rule::exists('contacts', 'id')->where('company_id', $company->id)],
            'project_id' => ['nullable', 'integer', Rule::exists('projects', 'id')->where('company_id', $company->id)],
        ])->validate();
        $range = $validated['range'] ?? ((! empty($validated['from']) || ! empty($validated['to'])) ? 'custom' : 'all');
        $today = $company->localNow()->startOfDay();
        [$from, $to] = match ($range) {
            'today' => [$today->toDateString(), $today->toDateString()],
            '7days' => [$today->copy()->subDays(6)->toDateString(), $today->toDateString()],
            'month' => [$today->copy()->startOfMonth()->toDateString(), $today->toDateString()],
            'quarter' => [$today->copy()->firstOfQuarter()->toDateString(), $today->toDateString()],
            'year' => [$today->copy()->startOfYear()->toDateString(), $today->toDateString()],
            'custom' => [$validated['from'] ?? null, $validated['to'] ?? null],
            default => [null, null],
        };
        if ($range === 'custom' && (! $from || ! $to)) {
            throw ValidationException::withMessages(['from' => 'Choose both a start date and an end date for a custom report.']);
        }

        return ['range' => $range, 'from' => $from, 'to' => $to, 'q' => trim($validated['q'] ?? ''),
            'type' => $validated['type'] ?? '', 'currency' => $validated['currency'] ?? '', 'status' => $validated['status'] ?? '',
            'account_id' => isset($validated['account_id']) ? (int) $validated['account_id'] : null,
            'contact_id' => isset($validated['contact_id']) ? (int) $validated['contact_id'] : null,
            'project_id' => isset($validated['project_id']) ? (int) $validated['project_id'] : null];
    }

    public function query(Company $company, array $filters): Builder
    {
        $query = QuickTransaction::where('quick_transactions.company_id', $company->id);
        if ($filters['from']) {
            $query->whereDate('transaction_date', '>=', $filters['from']);
        }
        if ($filters['to']) {
            $query->whereDate('transaction_date', '<=', $filters['to']);
        }
        foreach (['type', 'currency', 'contact_id', 'project_id'] as $key) {
            if ($filters[$key] !== '' && $filters[$key] !== null) {
                $query->where($key, $filters[$key]);
            }
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if ($filters['account_id']) {
            $query->where(fn (Builder $accounts) => $accounts->where('category_account_id', $filters['account_id'])->orWhere('cash_account_id', $filters['account_id']));
        }
        if ($filters['q'] !== '') {
            // LIKE is parameter bound. Treat SQL wildcard characters as literal search text.
            $search = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filters['q']).'%';
            $query->where(function (Builder $text) use ($search) {
                $text->whereRaw("transaction_no LIKE ? ESCAPE '!'", [$search])
                    ->orWhereRaw("description LIKE ? ESCAPE '!'", [$search])->orWhereRaw("reference LIKE ? ESCAPE '!'", [$search]);
            });
        }

        return $query;
    }

    public function data(Company $company, array $filters, bool $showCreators, bool $showJournals, string $format): array
    {
        $limit = $format === 'pdf' ? self::PDF_LIMIT : self::XLSX_LIMIT;
        $transactions = $this->query($company, $filters)->orderBy('transaction_date')->orderBy('id')->limit($limit + 1)->get();
        if ($transactions->count() > $limit) {
            throw ValidationException::withMessages(['export' => strtoupper($format).' exports support up to '.number_format($limit).' transactions. Narrow the date range or filters and try again.']);
        }
        $rows = $this->rows($company, $transactions, $showCreators, $showJournals);
        $summary = [];
        foreach ($rows as $row) {
            $currency = $row['currency'];
            $summary[$currency] ??= ['currency' => $currency, 'count' => 0, 'income_minor' => 0, 'expense_minor' => 0,
                'base_income_minor' => 0, 'base_expense_minor' => 0];
            $summary[$currency]['count']++;
            $type = $row['type'];
            $summary[$currency][$type.'_minor'] = SupportedMinor::sum([$summary[$currency][$type.'_minor'], $row['total_minor']]);
            $summary[$currency]['base_'.$type.'_minor'] = SupportedMinor::sum([$summary[$currency]['base_'.$type.'_minor'], $row['base_total_minor']]);
        }
        ksort($summary);
        foreach ($summary as &$group) {
            $group['net_minor'] = SupportedMinor::difference($group['income_minor'], $group['expense_minor']);
            $group['base_net_minor'] = SupportedMinor::difference($group['base_income_minor'], $group['base_expense_minor']);
        }
        unset($group);

        return ['company' => $company, 'filters' => $filters, 'filterLabels' => $this->filterLabels($company, $filters),
            'rows' => $rows, 'summary' => array_values($summary), 'showCreators' => $showCreators,
            'showJournals' => $showJournals, 'generatedAt' => $company->localNow()->format('Y-m-d H:i:s T'),
            'money' => static fn (int $amount): string => Money::toDecimal($amount)];
    }

    private function rows(Company $company, Collection $transactions, bool $showCreators, bool $showJournals): array
    {
        $accounts = Account::where('company_id', $company->id)->whereIn('id', $transactions->pluck('category_account_id')->merge($transactions->pluck('cash_account_id')))
            ->get(['id', 'code', 'name'])->keyBy('id');
        $contacts = Contact::where('company_id', $company->id)->whereIn('id', $transactions->pluck('contact_id')->filter())->pluck('name', 'id');
        $projects = Project::where('company_id', $company->id)->whereIn('id', $transactions->pluck('project_id')->filter())->get(['id', 'code', 'name'])->keyBy('id');
        // Export a creator's display name only, never their login/email or global profile record.
        $creators = $showCreators ? DB::table('users')->join('company_user', 'company_user.user_id', '=', 'users.id')
            ->where('company_user.company_id', $company->id)->whereIn('users.id', $transactions->pluck('created_by')->filter())
            ->select(['users.id', 'users.name', 'users.display_name'])->get()->keyBy('id') : collect();
        $journals = $showJournals ? DB::table('journal_entries')->where('company_id', $company->id)->where('source_type', 'quick_transaction')
            ->whereIn('source_id', $transactions->modelKeys())->where('status', 'posted')->pluck('entry_no', 'source_id') : collect();

        return $transactions->map(function (QuickTransaction $transaction) use ($company, $accounts, $contacts, $projects, $creators, $journals) {
            $category = $accounts->get($transaction->category_account_id);
            $cash = $accounts->get($transaction->cash_account_id);
            $project = $projects->get($transaction->project_id);
            $creator = $creators->get($transaction->created_by);
            $total = SupportedMinor::amount($transaction->total_minor);
            Money::assertCurrencyRate($company->base_currency, $transaction->currency, (string) $transaction->exchange_rate);

            return ['date' => $transaction->transaction_date->toDateString(), 'number' => $transaction->transaction_no,
                'reference' => $transaction->reference ?? '', 'description' => $transaction->description,
                'type' => $transaction->type, 'category' => $category ? $category->code.' · '.$category->name : 'Unavailable account',
                'cash_account' => $cash ? $cash->code.' · '.$cash->name : 'Unavailable account', 'contact' => $contacts->get($transaction->contact_id, ''),
                'project' => $project ? $project->code.' · '.$project->name : '', 'currency' => $transaction->currency,
                'subtotal_minor' => SupportedMinor::amount($transaction->subtotal_minor), 'tax_minor' => SupportedMinor::amount($transaction->tax_minor),
                'total_minor' => $total, 'rate' => (string) $transaction->exchange_rate,
                'base_total_minor' => Money::baseAmount($total, (string) $transaction->exchange_rate),
                'status' => $transaction->status, 'creator' => $creator ? ($creator->display_name ?: $creator->name) : '',
                'source' => 'Quick transaction', 'journal' => $journals->get($transaction->id, '')];
        })->all();
    }

    private function filterLabels(Company $company, array $filters): array
    {
        $labels = ['Period' => $filters['from'] ? $filters['from'].' to '.$filters['to'] : 'All dates',
            'Type' => $filters['type'] ?: 'Income and expense', 'Currency' => $filters['currency'] ?: 'All currencies, summarized separately'];
        if ($filters['q']) {
            $labels['Search'] = $filters['q'];
        }
        if (! empty($filters['status'])) {
            $labels['Status'] = $filters['status'] === 'draft' ? 'Awaiting review' : 'Posted';
        }
        foreach (['account_id' => [Account::class, 'Account'], 'contact_id' => [Contact::class, 'Contact'], 'project_id' => [Project::class, 'Project']] as $key => [$model, $label]) {
            if ($filters[$key]) {
                $labels[$label] = $model::where('company_id', $company->id)->whereKey($filters[$key])->value('name') ?? 'Unavailable';
            }
        }

        return $labels;
    }

    public function xlsx(array $data, string $path): string
    {
        $book = new Spreadsheet;
        try {
            $sheet = $book->getActiveSheet();
            $sheet->setTitle('Transactions');
            $headers = ['Date', 'Transaction number', 'Reference', 'Description', 'Type', 'Category account', 'Cash or bank account', 'Contact', 'Project', 'Currency', 'Subtotal', 'Tax', 'Total incl tax', 'Saved rate to '.$data['company']->base_currency, 'Total in '.$data['company']->base_currency, 'Status', 'Source'];
            if ($data['showCreators']) {
                $headers[] = 'Created by';
            }
            if ($data['showJournals']) {
                $headers[] = 'Original journal reference';
            }
            $this->writeRow($sheet, 1, $headers);
            foreach ($data['rows'] as $index => $row) {
                $values = [$row['date'], $row['number'], $row['reference'], $row['description'], $row['type'], $row['category'], $row['cash_account'], $row['contact'], $row['project'], $row['currency'],
                    Money::toDecimal($row['subtotal_minor']), Money::toDecimal($row['tax_minor']), Money::toDecimal($row['total_minor']), $row['rate'], Money::toDecimal($row['base_total_minor']), $row['status'], $row['source']];
                if ($data['showCreators']) {
                    $values[] = $row['creator'];
                }
                if ($data['showJournals']) {
                    $values[] = $row['journal'];
                }
                $this->writeRow($sheet, $index + 2, $values);
            }
            $this->formatSheet($sheet, count($headers), count($data['rows']) + 1);
            $sheet->getColumnDimension('D')->setWidth(48);
            foreach (['F', 'G', 'H', 'I'] as $column) {
                $sheet->getColumnDimension($column)->setWidth(28);
            }
            $summary = $book->createSheet()->setTitle('Currency Summary');
            $this->writeRow($summary, 1, ['Original currency', 'Transaction count', 'Income incl tax', 'Expense incl tax', 'Net cash movement', 'Base currency', 'Base income incl tax', 'Base expense incl tax', 'Base net movement']);
            foreach ($data['summary'] as $index => $group) {
                $this->writeRow($summary, $index + 2, [$group['currency'], (string) $group['count'], Money::toDecimal($group['income_minor']), Money::toDecimal($group['expense_minor']),
                    Money::toDecimal($group['net_minor']), $data['company']->base_currency, Money::toDecimal($group['base_income_minor']), Money::toDecimal($group['base_expense_minor']), Money::toDecimal($group['base_net_minor'])]);
            }
            $this->formatSheet($summary, 9, count($data['summary']) + 1);
            $scope = $book->createSheet()->setTitle('Report Scope');
            $scopeRows = [['Report', 'Quick income and expense transaction register'], ['Company', $data['company']->name], ['Generated at', $data['generatedAt']], ['Timezone', $data['company']->timezone ?: 'Africa/Lagos'], ['Rows', (string) count($data['rows'])]];
            foreach ($data['filterLabels'] as $key => $value) {
                $scopeRows[] = [$key, $value];
            }
            $scopeRows[] = ['Amounts', 'Exact decimal text preserves saved minor units. Original currencies are never added together.'];
            $scopeRows[] = ['Base amounts', 'Original transaction totals converted using each saved exchange rate. Later defaults are not used.'];
            $scopeRows[] = ['Accounting scope', 'Quick transactions only; invoices, bills and payments have separate registers. This is not an income statement.'];
            $scopeRows[] = ['Corrections', 'Original transaction amounts remain visible. Separate journal reversals and corrections are not netted into this register.'];
            $scopeRows[] = ['Master labels', 'Account, contact, project and creator labels use current authorized company records.'];
            foreach ($scopeRows as $index => $values) {
                $this->writeRow($scope, $index + 1, $values);
            }
            $scope->getColumnDimension('A')->setWidth(24);
            $scope->getColumnDimension('B')->setWidth(115);
            $scope->getStyle('A1:B'.count($scopeRows))->getAlignment()->setWrapText(true);
            (new Xlsx($book))->save($path);
        } finally {
            $book->disconnectWorksheets();
        }

        return $path;
    }

    /** Explicit strings prevent formula execution and preserve values beyond Excel's numeric precision. */
    private function writeRow(Worksheet $sheet, int $row, array $values): void
    {
        foreach ($values as $index => $value) {
            $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($index + 1).$row, (string) $value, DataType::TYPE_STRING);
        }
    }

    private function formatSheet(Worksheet $sheet, int $columns, int $rows): void
    {
        $last = Coordinate::stringFromColumnIndex($columns);
        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:'.$last.$rows);
        $sheet->getStyle('A1:'.$last.'1')->getFont()->setBold(true)->getColor()->setRGB('FFFFFF');
        $sheet->getStyle('A1:'.$last.'1')->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setRGB('12385E');
        $sheet->getStyle('A1:'.$last.$rows)->getAlignment()->setVertical('top')->setWrapText(true);
        for ($index = 1; $index <= $columns; $index++) {
            $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($index))->setWidth(22);
        }
    }

    public function pdf(array $data)
    {
        return Pdf::loadView('reports.transactions', $data)->setPaper('a4', 'landscape')->setOptions([
            'isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false,
        ]);
    }
}
