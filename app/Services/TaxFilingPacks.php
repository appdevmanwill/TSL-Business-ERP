<?php

namespace App\Services;

use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\TaxFilingPack;
use App\Models\TaxReturn;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

final class TaxFilingPacks
{
    public const KINDS = ['vat' => 'VAT', 'withholding' => 'Withholding tax', 'company_tax' => 'Company income tax and levy'];

    public function __construct(private TaxFilingData $data, private MonthlyTaxSchedule $monthly, private AuditService $audit) {}

    public function prepare(Company $company, User $actor, array $input): TaxFilingPack
    {
        abort_unless($actor->hasPermission($company->id, 'tax.manage'), 403);

        return DB::transaction(function () use ($company, $actor, $input) {
            $company = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $authority = trim($input['authority']);
            $key = hash('sha256', mb_strtolower($authority));
            $scope = $this->scope($company, $input) + ['authority' => $authority];
            $this->lockBooks($company, $scope['as_of']);
            $matching = TaxFilingPack::where('company_id', $company->id)->where('kind', $scope['kind'])->where('authority_key', $key)
                ->whereDate('period_start', $scope['period_start'])->whereDate('period_end', $scope['period_end']);
            if ((clone $matching)->where('status', 'pending')->exists()) {
                throw new DomainException('Resolve the pending workbook for this return period and authority before preparing another.');
            }
            $previous = (clone $matching)->where('status', 'approved')->latest('id')->first(['id', 'snapshot_sha256', 'as_of']);
            if ($previous && $scope['as_of'] < $previous->as_of->toDateString()) {
                throw new DomainException('Use an evidence date on or after the last approved workbook.');
            }
            $snapshot = $this->data->build($company, $scope);
            $digest = $this->digest($snapshot);
            if ($previous && hash_equals($previous->snapshot_sha256, $digest)) {
                throw new DomainException('The same evidence is already approved. Open that workbook to record its receipt.');
            }
            $pack = TaxFilingPack::create($scope + ['company_id' => $company->id, 'authority_key' => $key, 'supersedes_id' => $previous?->id,
                'reference' => $input['reference'], 'prepared_by' => $actor->id, 'status' => 'pending', 'snapshot' => $snapshot, 'snapshot_sha256' => $digest]);
            $this->record('prepared', $pack, $actor);

            return $pack;
        }, 3);
    }

    public function review(Company $company, User $actor, TaxFilingPack $pack, array $input): void
    {
        $this->assertReviewer($company, $actor, $pack);
        DB::transaction(function () use ($company, $actor, $pack, $input) {
            $company = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $pack = TaxFilingPack::where('company_id', $company->id)->lockForUpdate()->findOrFail($pack->id);
            if ($pack->status !== 'pending' || $pack->prepared_by === $actor->id) {
                throw new DomainException('A different Finance user must review this pending workbook.');
            }
            $approve = $input['decision'] === 'approve';
            if ($approve) {
                $this->lockBooks($company, $pack->as_of->toDateString());
                $snapshot = $this->snapshot($pack);
                $current = $this->data->build($company, $snapshot['scope']);
                if (! hash_equals($pack->snapshot_sha256, $this->digest($current))) {
                    throw new DomainException('The source evidence changed. Decline this workbook and prepare a fresh one.');
                }
            }
            $pack->update(['status' => $approve ? 'approved' : 'declined', 'reviewed_by' => $actor->id,
                'reviewed_at' => now(), 'review_reference' => $input['review_reference']]);
            $this->record($pack->status, $pack, $actor);
        }, 3);
    }

    public function receipt(Company $company, User $actor, TaxFilingPack $pack, array $input): void
    {
        $this->assertReviewer($company, $actor, $pack);
        DB::transaction(function () use ($company, $actor, $pack, $input) {
            $company = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $pack = TaxFilingPack::where('company_id', $company->id)->lockForUpdate()->findOrFail($pack->id);
            $reference = trim($input['receipt_reference']);
            $date = $input['receipt_date'];
            $key = hash('sha256', implode('|', [$company->id, $pack->authority_key, mb_strtolower($reference)]));
            if ($pack->receipt_key === $key && $pack->receipt_date?->toDateString() === $date) {
                return;
            }
            if ($pack->status !== 'approved' || $pack->receipt_key || $date < $pack->period_end->toDateString()
                || $date > $company->localNow()->toDateString()) {
                throw new DomainException('Record one actual authority acknowledgement for an approved workbook, dated from the return period end through today.');
            }
            if (TaxFilingPack::where('receipt_key', $key)->exists()) {
                throw new DomainException('This authority receipt is already recorded for another workbook.');
            }
            $this->snapshot($pack);
            $pack->update(['receipt_reference' => $reference, 'receipt_key' => $key, 'receipt_date' => $date, 'receipt_recorded_at' => now(), 'receipt_recorded_by' => $actor->id]);
            $this->record('receipt_recorded', $pack, $actor);
        }, 3);
    }

    public function snapshot(TaxFilingPack $pack): array
    {
        $snapshot = $pack->snapshot;
        if (! is_array($snapshot) || ! hash_equals($pack->snapshot_sha256, $this->digest($snapshot))) {
            throw new DomainException('The stored workbook did not pass its evidence integrity check.');
        }

        return $snapshot;
    }

