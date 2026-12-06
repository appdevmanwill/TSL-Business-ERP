<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\WithholdingEntry;
use App\Models\WithholdingRemittance;
use App\Models\WithholdingRemittanceReturn;
use App\Models\WithholdingRule;
use App\Services\CompanyContext;
use App\Services\CurrentTaxSettlements;
use App\Services\MonthlyTaxSchedule;
use App\Services\WithholdingRemittanceHistory;
use App\Services\WithholdingRemittanceReturns;
use App\Services\WithholdingTax;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

final class WithholdingController extends Controller
{
    public function index(Request $request, CompanyContext $context, WithholdingTax $tax, CurrentTaxSettlements $settlements,
        WithholdingRemittanceHistory $history, WithholdingRemittanceReturns $returns)
    {
        $company = $context->current($request);
        $filters = $request->validate(['status' => 'nullable|in:outstanding,remitted,credits,all', 'month' => 'nullable|date_format:Y-m']);
        $status = $filters['status'] ?? 'outstanding';
        $month = isset($filters['month']) ? app(MonthlyTaxSchedule::class)->dates($company, $filters) : null;
        $today = $company->localNow()->toDateString();
        $records = WithholdingEntry::where('withholding_entries.company_id', $company->id)
            ->leftJoinSub($history->active($company->id, $today), 'receipt', 'receipt.deduction_id', '=', 'withholding_entries.id')
            ->select(['withholding_entries.*', 'receipt.id AS current_receipt_id', 'receipt.evidence_reference AS current_receipt_reference',
                'receipt.remittance_date AS current_receipt_date', 'receipt.amount_minor AS remitted_minor'])
            ->when($month, fn ($q) => $q->whereDate('deducted_on', '>=', $month['start'])->whereDate('deducted_on', '<=', $month['through']))
            ->when($status === 'outstanding', fn ($q) => $q->where('direction', 'payment')
                ->whereRaw('withholding_entries.amount_minor > COALESCE(receipt.amount_minor, 0)'))
            ->when($status === 'remitted', fn ($q) => $q->whereNotNull('receipt.id'))
            ->when($status === 'credits', fn ($q) => $q->where('direction', 'receipt'))
            ->with(['allocation.document:id,number', 'allocation.payment:id,payment_no,contact_id']);
        $page = $records->orderByDesc('deducted_on')->orderByDesc('withholding_entries.id')->paginate(50)->withQueryString();
        $used = DB::query()->fromSub($settlements->creditApplications($company->id, $today), 'applied')
            ->whereIn('withholding_entry_id', $page->getCollection()->where('direction', 'receipt')->modelKeys())->get()->keyBy('withholding_entry_id');
        $actor = $request->user();
        $canPrepare = $actor->hasPermission($company->id, 'tax.manage');
        $canReview = $canPrepare && $actor->hasPermission($company->id, 'journals.post');
        $receipts = WithholdingRemittance::where('company_id', $company->id)->latest('id')
            ->with(['latestReturn.journal:id,entry_no', 'journal.lines'])->paginate(20, pageName: 'remittance_page')->withQueryString();
        $receiptItems = $returns->availableItems($company, $receipts->getCollection()->modelKeys());
        $latestReturnIds = $receipts->getCollection()->map(fn ($row) => $row->latestReturn?->id)->filter();
        $returnItems = DB::table('withholding_remittance_return_items')->whereIn('return_id', $latestReturnIds)
            ->orderBy('remittance_item_id')->get()->groupBy('return_id');

        return Inertia::render('Tax/Withholding', [
            'today' => $today,
            'status' => $status,
            'month' => $month['month'] ?? null,
            'deductions' => $page->through(fn (WithholdingEntry $entry) => array_replace($entry->toArray(), [
                'deducted_on' => $entry->deducted_on->toDateString(),
                'remittance' => $entry->current_receipt_id ? ['id' => $entry->current_receipt_id,
                    'evidence_reference' => $entry->current_receipt_reference, 'remittance_date' => $entry->current_receipt_date] : null,
                'outstanding_minor' => $entry->direction === 'payment' ? $entry->amount_minor - ($entry->remitted_minor ?? 0) : null,
                'remaining_credit' => $entry->direction === 'receipt' ? [
                    'minor' => $entry->amount_minor - ($used->get($entry->id)->applied_minor ?? 0),
                    'base_minor' => $entry->base_amount_minor - ($used->get($entry->id)->applied_base_minor ?? 0),
                ] : null,
            ])),
            'rules' => WithholdingRule::where('company_id', $company->id)->orderBy('code')->orderByDesc('effective_from')->paginate(20, pageName: 'rule_page')->withQueryString(),
            'controls' => $tax->controls($company->id)->orderBy('code')->get(['id', 'name', 'code', 'type']),
            'banks' => Account::where('company_id', $company->id)->where('active', true)->where('type', 'asset')
                ->whereIn('subtype', ['cash', 'bank'])->orderBy('code')->get(['id', 'name', 'code']),
            'remittances' => $receipts->through(function (WithholdingRemittance $row) use ($company, $actor, $canPrepare, $canReview, $returns, $receiptItems, $returnItems) {
                $record = $row->latestReturn;
                $cash = $returns->originalCash($company, $row);
                $items = collect($receiptItems[$row->id] ?? [])->keyBy('id');
                $remaining = $items->where('remaining_minor', '>', 0)->map(fn ($item) => [
                    'id' => $item['id'], 'document_number' => $item['document_number'], 'remaining_minor' => $item['remaining_minor'],
                ])->values()->all();

                return $row->only(['id', 'cash_account_id', 'evidence_reference', 'authority', 'currency', 'amount_minor']) + [
                    'remittance_date' => $row->remittance_date->toDateString(), 'cash' => $cash,
                    'items' => $remaining, 'min_return_date' => $items->max('latest_returned_on') ?? $row->remittance_date->toDateString(),
                    'canPrepareReturn' => $canPrepare && $record?->status !== 'pending' && $cash !== null && $remaining !== [],
                    'return' => $record ? $record->only(['id', 'status', 'cash_currency', 'cash_minor', 'evidence_reference', 'reason', 'review_note'])
                        + ['returned_on' => $record->returned_on->toDateString(), 'journal_number' => $record->journal?->entry_no,
                            'items' => $returnItems->get($record->id, collect())->map(fn ($item) => [
                                'id' => $item->remittance_item_id, 'amount_minor' => $item->amount_minor,
                                'document_number' => $items->get($item->remittance_item_id)['document_number'] ?? null,
                            ])->all(),
                            'canReview' => $canReview && $record->status === 'pending' && $record->prepared_by && $record->prepared_by !== $actor->id] : null,
                ];
            }),
        ]);
    }

