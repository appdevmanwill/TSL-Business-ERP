<?php

namespace App\Services;

use App\Models\BankAccount;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\DocumentTemplate;
use App\Models\Signatory;
use Dompdf\Dompdf;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Constrained, versioned presentation data shared by browser preview and Dompdf. */
class DocumentPresentationService
{
    public const TITLES = ['invoice' => 'Sales Invoice', 'bill' => 'Purchase Bill', 'quote' => 'Quotation',
        'proforma' => 'Proforma Invoice', 'sales_credit' => 'Sales Credit Note', 'purchase_credit' => 'Purchase Debit Note'];

    private const COLUMNS = ['description', 'brand', 'uom', 'quantity', 'unit_price', 'discount', 'tax', 'amount'];

    private const BLOCKS = ['payment_terms', 'banks', 'notes', 'terms', 'signatories'];

    public function defaults(?string $type = null): array
    {
        return [
            'schema_version' => 1, 'title' => '', 'theme_color' => '#12385e',
            'logo_visible' => true, 'letterhead_visible' => true, 'letterhead_align' => 'center', 'header_mode' => 'standard',
            'company_name_visible' => true, 'address_visible' => true, 'email_visible' => true, 'phone_visible' => true,
            'tin_visible' => true, 'vat_visible' => true, 'tax_identity_visible' => true, 'amount_words_visible' => true, 'reference_visible' => true,
            'columns' => array_map(fn ($key, $label) => ['key' => $key, 'label' => $label,
                'visible' => ! in_array($key, ['brand', 'uom', 'discount', 'tax'], true)], self::COLUMNS,
                ['Description', 'Brand', 'UOM', 'Quantity', 'Unit Price', 'Discount', 'VAT', 'Amount']),
            'blocks' => array_map(fn ($key) => ['key' => $key, 'visible' => true, 'align' => 'left'], self::BLOCKS), 'custom_columns' => [],
        ];
    }

    public function normalize(array $input, ?string $type = null): array
    {
        $validated = Validator::make(['presentation' => $input], [
            'presentation' => 'array:schema_version,title,theme_color,logo_visible,letterhead_visible,letterhead_align,tax_identity_visible,amount_words_visible,reference_visible,header_mode,company_name_visible,address_visible,email_visible,phone_visible,tin_visible,vat_visible,columns,blocks,custom_columns',
            'presentation.schema_version' => 'sometimes|integer|in:1', 'presentation.title' => 'sometimes|nullable|string|max:100',
            'presentation.theme_color' => ['sometimes', 'regex:/^#[0-9a-fA-F]{6}$/D'],
            'presentation.logo_visible' => 'sometimes|boolean', 'presentation.letterhead_visible' => 'sometimes|boolean',
            'presentation.tax_identity_visible' => 'sometimes|boolean', 'presentation.amount_words_visible' => 'sometimes|boolean',
            'presentation.reference_visible' => 'sometimes|boolean',
            'presentation.header_mode' => 'sometimes|in:standard,artwork_replace',
            'presentation.letterhead_align' => 'sometimes|in:left,center,right',
            'presentation.company_name_visible' => 'sometimes|boolean', 'presentation.address_visible' => 'sometimes|boolean',
            'presentation.email_visible' => 'sometimes|boolean', 'presentation.phone_visible' => 'sometimes|boolean',
            'presentation.tin_visible' => 'sometimes|boolean', 'presentation.vat_visible' => 'sometimes|boolean',
            'presentation.columns' => 'sometimes|array|min:2|max:11', 'presentation.columns.*' => 'array:key,label,visible',
            'presentation.columns.*.key' => 'required|string|max:32|distinct', 'presentation.columns.*.label' => 'required|string|max:30',
            'presentation.columns.*.visible' => 'required|boolean', 'presentation.blocks' => 'sometimes|array|max:5',
            'presentation.blocks.*' => 'array:key,visible,align', 'presentation.blocks.*.key' => 'required|string|in:'.implode(',', self::BLOCKS).'|distinct',
            'presentation.blocks.*.visible' => 'required|boolean', 'presentation.blocks.*.align' => 'required|in:left,center,right',
            'presentation.custom_columns' => 'sometimes|array|max:3', 'presentation.custom_columns.*' => 'array:key,label',
            'presentation.custom_columns.*.key' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{0,23}$/D', 'distinct'],
            'presentation.custom_columns.*.label' => 'required|string|max:30',
        ])->validate()['presentation'];
        // Legacy combined visibility supplies defaults only; each new field is independent.
        foreach (['tin_visible', 'vat_visible'] as $field) {
            if (! array_key_exists($field, $validated) && array_key_exists('tax_identity_visible', $validated)) {
                $validated[$field] = $validated['tax_identity_visible'];
            }
        }
        $layout = array_replace($this->defaults($type), $validated);
        $layout['title'] = trim((string) ($layout['title'] ?? ''));
        $allowed = [...self::COLUMNS, ...array_map(fn ($c) => 'custom:'.$c['key'], $layout['custom_columns'])];
        foreach ($layout['columns'] as $column) {
            if (! in_array($column['key'], $allowed, true)) {
                throw ValidationException::withMessages(['presentation.columns' => 'Select supported item columns.']);
            }
        }
        foreach (['description', 'amount'] as $required) {
            if (! collect($layout['columns'])->contains(fn ($column) => $column['key'] === $required && $column['visible'])) {
                throw ValidationException::withMessages(['presentation.columns' => 'Description and Amount must remain visible.']);
            }
        }
        if (collect($layout['columns'])->where('visible', true)->count() > 8) {
            throw ValidationException::withMessages(['presentation.columns' => 'Show at most eight columns for a readable A4 document.']);
        }
        $layout['blocks'] = $this->ensureAcceptanceSection($layout['blocks']);

        return $layout;
    }

