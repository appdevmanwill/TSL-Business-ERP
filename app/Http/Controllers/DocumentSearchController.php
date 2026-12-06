<?php

namespace App\Http\Controllers;

use App\Services\CompanyContext;
use App\Services\DocumentPresentationService;
use App\Services\DocumentSearchService;
use Illuminate\Http\Request;
use Inertia\Inertia;

class DocumentSearchController extends Controller
{
    public function index(Request $request, CompanyContext $context, DocumentSearchService $search, string $type)
    {
        abort_unless(array_key_exists($type, DocumentPresentationService::TITLES), 404);
        $company = $context->current($request);
        abort_unless($request->user()->hasPermission($company->id, 'documents.view'), 403);

        return Inertia::render('Documents/Index', $search->search($company, $type, $request->query()));
    }
}
