<?php
// Vendor-free test; NOT a substitute for the Laravel framework suite.
require_once __DIR__.'/../app/Domain/Accounting/LedgerInvariant.php';
use App\Domain\Accounting\LedgerInvariant;

$good=LedgerInvariant::assertBalanced([
    ['debit_minor'=>10750,'credit_minor'=>0],
    ['debit_minor'=>0,'credit_minor'=>10000],
    ['debit_minor'=>0,'credit_minor'=>750],
]);
if($good['debit_minor']!==10750||$good['credit_minor']!==10750)exit(1);
try {
    LedgerInvariant::assertBalanced([['debit_minor'=>100,'credit_minor'=>0],['debit_minor'=>0,'credit_minor'=>99]]);
    fwrite(STDERR, "FAIL: unbalanced journal accepted\n"); exit(1);
} catch(DomainException) { }
try {
    LedgerInvariant::assertBalanced([['debit_minor'=>100,'credit_minor'=>100],['debit_minor'=>0,'credit_minor'=>100]]);
    fwrite(STDERR, "FAIL: invalid double-sided journal accepted\n"); exit(1);
} catch(DomainException) { }
echo "PASS: pure ledger balancing, imbalance rejection, malformed line rejection\n";