    /**
     * Acceptance is part of every document, never an optional display setting.
     * Read-time repair covers older templates/restores without rewriting their JSON.
     * The renderer also applies this invariant when passed a historical layout directly.
     */
    public function ensureAcceptanceSection(array $blocks): array
    {
        $result = [];
        $found = false;
        foreach ($blocks as $block) {
            if ($block['key'] === 'signatories') {
                if ($found) {
                    continue;
                }
                $block['visible'] = true;
                $found = true;
            }
            $result[] = $block;
        }
        if (! $found) {
            $result[] = ['key' => 'signatories', 'visible' => true, 'align' => 'left'];
        }

        return $result;
    }

    public function normalizePaymentTerms(array $terms): array
    {
        $validated = Validator::make(['payment_terms' => $terms], [
            'payment_terms' => 'array:mode,text,stages', 'payment_terms.mode' => 'required|in:text,percentage',
            'payment_terms.text' => 'nullable|string|max:2000', 'payment_terms.stages' => 'sometimes|array|max:6',
            'payment_terms.stages.*' => 'array:label,percentage', 'payment_terms.stages.*.label' => 'required|string|max:80',
            'payment_terms.stages.*.percentage' => ['required', 'regex:/^\d{1,3}(?:\.\d{1,2})?$/D'],
        ])->validate()['payment_terms'];
        $normalized = ['mode' => $validated['mode'], 'text' => $validated['text'] ?? '', 'stages' => []];
        if ($normalized['mode'] === 'percentage') {
            $total = 0;
            foreach ($validated['stages'] ?? [] as $stage) {
                $basis = Money::fromDecimal($stage['percentage']);
                if ($basis <= 0 || $basis > 10000) {
                    throw ValidationException::withMessages(['payment_terms.stages' => 'Each percentage must be greater than zero and no more than 100.']);
                }
                $total += $basis;
                $normalized['stages'][] = ['label' => $stage['label'], 'percentage' => Money::toDecimal($basis)];
            }
            if ($total !== 10000) {
                throw ValidationException::withMessages(['payment_terms.stages' => 'Payment percentages must add up to 100%.']);
            }
        }

        return $normalized;
    }

    public function paymentSchedule(int $total, array $terms): array
    {
        $schedule = [];
        $cumulative = $assigned = 0;
        foreach ($terms['mode'] === 'percentage' ? $terms['stages'] : [] as $stage) {
            $cumulative += Money::fromDecimal($stage['percentage']);
            $target = Money::proportion($total, $cumulative, 10000);
            $schedule[] = $stage + ['amount_minor' => $target - $assigned];
            $assigned = $target;
        }

        return $schedule;
    }

