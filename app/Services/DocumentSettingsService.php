<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\Company;
use App\Models\CurrencyRate;
use App\Models\DocumentTemplate;
use App\Models\Signatory;
use App\Models\TaxCode;
use Illuminate\Support\Facades\Storage;

/** Reusable company document choices; never recalculates existing financial data. */
class DocumentSettingsService
{
    public const CURRENCIES = ['NGN', 'USD', 'GBP', 'EUR', 'CAD', 'AUD', 'GHS', 'ZAR', 'KES', 'EGP', 'CHF'];

    public function __construct(private SettingService $settings) {}

    public function defaults(int $companyId): array
    {
        $company = Company::findOrFail($companyId);
        $stored = $this->settings->get($companyId, 'document_defaults', []);
        $stored = is_array($stored) ? $stored : [];
        $renderer = app(DocumentPresentationService::class);

        $defaults = array_replace([
            'presentation' => $renderer->normalize([]),
            'template_id' => null,
            'payment_terms' => ['mode' => 'text', 'text' => '', 'stages' => []],
            'bank_account_ids' => [],
            'signatory_ids' => [],
            'due_days' => 30,
            'terms' => '',
            'notes' => '',
            'default_tax_code_id' => null,
            'currency' => $company->base_currency,
        ], array_intersect_key($stored, array_flip([
            'presentation', 'template_id', 'payment_terms', 'bank_account_ids', 'signatory_ids',
            'due_days', 'terms', 'notes', 'default_tax_code_id', 'currency',
        ])));
        $defaults['presentation'] = $renderer->normalize(is_array($defaults['presentation']) ? $defaults['presentation'] : []);
        // A deactivated master must not become an invisible, invalid selection in
        // the next Studio draft. This affects defaults only, never saved documents.
        $defaults['bank_account_ids'] = $this->availableIds(BankAccount::class, $companyId, $defaults['bank_account_ids']);
        $defaults['signatory_ids'] = $this->availableIds(Signatory::class, $companyId, $defaults['signatory_ids']);
        if ($defaults['template_id'] && ! DocumentTemplate::where('company_id', $companyId)->where('active', true)->whereKey($defaults['template_id'])->exists()) {
            $defaults['template_id'] = null;
        }
        if ($defaults['default_tax_code_id'] && ! TaxCode::where('company_id', $companyId)->where('active', true)->whereKey($defaults['default_tax_code_id'])->exists()) {
            $defaults['default_tax_code_id'] = null;
        }
        if (! in_array($defaults['currency'], $this->enabledCurrencies($companyId), true)) {
            $defaults['currency'] = $company->base_currency;
        }

        return $defaults;
    }

    public function enabledCurrencies(int $companyId): array
    {
        $base = Company::findOrFail($companyId)->base_currency;
        // Preserve the previously supported currency choices on existing installs.
        $stored = $this->settings->get($companyId, 'document_enabled_currencies', self::CURRENCIES);

        return array_values(array_unique([$base, ...array_intersect(is_array($stored) ? $stored : [], self::CURRENCIES)]));
    }

    public function options(int $companyId): array
    {
        $defaults = $this->defaults($companyId);
        $stored = $this->settings->get($companyId, 'document_defaults', []);
        $warnings = [];
        foreach (['bank_account_ids' => 'bank account', 'signatory_ids' => 'signatory', 'template_id' => 'template', 'default_tax_code_id' => 'VAT / tax code', 'currency' => 'currency'] as $key => $label) {
            if (is_array($stored) && array_key_exists($key, $stored) && $stored[$key] !== $defaults[$key]) {
                $warnings[] = 'A default '.$label.' is no longer available and has been omitted from new-document choices. Review and save your defaults.';
            }
        }

        return [
            'defaults' => $defaults,
            'defaultWarnings' => $warnings,
            'templates' => DocumentTemplate::where('company_id', $companyId)->where('active', true)->orderBy('name')->orderByDesc('version')->get()->map(fn ($template) => $template->setAttribute('schema', app(DocumentPresentationService::class)->normalize($template->schema ?? []))),
            // Ledger links and other internal bank metadata never enter client output.
            'bankAccounts' => BankAccount::where('company_id', $companyId)->where('active', true)->orderBy('name')
                ->get(['id', 'name', 'bank_name', 'account_number', 'currency', 'active']),
            'signatories' => Signatory::where('company_id', $companyId)->where('active', true)->orderBy('name')->get()
                ->map(fn ($row) => $this->signatoryOption($row)),
            'enabledCurrencies' => $this->enabledCurrencies($companyId),
            'currencyRates' => CurrencyRate::where('company_id', $companyId)->orderByDesc('effective_date')->orderByDesc('id')
                ->get(['id', 'base_currency', 'currency', 'rate', 'effective_date', 'description', 'active', 'created_at']),
        ];
    }

    public function signatoryOption(Signatory $signatory): array
    {
        return $signatory->only(['id', 'name', 'title', 'active', 'authorized_user_id']) + [
            'signature_url' => $this->managedAssetPath($signatory->company_id, $signatory->signature_path, 'signatures')
                ? '/admin/settings/documents/signatories/'.$signatory->id.'/signature?v='.substr(hash('sha256', $signatory->signature_path), 0, 16) : null,
        ];
    }

    private function availableIds(string $model, int $companyId, mixed $ids): array
    {
        if (! is_array($ids) || ! $ids) {
            return [];
        }
        $owned = $model::where('company_id', $companyId)->where('active', true)->whereIn('id', $ids)->pluck('id')->all();

        return array_values(array_filter(array_map('intval', $ids), fn ($id) => in_array($id, $owned, true)));
    }

    public function resolveRate(int $companyId, string $currency, string $date): ?string
    {
        $base = Company::findOrFail($companyId)->base_currency;
        if ($currency === $base) {
            return '1.00000000';
        }
        if (! in_array($currency, $this->enabledCurrencies($companyId), true)) {
            return null;
        }

        return CurrencyRate::where('company_id', $companyId)->where('base_currency', $base)->where('currency', $currency)
            ->where('active', true)->whereDate('effective_date', '<=', $date)
            ->orderByDesc('effective_date')->orderByDesc('id')->value('rate');
    }

    /** Public rate choices for new transaction/payment forms, without document assets. */
    public function currencyConfiguration(int $companyId): array
    {
        return ['enabledCurrencies' => $this->enabledCurrencies($companyId),
            'currencyRates' => CurrencyRate::where('company_id', $companyId)->where('active', true)
                ->orderByDesc('effective_date')->orderByDesc('id')
                ->get(['currency', 'rate', 'effective_date'])->toArray()];
    }

    public function letterheadPath(int $companyId): ?string
    {
        return $this->managedAssetPath($companyId, $this->settings->get($companyId, 'document_letterhead_path'), 'letterhead');
    }

    public function managedAssetPath(int $companyId, mixed $path, string $kind): ?string
    {
        if (! in_array($kind, ['letterhead', 'signatures'], true) || ! is_string($path)
            || ! preg_match('#\Acompanies/'.$companyId.'/documents/'.$kind.'/[0-9a-f-]{36}\.(png|jpg|webp)\z#D', $path)) {
            return null;
        }

        return Storage::disk('local')->exists($path) ? $path : null;
    }
}
