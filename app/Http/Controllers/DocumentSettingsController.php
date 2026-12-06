<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\BankAccount;
use App\Models\Company;
use App\Models\CurrencyRate;
use App\Models\DocumentTemplate;
use App\Models\NumberSequence;
use App\Models\Signatory;
use App\Models\TaxCode;
use App\Models\User;
use App\Services\AuditService;
use App\Services\CompanyContext;
use App\Services\DocumentPresentationService;
use App\Services\DocumentSettingsService;
use App\Services\Money;
use App\Services\SettingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class DocumentSettingsController extends Controller
{
    private const IMAGE_TYPES = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'];

    public function index(Request $request, CompanyContext $context, DocumentSettingsService $settings)
    {
        $company = $context->current($request);
        $letterhead = $settings->letterheadPath($company->id);

        return Inertia::render('Admin/DocumentSettings', $settings->options($company->id) + [
            'companyRecord' => $company->toArray() + ['logo_url' => $company->logoUrl()],
            'supportedCurrencies' => DocumentSettingsService::CURRENCIES,
            'letterheadUrl' => $letterhead ? '/admin/settings/documents/letterhead?v='.substr(hash('sha256', $letterhead), 0, 16) : null,
            'signingUsers' => User::whereHas('companies', fn ($q) => $q->where('companies.id', $company->id)->where('company_user.status', 'active'))->where('status', 'active')->get(['id', 'name']),
            'managedBanks' => BankAccount::profilesWithLedger($company->id)->sortBy('name')->values()->each(fn ($bank) => $bank->unsetRelation('ledgerAccount')),
            'managedSignatories' => Signatory::where('company_id', $company->id)->orderBy('name')->get()->map(fn ($row) => $settings->signatoryOption($row)),
            'ledgerAccounts' => BankAccount::availableLedgers($company->id)->get(['id', 'code', 'name']),
            'taxCodes' => TaxCode::where('company_id', $company->id)->where('active', true)->get(['id', 'code', 'name']),
            'numberSequences' => NumberSequence::where('company_id', $company->id)->where('key', 'like', 'document:%')->orderBy('key')->get(),
        ]);
    }

    public function updateCompany(Request $request, CompanyContext $context, AuditService $audit)
    {
        $company = $context->current($request);
        $data = $request->validate([
            'name' => 'required|string|max:255', 'legal_name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255', 'phone' => 'nullable|string|max:50', 'address' => 'nullable|string|max:2000',
            'tin' => 'nullable|string|max:100', 'vat_number' => 'nullable|string|max:100',
            'base_currency' => 'prohibited', 'slug' => 'prohibited', 'company_id' => 'prohibited',
        ]);
        DB::transaction(function () use ($company, $data, $audit, $request) {
            $locked = Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $before = $locked->only(array_keys($data));
            $locked->update($data);
            $audit->record('company.document_identity.updated', $locked, $before, $data, [], $company->id, $request->user()->id, $request);
        });

        return back()->with('success', 'Company document identity saved. Issued document snapshots keep their original details.');
    }

    public function updateDefaults(Request $request, CompanyContext $context, SettingService $storage, DocumentSettingsService $settings, DocumentPresentationService $presentation, AuditService $audit)
    {
        $company = $context->current($request);
        $data = $request->validate([
            'defaults' => 'required|array:presentation,template_id,payment_terms,bank_account_ids,signatory_ids,due_days,terms,notes,default_tax_code_id,currency',
            'defaults.presentation' => 'required|array',
            'defaults.template_id' => ['nullable', 'integer', Rule::exists('document_templates', 'id')->where('company_id', $company->id)->where('active', true)],
            'defaults.payment_terms' => 'required|array:mode,text,stages',
            'defaults.bank_account_ids' => 'present|array|max:4',
            'defaults.bank_account_ids.*' => ['integer', 'distinct', Rule::exists('bank_accounts', 'id')->where('company_id', $company->id)->where('active', true)],
            'defaults.signatory_ids' => 'present|array|max:3',
            'defaults.signatory_ids.*' => ['integer', 'distinct', Rule::exists('signatories', 'id')->where('company_id', $company->id)->where('active', true)],
            'defaults.due_days' => 'required|integer|min:0|max:365',
            'defaults.terms' => 'nullable|string|max:10000', 'defaults.notes' => 'nullable|string|max:5000',
            'defaults.default_tax_code_id' => ['nullable', 'integer', Rule::exists('tax_codes', 'id')->where('company_id', $company->id)->where('active', true)],
            'defaults.currency' => ['required', Rule::in($settings->enabledCurrencies($company->id))],
        ])['defaults'];
        $data['presentation'] = $presentation->normalize($data['presentation']);
        $data['payment_terms'] = $presentation->normalizePaymentTerms($data['payment_terms']);
        $data['terms'] = $data['terms'] ?? '';
        $data['notes'] = $data['notes'] ?? '';
        DB::transaction(function () use ($company, $storage, $data, $audit, $request) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $before = $storage->get($company->id, 'document_defaults', []);
            $record = $storage->set($company->id, 'documents', 'document_defaults', $data);
            $audit->record('document.defaults.updated', $record, is_array($before) ? $before : [], $data, [], $company->id, $request->user()->id, $request);
        });

        return back()->with('success', 'Document defaults saved for new documents. Existing documents keep their own choices.');
    }

    public function storeTemplate(Request $request, CompanyContext $context, DocumentPresentationService $presentation, AuditService $audit)
    {
        $company = $context->current($request);
        $data = $request->validate(['name' => 'required|string|max:100', 'schema' => 'required|array']);
        $schema = $presentation->normalize($data['schema']);
        DB::transaction(function () use ($company, $data, $schema, $audit, $request) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $version = (int) DocumentTemplate::where('company_id', $company->id)->where('name', $data['name'])->max('version') + 1;
            $record = DocumentTemplate::create(['company_id' => $company->id, 'name' => $data['name'], 'version' => $version, 'schema' => $schema, 'active' => true]);
            $audit->record('document.template.created', $record, [], $record->only(['name', 'version', 'schema', 'active']), [], $company->id, $request->user()->id, $request);
        });

        return back()->with('success', 'Template revision saved. Previous versions remain available.');
    }

    /** Editing adds a revision so issued documents and previous choices remain reproducible. */
    public function updateTemplate(Request $request, CompanyContext $context, DocumentTemplate $template, DocumentPresentationService $presentation, AuditService $audit)
    {
        $company = $context->current($request);
        abort_unless($template->company_id === $company->id, 404);
        $data = $request->validate(['name' => 'required|string|max:100', 'schema' => 'required|array']);
        $schema = $presentation->normalize($data['schema']);
        DB::transaction(function () use ($company, $template, $data, $schema, $audit, $request) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $previous = DocumentTemplate::where('company_id', $company->id)->lockForUpdate()->findOrFail($template->id);
            $version = (int) DocumentTemplate::where('company_id', $company->id)->where('name', $data['name'])->max('version') + 1;
            $record = DocumentTemplate::create(['company_id' => $company->id, 'name' => $data['name'], 'version' => $version, 'schema' => $schema, 'active' => true]);
            // Follow the edited revision only when it was the company's selected default.
            $storage = app(SettingService::class);
            $defaults = $storage->get($company->id, 'document_defaults', []);
            if (is_array($defaults) && (int) ($defaults['template_id'] ?? 0) === $previous->id) {
                $defaults['template_id'] = $record->id;
                $defaults['presentation'] = $schema;
                $storage->set($company->id, 'documents', 'document_defaults', $defaults);
            }
            $audit->record('document.template.updated', $record, $previous->only(['id', 'name', 'version']), $record->only(['id', 'name', 'version', 'schema']), [], $company->id, $request->user()->id, $request);
        });

        return back()->with('success', 'Template changes saved as a new revision. Previous revisions remain available.');
    }

    public function updateCurrencies(Request $request, CompanyContext $context, SettingService $storage, DocumentSettingsService $settings, AuditService $audit)
    {
        $company = $context->current($request);
        $data = $request->validate(['currencies' => 'required|array|min:1|max:11', 'currencies.*' => ['string', 'distinct', Rule::in(DocumentSettingsService::CURRENCIES)]]);
        if (! in_array($company->base_currency, $data['currencies'], true)) {
            throw ValidationException::withMessages(['currencies' => 'Your functional base currency must stay enabled.']);
        }
        DB::transaction(function () use ($company, $data, $storage, $settings, $audit, $request) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $default = $settings->defaults($company->id)['currency'];
            if (! in_array($default, $data['currencies'], true)) {
                throw ValidationException::withMessages(['currencies' => 'Choose another default document currency before disabling '.$default.'.']);
            }
            $before = $settings->enabledCurrencies($company->id);
            $record = $storage->set($company->id, 'documents', 'document_enabled_currencies', $data['currencies']);
            $audit->record('document.currencies.updated', $record, ['currencies' => $before], $data, [], $company->id, $request->user()->id, $request);
        });

        return back()->with('success', 'Enabled currencies saved. Historical records are unchanged.');
    }

    public function storeRate(Request $request, CompanyContext $context, DocumentSettingsService $settings, AuditService $audit)
    {
        $company = $context->current($request);
        $data = $request->validate([
            'currency' => ['required', Rule::in($settings->enabledCurrencies($company->id))],
            'rate' => ['required', 'string', 'regex:/^\d{1,10}(?:\.\d{1,8})?$/D'],
            'effective_date' => 'required|date_format:Y-m-d', 'description' => 'nullable|string|max:255', 'active' => 'required|boolean',
            'base_currency' => ['sometimes', Rule::in([$company->base_currency])],
        ]);
        Money::assertCurrencyRate($company->base_currency, $data['currency'], $data['rate']);
        if ($data['currency'] === $company->base_currency) {
            throw ValidationException::withMessages(['currency' => 'The functional currency always uses a rate of 1; add a foreign currency rate.']);
        }
        DB::transaction(function () use ($company, $data, $audit, $request) {
            $record = CurrencyRate::create($data + ['company_id' => $company->id, 'base_currency' => $company->base_currency, 'created_by' => $request->user()->id]);
            $audit->record('document.exchange_rate.recorded', $record, [], $record->only(['base_currency', 'currency', 'rate', 'effective_date', 'description', 'active']), [], $company->id, $request->user()->id, $request);
        });

        return back()->with('success', 'Manual rate added to history. New documents use the latest active rate effective on their issue date.');
    }

    public function storeBank(Request $request, CompanyContext $context, AuditService $audit)
    {
        $company = $context->current($request);
        $data = $request->validate($this->bankRules() + [
            'ledger_account_id' => ['required', 'integer', Rule::exists('accounts', 'id')->where('company_id', $company->id)->where('active', true)->whereIn('subtype', ['cash', 'bank'])],
        ]);
        DB::transaction(function () use ($company, $data, $audit, $request) {
            $record = BankAccount::create($data + ['company_id' => $company->id, 'currency' => $company->base_currency]);
            $audit->record('company.bank.created', $record, [], $record->only(['name', 'bank_name', 'account_number', 'currency', 'active', 'ledger_account_id']), [], $company->id, $request->user()->id, $request);
        });

        return back()->with('success', 'Company bank account added. Select it in document defaults or on an individual document.');
    }

    public function updateBank(Request $request, CompanyContext $context, BankAccount $bank, AuditService $audit)
    {
        $company = $context->current($request);
        abort_unless($bank->company_id === $company->id, 404);
        $data = $request->validate($this->bankRules());
        DB::transaction(function () use ($company, $bank, $data, $audit, $request) {
            Account::where('company_id', $company->id)->lockForUpdate()->find($bank->ledger_account_id);
            $record = BankAccount::where('company_id', $company->id)->whereKey($bank->id)->lockForUpdate()->firstOrFail();
            $before = $record->only(array_keys($data));
            $record->update($data);
            $audit->record('company.bank.updated', $record, $before, $data, [], $company->id, $request->user()->id, $request);
        });

        return back()->with('success', 'Bank display details saved. Existing financial ledger links are preserved.');
    }

    private function bankRules(): array
    {
        return ['name' => 'required|string|max:255', 'bank_name' => 'nullable|string|max:255',
            'account_number' => 'nullable|string|max:100', 'active' => 'required|boolean',
            'currency' => 'prohibited', 'company_id' => 'prohibited'];
    }

    public function storeSignatory(Request $request, CompanyContext $context, AuditService $audit)
    {
        return $this->saveSignatory($request, $context->current($request), null, $audit);
    }

    public function updateSignatory(Request $request, CompanyContext $context, Signatory $signatory, AuditService $audit)
    {
        $company = $context->current($request);
        abort_unless($signatory->company_id === $company->id, 404);

        return $this->saveSignatory($request, $company, $signatory, $audit);
    }

    private function saveSignatory(Request $request, Company $company, ?Signatory $signatory, AuditService $audit)
    {
        $data = $request->validate(['name' => 'required|string|max:255', 'title' => 'nullable|string|max:255',
            'authorized_user_id' => ['nullable', 'integer', Rule::exists('company_user', 'user_id')->where('company_id', $company->id)->where('status', 'active')],
            'active' => 'required|boolean', 'signature' => ['nullable', ...$this->imageRules()],
            'signature_authorized' => $request->hasFile('signature') ? 'required|accepted' : 'exclude', 'remove_signature' => 'sometimes|boolean']);
        $path = $request->hasFile('signature') ? $this->storeImage($request, 'signature', $company->id, 'signatures') : null;
        try {
            DB::transaction(function () use ($company, $signatory, $data, $path, $audit, $request) {
                $record = $signatory ? Signatory::whereKey($signatory->id)->lockForUpdate()->firstOrFail() : new Signatory(['company_id' => $company->id]);
                $before = $record->only(['name', 'title', 'active', 'authorized_user_id']);
                $record->fill(array_intersect_key($data, array_flip(['name', 'title', 'active', 'authorized_user_id'])));
                if ($path || ($data['remove_signature'] ?? false)) {
                    $record->signature_path = $path;
                }
                $record->save();
                $audit->record($signatory ? 'company.signatory.updated' : 'company.signatory.created', $record, $before,
                    $record->only(['name', 'title', 'active', 'authorized_user_id']) + ['signature_configured' => filled($record->signature_path)],
                    ['image_display_authorized' => $path !== null], $company->id, $request->user()->id, $request);
            });
        } catch (\Throwable $error) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $error;
        }

        return back()->with('success', 'Signatory saved. Displaying an image is not a digital signing or approval process.');
    }

    public function uploadLetterhead(Request $request, CompanyContext $context, SettingService $settings, AuditService $audit)
    {
        $company = $context->current($request);
        $request->validate(['letterhead' => ['required', ...$this->imageRules()]]);
        $path = $this->storeImage($request, 'letterhead', $company->id, 'letterhead');
        try {
            DB::transaction(function () use ($company, $settings, $path, $audit, $request) {
                Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
                $record = $settings->set($company->id, 'documents', 'document_letterhead_path', $path);
                $audit->record('company.letterhead.updated', $record, [], ['configured' => true], [], $company->id, $request->user()->id, $request);
            });
        } catch (\Throwable $error) {
            Storage::disk('local')->delete($path);
            throw $error;
        }

        return back()->with('success', 'Document letterhead saved. Issued documents retain their original branding snapshot.');
    }

    public function removeLetterhead(Request $request, CompanyContext $context, SettingService $settings, AuditService $audit)
    {
        $company = $context->current($request);
        DB::transaction(function () use ($company, $settings, $audit, $request) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $record = $settings->set($company->id, 'documents', 'document_letterhead_path', null);
            $audit->record('company.letterhead.removed', $record, [], ['configured' => false], [], $company->id, $request->user()->id, $request);
        });

        return back()->with('success', 'Letterhead removed from new documents.');
    }

    public function letterhead(Request $request, CompanyContext $context, DocumentSettingsService $settings)
    {
        $company = $context->current($request);
        $this->authorizeAsset($request, $company->id);

        return $this->imageResponse($settings->letterheadPath($company->id));
    }

    public function signature(Request $request, CompanyContext $context, Signatory $signatory, DocumentSettingsService $settings)
    {
        $company = $context->current($request);
        $this->authorizeAsset($request, $company->id);
        abort_unless($signatory->company_id === $company->id, 404);

        return $this->imageResponse($settings->managedAssetPath($company->id, $signatory->signature_path, 'signatures'));
    }

    public function updateNumbering(Request $request, CompanyContext $context, NumberSequence $sequence, AuditService $audit)
    {
        $company = $context->current($request);
        abort_unless($sequence->company_id === $company->id && str_starts_with($sequence->key, 'document:'), 404);
        $data = $request->validate(['prefix' => ['required', 'string', 'max:25', 'regex:/^[A-Za-z0-9_.\/-]+$/D'],
            'next_number' => 'required|integer|min:1|max:999999999999', 'padding' => 'required|integer|min:1|max:12']);
        DB::transaction(function () use ($sequence, $company, $data, $audit, $request) {
            $locked = NumberSequence::whereKey($sequence->id)->lockForUpdate()->firstOrFail();
            if ((int) $data['next_number'] < (int) $locked->next_number) {
                throw ValidationException::withMessages(['next_number' => 'The next number can only move forward.']);
            }
            if ((int) $locked->next_number > 1 && ($data['prefix'] !== $locked->prefix || (int) $data['padding'] !== (int) $locked->padding)) {
                throw ValidationException::withMessages(['prefix' => 'After a number has been reserved, keep its prefix and digit format. You can move the next number forward.']);
            }
            $before = $locked->only(['prefix', 'next_number', 'padding']);
            $locked->update($data);
            $audit->record('document.numbering.updated', $locked, $before, $data, [], $company->id, $request->user()->id, $request);
        });

        return back()->with('success', 'Future document numbering saved. Existing document numbers are unchanged.');
    }

    private function imageRules(): array
    {
        return ['file', 'image', 'mimetypes:image/png,image/jpeg,image/webp', 'max:2048', 'dimensions:max_width=2048,max_height=2048'];
    }

    private function storeImage(Request $request, string $field, int $companyId, string $kind): string
    {
        $file = $request->file($field);
        $image = @getimagesize($file->getRealPath());
        $mime = $image['mime'] ?? '';
        if (! isset(self::IMAGE_TYPES[$mime]) || $file->getMimeType() !== $mime) {
            throw ValidationException::withMessages([$field => 'Choose a valid PNG, JPEG or WebP image.']);
        }
        $path = $file->storeAs('companies/'.$companyId.'/documents/'.$kind, Str::uuid().'.'.self::IMAGE_TYPES[$mime], 'local');
        if (! is_string($path) || $path === '') {
            throw new \RuntimeException('The document image could not be stored.');
        }

        return $path;
    }

    private function authorizeAsset(Request $request, int $companyId): void
    {
        abort_unless($request->user()->hasPermission($companyId, 'settings.manage') || $request->user()->hasPermission($companyId, 'documents.view'), 403);
    }

    private function imageResponse(?string $path)
    {
        abort_unless($path, 404);
        $absolute = Storage::disk('local')->path($path);
        $image = @getimagesize($absolute);
        $mime = $image['mime'] ?? '';
        abort_unless(isset(self::IMAGE_TYPES[$mime]) && filesize($absolute) <= 2048 * 1024 && $image[0] <= 2048 && $image[1] <= 2048, 404);

        return response()->file($absolute, ['Content-Type' => $mime, 'Content-Disposition' => 'inline; filename="document-image.'.self::IMAGE_TYPES[$mime].'"',
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"]);
    }
}