    /** Resolve tenant-owned records; snapshot only client-facing fields and validated image bytes. */
    public function prepare(int $companyId, array $data, ?BusinessDocument $previous = null, bool $readOnly = false): array
    {
        $company = Company::findOrFail($companyId);
        $defaults = app(DocumentSettingsService::class)->defaults($companyId);
        $prior = $previous?->presentation ?? [];
        $templateId = array_key_exists('template_id', $data) ? $data['template_id'] : ($prior['template_id'] ?? ($defaults['template_id'] ?? null));
        $template = $templateId ? DocumentTemplate::where('company_id', $companyId)->where('active', true)->findOrFail($templateId) : null;
        $input = $data['presentation'] ?? ($prior['layout'] ?? ($defaults['presentation'] ?? []));
        $layout = $this->normalize(array_replace($template?->schema ?? [], $input), $data['type'] ?? $previous?->type);
        $customer = $this->customer($companyId, $data, $previous);
        $bankIds = $data['bank_account_ids'] ?? ($prior['bank_account_ids'] ?? ($defaults['bank_account_ids'] ?? []));
        $signatoryIds = $data['signatory_ids'] ?? ($prior['signatory_ids'] ?? ($defaults['signatory_ids'] ?? []));
        $banks = $this->selected($bankIds, 'bank_account_ids', BankAccount::class, $companyId);
        $signatories = $this->selected($signatoryIds, 'signatory_ids', Signatory::class, $companyId);
        $terms = $this->normalizePaymentTerms($data['payment_terms'] ?? ($prior['payment_terms'] ?? ($defaults['payment_terms'] ?? ['mode' => 'text', 'text' => '', 'stages' => []])));
        $snapshot = [
            'schema_version' => 1, 'captured_at' => now()->toIso8601String(), 'provenance' => 'document_save',
            'company' => $company->only(['name', 'legal_name', 'email', 'phone', 'address', 'tin', 'vat_number']),
            'customer' => $customer, 'template' => $template ? $template->only(['id', 'name', 'version']) : null,
            'banks' => $banks->map(fn ($bank) => $bank->only(['id', 'name', 'bank_name', 'account_number', 'currency']))->all(),
            // Selecting template defaults is never authority to sign a document.
            'signatories' => [],
            'payment_terms' => $terms, 'logo_data' => $this->imageData($companyId, $company->managedLogoPath(), 'logo'),
            'letterhead_data' => $this->imageData($companyId, app(DocumentSettingsService::class)->letterheadPath($companyId), 'letterhead'),
        ];

        return ['customer_snapshot' => $customer, 'presentation' => ['layout' => $layout, 'payment_terms' => $terms,
            'bank_account_ids' => array_map('intval', $bankIds), 'signatory_ids' => array_map('intval', $signatoryIds), 'template_id' => $template?->id],
            'presentation_snapshot' => $snapshot];
    }

    private function customer(int $companyId, array $data, ?BusinessDocument $previous): array
    {
        if (($data['contact_mode'] ?? '') === 'manual') {
            return Validator::make(['customer' => $data['customer'] ?? []], [
                'customer' => 'required|array:name,address,contact_person,email,phone,tax_id', 'customer.name' => 'required|string|max:255',
                'customer.address' => 'nullable|string|max:2000', 'customer.contact_person' => 'nullable|string|max:255',
                'customer.email' => 'nullable|email|max:255', 'customer.phone' => 'nullable|string|max:100', 'customer.tax_id' => 'nullable|string|max:100',
            ])->validate()['customer'];
        }
        if (! empty($data['contact_id'])) {
            $contact = Contact::where('company_id', $companyId)->findOrFail($data['contact_id']);
            if ($previous && (int) $previous->contact_id === (int) $contact->id && $previous->customer_snapshot) {
                return $previous->customer_snapshot;
            }

            return $contact->only(['name', 'address', 'email', 'phone', 'tax_id']) + ['contact_person' => $contact->metadata['contact_person'] ?? null];
        }

        return [];
    }

