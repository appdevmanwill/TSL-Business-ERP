<?php

namespace App\Http\Controllers;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\AssetPolicy;
use App\Models\Employee;
use App\Models\FixedAsset;
use App\Services\AssetCustody;
use App\Services\AssetRegisterService;
use App\Services\CompanyContext;
use App\Services\DocumentSettingsService;
use App\Support\UnsignedDecimalSum;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class AssetRegisterController extends Controller
{
    public function index(Request $r, CompanyContext $context)
    {
        $c = $context->current($r);
        $filter = $r->validate(['status' => 'nullable|in:active,archived,disposed,retired',
            'q' => 'nullable|string|max:100', 'needs_return' => 'sometimes|boolean']);
        $q = FixedAsset::where('company_id', $c->id);
        if (! empty($filter['status'])) {
            $q->where('status', $filter['status']);
        }
        if (($filter['q'] ?? '') !== '') {
            $term = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $filter['q']).'%';
            $q->where(fn ($match) => $match->whereRaw("fixed_assets.name LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("serial_number LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("fixed_assets.custodian LIKE ? ESCAPE '!'", [$term])
                ->orWhereHas('currentCustody', fn ($latest) => $latest->whereRaw("asset_custody_events.employee_number LIKE ? ESCAPE '!'", [$term])));
        }
        if ($filter['needs_return'] ?? false) {
            $q->whereHas('currentCustody.employee', fn ($employee) => $employee->where('company_id', $c->id)->where('active', false));
        }
        $costTotal = $depreciationTotal = '0';
        foreach ((clone $q)->orderBy('id')->cursor(['cost_minor', 'residual_value_minor', 'accumulated_depreciation_minor']) as $row) {
            foreach (['cost_minor', 'residual_value_minor', 'accumulated_depreciation_minor'] as $key) {
                SupportedMinor::amount($row->$key);
            }$costTotal = UnsignedDecimalSum::add($costTotal, $row->cost_minor);
            $depreciationTotal = UnsignedDecimalSum::add($depreciationTotal, $row->accumulated_depreciation_minor);
        }

        $lines = $r->user()->hasPermission($c->id, 'accounting.view') ? DB::table('journal_lines as l')->join('journal_entries as j', 'j.id', '=', 'l.journal_entry_id')->join('accounts as a', 'a.id', '=', 'l.account_id')->where('j.company_id', $c->id)->where('j.status', 'posted')->where('a.subtype', 'fixed_asset')->where('l.debit_minor', '>', 0)->whereNotIn('l.id', FixedAsset::where('company_id', $c->id)->whereNotNull('acquisition_line_id')->select('acquisition_line_id'))->latest('j.entry_date')->limit(200)->get(['l.id', 'j.entry_no', 'j.entry_date', 'l.debit_minor', 'a.name']) : [];

        $assets = $q->with(['currentCustody:id,fixed_asset_id,employee_id,employee_number',
            'currentCustody.employee' => fn ($employee) => $employee->where('company_id', $c->id)->select('id', 'active')])
            ->orderBy('id')->paginate(20)->withQueryString();

        return Inertia::render('Assets/Register', ['assets' => $assets, 'filter' => $filter, 'totals' => ['cost' => $costTotal, 'depreciation' => $depreciationTotal], 'accounts' => Account::where('company_id', $c->id)->where('active', true)->get(['id', 'code', 'name', 'type', 'subtype', 'normal_balance']), 'policies' => AssetPolicy::where('company_id', $c->id)->orderByDesc('effective_from')->orderByDesc('version')->get(), 'acquisitionLines' => $lines, 'currencyConfiguration' => app(DocumentSettingsService::class)->currencyConfiguration($c->id)]);
    }

    public function custody(Request $request, CompanyContext $context, FixedAsset $asset)
    {
        $this->own($request, $context, $asset);
        $tenant = $context->current($request);
        $latest = $asset->currentCustody()->with(['employee' => fn ($employee) => $employee->where('company_id', $tenant->id)->select('id', 'active')])->first();
        $canManage = $request->user()->hasPermission($tenant->id, 'assets.manage');

        return Inertia::render('Assets/Custody', [
            'asset' => $asset->only(['id', 'name', 'status', 'serial_number', 'acquired_on', 'custodian', 'location']),
            'current' => $latest,
            'history' => $asset->custodyEvents()->with('recorder:id,name')->orderByDesc('id')->paginate(20)->withQueryString(),
            'employees' => $canManage && $asset->status === 'active' ? Employee::where('company_id', $tenant->id)
                ->where('active', true)->orderBy('name')->orderBy('id')->get(['id', 'name', 'employee_no']) : [],
            'canManage' => $canManage,
        ]);
    }

    public function recordCustody(Request $request, CompanyContext $context, FixedAsset $asset, AssetCustody $custody)
    {
        $custody->record($context->current($request), $asset, $request->user(), $request->all());

        return redirect('/assets/'.$asset->id.'/custody')->with('success', 'Equipment custody recorded.');
    }

    public function create(Request $r, CompanyContext $context, AssetRegisterService $service)
    {
        $service->create($context->current($r), $r->user(), $r->all());

        return back()->with('success', 'Asset registered with its acquisition and policy history.');
    }

    public function policy(Request $r, CompanyContext $context, AssetRegisterService $service)
    {
        $service->policy($context->current($r), $r->user(), $r->all());

        return back()->with('success', 'New class policy version saved. Existing asset policies and posted depreciation are unchanged.');
    }

    private function own(Request $r, CompanyContext $context, FixedAsset $asset): void
    {
        abort_unless($asset->company_id === $context->current($r)->id, 404);
    }

    public function dispose(Request $r, CompanyContext $context, FixedAsset $asset, AssetRegisterService $service)
    {
        $this->own($r, $context, $asset);
        $service->dispose($asset, $r->user(), $r->all());

        return back()->with('success', 'Disposal journal posted; original acquisition and depreciation retained.');
    }

    public function archive(Request $r, CompanyContext $context, FixedAsset $asset, AssetRegisterService $service)
    {
        $this->own($r, $context, $asset);
        $r->validate(['confirmed' => 'required|accepted']);
        $service->archive($asset, $r->user());

        return back()->with('success', 'Register visibility status changed. Accounting history retained.');
    }

    public function link(Request $r, CompanyContext $context, FixedAsset $asset, AssetRegisterService $service)
    {
        $this->own($r, $context, $asset);
        $d = $r->validate(['acquisition_line_id' => 'required|integer', 'confirmed' => 'required|accepted']);
        $service->link($asset, $r->user(), $d['acquisition_line_id']);

        return back()->with('success', 'Existing capitalisation linked without creating another journal.');
    }
}
