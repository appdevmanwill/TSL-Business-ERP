<?php

namespace App\Http\Controllers;

use App\Services\CompanyContext;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class CompanyController extends Controller
{
    public function landing(Request $request, CompanyContext $context)
    {
        return redirect($context->landingPath($request->user(), $context->current($request)));
    }

    public function switch(Request $request, CompanyContext $context, AuditService $audit, int $company)
    {
        $selected = $context->switch($request->user(), $company, $request);
        $audit->record('auth.company_switched', companyId: $selected->id, userId: $request->user()->id, r: $request);
        Inertia::clearHistory();

        return redirect($context->landingPath($request->user(), $selected));
    }
}