    private function selected(array $ids, string $key, string $model, int $companyId)
    {
        Validator::make([$key => $ids], [$key => 'array|max:4', $key.'.*' => 'integer|distinct'])->validate();
        $records = $model::where('company_id', $companyId)->where('active', true)->whereIn('id', $ids)->get()->keyBy('id');
        if ($records->count() !== count($ids)) {
            throw ValidationException::withMessages([$key => 'A selected record is unavailable in this company.']);
        }

        return collect($ids)->map(fn ($id) => $records->get($id));
    }

    public function imageData(int $companyId, ?string $path, string $kind): ?string
    {
        $directory = match ($kind) {
            'logo' => 'branding', 'letterhead' => 'documents/letterhead', 'signature' => 'documents/signatures'
        };
        if (! $path || ! preg_match('#\Acompanies/'.$companyId.'/'.$directory.'/[0-9a-f-]{36}\.(png|jpg|webp)\z#D', $path)
            || ! Storage::disk('local')->exists($path)) {
            return null;
        }
        $absolute = Storage::disk('local')->path($path);
        $info = @getimagesize($absolute);
        if (! $info || ! in_array($info['mime'] ?? '', ['image/png', 'image/jpeg', 'image/webp'], true)
            || filesize($absolute) > 2 * 1024 * 1024 || $info[0] > 4096 || $info[1] > 4096) {
            return null;
        }
        $bytes = Storage::disk('local')->get($path);
        if ($info['mime'] === 'image/webp') {
            if (! function_exists('imagecreatefromwebp')) {
                return null;
            }
            $raster = @imagecreatefromwebp($absolute);
            if (! $raster) {
                return null;
            }
            ob_start();
            imagepng($raster);
            $bytes = ob_get_clean();
            imagedestroy($raster);
            $info['mime'] = 'image/png';
        }

        return 'data:'.$info['mime'].';base64,'.base64_encode($bytes);
    }

    public function freeze(BusinessDocument $document): void
    {
        if (! $document->presentation_snapshot) {
            $document->fill($this->prepare($document->company_id, $this->storedData($document), $document));
        }
        $snapshot = $document->presentation_snapshot;
        $snapshot['finalized_at'] = now()->toIso8601String();
        $snapshot['payment_schedule'] = $this->paymentSchedule((int) $document->total_minor, $snapshot['payment_terms']);
        $document->presentation_snapshot = $snapshot;
        $document->save();
    }

    private function storedData(BusinessDocument $document): array
    {
        $data = $document->toArray();
        $data['presentation'] = $document->presentation['layout'] ?? [];

        return $data;
    }

