<?php

namespace App\Http\Controllers;

use App\Domain\Accounting\SupportedMinor;
use App\Models\Account;
use App\Models\Contact;
use App\Models\FixedAsset;
use App\Models\Project;
use App\Services\CompanyContext;
use App\Services\FixedAssetService;
use App\Services\Money;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ProjectAssetController extends Controller
{
    public function projects(Request $r, CompanyContext $ctx)
    {
        $c = $ctx->current($r);

        return Inertia::render('Projects/Index', ['projects' => Project::where('company_id', $c->id)->latest()->get(), 'customers' => Contact::where('company_id', $c->id)->whereIn('type', ['customer', 'both'])->get()]);
    }

    public function project(Request $r, CompanyContext $ctx)
    {
        $c = $ctx->current($r);
        $d = $r->validate(['code' => 'required|string', 'name' => 'required|string', 'contact_id' => 'nullable|integer', 'currency' => 'required|string|size:3', 'budget' => 'nullable|numeric', 'contract_value' => 'nullable|numeric']);
        if (! empty($d['contact_id'])) {
            abort_unless(Contact::where('company_id', $c->id)->whereKey($d['contact_id'])->exists(), 422);
        }$d['company_id'] = $c->id;
        $d['budget_minor'] = Money::fromDecimal($d['budget'] ?? 0);
        $d['contract_value_minor'] = Money::fromDecimal($d['contract_value'] ?? 0);
        unset($d['budget'],$d['contract_value']);
        Project::create($d);

        return back();
    }

    public function assets(Request $r, CompanyContext $ctx)
    {
        $c = $ctx->current($r);
        $assets = FixedAsset::where('company_id', $c->id)->get();
        foreach ($assets as $asset) {
            // Register totals use BigInt in the UI; every numeric JSON operand must be exact first.
            foreach (['cost_minor', 'residual_value_minor', 'accumulated_depreciation_minor'] as $field) {
                SupportedMinor::amount($asset->$field);
            }
        }

        return Inertia::render('Assets/Index', ['assets' => $assets, 'accounts' => Account::where('company_id', $c->id)->get()]);
    }

    public function asset(Request $r, CompanyContext $ctx)
    {
        $c = $ctx->current($r);
        $d = $r->validate(['name' => 'required|string', 'category' => 'required|string', 'asset_account_id' => 'required|integer', 'accum_depr_account_id' => 'required|integer', 'depr_expense_account_id' => 'required|integer', 'acquired_on' => 'required|date', 'cost' => 'required|numeric|min:0.01', 'residual_value' => 'nullable|numeric|min:0|lte:cost', 'useful_life_months' => 'required|integer|min:1|max:1200']);
        foreach (['asset_account_id', 'accum_depr_account_id', 'depr_expense_account_id'] as $key) {
            abort_unless(Account::where('company_id', $c->id)->whereKey($d[$key])->exists(), 422);
        }$d['company_id'] = $c->id;
        $d['cost_minor'] = Money::fromDecimal($d['cost']);
        $d['residual_value_minor'] = Money::fromDecimal($d['residual_value'] ?? 0);
        unset($d['cost'],$d['residual_value']);
        FixedAsset::create($d);

        return back();
    }

    public function depreciate(Request $r, CompanyContext $ctx, FixedAssetService $s, FixedAsset $a)
    {
        $c = $ctx->current($r);
        abort_unless($a->company_id === $c->id, 404);
        $s->depreciate($a, $r->validate(['date' => 'required|date'])['date'], $r->user()->id);

        return back();
    }
}
