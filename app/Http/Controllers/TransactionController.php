<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\AccountingActionRequest;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Models\Project;
use App\Models\QuickTransaction;
use App\Models\TaxCode;
use App\Services\AccountingActionReview;
use App\Services\AnnualBudgetControl;
use App\Services\ClassificationDefaults;
use App\Services\CompanyContext;
use App\Services\DocumentSettingsService;
use App\Services\FinancialDimensions;
use App\Services\Money;
use App\Services\QuickTransactionService;
use App\Services\TransactionCorrectionService;
use App\Services\TransactionExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Inertia\Inertia;

class TransactionController extends Controller
{
    public function index(Request $request, CompanyContext $context, TransactionExportService $exports, QuickTransactionService $service)
    {
        $company = $context->current($request);
        $filters = $exports->filters($company, $request->query());

        return Inertia::render('Transactions/Index', [
            'classificationDefaults' => app(ClassificationDefaults::class)->values($company->id),
            'reviewRequired' => $service->requiresReview($company->id),
            'currencyConfiguration' => app(DocumentSettingsService::class)->currencyConfiguration($company->id),
            'transactions' => $exports->query($company, $filters)->with(['contact', 'categoryAccount'])
                ->latest('transaction_date')->orderByDesc('id')->paginate(40)->withQueryString(),
            'filters' => $filters,
            'exportLimits' => ['xlsx' => TransactionExportService::XLSX_LIMIT, 'pdf' => TransactionExportService::PDF_LIMIT],
            'contacts' => Contact::where('company_id', $company->id)->orderBy('name')->get(),
            'projects' => Project::where('company_id', $company->id)->where('status', 'active')->get(),
            'filterProjects' => Project::where('company_id', $company->id)->orderBy('name')->get(['id', 'code', 'name']),
            'filterAccounts' => Account::where('company_id', $company->id)->orderBy('code')->get(['id', 'code', 'name']),
            'cashAccounts' => Account::where('company_id', $company->id)->whereIn('subtype', ['cash', 'bank'])->get(),
            'incomeAccounts' => Account::where('company_id', $company->id)->whereIn('type', ['income', 'other_income'])->get(),
            'expenseAccounts' => Account::where('company_id', $company->id)->whereIn('type', ['expense', 'cost_of_sales'])->get(),
            'taxCodes' => TaxCode::where('company_id', $company->id)->where('active', true)->get(),
            'dimensionOptions' => app(FinancialDimensions::class)->options($company->id),
        ]);
    }

    public function store(Request $request, CompanyContext $context, QuickTransactionService $service)
    {
        $company = $context->current($request);
        $service->post($company->id, $this->transactionData($request), $request->user()->id);

        return back()->with('success', 'Transaction recorded and posted.');
    }

    public function storeDraft(Request $request, CompanyContext $context, QuickTransactionService $service)
    {
        $company = $context->current($request);
        $draft = $service->createDraft($company->id, $this->transactionData($request), $request->user()->id);

        return redirect('/transactions/'.$draft->id)->with('success', 'Draft saved for review. No ledger entry was posted.');
    }

    private function transactionData(Request $request): array
    {
        $data = $request->validate([
            'type' => 'required|in:income,expense', 'contact_id' => 'nullable|integer', 'project_id' => 'nullable|integer',
            'transaction_date' => 'required|date', 'currency' => 'required|string|size:3', 'exchange_rate' => 'required|numeric|min:0.00000001',
            'cash_account_id' => 'required|integer', 'category_account_id' => 'required|integer', 'tax_code_id' => 'nullable|integer',
            'amount' => 'required|numeric|min:.01', 'description' => 'required|string', 'reference' => 'nullable|string',
        ] + array_fill_keys(FinancialDimensions::FIELDS, 'nullable|integer|min:1') + AnnualBudgetControl::CONFIRMATION_RULES);
        $data['subtotal_minor'] = Money::fromDecimal($data['amount']);
        unset($data['amount']);
        return $data;
    }

