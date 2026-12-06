<?php

namespace App\Http\Controllers;

use App\Domain\Accounting\SupportedMinor;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Product;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class IntegrationReadController extends Controller
{
    public function catalog(Request $request): JsonResponse
    {
        $company = $request->attributes->get('integration_company');
        $query = Product::where('company_id', $company->id)->where('active', true)
            ->select(['id', 'sku', 'name', 'type', 'sale_price_minor']);

        return $this->page($request, $query, fn (Product $product) => [
            'id' => $product->id,
            'sku' => $product->sku,
            'name' => $product->name,
            'type' => $product->type,
            'currency' => $company->base_currency,
            'sale_price_minor' => SupportedMinor::amount($product->sale_price_minor),
        ]);
    }

    public function invoices(Request $request): JsonResponse
    {
        /** @var Company $company */
        $company = $request->attributes->get('integration_company');
        $query = BusinessDocument::where('company_id', $company->id)->where('type', 'invoice')->whereIn('status', ['posted', 'paid'])
            ->select(['id', 'number', 'issue_date', 'due_date', 'status', 'currency', 'total_minor', 'balance_minor']);

        return $this->page($request, $query, fn (BusinessDocument $invoice) => [
            'id' => $invoice->id,
            'number' => $invoice->number,
            'issue_date' => $invoice->issue_date->toDateString(),
            'due_date' => $invoice->due_date?->toDateString(),
            'status' => $invoice->status,
            'currency' => $invoice->currency,
            'total_minor' => SupportedMinor::amount($invoice->total_minor),
            'balance_minor' => SupportedMinor::amount($invoice->balance_minor),
        ]);
    }

    private function page(Request $request, Builder $query, callable $record): JsonResponse
    {
        $params = $request->validate(['after_id' => 'sometimes|integer|min:0', 'limit' => 'sometimes|integer|min:1|max:100']);
        $limit = (int) ($params['limit'] ?? 50);
        $rows = $query->where('id', '>', (int) ($params['after_id'] ?? 0))->orderBy('id')->limit($limit + 1)->get();
        $page = $rows->take($limit);

        return response()->json([
            'data' => $page->map($record)->values(),
            'next_after_id' => $rows->count() > $limit ? $page->last()->id : null,
        ], headers: ['Cache-Control' => 'private, no-store']);
    }
}
