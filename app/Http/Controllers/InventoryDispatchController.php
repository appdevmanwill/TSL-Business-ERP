<?php

namespace App\Http\Controllers;

use App\Models\BusinessDocument;
use App\Models\InventoryAccountingPolicy;
use App\Models\InventoryDispatch;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\CompanyContext;
use App\Services\InventoryStockService;
use DomainException;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class InventoryDispatchController extends Controller
{
    public function index(Request $request, CompanyContext $context)
    {
        $company = $context->current($request);
        $canPrepare = $request->user()->hasPermission($company->id, 'inventory.prepare');
        $dispatches = InventoryDispatch::where('inventory_dispatches.company_id', $company->id)
            ->with(['firstOperation' => fn ($query) => $query->where('inventory_operations.company_id', $company->id)])
            ->latest('id')->paginate(15)->through(fn ($dispatch) => [
                'id' => $dispatch->id,
                'number' => $dispatch->number,
                'status' => $dispatch->firstOperation?->status,
                'item_count' => $dispatch->item_count,
                'destination' => $dispatch->firstOperation?->destination,
                'movement_date' => $dispatch->firstOperation?->movement_date->toDateString(),
            ]);

        return Inertia::render('Inventory/Dispatches', [
            'dispatches' => $dispatches,
            'products' => $canPrepare ? Product::where('company_id', $company->id)->where('active', true)->where('track_stock', true)
                ->orderBy('sku')->get(['id', 'name', 'sku', 'track_serials']) : [],
            'warehouses' => $canPrepare ? Warehouse::where('company_id', $company->id)->where('active', true)->where('repair_only', false)
                ->orderBy('name')->get(['id', 'name']) : [],
            'today' => $company->localNow()->toDateString(),
            'canPrepare' => $canPrepare,
        ]);
    }

    public function prepare(Request $request, CompanyContext $context, InventoryStockService $stock)
    {
        $company = $context->current($request);
        $data = $request->validate([
            'warehouse_id' => 'required|integer|min:1',
            'movement_date' => 'required|date_format:Y-m-d',
            'destination' => 'required|string|max:240',
            'reference' => 'required|string|max:160',
            'reason' => 'required|string|min:8|max:500',
            'invoice_number' => 'nullable|string|max:50',
            'items' => 'required|array|min:1|max:50',
            'items.*' => 'required|array:product_id,quantity,serial_entries',
            'items.*.product_id' => 'required|integer|min:1|distinct',
            'items.*.quantity' => ['required', 'regex:'.InventoryStockService::QUANTITY_PATTERN],
            'items.*.serial_entries' => 'array|max:100',
            'items.*.serial_entries.*' => 'array:serial_number',
            'items.*.serial_entries.*.serial_number' => 'required|string|max:120',
            'confirmed' => 'accepted',
            'idempotency_key' => 'required|uuid',
        ]);
        if (! empty($data['invoice_number'])) {
            $data['business_document_id'] = BusinessDocument::where('company_id', $company->id)
                ->where('type', 'invoice')->whereIn('status', ['posted', 'paid'])->where('number', $data['invoice_number'])->value('id');
            if (! $data['business_document_id']) {
                throw new DomainException('Use the number of a posted sales invoice from this company.');
            }
        }
        $dispatch = $stock->prepareDispatch($company, $request->user(), $data);

        return redirect('/inventory/dispatches/'.$dispatch->id)->with('success', 'Dispatch submitted for independent review.');
    }

    public function show(Request $request, CompanyContext $context, InventoryDispatch $dispatch)
    {
        $company = $context->current($request);
        abort_unless($dispatch->company_id === $company->id, 404);
        $lines = $dispatch->operations()->where('company_id', $company->id)->orderBy('id')->get();
        abort_if($lines->isEmpty() || $lines->count() !== $dispatch->item_count, 404);
        $operation = $lines->first();
        $operation->load('preparer:id,name', 'reviewer:id,name');
        $actor = $request->user();

        return Inertia::render('Inventory/Dispatch', [
            'dispatch' => $dispatch->only(['id', 'number']),
            'details' => $operation->only(['destination', 'reference', 'reason', 'status', 'item_snapshot', 'preparer', 'reviewer', 'review_note'])
                + ['movement_date' => $operation->movement_date->toDateString()],
            'items' => $lines->map(fn ($line) => $line->only(['id', 'number', 'item_snapshot', 'quantity_units', 'serial_entries'])),
            'canReview' => $operation->status === 'pending' && $operation->prepared_by && $operation->prepared_by !== $actor->id
                && $actor->hasPermission($company->id, 'inventory.review'),
            'canApprove' => ! InventoryAccountingPolicy::forCompany($company->id) || $actor->hasPermission($company->id, 'journals.post'),
        ]);
    }

    public function review(Request $request, CompanyContext $context, InventoryStockService $stock, InventoryDispatch $dispatch)
    {
        $company = $context->current($request);
        abort_unless($dispatch->company_id === $company->id, 404);
        $data = $request->validate(['decision' => 'required|in:approve,decline',
            'note' => 'required_if:decision,decline|nullable|string|max:500', 'confirmed' => 'accepted']);
        $stock->decideDispatch($company, $request->user(), $dispatch, $data['decision'] === 'approve', $data['note'] ?? null);

        return back()->with('success', 'Dispatch decision recorded.');
    }

    public function waybill(Request $request, CompanyContext $context, InventoryDispatch $dispatch)
    {
        $company = $context->current($request);
        abort_unless($dispatch->company_id === $company->id, 404);
        $lines = $dispatch->operations()->where('company_id', $company->id)->orderBy('id')->get();
        abort_if($lines->isEmpty() || $lines->count() !== $dispatch->item_count
            || $lines->contains(fn ($line) => $line->kind !== 'issue' || $line->status !== 'posted'), 404);

        return response()->view('inventory.waybill', [
            'company' => $company, 'number' => $dispatch->number, 'operation' => $lines->first(), 'items' => $lines,
        ])->header('Cache-Control', 'private, no-store');
    }
}
