<?php

namespace App\Http\Controllers;

use App\Models\Company;
use App\Models\CurrentTaxPosting;
use App\Models\TaxFilingPack;
use App\Models\TaxReturn;
use App\Services\CompanyContext;
use App\Services\TaxFilingPacks;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Inertia\Inertia;

final class TaxFilingController extends Controller
{
    public function index(Request $request, CompanyContext $context, TaxFilingPacks $service)
    {
        return $this->page($request, $context->current($request), $service);
    }

    public function show(Request $request, CompanyContext $context, TaxFilingPacks $service, TaxFilingPack $pack)
    {
        $company = $context->current($request);
        abort_unless($pack->company_id === $company->id, 404);

        return $this->page($request, $company, $service, $pack);
    }

    public function prepare(Request $request, CompanyContext $context, TaxFilingPacks $service)
    {
        $input = $request->validate([
            'kind' => 'required|in:vat,withholding,company_tax', 'month' => 'exclude_if:kind,company_tax|required|date_format:Y-m',
            'tax_return_id' => 'exclude_unless:kind,company_tax|required|integer|min:1', 'as_of' => 'required|date_format:Y-m-d',
            'authority' => ['required', 'string', 'min:2', 'max:100', 'regex:/\A[^\p{Cc}]+\z/u'],
            'reference' => 'required|string|min:8|max:500', 'confirmed' => 'accepted',
        ]);
        $pack = $service->prepare($context->current($request), $request->user(), $input);

        return redirect('/tax/filing/'.$pack->id)->with('success', 'Filing workbook submitted for independent review.');
    }

    public function review(Request $request, CompanyContext $context, TaxFilingPacks $service, TaxFilingPack $pack)
    {
        $input = $request->validate(['decision' => 'required|in:approve,decline', 'review_reference' => 'required|string|min:8|max:500', 'confirmed' => 'accepted']);
        $service->review($context->current($request), $request->user(), $pack, $input);

        return redirect('/tax/filing/'.$pack->id)->with('success', 'Workbook decision recorded.');
    }

    public function receipt(Request $request, CompanyContext $context, TaxFilingPacks $service, TaxFilingPack $pack)
    {
        $input = $request->validate([
            'receipt_reference' => ['required', 'string', 'min:2', 'max:160', 'regex:/\A[^\p{Cc}]+\z/u'],
            'receipt_date' => 'required|date_format:Y-m-d', 'confirmed' => 'accepted',
        ]);
        $service->receipt($context->current($request), $request->user(), $pack, $input);

        return redirect('/tax/filing/'.$pack->id)->with('success', 'Authority receipt recorded from the evidence supplied by Finance.');
    }