    public function write(TaxFilingPack $pack, array $snapshot, string $path): void
    {
        $book = new Spreadsheet;
        try {
            $book->getProperties()->setTitle('Finance filing reconciliation workbook');
            $this->writeSheet($book->getActiveSheet(), 'Read me', ['Field', 'Value'], [
                ['Workbook use', 'Finance reconciliation. Enter or transfer the reviewed evidence using the official portal form or current authority template.'],
                ['Amount format', 'Amounts are exact decimal text in the specified currency. Book amounts use the functional currency.'],
                ['Taxpayer', $snapshot['taxpayer']], ['Tax ID', $snapshot['tin']], ['VAT registration', $snapshot['vat_number']],
                ['Functional currency', $snapshot['functional_currency']], ['Return kind', self::KINDS[$pack->kind]], ['Recorded authority', $pack->authority],
                ['Period start', $pack->period_start->toDateString()], ['Period end', $pack->period_end->toDateString()], ['Evidence through', $pack->as_of->toDateString()],
                ['Workbook ID', $pack->id], ['Supersedes workbook ID', $pack->supersedes_id], ['Prepared by user ID', $pack->prepared_by],
                ['Reviewed by user ID', $pack->reviewed_by], ['Reviewed at (UTC)', $pack->reviewed_at?->utc()->toDateTimeString()],
                ['Preparation reference', $pack->reference], ['Review reference', $pack->review_reference], ['Evidence SHA-256', $pack->snapshot_sha256],
            ]);
            foreach ($snapshot['sheets'] as $sheet) {
                $this->writeSheet($book->createSheet(), $sheet['name'], $sheet['columns'], $sheet['rows']);
            }
            $book->setActiveSheetIndex(0);
            (new Xlsx($book))->save($path);
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function writeSheet(Worksheet $worksheet, string $name, array $headers, array $rows): void
    {
        $worksheet->setTitle($name);
        $worksheet->freezePane('A2');
        $last = Coordinate::stringFromColumnIndex(count($headers));
        $worksheet->getStyle('A1:'.$last.'1')->getFont()->setBold(true);
        $worksheet->getDefaultColumnDimension()->setWidth(23);
        if ($name === 'Read me') {
            $worksheet->getColumnDimension('A')->setWidth(33);
            $worksheet->getColumnDimension('B')->setWidth(100);
            $worksheet->getStyle('B2:B'.(count($rows) + 1))->getAlignment()->setWrapText(true);
        } elseif ($rows !== []) {
            $worksheet->setAutoFilter('A1:'.$last.(count($rows) + 1));
        }
        foreach ([$headers, ...$rows] as $rowIndex => $row) {
            foreach ($row as $columnIndex => $value) {
                if ($value !== null) {
                    $worksheet->setCellValueExplicit([$columnIndex + 1, $rowIndex + 1], (string) $value, DataType::TYPE_STRING);
                }
            }
        }
    }

    private function scope(Company $company, array $input): array
    {
        $asOf = $input['as_of'];
        $returnId = null;
        if ($input['kind'] === 'company_tax') {
            $record = TaxReturn::where('company_id', $company->id)->lockForUpdate()->findOrFail($input['tax_return_id']);
            $returnId = $record->id;
            $start = $record->period_start->toDateString();
            $end = $record->period_end->toDateString();
        } else {
            $dates = $this->monthly->dates($company, ['month' => $input['month'], 'as_of' => $asOf]);
            $start = $dates['start'];
            $end = $dates['end'];
        }
        if ($asOf < $end || $asOf > $company->localNow()->toDateString()) {
            throw new DomainException('Choose an evidence date from the return period end through today.');
        }

        return ['kind' => $input['kind'], 'period_start' => $start, 'period_end' => $end, 'as_of' => $asOf, 'tax_return_id' => $returnId];
    }

    private function lockBooks(Company $company, string $date): void
    {
        // Opening balances include earlier periods. JournalService and the period workflows lock these same rows.
        foreach ([FiscalYear::class, AccountingPeriod::class] as $calendar) {
            $calendar::where('company_id', $company->id)->whereDate('starts_on', '<=', $date)->orderBy('id')->lockForUpdate()->get(['id']);
        }
    }

    private function assertReviewer(Company $company, User $actor, TaxFilingPack $pack): void
    {
        abort_unless($pack->company_id === $company->id, 404);
        abort_unless($actor->hasPermission($company->id, 'tax.manage') && $actor->hasPermission($company->id, 'journals.post'), 403);
    }

    private function digest(array $value): string
    {
        return hash('sha256', json_encode($this->canonical($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    }

    private function canonical(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        return array_map(fn ($item) => is_array($item) ? $this->canonical($item) : $item, $value);
    }

    private function record(string $event, TaxFilingPack $pack, User $actor): void
    {
        $this->audit->record('tax.filing_workbook.'.$event, $pack, [], $pack->only(['kind', 'status', 'snapshot_sha256', 'supersedes_id']), [], $pack->company_id, $actor->id);
    }
}
