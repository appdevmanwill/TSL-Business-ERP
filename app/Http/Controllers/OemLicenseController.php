<?php

namespace App\Http\Controllers;

use App\Models\Contact;
use App\Models\OemLicense;
use App\Models\OemLicenseTerm;
use App\Models\Product;
use App\Models\Project;
use App\Services\CompanyContext;
use App\Services\OemLicenseRegister;
use App\Support\SqlLike;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class OemLicenseController extends Controller
{
    private const TERM_RULES = [
        'starts_on' => 'required|date_format:Y-m-d|after_or_equal:1000-01-01',
        'ends_on' => 'required|date_format:Y-m-d|after_or_equal:starts_on',
        'renew_by_on' => 'nullable|date_format:Y-m-d|after_or_equal:1000-01-01|before_or_equal:ends_on',
        'seats' => 'required|integer|min:1|max:2147483647',
        'evidence_reference' => 'required|string|max:160',
        'purchase_order_number' => 'nullable|string|max:48',
        'confirmed' => 'accepted',
        'idempotency_key' => 'required|uuid',
    ];

    public function index(Request $request, CompanyContext $context, OemLicenseRegister $register)
    {
        $company = $context->current($request);
        $filters = $request->validate(['search' => 'nullable|string|max:160', 'state' => 'nullable|in:all,due,expired,active,scheduled,pending']);
        $search = $filters['search'] ?? '';
        $state = $filters['state'] ?? 'all';
        $today = $company->localNow()->toDateString();
        $canRecord = $register->canRecord($company, $request->user());
        $licenses = OemLicense::where('company_id', $company->id)->with('supplier:id,name')->withRegisterTerms($today)->withRegisterState($state, $today)
            ->when($search !== '', function ($query) use ($search) {
                $term = SqlLike::pattern($search);

                return $query->where(fn ($matches) => $matches
                    ->whereRaw("name LIKE ? ESCAPE '!'", [$term])
                    ->orWhereRaw("entitlement_reference LIKE ? ESCAPE '!'", [$term])
                    ->orWhereHas('supplier', fn ($supplier) => $supplier->whereRaw("name LIKE ? ESCAPE '!'", [$term])));
            })
            ->orderBy('name')->orderBy('id')->paginate(25)->withQueryString()->through(fn (OemLicense $license) => $this->summary($license, $today));

        return Inertia::render('Procurement/OemLicenses', [
            'licenses' => $licenses, 'filters' => ['search' => $search, 'state' => $state], 'canRecord' => $canRecord, 'today' => $today,
            'suppliers' => $canRecord ? Contact::where('company_id', $company->id)->whereIn('type', ['supplier', 'both'])->orderBy('name')->get(['id', 'name']) : [],
            'products' => $canRecord ? Product::where('company_id', $company->id)->where('active', true)->orderBy('sku')->get(['id', 'sku', 'name']) : [],
            'projects' => $canRecord ? Project::where('company_id', $company->id)->orderBy('code')->get(['id', 'code', 'name']) : [],
        ]);
    }

    public function show(Request $request, CompanyContext $context, OemLicense $license, OemLicenseRegister $register)
    {
        $company = $context->current($request);
        abort_unless($license->company_id === $company->id, 404);
        $today = $company->localNow()->toDateString();
        $license = OemLicense::where('company_id', $company->id)->withRegisterTerms($today)
            ->with(['supplier:id,name', 'product:id,sku,name', 'project:id,code,name'])->findOrFail($license->id);
        $terms = $license->terms()->with(['purchaseOrder:id,number', 'recorder:id,name', 'reviewer:id,name'])->latest('id')->paginate(15)
            ->through(fn (OemLicenseTerm $term) => $term->toArray() + ['can_review' => $register->canReview($company, $request->user(), $term)]);

        return Inertia::render('Procurement/OemLicense', [
            'license' => $this->summary($license, $today) + ['product' => $license->product, 'project' => $license->project],
            'terms' => $terms, 'canRecord' => $register->canRecord($company, $request->user()) && ! $license->pendingTerm,
            'today' => $today,
        ]);
    }

    public function store(Request $request, CompanyContext $context, OemLicenseRegister $register)
    {
        $company = $context->current($request);
        $data = $request->validate(self::TERM_RULES + [
            'supplier_id' => 'required|integer|min:1', 'product_id' => 'nullable|integer|min:1', 'project_id' => 'nullable|integer|min:1',
            'name' => 'required|string|max:160', 'entitlement_reference' => 'required|string|max:160',
        ]);
        $license = $register->register($company, $request->user(), $data);

        return redirect('/procurement/licenses/'.$license->id)->with('success', 'OEM licence registered.');
    }

    public function submit(Request $request, CompanyContext $context, OemLicense $license, OemLicenseRegister $register)
    {
        $company = $context->current($request);
        abort_unless($license->company_id === $company->id, 404);
        $register->submit($company, $request->user(), $license, $request->validate(self::TERM_RULES));

        return redirect('/procurement/licenses/'.$license->id)->with('success', 'Licence renewal submitted for review.');
    }

    public function review(Request $request, CompanyContext $context, OemLicense $license, OemLicenseTerm $term, OemLicenseRegister $register)
    {
        $company = $context->current($request);
        abort_unless($license->company_id === $company->id && $term->oem_license_id === $license->id, 404);
        $data = $request->validate(['decision' => 'required|in:approve,decline', 'confirmed' => 'accepted',
            'note' => 'nullable|required_if:decision,decline|string|min:8|max:500']);
        $register->review($company, $request->user(), $license, $term, $data['decision'] === 'approve', $data['note'] ?? null);

        return redirect('/procurement/licenses/'.$license->id)->with('success', 'Licence renewal review recorded.');
    }

    private function summary(OemLicense $license, string $today): array
    {
        $term = $license->currentTerm ?? $license->lastExpiredTerm ?? $license->nextTerm;
        $next = $license->nextTerm;
        $gapStart = $license->currentTerm?->ends_on->addDay();

        return $license->only(['id', 'name', 'entitlement_reference', 'supplier']) + [
            'state' => $license->registerState($today), 'pending_renewal' => (bool) $license->pendingTerm,
            'seats' => $term?->seats,
            'starts_on' => $term?->starts_on->toDateString(), 'ends_on' => $term?->ends_on->toDateString(),
            'renew_by_on' => $term?->renew_by_on->toDateString(),
            'next_starts_on' => $next?->starts_on->toDateString(),
            'gap_starts_on' => $gapStart && $next && $gapStart->lt($next->starts_on) ? $gapStart->toDateString() : null,
        ];
    }
}