    public function download(Request $request, CompanyContext $context, TaxFilingPacks $service, TaxFilingPack $pack)
    {
        abort_unless($pack->company_id === $context->current($request)->id, 404);
        abort_unless($pack->status === 'approved', 403);
        $snapshot = $service->snapshot($pack);

        return response()->streamDownload(fn () => $service->write($pack, $snapshot, 'php://output'), 'tax-filing-workbook-'.$pack->id.'.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'Cache-Control' => 'private, no-store',
        ]);
    }

    private function page(Request $request, Company $company, TaxFilingPacks $service, ?TaxFilingPack $pack = null)
    {
        $input = $request->validate(['sheet' => 'nullable|integer|min:0|max:15', 'rows' => 'nullable|integer|min:1|max:200', 'calculation' => 'nullable|integer|min:1']);
        $actor = $request->user();
        $manage = $actor->hasPermission($company->id, 'tax.manage');
        $review = $manage && $actor->hasPermission($company->id, 'journals.post');
        $records = TaxFilingPack::where('company_id', $company->id)->latest('id')->paginate(15, [
            'id', 'kind', 'status', 'authority', 'period_start', 'period_end', 'as_of', 'receipt_date',
        ])->through(fn (TaxFilingPack $entry) => $this->summary($entry));
        $snapshot = $pack ? $service->snapshot($pack) : null;
        $selectedSheet = $snapshot['sheets'][$input['sheet'] ?? 0] ?? null;
        $page = (int) ($input['rows'] ?? 1);
        $rowCount = $selectedSheet ? count($selectedSheet['rows']) : 0;
        $preview = $selectedSheet ? [
            'columns' => $selectedSheet['columns'], 'rows' => new LengthAwarePaginator(
                array_slice($selectedSheet['rows'], ($page - 1) * 25, 25), $rowCount, 25, $page,
                ['path' => $request->url(), 'pageName' => 'rows', 'query' => ['sheet' => (int) ($input['sheet'] ?? 0)]],
            ),
        ] : null;
        $calculations = $manage && ! $pack ? $this->calculations($company, $input['calculation'] ?? null) : [];
        $authorities = $manage && ! $pack ? $company->getConnection()->table('withholding_rules')->where('company_id', $company->id)
            ->distinct()->orderBy('authority')->limit(40)->pluck('authority')->all() : [];

        return Inertia::render('Tax/Filing', [
            'today' => $company->localNow()->toDateString(), 'month' => $company->localNow()->subMonthNoOverflow()->format('Y-m'),
            'kinds' => TaxFilingPacks::KINDS, 'records' => $records, 'canPrepare' => $manage && ! $pack,
            'canReview' => $review && $pack?->status === 'pending' && $pack->prepared_by !== $actor->id,
            'canRecordReceipt' => $review && $pack?->status === 'approved' && ! $pack->receipt_key,
            'canDownload' => $pack?->status === 'approved' && $actor->hasPermission($company->id, 'reports.export'),
            'calculations' => $calculations, 'calculation' => (int) ($input['calculation'] ?? 0), 'authorities' => $authorities,
            'selected' => $pack ? $this->summary($pack) + $pack->only(['supersedes_id', 'tax_return_id', 'prepared_by', 'reviewed_by', 'reference',
                'review_reference', 'snapshot_sha256', 'receipt_reference', 'receipt_recorded_by']) + [
                    'taxpayer' => $snapshot['taxpayer'], 'tin' => $snapshot['tin'], 'functional_currency' => $snapshot['functional_currency'],
                    'sheets' => array_map(fn ($sheet) => ['name' => $sheet['name'], 'count' => count($sheet['rows'])], $snapshot['sheets']),
                    'sheet' => (int) ($input['sheet'] ?? 0), 'preview' => $preview,
                ] : null,
        ])->toResponse($request)->header('Cache-Control', 'private, no-store');
    }

    private function calculations(Company $company, ?int $selected): array
    {
        $query = TaxReturn::where('company_id', $company->id)->whereIn('id', CurrentTaxPosting::where('company_id', $company->id)
            ->where('status', 'posted')->whereNull('corrects_id')->whereNotExists(fn ($q) => $q->from('current_tax_postings as correction')
            ->whereColumn('correction.corrects_id', 'current_tax_postings.id')->where('correction.company_id', $company->id)->where('correction.status', 'posted'))->select('tax_return_id'));
        $fields = ['id', 'period_start', 'period_end'];
        $records = (clone $query)->latest('id')->limit(40)->get($fields);
        if ($selected && ! $records->contains('id', $selected) && ($record = (clone $query)->find($selected, $fields))) {
            $records->prepend($record);
        }

        return $records->map(fn (TaxReturn $record) => ['id' => $record->id,
            'period_start' => $record->period_start->toDateString(), 'period_end' => $record->period_end->toDateString()])->all();
    }

    private function summary(TaxFilingPack $pack): array
    {
        return $pack->only(['id', 'kind', 'authority', 'status']) + ['period_start' => $pack->period_start->toDateString(),
            'period_end' => $pack->period_end->toDateString(), 'as_of' => $pack->as_of->toDateString(), 'receipt_date' => $pack->receipt_date?->toDateString()];
    }
}
