<?php

namespace App\Services;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\TaxCode;
use DomainException;
use Illuminate\Support\Facades\DB;

final class DocumentLineVat
{
    public static function applies(BusinessDocument $document): bool
    {
        return ($document->metadata['document_adjustments']['input']['tax_mode'] ?? null) === 'line';
    }

    public function codes(int $company, string $type, string $date, array $lines): array
    {
        if (! in_array($type, DocumentService::CATALOG_TYPES, true)) {
            throw new DomainException('For a credit, select and credit the original taxed lines.');
        }
        $codes = [];
        $ids = array_unique(array_filter(array_column($lines, 'tax_code_id')));
        $side = $type === 'bill' ? 'input' : 'output';
        foreach (TaxCode::where('company_id', $company)->whereKey($ids)->get() as $code) {
            app(TaxCodeService::class)->assertUsable($code, $date, $type);
            $rate = Money::fromDecimal($code->rate, 6);
            if ($rate < 0 || $rate > 1000000) {
                throw new DomainException('Tax rate must be between zero and one.');
            }
            $account = $code->{$side.'_account_id'};
            if ($rate > 0 && ! $account) {
                throw new DomainException('Configure a VAT control account for this TaxCode before applying it.');
            }
            $codes[$code->id] = $code->only(['code', 'name', 'rate', 'version']) + [
                'account_id' => $account ? (int) $account : null,
            ];
        }
        if (count($codes) !== count($ids)) {
            throw new DomainException('Choose a TaxCode from this company for each taxed line.');
        }

        return $codes;
    }

    public function credit(BusinessDocument $source, array $requested, bool $lock = false, ?array $purchaseBasis = null): array
    {
        if ((! self::applies($source) && $purchaseBasis === null) || $requested === [] || count($requested) > 500) {
            throw new DomainException('Select original lines on the invoice or bill to credit.');
        }
        $lines = $source->lines()->get()->keyBy('id');
        $used = $this->credited($source, $lock);
        $credit = [];
        foreach ($requested as $request) {
            $id = $request['source_line_id'] ?? 0;
            $net = $request['unit_price_minor'] ?? 0;
            $line = $lines->get($id);
            if (! $line || isset($credit[$id]) || ! is_int($net) || $net <= 0) {
                throw new DomainException('Select each original VAT line once and enter a positive net credit amount.');
            }
            if ($purchaseBasis[$id]['requires_stock_return'] ?? false) {
                throw new DomainException('Use a reviewed supplier stock return for this original line.');
            }
            $original = $purchaseBasis === null ? ($line->metadata['vat_posting'] ?? null) : ($purchaseBasis[$id]['posting'] ?? null);
            $previous = $used[$id] ?? 0;
            $cumulative = SupportedMinor::sum([$previous, $net]);
            if (! is_array($original) || ! isset($original['detail_account_id'], $original['base_subtotal_minor'], $original['base_tax_minor'])
                || $cumulative > $line->subtotal_minor || $line->subtotal_minor <= 0) {
                throw new DomainException('The requested net credit exceeds the remaining original line amount or its posting evidence is unavailable.');
            }
            $portion = fn (int $amount) => Money::proportion($amount, $cumulative, $line->subtotal_minor)
                - Money::proportion($amount, $previous, $line->subtotal_minor);
            $tax = $portion($line->tax_minor);
            $credit[$id] = ['source_line_id' => (int) $id, 'account_id' => $original['detail_account_id'],
                'tax_code_id' => $line->tax_code_id, 'description' => mb_substr('Credit: '.$line->description, 0, 4000),
                'quantity' => '1.0000', 'unit_price_minor' => $net, 'discount_rate' => '0.000000', 'subtotal_minor' => $net,
                'tax_minor' => $tax, 'total_minor' => SupportedMinor::sum([$net, $tax]),
                'metadata' => ['custom_values' => [], 'tax' => $line->metadata['tax'] ?? null, 'vat_posting' => [
                    'detail_account_id' => $original['detail_account_id'], 'account_id' => $original['account_id'],
                    'base_subtotal_minor' => $portion($original['base_subtotal_minor']), 'base_tax_minor' => $portion($original['base_tax_minor']),
                    'prior_credited_minor' => $previous,
                ]]];
        }
        $net = SupportedMinor::sum(array_column($credit, 'subtotal_minor'));
        $tax = SupportedMinor::sum(array_column($credit, 'tax_minor'));
        $total = SupportedMinor::sum([$net, $tax]);
        if ($total > $source->balance_minor) {
            throw new DomainException('The credit exceeds the outstanding invoice or bill balance.');
        }

        return ['lines' => array_values($credit), 'subtotal_minor' => $net, 'tax_minor' => $tax, 'total_minor' => $total];
    }

    public function credited(BusinessDocument $source, bool $lock = false): array
    {
        $used = [];
        $rows = DB::table('business_document_lines as lines')->join('business_documents as credit', 'credit.id', '=', 'lines.business_document_id')
            ->where('credit.company_id', $source->company_id)->where('credit.source_document_id', $source->id)
            ->where('credit.status', 'posted')->whereNotNull('lines.source_line_id')->orderBy('lines.id')
            ->when($lock, fn ($q) => $q->lockForUpdate())->get(['lines.source_line_id', 'lines.subtotal_minor']);
        foreach ($rows as $row) {
            $used[$row->source_line_id] = SupportedMinor::sum([$used[$row->source_line_id] ?? 0, $row->subtotal_minor]);
        }

        return $used;
    }

    public function journalLines(BusinessDocument $document, array $byAccount, bool $debit, bool $sales): array
    {
        $required = array_keys(array_filter($byAccount));
        $accounts = Account::where('company_id', $document->company_id)->where('active', true)
            ->where('type', $sales ? 'liability' : 'asset')->where('subtype', 'tax')->whereKey($required)
            ->lockForUpdate()->pluck('id')->all();
        if (count($required) !== count($accounts)) {
            throw new DomainException('An original VAT control account is missing or inactive. Review the VAT account mapping.');
        }

        return array_map(fn ($id) => ['account_id' => $id, 'debit_minor' => $debit ? $byAccount[$id] : 0,
            'credit_minor' => $debit ? 0 : $byAccount[$id], 'memo' => $sales ? 'Output VAT' : 'Input VAT'], $accounts);
    }
}
