<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Company;
use App\Models\TaxCode;
use App\Models\User;
use App\Models\WithholdingRule;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class TaxCodeService
{
    public function assertUsable(TaxCode $code, string $date, string $type): void
    {
        $usage = in_array($type, ['invoice', 'quote', 'proforma', 'sales_credit', 'income'], true) ? 'sales' : 'purchase';
        if (! $code->active || ($code->effective_from && substr((string) $code->effective_from, 0, 10) > $date) || ($code->effective_to && substr((string) $code->effective_to, 0, 10) < $date) || ! in_array($code->usage, ['both', $usage], true)) {
            throw new DomainException('Choose an active TaxCode applicable to this source date and sales/purchase use.');
        }
    }

    public function save(Company $c, User $actor, array $input, ?TaxCode $code = null): TaxCode
    {
        abort_unless($actor->hasPermission($c->id, 'tax.manage'), 403);
        if ($code) {
            abort_unless($code->company_id === $c->id, 404);
        }
        $d = validator($input, ['code' => ['required', 'string', 'max:40', Rule::unique('tax_codes')->where('company_id', $c->id)->ignore($code?->id)], 'name' => 'required|string|max:150', 'percent' => 'required|numeric|min:0|max:100', 'usage' => 'required|in:sales,purchase,both', 'effective_from' => 'nullable|date_format:Y-m-d', 'effective_to' => 'nullable|date_format:Y-m-d|after_or_equal:effective_from', 'output_account_id' => 'required|integer', 'input_account_id' => 'required|integer', 'active' => 'required|boolean', 'confirmed' => 'required|accepted'])->validate();
        Account::where('company_id', $c->id)->where('active', true)->where('type', 'liability')->where('subtype', 'tax')->findOrFail($d['output_account_id']);
        Account::where('company_id', $c->id)->where('active', true)->where('type', 'asset')->where('subtype', 'tax')->findOrFail($d['input_account_id']);
        $d['rate'] = Money::toDecimal(Money::fromDecimal($d['percent'], 4), 6);
        unset($d['percent'],$d['confirmed']);

        return DB::transaction(function () use ($c, $actor, $d, $code) {
            Company::whereKey($c->id)->lockForUpdate()->firstOrFail();
            if (WithholdingRule::where('company_id', $c->id)->whereIn('account_id', [$d['input_account_id'], $d['output_account_id']])->exists()) {
                throw new DomainException('Choose VAT accounts separate from the withholding controls.');
            }
            $before = $code?->getAttributes() ?? [];
            if ($code) {
                $code = TaxCode::lockForUpdate()->findOrFail($code->id);
                $code->update($d + ['version' => $code->version + 1]);
            } else {
                $code = TaxCode::create($d + ['company_id' => $c->id, 'version' => 1, 'kind' => 'vat']);
            }app(AuditService::class)->record('tax_code.version_saved', $code, $before, $code->getAttributes(), [], $c->id, $actor->id);

            return $code;
        });
    }
}
