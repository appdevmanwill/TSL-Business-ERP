<?php

namespace Tests\Feature;

use App\Models\AccountingPeriod;
use App\Models\BankReconciliation;
use App\Models\BankTransaction;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\FixedAsset;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\Project;
use App\Models\QuickTransaction;
use App\Models\TaxRegime;
use App\Models\TaxReturn;
use Tests\TestCase;

final class CalendarDateContractTest extends TestCase
{
    public function test_calendar_dates_serialize_without_utc_or_browser_timezone_day_shifts(): void
    {
        $original = date_default_timezone_get();
        try {
            foreach (['Africa/Lagos', 'UTC', 'America/Los_Angeles'] as $timezone) {
                date_default_timezone_set($timezone);
                foreach ([AccountingPeriod::class => ['starts_on', 'ends_on'], BankReconciliation::class => ['period_end'],
                    BankTransaction::class => ['transaction_date'], BusinessDocument::class => ['issue_date', 'due_date'],
                    Company::class => ['financial_year_start'], FiscalYear::class => ['starts_on', 'ends_on'],
                    FixedAsset::class => ['acquired_on', 'disposed_on'], JournalEntry::class => ['entry_date'],
                    Payment::class => ['payment_date'], Project::class => ['starts_on', 'ends_on'],
                    QuickTransaction::class => ['transaction_date'], TaxRegime::class => ['effective_from', 'effective_to'],
                    TaxReturn::class => ['period_start', 'period_end']] as $model => $fields) {
                    $record = new $model;
                    foreach ($fields as $field) {
                        $record->setAttribute($field, '2026-10-20');
                        self::assertSame('2026-10-20', $record->getAttribute($field)->toDateString());
                        self::assertSame('2026-10-20', $record->toArray()[$field], $model.' '.$field.' '.$timezone);
                    }
                }
            }
            $document = new BusinessDocument(['issue_date' => '2026-10-20', 'due_date' => null, 'posted_at' => '2026-10-20 09:30:00']);
            self::assertNull($document->toArray()['due_date']);
            self::assertStringContainsString('T', $document->toArray()['posted_at'], 'Audit timestamps retain their timestamp contract.');
        } finally {
            date_default_timezone_set($original);
        }
    }
}
