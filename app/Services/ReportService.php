<?php

namespace App\Services;

use App\Models\Company;
use Barryvdh\DomPDF\Facade\Pdf;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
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
        return Pdf::loadView('reports.management', $this->data($company, $from, $to));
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
            $summary->fromArray([['Revenue', Money::toDecimal($data['income']['revenue'])],
                ['Expenses', Money::toDecimal($data['income']['expenses'])],
                ['Profit', Money::toDecimal($data['income']['profit_minor'])],
                ['Assets', Money::toDecimal($data['balance']['assets_minor'])]], null, 'A5');
            $trial = $book->createSheet();
            $trial->setTitle('Trial Balance');
            $trial->fromArray([['Code', 'Account', 'Type', 'Debit', 'Credit', 'Balance']]);
            $row = 2;
            foreach ($data['trial_balance'] as $item) {
                foreach (['A' => 'code', 'B' => 'name', 'C' => 'type'] as $column => $key) {
                    // User-controlled labels are strings even when they start with '='.
                    $trial->setCellValueExplicit($column.$row, $item[$key], DataType::TYPE_STRING);
                }
                $trial->fromArray([[Money::toDecimal($item['debit_minor']), Money::toDecimal($item['credit_minor']), Money::toDecimal($item['balance_minor'])]], null, 'D'.$row++);
            }
            (new Xlsx($book))->save($path);
        } finally {
            $book->disconnectWorksheets();
        }

        return $path;
    }

    public function csv(Company $company, string $from, string $to, string $path): string
    {
        $handle = fopen($path, 'w');
        if ($handle === false) {
            throw new \RuntimeException('Report destination is unavailable.');
        }
        try {
            fputcsv($handle, ['Code', 'Account', 'Type', 'Debit', 'Credit', 'Balance'], ',', '"', '');
            foreach ($this->data($company, $from, $to)['trial_balance'] as $item) {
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
}
