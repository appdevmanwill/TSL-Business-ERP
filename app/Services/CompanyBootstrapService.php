<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\Company;
use App\Models\FiscalYear;
use App\Models\NumberSequence;
use App\Models\Permission;
use App\Models\Role;
use App\Models\TaxCode;
use App\Models\User;
use App\Support\PermissionCatalog;

class CompanyBootstrapService
{
    public function bootstrap(Company $c, ?User $owner = null): void
    {
        $accounts = [['1000', 'Cash & Bank', 'asset', 'cash', 'debit'], ['1100', 'Accounts Receivable', 'asset', 'receivable', 'debit'], ['1150', 'Input VAT', 'asset', 'tax', 'debit'], ['1200', 'Inventory', 'asset', 'inventory', 'debit'], ['1250', 'Supplier Advances', 'asset', 'prepayment', 'debit'], ['1500', 'Fixed Assets', 'asset', 'fixed_asset', 'debit'], ['1510', 'Accumulated Depreciation', 'asset', 'accumulated_depreciation', 'credit'], ['2000', 'Accounts Payable', 'liability', 'payable', 'credit'], ['2100', 'Output VAT', 'liability', 'tax', 'credit'], ['2200', 'Customer Deposits', 'liability', 'deposit', 'credit'], ['3000', 'Share Capital', 'equity', 'capital', 'credit'], ['3100', 'Retained Earnings', 'equity', 'retained', 'credit'], ['4000', 'Sales Revenue', 'income', 'sales', 'credit'], ['4100', 'Other Income', 'other_income', 'other', 'credit'], ['5000', 'Cost of Sales', 'cost_of_sales', 'direct', 'debit'], ['6000', 'Operating Expenses', 'expense', 'operating', 'debit'], ['6100', 'Depreciation Expense', 'expense', 'depreciation', 'debit'], ['6900', 'FX Gain / Loss', 'expense', 'fx', 'debit']];
        foreach ($accounts as [$code,$name,$type,$sub,$normal]) {
            Account::firstOrCreate(['company_id' => $c->id, 'code' => $code], ['name' => $name, 'type' => $type, 'subtype' => $sub, 'normal_balance' => $normal, 'system' => true, 'active' => true]);
        }$out = Account::where('company_id', $c->id)->where('code', '2100')->first();
        $in = Account::where('company_id', $c->id)->where('code', '1150')->first();
        TaxCode::firstOrCreate(['company_id' => $c->id, 'code' => 'VAT7.5'], ['name' => 'VAT 7.5%', 'rate' => .075, 'output_account_id' => $out->id, 'input_account_id' => $in->id, 'active' => true]);
        foreach (['journal' => 'JRN-', 'transaction' => 'TXN-', 'document:invoice' => 'INV-', 'document:bill' => 'BILL-', 'document:quote' => 'QUO-', 'document:proforma' => 'PRO-', 'document:sales_credit' => 'SCN-', 'document:purchase_credit' => 'PCN-', 'payment:receipt' => 'RCT-', 'payment:payment' => 'PAY-'] as $k => $p) {
            NumberSequence::firstOrCreate(['company_id' => $c->id, 'key' => $k], ['prefix' => $p, 'next_number' => 1, 'padding' => 6]);
        }$start = $c->localNow()->startOfYear();
        $fy = FiscalYear::firstOrCreate(['company_id' => $c->id, 'starts_on' => $start->toDateString()], ['name' => 'FY'.$start->year, 'ends_on' => $c->localNow()->endOfYear()->toDateString()]);
        for ($m = 1; $m <= 12; $m++) {
            $d = $start->copy()->month($m);
            AccountingPeriod::firstOrCreate(['company_id' => $c->id, 'fiscal_year_id' => $fy->id, 'starts_on' => $d->copy()->startOfMonth()->toDateString()], ['name' => $d->format('M Y'), 'ends_on' => $d->copy()->endOfMonth()->toDateString()]);
        }if ($owner) {
            $c->users()->syncWithoutDetaching([$owner->id => ['is_default' => true]]);
            $role = Role::firstOrCreate(['company_id' => $c->id, 'slug' => 'owner'], ['name' => 'Company Owner', 'system' => true]);
            $permissionIds = [];
            foreach (PermissionCatalog::SLUGS as $slug) {
                $p = Permission::firstOrCreate(['slug' => $slug], ['name' => ucwords(str_replace('.', ' ', $slug)), 'module' => explode('.', $slug)[0]]);
                $permissionIds[] = $p->id;
            }
            $role->permissions()->syncWithoutDetaching($permissionIds);
            $owner->roles()->syncWithoutDetaching([$role->id => ['company_id' => $c->id]]);
        }
    }
}
