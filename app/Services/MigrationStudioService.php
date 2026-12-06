<?php

namespace App\Services;

use App\Domain\Accounting\LedgerInvariant;
use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\Company;
use App\Models\MigrationItem;
use App\Models\MigrationJob;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Reader\Csv;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class MigrationStudioService
{
    public function analyse(int $companyId, UploadedFile $file, ?int $userId = null): MigrationJob
    {
        $extension = strtolower($file->getClientOriginalExtension());
        if (! in_array($extension, ['xlsx', 'xls', 'ods', 'csv', 'tsv', 'docx', 'pdf'], true) || $file->getSize() > 50 * 1024 * 1024) {
            throw new DomainException('Use a supported workbook, CSV/TSV, PDF or DOCX up to 50 MB.');
        }
        $magic = @file_get_contents($file->getRealPath(), false, null, 0, 4);
        $isZip = is_string($magic) && in_array($magic, ["PK\x03\x04", "PK\x05\x06", "PK\x07\x08"], true);
        if ($isZip || in_array($extension, ['xlsx', 'ods', 'docx'], true)) {
            $this->inspectArchive($file->getRealPath());
        }
        $hash = hash_file('sha256', $file->getRealPath());
        $path = $file->store("companies/{$companyId}/migration", 'local');
        if (! $path) {
            throw new DomainException('Unable to retain the migration source.');
        }
        $job = MigrationJob::create(['uuid' => (string) Str::uuid(), 'company_id' => $companyId, 'name' => basename($file->getClientOriginalName()), 'status' => 'analysing', 'source_type' => $extension, 'source_filename' => basename($file->getClientOriginalName()), 'source_path' => $path, 'source_sha256' => $hash, 'created_by' => $userId]);
        try {
            $summary = match ($extension) {
                'xlsx', 'xls', 'ods', 'csv', 'tsv' => $this->sheet($job, $file->getRealPath()),
                'docx' => $this->docx($file->getRealPath()),
                'pdf' => $this->pdf($file->getRealPath()),
            };
            $job->update(['status' => 'review', 'summary' => $summary, 'detected_periods' => $summary['years'] ?? []]);

            return $job->fresh('items.mappedAccount');
        } catch (\Throwable $exception) {
            $job->update(['status' => 'failed', 'summary' => ['error' => 'Source analysis failed. Check format, supported decimal values and workbook size.']]);
            throw new DomainException('Migration source could not be analysed safely. Review the source format and numeric cells.', previous: $exception);
        }
    }

    private function inspectArchive(string $path): void
    {
        app(OfficeArchiveGuard::class)->inspect($path);
    }

    private function classify(string $title): string
    {
        $title = strtolower($title);

        return match (true) {
            str_contains($title, 'trial') => 'trial_balance',
            str_contains($title, 'income'), (bool) preg_match('/\bsci\b/', $title) => 'income_statement',
            str_contains($title, 'financial position'), (bool) preg_match('/\bsfp\b/', $title) => 'balance_sheet',
            str_contains($title, 'cash flow') => 'cash_flow',
            str_contains($title, 'equity') => 'changes_in_equity',
            str_contains($title, 'tax') => 'tax',
            str_contains($title, 'ppe'), str_contains($title, 'fixed asset') => 'fixed_assets',
            default => 'supporting_schedule',
        };
    }

    private function sheet(MigrationJob $job, string $path): array
    {
        $reader = match ($job->source_type) {
            'csv', 'tsv' => new Csv,
            'xlsx' => IOFactory::createReader('Xlsx'),
            'xls' => IOFactory::createReader('Xls'),
            'ods' => IOFactory::createReader('Ods'),
            default => throw new DomainException('Unsupported spreadsheet format.'),
        };
        if ($reader instanceof Csv) {
            $reader->setDelimiter($job->source_type === 'tsv' ? "\t" : ',');
        }
        // Inspect dimensions before materializing cells; reject oversized sources.
        $cells = 0;
        foreach ($reader->listWorksheetInfo($path) as $info) {
            $cells += $info['totalRows'] * $info['totalColumns'];
            if ($cells > 100000) {
                throw new DomainException('Workbook exceeds 100,000 cells. Split it before analysis.');
            }
        }
        $book = $reader->load($path);
        $years = $broken = $sheets = $warnings = [];
        $items = 0;
        $trialSheets = 0;
        try {
            foreach ($book->getWorksheetIterator() as $sheet) {
                $kind = in_array($job->source_type, ['csv', 'tsv'], true) ? 'trial_balance' : $this->classify($sheet->getTitle());
                $sheets[] = ['title' => $sheet->getTitle(), 'kind' => $kind, 'rows' => $sheet->getHighestDataRow(), 'columns' => $sheet->getHighestDataColumn()];
                foreach ($sheet->getCellCollection()->getCoordinates() as $coordinate) {
                    $value = $sheet->getCell($coordinate)->getValue();
                    if (is_string($value)) {
                        preg_match_all('/\b(?:19|20)\d{2}\b/', $value, $matches);
                        $years = array_merge($years, array_map('intval', $matches[0]));
                        if (str_contains($value, '#REF!')) {
                            $broken[] = $sheet->getTitle().'!'.$coordinate;
                        }
                    }
                }
                if ($kind === 'trial_balance') {
                    $trialSheets++;
                    $items += $this->extractTrialBalance($job, $sheet, $warnings);
                }
            }
        } finally {
            $book->disconnectWorksheets();
        }
        if ($trialSheets > 1) {
            $warnings[] = 'Multiple trial-balance worksheets require an explicit single-period source before import.';
        }
        sort($years);

        return ['sheet_count' => count($sheets), 'sheets' => $sheets, 'years' => array_values(array_unique($years)), 'broken_references' => $broken, 'broken_reference_count' => count($broken), 'trial_balance_items' => $items, 'warnings' => $warnings, 'requires_review' => true];
    }

    private function extractTrialBalance(MigrationJob $job, Worksheet $sheet, array &$warnings): int
    {
        $columns = Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
        $header = null;
        for ($row = 1; $row <= min(25, $sheet->getHighestDataRow()); $row++) {
            $debits = $credits = [];
            for ($column = 1; $column <= $columns; $column++) {
                $value = strtoupper(trim((string) $sheet->getCell([$column, $row])->getValue()));
                if (in_array($value, ['DR', 'DEBIT'], true)) {
                    $debits[] = $column;
                }
                if (in_array($value, ['CR', 'CREDIT'], true)) {
                    $credits[] = $column;
                }
            }
            if ($debits && $credits) {
                if (count($debits) !== 1 || count($credits) !== 1) {
                    $warnings[] = $sheet->getTitle().': multiple debit/credit periods require a single-period source before import.';

                    return 0;
                }
                $header = [$row, $debits[0], $credits[0]];
                break;
            }
        }
        if (! $header) {
            return 0;
        }
        [$headerRow, $debitColumn, $creditColumn] = $header;
        $count = 0;
        for ($row = $headerRow + 1; $row <= $sheet->getHighestDataRow(); $row++) {
            $label = trim((string) $sheet->getCell([1, $row])->getValue());
            if (preg_match('/^totals?\b/i', $label)) {
                continue;
            }
            $debit = $this->cellMinor($sheet, $debitColumn, $row);
            $credit = $this->cellMinor($sheet, $creditColumn, $row);
            if ($debit === 0 && $credit === 0) {
                continue;
            }
            if ($label === '') {
                throw new DomainException('Nonzero trial balance rows require source labels.');
            }
            if ($debit < 0 || $credit < 0 || ($debit > 0 && $credit > 0)) {
                throw new DomainException('Trial balance rows must be positive and single sided.');
            }
            $suggested = $this->suggest($job->company_id, $label);
            MigrationItem::create(['migration_job_id' => $job->id, 'source_section' => $sheet->getTitle(), 'source_location' => 'row '.$row, 'source_label' => $label, 'detected_type' => $debit ? 'debit' : 'credit', 'debit_minor' => $debit, 'credit_minor' => $credit, 'mapped_account_id' => $suggested, 'confidence' => $suggested ? '.85' : '.25', 'validation_status' => 'pending', 'provenance' => ['sheet' => $sheet->getTitle(), 'row' => $row, 'debit_cell' => [$debitColumn, $row], 'credit_cell' => [$creditColumn, $row]]]);
            $count++;
        }

        return $count;
    }

    private function cellMinor(Worksheet $sheet, int $column, int $row): int
    {
        $cell = $sheet->getCell([$column, $row]);
        // Untrusted spreadsheet formulas are never executed; replace formulas with reviewed values.
        if ($cell->isFormula()) {
            throw new DomainException('Formula cells are not executed during migration analysis. Replace formulas with reviewed values.');
        }
        $value = $cell->getValue();
        if ($value === null || $value === '') {
            return 0;
        }

        return Money::fromDecimal(is_float($value) ? number_format($value, 8, '.', '') : (string) $value);
    }

    private function suggest(int $companyId, string $label): ?int
    {
        $map = ['accumulated depreciation' => '1510', 'cost of sales' => '5000', 'direct cost' => '5000', 'revenue' => '4000', 'sales' => '4000', 'cash' => '1000', 'bank' => '1000', 'receivable' => '1100', 'payable' => '2000', 'share capital' => '3000', 'retained' => '3100', 'inventory' => '1200', 'depreciation' => '6100', 'expense' => '6000'];
        foreach ($map as $needle => $code) {
            if (str_contains(strtolower($label), $needle)) {
                return Account::where('company_id', $companyId)->where('active', true)->where('code', $code)->value('id');
            }
        }

        return null;
    }

    private function docx(string $path): array
    {
        $zip = new \ZipArchive;
        if ($zip->open($path) !== true) {
            throw new DomainException('Invalid DOCX archive.');
        }
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        if ($xml === false) {
            throw new DomainException('DOCX document content missing.');
        }
        $text = strip_tags(str_replace('</w:p>', "\n", $xml));
        preg_match_all('/\b(?:19|20)\d{2}\b/', $text, $matches);

        return ['sheet_count' => 1, 'years' => array_values(array_unique(array_map('intval', $matches[0]))), 'text_preview' => mb_substr($text, 0, 5000), 'requires_review' => true, 'message' => 'Evidence retained. Supply a reviewed single-period trial balance for posting.'];
    }

    private function pdf(string $path): array
    {
        $pdf = app(LocalPdfText::class)->extract($path);
        $text = $pdf['text'];
        preg_match_all('/\b(?:19|20)\d{2}\b/', $text, $matches);

        return ['sheet_count' => $pdf['pages'], 'years' => array_values(array_unique(array_map('intval', $matches[0]))), 'text_preview' => mb_substr($text, 0, 8000), 'scanned_or_low_text' => mb_strlen($text) < 100, 'truncated' => $pdf['truncated'], 'requires_review' => true, 'message' => 'Evidence retained; bounded text preview only. Review all pages; no authoritative financial values inferred from narrative.'];
    }

    public function validation(MigrationJob $job): array
    {
        $items = $job->items;
        $debit = SupportedMinor::sum($items->pluck('debit_minor'));
        $credit = SupportedMinor::sum($items->pluck('credit_minor'));
        $unmapped = $items->filter(fn ($item) => ! $item->mapped_account_id || $item->validation_status !== 'mapped')->count();

        return ['debit_minor' => $debit, 'credit_minor' => $credit, 'difference_minor' => SupportedMinor::difference($debit, $credit), 'unmapped' => $unmapped, 'balanced' => $items->isNotEmpty() && $debit === $credit && $unmapped === 0 && empty($job->summary['warnings']) && empty($job->summary['broken_references'])];
    }

    public function import(MigrationJob $job, string $date, int $userId, JournalService $ledger, ?array $historicalSource = null): void
    {
        DB::transaction(function () use ($job, $date, $userId, $ledger, $historicalSource) {
            Company::lockForUpdate()->findOrFail($job->company_id);
            $job = MigrationJob::where('company_id', $job->company_id)->lockForUpdate()->findOrFail($job->id);
            if ($job->status !== 'review') {
                throw new DomainException('Only reviewed, not previously imported migrations may be posted.');
            }
            $path = $job->source_path;
            if (! $path || ! str_starts_with($path, "companies/{$job->company_id}/migration/") || ! Storage::disk('local')->exists($path) || ! hash_equals((string) $job->source_sha256, hash_file('sha256', Storage::disk('local')->path($path)))) {
                throw new DomainException('Original source checksum cannot be verified.');
            }
            if (DB::table('migration_imports')->where('company_id', $job->company_id)->where('source_sha256', $job->source_sha256)->exists() || MigrationJob::where('company_id', $job->company_id)->where('source_sha256', $job->source_sha256)->where('status', 'imported')->exists()) {
                throw new DomainException('This source checksum was already imported into this company.');
            }
            $job->load('items');
            if (! $this->validation($job)['balanced']) {
                throw new DomainException('Review every mapping, resolve source warnings and balance debits/credits before import.');
            }
            foreach ($job->items as $item) {
                if (! Account::where('company_id', $job->company_id)->where('active', true)->whereKey($item->mapped_account_id)->exists()) {
                    throw new DomainException('A mapped account is unavailable in this company.');
                }
            }
            $lines = $job->items->map(fn ($item) => ['account_id' => $item->mapped_account_id, 'debit_minor' => (int) $item->debit_minor, 'credit_minor' => (int) $item->credit_minor, 'memo' => 'Historical: '.$item->source_label])->all();
            LedgerInvariant::assertBalanced($lines);
            DB::table('migration_imports')->insert(['company_id' => $job->company_id, 'source_sha256' => $job->source_sha256, 'migration_job_id' => $job->id, 'created_at' => now()]);
            $sourceType = 'migration_job';
            $sourceId = $job->id;
            if ($historicalSource !== null) {
                if ($job->source_type !== 'portability_history' || ($job->summary['policy'] ?? null) !== 'verified_recorded_history') {
                    throw new DomainException('Recorded source binding requires a verified portability migration job.');
                }
                $sourceType = $historicalSource['type'];
                $sourceId = (int) $historicalSource['id'];
                $table = match ($sourceType) {
                    'business_document' => 'business_documents', 'payment' => 'payments', 'quick_transaction', 'quick_transaction_reversal' => 'quick_transactions',
                    'fixed_asset_acquisition','fixed_asset_disposal','fixed_asset_depreciation' => 'fixed_assets',
                    'journal_reversal' => 'journal_entries', default => null,
                };
                if ($table === null || ! DB::table($table)->where('company_id', $job->company_id)->where('id', $sourceId)->exists()) {
                    throw new DomainException('The recorded historical source must resolve inside the target company.');
                }
                if ($sourceType === 'fixed_asset_depreciation') {
                    if (($historicalSource['period'] ?? null) !== substr($date, 0, 7)) {
                        throw new DomainException('Recorded depreciation period must match the journal date.');
                    }$sourceId = $sourceId * 1000000 + (int) str_replace('-', '', $historicalSource['period']);
                }
            }
            $ledger->post($job->company_id, $date, 'Historical migration '.$job->name, $lines, $sourceType, $sourceId, $userId,
                ['source_sha256' => $job->source_sha256, 'migration_job_id' => $job->id, 'recorded_history' => $historicalSource !== null]);
            $job->update(['status' => 'imported', 'approved_at' => now(), 'approved_by' => $userId]);
        });
    }
}