    public function viewModel(BusinessDocument $document): array
    {
        $legacy = ! $document->presentation_snapshot;
        $snapshot = $document->presentation_snapshot ?: $this->prepare($document->company_id, $this->storedData($document), $document, true)['presentation_snapshot'];
        $layout = $this->normalize($document->presentation['layout'] ?? [], $document->type);
        $warnings = [];
        if ($legacy && $document->status !== 'draft') {
            $warnings[] = 'Legacy document: current company/customer presentation was reconstructed; historical presentation is not verified.';
        }
        if (empty($snapshot['customer']['name'])) {
            $warnings[] = 'No customer details are shown. Add a customer unless this is intentionally a walk-in document.';
        }
        if (in_array($document->type, ['invoice', 'quote', 'proforma'], true) && empty($snapshot['banks'])) {
            $warnings[] = 'No bank account is selected. Confirm how the customer should pay.';
        }
        if ($document->type === 'invoice' && ! $document->due_date) {
            $warnings[] = 'No due date is set. Confirm when payment is expected.';
        }
        if ($document->tax_minor > 0 && empty($snapshot['company']['tin']) && empty($snapshot['company']['vat_number'])) {
            $warnings[] = 'VAT is included but company tax identity is missing. Check Company & Branding settings.';
        }
        if ($layout['header_mode'] === 'artwork_replace' && empty($snapshot['letterhead_data'])) {
            $warnings[] = 'Header artwork is unavailable. The standard company header is shown until artwork is uploaded.';
        }
        // Old presentation snapshots may contain images without an actual signing record.
        // Those records remain unsigned and must never leak a name or image into output.
        if (! $document->signature_confirmation) {
            $snapshot['signatories'] = [];
        }
        if (! empty($document->metadata['clone_warning'])) {
            $warnings[] = $document->metadata['clone_warning'];
        }

        $paymentStatus = $document->exists && in_array($document->status, ['posted', 'paid'], true)
            ? app(DocumentStatusService::class)->forDocument($document) : null;

        return ['render_rows' => $this->renderRows($document, $layout), 'payment_status' => $paymentStatus, 'document' => $document, 'snapshot' => $snapshot, 'layout' => $layout, 'warnings' => $warnings,
            'payment_schedule' => $snapshot['payment_schedule'] ?? $this->paymentSchedule((int) $document->total_minor, $snapshot['payment_terms']),
            'amount_words' => app(AmountInWords::class)->format((int) $document->total_minor, $document->currency),
            'money' => static function (int $minor): string {
                [$whole, $fraction] = explode('.', Money::toDecimal($minor));

                return preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole).'.'.$fraction;
            }];
    }

    /**
     * Dompdf keeps a table cell on one sheet. A description taller than a sheet
     * therefore needs explicit continuation rows. Measure with the same bundled
     * font and physical column width; monetary cells appear only on its first row.
     * Ordinary descriptions continue to use native layout and wrapping.
     */
    private function renderRows(BusinessDocument $document, array $layout): array
    {
        $visible = count(array_filter($layout['columns'], fn ($column) => $column['visible']));
        $columnPoints = (190 / 25.4 * 72) * ($visible > 6 ? .27 : .36) - 8;
        $metrics = null;
        $font = null;
        $rows = [];
        foreach ($document->lines as $index => $line) {
            $description = str_replace(["\r\n", "\r"], "\n", $line->description);
            $chunks = [$description];
            if (mb_strlen($description) > 1400 || substr_count($description, "\n") > 35) {
                $metrics ??= (new Dompdf)->getFontMetrics();
                $font ??= $metrics->getFont('DejaVu Sans', 'normal');
                $wrapped = [];
                foreach (explode("\n", $description) as $paragraph) {
                    $current = '';
                    foreach (preg_split('/(\s+)/u', $paragraph, -1, PREG_SPLIT_DELIM_CAPTURE) as $token) {
                        if ($metrics->getTextWidth($current.$token, $font, 6.75) <= $columnPoints) {
                            $current .= $token;

                            continue;
                        }
                        if (trim($current) !== '') {
                            $wrapped[] = rtrim($current);
                            $current = '';
                        }
                        $token = ltrim($token);
                        // A product code or unbroken word must also fit the column.
                        foreach (preg_split('//u', $token, -1, PREG_SPLIT_NO_EMPTY) as $character) {
                            if ($current !== '' && $metrics->getTextWidth($current.$character, $font, 6.75) > $columnPoints) {
                                $wrapped[] = $current;
                                $current = '';
                            }
                            $current .= $character;
                        }
                    }
                    $wrapped[] = rtrim($current);
                }
                if (count($wrapped) > 40) {
                    $chunks = array_map(fn ($lines) => implode("\n", $lines), array_chunk($wrapped, 40));
                }
            }
            foreach ($chunks as $part => $text) {
                $rows[] = ['line' => $line, 'description' => $text, 'continuation' => $part > 0,
                    'page_break' => $part === 0 && $index > 0 && $index % 18 === 0];
            }
        }

        return $rows;
    }

    public function html(BusinessDocument $document, bool $pdf = false): string
    {
        return view('documents.business', $this->viewModel($document) + ['pdf' => $pdf])->render();
    }

    /** Ignore capture time while detecting any meaningful master/presentation change. */
    public function fingerprint(array $prepared): string
    {
        $snapshot = $prepared['presentation_snapshot'];
        unset($snapshot['captured_at']);

        return hash('sha256', json_encode([$prepared['customer_snapshot'], $prepared['presentation'], $snapshot], JSON_THROW_ON_ERROR));
    }
}
