<?php

namespace App\Http\Controllers;

use App\Services\CompanyContext;
use Illuminate\Http\Request;
use Inertia\Inertia;

class CompanyController extends Controller
{
    public function switch(Request $request, CompanyContext $context, int $company)
    {
        $context->switch($request->user(), $company, $request);
        Inertia::clearHistory();

        return redirect('/dashboard');
    }
}
