<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\Contact;
use App\Models\IntakeItem;
use App\Models\IntakeSource;
use App\Models\Project;
use App\Models\TaxCode;
use App\Services\CompanyContext;
use App\Services\DocumentSettingsService;
use App\Services\IntakeService;
use App\Services\LocalOcr;
use App\Services\LocalPdfOcr;
use App\Services\SettingService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class IntakeController extends Controller
{
    public function index(Request $request, CompanyContext $context)
    {
        $company = $context->current($request);
        $data = $request->validate(['status' => 'nullable|in:review,draft_created,rejected', 'batch' => 'nullable|uuid']);
        $query = IntakeItem::where('company_id', $company->id)->with(['source' => fn ($q) => $q->select('id', 'original_name', 'mime', 'sha256', 'method', 'text_preview', 'warnings')]);
        if (! empty($data['status'])) {
            $query->where('status', $data['status']);
        }if (! empty($data['batch'])) {
            $query->whereHas('source', fn ($q) => $q->where('batch_uuid', $data['batch']));
        }

        $settings = app(SettingService::class);
        $browserOcrEnabled = (bool) $settings->get($company->id, 'browser_ocr_enabled', true);
        $pageLimit = max(1, min(30, (int) $settings->get($company->id, 'browser_ocr_page_limit', LocalPdfOcr::MAX_PAGES)));

        return Inertia::render('Intake/Index', ['items' => $query->latest('id')->paginate(15)->withQueryString(), 'filters' => $data, 'currencyConfiguration' => app(DocumentSettingsService::class)->currencyConfiguration($company->id),
            'accounts' => Account::where('company_id', $company->id)->where('active', true)->whereIn('type', ['expense', 'cost_of_sales', 'income', 'other_income'])->get(['id', 'code', 'name', 'type']),
            'cashAccounts' => Account::where('company_id', $company->id)->where('active', true)->whereIn('subtype', ['cash', 'bank'])->get(['id', 'name']),
            'suppliers' => Contact::where('company_id', $company->id)->whereIn('type', ['customer', 'supplier', 'both'])->get(['id', 'name', 'type']), 'projects' => Project::where('company_id', $company->id)->whereNotIn('status', ['archived', 'cancelled'])->get(['id', 'name']),
            'taxCodes' => TaxCode::where('company_id', $company->id)->where('active', true)->get(['id', 'name', 'rate']),
            'ocrAvailable' => app(LocalOcr::class)->available(), 'pdfOcrAvailable' => app(LocalPdfOcr::class)->available(),
            'browserOcrEnabled' => $browserOcrEnabled,
            'pdfOcrPageLimit' => $pageLimit]);
    }

    public function capture(Request $request, CompanyContext $context, IntakeService $service)
    {
        $request->validate([
            'files' => 'required|array|min:1|max:10',
            'mode' => 'required|in:expense,income,bill',
            'client_ocr' => 'nullable',
        ]);
        $clientOcr = $this->parseClientOcr($request);
        $batch = $service->capture($context->current($request), $request->user(), $request->file('files') ?? [], $request->string('mode')->toString(), $clientOcr);

        return redirect('/intake?batch='.$batch)->with('success', 'Source candidates ready. Review and save each candidate before creating its draft.');
    }

    private function parseClientOcr(Request $request): array
    {
        $raw = $request->input('client_ocr');
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }
        if (is_string($raw)) {
            if (strlen($raw) > 650000) {
                throw ValidationException::withMessages(['client_ocr' => 'Browser OCR payload exceeds the maximum allowed size.']);
            }
            $decoded = json_decode($raw, true);
            if (! is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
                throw ValidationException::withMessages(['client_ocr' => 'Browser OCR payload is not valid JSON.']);
            }
        } elseif (is_array($raw)) {
            $decoded = $raw;
        } else {
            throw ValidationException::withMessages(['client_ocr' => 'Browser OCR payload format is invalid.']);
        }

        $normalized = [];
        foreach ($decoded as $key => $entry) {
            if (! is_int($key) && ! (is_string($key) && ctype_digit($key))) {
                throw ValidationException::withMessages(['client_ocr' => 'Browser OCR payload keys must be file indices.']);
            }
            $index = (int) $key;
            if ($index < 0 || $index > 9 || ! is_array($entry)) {
                throw ValidationException::withMessages(['client_ocr' => 'Browser OCR payload contains an invalid file entry.']);
            }
            $normalized[$index] = $entry;
        }

        validator(['client_ocr' => $normalized], [
            'client_ocr' => 'array|max:10',
            'client_ocr.*' => 'array',
            'client_ocr.*.kind' => 'nullable|in:pdf,image',
            'client_ocr.*.text' => 'nullable|string|max:60000',
            'client_ocr.*.pages_read' => 'nullable|array|max:100',
            'client_ocr.*.pages_read.*' => 'integer|min:1|max:5000',
            'client_ocr.*.pages_total' => 'nullable|integer|min:1|max:5000',
            'client_ocr.*.manual_pages' => 'nullable|array|max:500',
            'client_ocr.*.manual_pages.*' => 'integer|min:1|max:5000',
            'client_ocr.*.ocr_used' => 'nullable|boolean',
        ])->validate();

        return $normalized;
    }

    private function own(Request $request, CompanyContext $context, IntakeItem $item): void
    {
        abort_unless($item->company_id === $context->current($request)->id, 404);
    }

    public function save(Request $request, CompanyContext $context, IntakeItem $item, IntakeService $service)
    {
        $this->own($request, $context, $item);
        $service->save($item, $request->user(), $request->all());

        return back()->with('success', 'Review saved. No ledger entries were created.');
    }

    public function approve(Request $request, CompanyContext $context, IntakeItem $item, IntakeService $service)
    {
        $this->own($request, $context, $item);
        $service->approve($item, $request->user(), $request->all());

        return back()->with('success', 'Reviewed draft created. Open it to complete normal approval and posting.');
    }

    public function reject(Request $request, CompanyContext $context, IntakeItem $item, IntakeService $service)
    {
        $this->own($request, $context, $item);
        $data = $request->validate(['reason' => 'required|string|min:5|max:500']);
        $service->reject($item, $request->user(), $data['reason']);

        return back()->with('success', 'Candidate rejected. Source evidence retained.');
    }

    public function source(Request $request, CompanyContext $context, IntakeSource $source, IntakeService $service)
    {
        abort_unless($source->company_id === $context->current($request)->id, 404);
        $path = $service->sourcePath($source);
        $allowedInline = ['image/png', 'image/jpeg', 'image/webp'];
        $image = in_array($source->mime, $allowedInline, true) ? @getimagesize($path) : false;
        if ($image && in_array($image['mime'] ?? '', $allowedInline, true) && $image['mime'] === $source->mime) {
            return response()->file($path, [
                'Content-Type' => $source->mime,
                'Content-Disposition' => 'inline',
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
                'Content-Security-Policy' => "default-src 'none'; sandbox",
            ]);
        }

        return response()->download($path, $source->original_name, [
            'Content-Type' => 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }
}