    public function publish(Request $request, CompanyContext $context, WithholdingTax $tax)
    {
        $data = $request->validate([
            'direction' => 'required|in:receipt,payment', 'code' => ['required', 'regex:/^[A-Za-z0-9][A-Za-z0-9_-]{0,34}$/D'],
            'name' => 'required|string|max:120', 'authority' => 'required|string|max:100', 'account_id' => 'required|integer',
            'rate_percent' => ['required', 'regex:/^\d{1,3}(?:\.\d{1,6})?$/D'],
            'effective_from' => 'required|date_format:Y-m-d', 'effective_to' => 'nullable|date_format:Y-m-d|after_or_equal:effective_from',
            'policy_reference' => 'required|string|max:240', 'confirmed' => 'accepted',
        ]);
        $tax->publish($context->current($request), $request->user(), $data);

        return back()->with('success', 'Approved withholding rule published.');
    }

    public function end(Request $request, CompanyContext $context, WithholdingTax $tax, WithholdingRule $rule)
    {
        $company = $context->current($request);
        abort_unless($rule->company_id === $company->id, 404);
        $data = $request->validate(['effective_to' => 'required|date_format:Y-m-d', 'confirmed' => 'accepted']);
        $tax->end($company, $request->user(), $rule, $data['effective_to']);

        return back()->with('success', 'Withholding rule validity updated.');
    }

    public function remit(Request $request, CompanyContext $context, WithholdingTax $tax)
    {
        $data = $request->validate([
            'deductions' => 'required|array|min:1|max:200', 'deductions.*' => 'required|integer|distinct|min:1',
            'date' => 'required|date_format:Y-m-d', 'cash_account_id' => 'required|integer',
            'amount' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
            'exchange_rate' => ['required', 'regex:/^\d{1,10}(?:\.\d{1,8})?$/D'],
            'evidence_reference' => 'required|string|max:160', 'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid',
        ]);
        $tax->remit($context->current($request), $request->user(), $data);

        return redirect('/tax/withholding?status=remitted')->with('success', 'Withholding remittance recorded.');
    }

    public function prepareReturn(Request $request, CompanyContext $context, WithholdingRemittanceReturns $returns, WithholdingRemittance $remittance)
    {
        $data = $request->validate([
            'returned_on' => 'required|date_format:Y-m-d', 'cash_account_id' => 'required|integer|min:1',
            'cash_amount' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
            'allocations' => 'sometimes|array|min:1|max:200', 'allocations.*' => 'required|array:item_id,amount',
            'allocations.*.item_id' => 'required|integer|min:1|distinct', 'allocations.*.amount' => ['required', 'regex:/^\d{1,14}(?:\.\d{1,2})?$/D'],
            'evidence_reference' => 'required|string|min:3|max:160', 'reason' => 'required|string|min:8|max:500',
            'confirmed' => 'accepted', 'idempotency_key' => 'required|uuid',
        ]);
        $returns->prepare($context->current($request), $request->user(), $remittance, $data);

        return back()->with('success', 'Remittance return submitted for independent review.');
    }

    public function reviewReturn(Request $request, CompanyContext $context, WithholdingRemittanceReturns $returns, WithholdingRemittanceReturn $record)
    {
        $data = $request->validate(['decision' => 'required|in:approve,decline', 'confirmed' => 'accepted',
            'note' => 'required_if:decision,decline|nullable|string|min:8|max:500']);
        $returns->review($context->current($request), $request->user(), $record, $data['decision'] === 'approve', $data['note'] ?? null);

        return back()->with('success', 'Remittance return decision recorded.');
    }
}
