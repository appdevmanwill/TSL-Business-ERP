<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Company;
use App\Models\Contact;
use App\Models\Project;
use App\Models\QuickTransaction;
use App\Models\TaxCode;
use DomainException;
use Illuminate\Support\Facades\DB;

class QuickTransactionService
{
    public function __construct(private SequenceService $seq, private JournalService $journals) {}

    public function post(int $companyId, array $data, ?int $userId = null): QuickTransaction
    {
        return DB::transaction(function () use ($companyId, $data, $userId) {
            $company = Company::findOrFail($companyId);
            Money::assertCurrencyRate($company->base_currency, $data['currency'], $data['exchange_rate'] ?? '1');
            if (! in_array($data['type'] ?? '', ['income', 'expense'], true) || ! is_int($data['subtotal_minor'] ?? null) || $data['subtotal_minor'] <= 0 || $data['subtotal_minor'] > Money::MAX_MINOR) {
                throw new DomainException('A quick transaction requires a positive amount and an income or expense type.');
            }
            if (! empty($data['contact_id'])) {
                Contact::where('company_id', $companyId)->findOrFail($data['contact_id']);
            }
            if (! empty($data['project_id'])) {
                Project::where('company_id', $companyId)->findOrFail($data['project_id']);
            }
            $cash = Account::where('company_id', $companyId)->where('active', true)->findOrFail($data['cash_account_id']);
            $category = Account::where('company_id', $companyId)->where('active', true)->findOrFail($data['category_account_id']);
            if ($cash->type !== 'asset' || ! in_array($cash->subtype, ['cash', 'bank'], true)) {
                throw new DomainException('An active cash or bank asset account is required.');
            }
            $categoryTypes = $data['type'] === 'income' ? ['income', 'other_income'] : ['expense', 'cost_of_sales'];
            if (! in_array($category->type, $categoryTypes, true)) {
                throw new DomainException('The category account does not match the transaction type.');
            }
            $tax = 0;
            $taxCode = null;
            if (! empty($data['tax_code_id'])) {
                $taxCode = TaxCode::where('company_id', $companyId)->where('active', true)->findOrFail($data['tax_code_id']);
                if (Money::fromDecimal($taxCode->rate, 6) < 0 || Money::fromDecimal($taxCode->rate, 6) > 1000000) {
                    throw new DomainException('Tax rate must be between zero and one.');
                }
                $tax = Money::multiply($data['subtotal_minor'], (string) $taxCode->rate);
            }
            $total = $data['subtotal_minor'] + $tax;
            if ($total > Money::MAX_MINOR) {
                throw new DomainException('Transaction total exceeds the supported monetary range.');
            }
            $transaction = QuickTransaction::create([
                'company_id' => $companyId,
                'contact_id' => $data['contact_id'] ?? null,
                'project_id' => $data['project_id'] ?? null,
                'cash_account_id' => $cash->id,
                'category_account_id' => $category->id,
                'tax_code_id' => $taxCode?->id,
                'transaction_no' => $this->seq->next($companyId, 'transaction', 'TXN-'),
                'type' => $data['type'],
                'transaction_date' => $data['transaction_date'],
                'currency' => $data['currency'],
                'exchange_rate' => $data['exchange_rate'] ?? '1',
                'subtotal_minor' => $data['subtotal_minor'],
                'tax_minor' => $tax,
                'total_minor' => $total,
                'description' => $data['description'],
                'reference' => $data['reference'] ?? null,
                'status' => 'posted',
                'created_by' => $userId,
                'posted_at' => now(),
            ]);
            $baseTotal = Money::baseAmount($total, $transaction->exchange_rate);
            $baseTax = Money::baseAmount($tax, $transaction->exchange_rate);
            $baseSubtotal = $baseTotal - $baseTax;
            $income = $transaction->type === 'income';
            $lines = [];
            if ($baseTotal > 0) {
                $lines[] = ['account_id' => $cash->id, 'debit_minor' => $income ? $baseTotal : 0, 'credit_minor' => $income ? 0 : $baseTotal];
            }
            if ($baseSubtotal > 0) {
                $lines[] = ['account_id' => $category->id, 'debit_minor' => $income ? 0 : $baseSubtotal, 'credit_minor' => $income ? $baseSubtotal : 0];
            }
            if ($baseTax > 0) {
                $taxAccountId = $income ? $taxCode->output_account_id : $taxCode->input_account_id;
                $taxAccount = Account::where('company_id', $companyId)->where('active', true)->findOrFail($taxAccountId);
                $lines[] = ['account_id' => $taxAccount->id, 'debit_minor' => $income ? 0 : $baseTax, 'credit_minor' => $income ? $baseTax : 0];
            }
            $this->journals->post($companyId, $transaction->transaction_date->toDateString(), 'Quick '.$transaction->type.' '.$transaction->transaction_no, $lines, 'quick_transaction', $transaction->id, $userId);

            return $transaction;
        });
    }
}
