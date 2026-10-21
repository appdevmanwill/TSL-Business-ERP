<?php
// Pure arithmetic/DTO probe only: no framework bootstrap, connections, or writes outside this evidence folder.
$source = 'C:/Users/NTK/Projects/TSL-Nsikan/TSL_Business_Laravel';
require $source.'/app/Services/Money.php';
require $source.'/app/Domain/Accounting/LedgerInvariant.php';
require $source.'/app/Services/FinancialStatementService.php';
use App\Services\Money;
use App\Domain\Accounting\LedgerInvariant;
$max = Money::MAX_MINOR;
$entries = [
 [['debit_minor'=>$max,'credit_minor'=>0],['debit_minor'=>0,'credit_minor'=>$max]],
 [['debit_minor'=>2,'credit_minor'=>0],['debit_minor'=>0,'credit_minor'=>2]],
 [['debit_minor'=>$max,'credit_minor'=>0],['debit_minor'=>0,'credit_minor'=>$max]],
];
$totals = array_map(fn($entry)=>LedgerInvariant::assertBalanced($entry),$entries);
$payload = ['assets_minor'=>($max+2)-$max,'liabilities_minor'=>$max+2,'equity_minor'=>-$max];
$payload['balanced'] = $payload['assets_minor'] === $payload['liabilities_minor']+$payload['equity_minor'];
try { Money::toDecimal($payload['liabilities_minor']); $exportRange='allowed'; }
catch (DomainException $e) { $exportRange=$e->getMessage(); }
final class StatementFixture extends App\Services\FinancialStatementService {
 public function trialBalance(int $companyId,string $to,?string $from=null):array {
  return [
   ['type'=>'income','normal_balance'=>'debit','debit_minor'=>1000,'credit_minor'=>0,'balance_minor'=>1000,'name'=>'Contra revenue'],
   ['type'=>'expense','normal_balance'=>'credit','debit_minor'=>0,'credit_minor'=>500,'balance_minor'=>500,'name'=>'Contra expense'],
  ];
 }
}
$statement=(new StatementFixture)->incomeStatement(1,'2026-01-01','2026-10-21');
echo json_encode(['probe'=>'pure PHP actual Money, LedgerInvariant and incomeStatement with fixture override; no Laravel bootstrap or database','individual_journals_within_max'=>!array_filter($totals,fn($t)=>$t['debit_minor']>$max),'exact_balance_payload'=>$payload,'exact_combined_minor'=>$payload['liabilities_minor']+$payload['equity_minor'],'export_range_refusal'=>$exportRange,'contra_statement'=>$statement],JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR),PHP_EOL;
