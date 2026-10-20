<?php
namespace Tests\Unit;

use App\Domain\Accounting\LedgerInvariant;
use DomainException;
use PHPUnit\Framework\TestCase;

final class LedgerInvariantTest extends TestCase
{
    public function test_exact_balancing_in_minor_units(): void
    {
        self::assertSame(['debit_minor' => 10750, 'credit_minor' => 10750], LedgerInvariant::assertBalanced([
            ['debit_minor' => 10750, 'credit_minor' => 0],
            ['debit_minor' => 0, 'credit_minor' => 10000],
            ['debit_minor' => 0, 'credit_minor' => 750],
        ]));
    }

    public function test_unbalanced_journal_is_rejected(): void
    {
        $this->expectException(DomainException::class);
        LedgerInvariant::assertBalanced([
            ['debit_minor' => 100, 'credit_minor' => 0],
            ['debit_minor' => 0, 'credit_minor' => 99],
        ]);
    }

    public function test_double_sided_line_is_rejected(): void
    {
        $this->expectException(DomainException::class);
        LedgerInvariant::assertBalanced([
            ['debit_minor' => 50, 'credit_minor' => 50],
            ['debit_minor' => 0, 'credit_minor' => 50],
        ]);
    }
}
