<?php

namespace App\Http\Controllers;

use App\Models\TaxRegime;
use App\Models\TaxReturn;
use App\Services\CompanyContext;
use App\Services\TaxService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class TaxController extends Controller
{
    public function index(Request $r, CompanyContext $ctx, TaxService $s)
    {
        $c = $ctx->current($r);

        return Inertia::render('Tax/Index', ['returns' => TaxReturn::where('company_id', $c->id)->latest('period_end')->get(), 'regimes' => TaxRegime::where('country_code', $c->country_code)->get(), 'activeRegime' => $s->regime($c->country_code, $c->localNow()->toDateString())]);
    }
}
