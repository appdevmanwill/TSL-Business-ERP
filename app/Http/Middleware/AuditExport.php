<?php

namespace App\Http\Middleware;

use App\Services\AuditService;
use App\Services\CompanyContext;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

final class AuditExport
{
    public function __construct(private AuditService $audit, private CompanyContext $companies) {}

    public function handle(Request $request, Closure $next, string $export): Response
    {
        $response = $next($request);
        if (! $request->isMethod('GET') || ! $response->isSuccessful()) {
            return $response;
        }
        $company = $this->companies->current($request);
        $record = [];
        foreach ($request->route()->parameters() as $parameter => $bound) {
            $id = $bound instanceof Model ? $bound->getKey() : $bound;
            if (is_int($id) || (is_string($id) && (ctype_digit($id) || Str::isUuid($id)))) {
                $record[$parameter] = $id;
            }
        }
        $this->audit->record('data.export_prepared', meta: [
            'export' => $export, 'route' => $request->route()->uri(), 'records' => $record,
        ], companyId: $company->id, userId: $request->user()->id, r: $request);

        return $response;
    }
}