    public function show(Request $request, CompanyContext $context, QuickTransaction $transaction, QuickTransactionService $service, AccountingActionReview $review)
    {
        $company = $context->current($request);
        abort_unless($transaction->company_id === $company->id, 404);
        $transaction->load(['contact:id,name', 'categoryAccount:id,name', 'cashAccount:id,name', 'attachments']);
        $revision = $transaction->revision();
        $transaction->setRelation('attachments', $transaction->attachments->map(fn ($file) => ['id' => $file->id, 'original_name' => $file->original_name, 'mime_type' => $file->mime_type, 'size' => $file->size, 'sha256' => $file->sha256, 'download_url' => '/attachments/'.$file->id.'/download']));
        $blocker = $transaction->status === 'draft' && $service->requiresReview($company->id)
            ? $service->reviewBlocker($transaction, $request->user()->id) : null;

        return Inertia::render('Transactions/Show', ['revision' => $revision, 'transaction' => $transaction,
            'classification' => app(FinancialDimensions::class)->labels($transaction),
            'reversal' => JournalEntry::where('company_id', $company->id)->where('source_type', 'quick_transaction_reversal')->where('source_id', $transaction->id)->first(['id', 'entry_date', 'description']),
            'today' => $company->localNow()->toDateString(),
            'actionReviewRequired' => $review->required($company->id),
            'canUploadEvidence' => $transaction->canAttachEvidence($request->user()),
            'reviewAccess' => ['can_post' => $transaction->status === 'draft' && $blocker === null && $request->user()->hasPermission($company->id, 'transactions.post'), 'blocker' => $blocker]]);
    }

    public function postDraft(Request $request, CompanyContext $context, QuickTransaction $transaction, QuickTransactionService $service)
    {
        abort_unless($transaction->company_id === $context->current($request)->id, 404);
        $data = $request->validate(['confirmed' => 'required|accepted', 'expected_revision' => 'required|string|size:64'] + AnnualBudgetControl::CONFIRMATION_RULES);
        $service->postDraft($transaction, $request->user()->id, $data['expected_revision'], $data);

        return back()->with('success', 'Reviewed transaction posted once to the ledger.');
    }

    public function reverse(Request $request, CompanyContext $context, QuickTransaction $transaction, TransactionCorrectionService $service, AccountingActionReview $review)
    {
        $company = $context->current($request);
        abort_unless($transaction->company_id === $company->id, 404);
        $data = $request->validate(['confirmed' => 'required|accepted', 'date' => 'required|date_format:Y-m-d', 'reason' => 'required|string|min:8|max:500']);
        if ($request->boolean('request_review') || $review->required($company->id)) {
            $review->submit($transaction, AccountingActionRequest::TRANSACTION_REVERSAL, $request->user(), $data['date'], $data['reason']);

            return redirect('/accounting/action-review')->with('success', 'Transaction correction sent for independent review.');
        }
        $service->reverse($transaction, $request->user(), $data['date'], $data['reason']);

        return back()->with('success', 'Correction posted. The original transaction and evidence are retained.');
    }

    public function xlsx(Request $request, CompanyContext $context, TransactionExportService $exports)
    {
        $company = $context->current($request);
        $this->authorizeExport($request, $company->id);
        $data = $exports->data($company, $exports->filters($company, $request->query()),
            $request->user()->hasPermission($company->id, 'users.manage'),
            $request->user()->hasPermission($company->id, 'accounting.view'), 'xlsx');
        File::ensureDirectoryExists(storage_path('app/private'));
        $path = storage_path('app/private/transactions-'.Str::uuid().'.xlsx');
        try {
            $exports->xlsx($data, $path);
        } catch (\Throwable $error) {
            if (is_file($path)) {
                unlink($path);
            }
            throw $error;
        }

        return response()->download($path, 'TSL-Transactions-'.$company->localNow()->toDateString().'.xlsx')->deleteFileAfterSend(true);
    }

    public function pdf(Request $request, CompanyContext $context, TransactionExportService $exports)
    {
        $company = $context->current($request);
        $this->authorizeExport($request, $company->id);
        $data = $exports->data($company, $exports->filters($company, $request->query()),
            $request->user()->hasPermission($company->id, 'users.manage'),
            $request->user()->hasPermission($company->id, 'accounting.view'), 'pdf');

        return $exports->pdf($data)->download('TSL-Transactions-'.$company->localNow()->toDateString().'.pdf');
    }

    private function authorizeExport(Request $request, int $companyId): void
    {
        abort_unless($request->user()->hasPermission($companyId, 'transactions.view')
            && $request->user()->hasPermission($companyId, 'reports.export'), 403);
    }
}
