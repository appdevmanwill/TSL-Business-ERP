<?php

namespace App\Services;

use App\Models\Company;
use Barryvdh\DomPDF\Facade\Pdf;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class ReportService
{
    public function __construct(private FinancialStatementService $fs, private FinancialHealthService $health) {}

    public function data(Company $company, string $from, string $to): array
    {
        return ['company' => $company, 'from' => $from, 'to' => $to,
            'income' => $this->fs->incomeStatement($company->id, $from, $to),
            'balance' => $this->fs->balanceSheet($company->id, $to),
            'cashflow' => $this->fs->cashFlow($company->id, $from, $to),
            'trial_balance' => $this->fs->trialBalance($company->id, $to),
            'health' => $this->health->check($company->id, $from, $to)];
    }

    public function pdf(Company $company, string $from, string $to)
    {
        return Pdf::loadView('reports.management', $this->data($company, $from, $to))
            ->setOptions(['isRemoteEnabled' => false, 'isPhpEnabled' => false, 'isJavascriptEnabled' => false]);
    }

    public function xlsx(Company $company, string $from, string $to, string $path): string
    {
        $data = $this->data($company, $from, $to);
        $book = new Spreadsheet;
        try {
            $summary = $book->getActiveSheet();
            $summary->setTitle('Executive Summary');
            $summary->setCellValueExplicit('A1', 'TSL Business Management Accounts', DataType::TYPE_STRING);
            $summary->setCellValueExplicit('A2', $company->name, DataType::TYPE_STRING);
            $summary->setCellValueExplicit('A3', 'Period', DataType::TYPE_STRING);
            $summary->setCellValueExplicit('B3', $from.' to '.$to, DataType::TYPE_STRING);
            $income = $data['income'];
            $margin = $income['gross_margin_percent'] === null ? 'Unavailable' : number_format($income['gross_margin_percent'], 1, '.', '').'%';
            $summaryRow = 5;
            foreach (['Revenue' => $data['income']['revenue'], 'Expenses' => $data['income']['expenses'],
                'Profit' => $data['income']['profit_minor'], 'Assets' => $data['balance']['assets_minor']] as $label => $minor) {
                $summary->setCellValueExplicit('A'.$summaryRow, $label, DataType::TYPE_STRING);
                // The generic binder would turn exact decimal text back into a float.
                $summary->setCellValueExplicit('B'.$summaryRow, Money::toDecimal($minor), DataType::TYPE_STRING);
                $summaryRow++;
            }
            foreach ($income['sections'] as $key => $section) {
                if ($key === 'net_profit') {
                    continue;
                }
                $summary->setCellValueExplicit('A'.$summaryRow, $section['label'], DataType::TYPE_STRING);
                $summary->setCellValueExplicit('B'.$summaryRow, Money::toDecimal($section['total_minor']), DataType::TYPE_STRING);
                $summaryRow++;
                if ($key === 'gross_profit') {
                    $summary->setCellValueExplicit('A'.$summaryRow, 'Gross margin', DataType::TYPE_STRING);
                    $summary->setCellValueExplicit('B'.$summaryRow, $margin, DataType::TYPE_STRING);
                    $summaryRow++;
                }
            }
            $summary->getColumnDimension('A')->setWidth(42);
            $summary->getColumnDimension('B')->setWidth(28);
            $trial = $book->createSheet();
            $trial->setTitle('Trial Balance');
            $trial->fromArray([['Code', 'Account', 'Type', 'Debit', 'Credit', 'Balance']]);
            $row = 2;
            foreach ($data['trial_balance'] as $item) {
                foreach (['A' => 'code', 'B' => 'name', 'C' => 'type'] as $column => $key) {
                    // User-controlled labels are strings even when they start with '='.
                    $trial->setCellValueExplicit($column.$row, $item[$key], DataType::TYPE_STRING);
                }
                foreach (['D' => 'debit_minor', 'E' => 'credit_minor', 'F' => 'balance_minor'] as $column => $key) {
                    $trial->setCellValueExplicit($column.$row, Money::toDecimal($item[$key]), DataType::TYPE_STRING);
                }
                $row++;
            }
            $incomeRows = [];
            foreach ($income['sections'] as $key => $section) {
                foreach ($section['rows'] as $item) {
                    $incomeRows[] = [$item['name'], $item['balance_minor']];
                }
                $incomeRows[] = [$section['label'], $section['total_minor']];
                if ($key === 'gross_profit') {
                    $incomeRows[] = ['Gross margin', $margin];
                }
            }
            $this->statementSheet($book, 'Income Statement', $incomeRows);
            $balanceRows = [];
            foreach (['asset', 'liability', 'equity'] as $type) {
                foreach ($data['balance'][$type] as $item) {
                    $balanceRows[] = [ucfirst($type).': '.$item['name'], $item['balance_minor']];
                }
            }
            foreach (['assets_minor' => 'Total assets', 'liabilities_minor' => 'Total liabilities', 'current_earnings_minor' => 'Current earnings', 'prior_earnings_minor' => 'Prior unclosed earnings', 'equity_minor' => 'Total equity including unclosed earnings'] as $key => $label) {
                $balanceRows[] = [$label, $data['balance'][$key]];
            }
            $this->statementSheet($book, 'Balance Sheet', $balanceRows);
            $cashRows = [];
            foreach (['opening_cash_minor' => 'Opening cash', 'operating' => 'Operating cash flow', 'investing' => 'Investing cash flow', 'financing' => 'Financing cash flow', 'unclassified' => 'Unclassified cash flow - review required',
                'net_change_minor' => 'Net cash movement', 'closing_cash_minor' => 'Closing cash',
                'net_cash_flows_minor' => 'Net cash flows', 'exchange_effect_minor' => 'Effect of exchange rates on cash'] as $key => $label) {
                $cashRows[] = [$label, $data['cashflow'][$key]];
            }
            $cashSheet = $this->statementSheet($book, 'Cash Flow', $cashRows);
            $cashSheet->setCellValueExplicit('A11', $data['cashflow']['classification_complete'] ? 'Classification complete for these ledger accounts.' : 'Unclassified or mixed entries require review; do not treat these categories as finalized.', DataType::TYPE_STRING);
            (new Xlsx($book))->save($path);
        } finally {
            $book->disconnectWorksheets();
        }

        return $path;
    }

    public function csv(Company $company, string $from, string $to, string $path): string
    {
        $rows = $this->data($company, $from, $to)['trial_balance'];
        $handle = fopen($path, 'w');
        if ($handle === false) {
            throw new \RuntimeException('Report destination is unavailable.');
        }
        try {
            fputcsv($handle, ['Code', 'Account', 'Type', 'Debit', 'Credit', 'Balance'], ',', '"', '');
            foreach ($rows as $item) {
                fputcsv($handle, [$this->csvLabel($item['code']), $this->csvLabel($item['name']), $this->csvLabel($item['type']),
                    Money::toDecimal($item['debit_minor']), Money::toDecimal($item['credit_minor']), Money::toDecimal($item['balance_minor'])], ',', '"', '');
            }
        } finally {
            fclose($handle);
        }

        return $path;
    }

    private function csvLabel(string $value): string
    {
        return preg_match('/^[\\x00-\\x20]*[=+@\\-]/u', $value) ? "'".$value : $value;
    }

    private function statementSheet(Spreadsheet $book, string $title, array $rows): Worksheet
    {
        $sheet = $book->createSheet();
        $sheet->setTitle($title);
        $sheet->fromArray([['Ledger-derived '.$title, 'Amount']]);
        foreach ($rows as $index => [$label, $value]) {
            $sheet->setCellValueExplicit('A'.($index + 2), $label, DataType::TYPE_STRING);
            // Decimal strings preserve exact minor-unit amounts, including values above Excel's numeric precision.
            $sheet->setCellValueExplicit('B'.($index + 2), is_int($value) ? Money::toDecimal($value) : $value, DataType::TYPE_STRING);
        }
        $sheet->getColumnDimension('A')->setWidth(62);
        $sheet->getColumnDimension('B')->setWidth(24);

        return $sheet;
    }
}
