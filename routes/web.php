<?php

use App\Http\Controllers\AccountingActionReviewController;
use App\Http\Controllers\AccountingController;
use App\Http\Controllers\AccountLedgerController;
use App\Http\Controllers\AdminController;
use App\Http\Controllers\AIController;
use App\Http\Controllers\AnnotationController;
use App\Http\Controllers\AssetRegisterController;
use App\Http\Controllers\CompanyLeaseController;
use App\Http\Controllers\SoftwareIntangibleController;
use App\Http\Controllers\AttachmentController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\AuditController;
use App\Http\Controllers\BankingController;
use App\Http\Controllers\BankLedgerCutoverController;
use App\Http\Controllers\BusinessAnalysisController;
use App\Http\Controllers\CashForecastController;
use App\Http\Controllers\CompanyController;
use App\Http\Controllers\CompanyLogoController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\CurrentTaxPostingController;
use App\Http\Controllers\CurrentTaxSettlementController;
use App\Http\Controllers\DeferredTaxController;
use App\Http\Controllers\TaxFilingController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentActionController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\RecurringInvoiceController;
use App\Http\Controllers\DocumentRecoveryController;
use App\Http\Controllers\DocumentRevisionController;
use App\Http\Controllers\DocumentSearchController;
use App\Http\Controllers\DocumentSettingsController;
use App\Http\Controllers\FinanceControlsController;
use App\Http\Controllers\FinancialBudgetController;
use App\Http\Controllers\FiscalYearController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\IntakeController;
use App\Http\Controllers\IntegrationKeyController;
use App\Http\Controllers\IntegrationWebhookController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\InventoryDispatchController;
use App\Http\Controllers\InventoryAccountingController;
use App\Http\Controllers\InventoryNrvController;
use App\Http\Controllers\LedgerEvidenceController;
use App\Http\Controllers\MigrationController;
use App\Http\Controllers\PaymentController;
use App\Http\Controllers\PaymentReviewController;
use App\Http\Controllers\PortalBrandingController;
use App\Http\Controllers\PortabilityController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ProjectAssetController;
use App\Http\Controllers\ProjectChangeOrderController;
use App\Http\Controllers\ProjectController;
use App\Http\Controllers\ProjectProfitabilityController;
use App\Http\Controllers\PwaController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RestoreExecutionController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\StaffExpenseController;
use App\Http\Controllers\TimesheetController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\PayrollBankFileController;
use App\Http\Controllers\PayrollSettlementController;
use App\Http\Controllers\ContractAccountingController;
use App\Http\Controllers\ContractAdvanceController;
use App\Http\Controllers\ContractFulfilmentController;
use App\Http\Controllers\ContractRevenueReportController;
use App\Http\Controllers\TaxController;
use App\Http\Controllers\MonthlyTaxScheduleController;
use App\Http\Controllers\WithholdingController;
use App\Http\Controllers\ProcurementController;
use App\Http\Controllers\OemLicenseController;
use App\Http\Controllers\ProcurementRfqController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\TwoFactorController;
use Illuminate\Support\Facades\Route;

Route::get('/pwa/manifest.json', [PwaController::class, 'manifest'])->name('pwa.manifest');
Route::get('/platform/audit', [AuditController::class, 'platform'])->middleware(['auth', 'auth.session']);

Route::get('/brand/logo', [PortalBrandingController::class, 'logo'])->name('brand.logo');

Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'loginForm'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);
    Route::get('/two-factor-challenge', [TwoFactorController::class, 'challengeForm'])->name('two-factor.login');
    Route::post('/two-factor-challenge', [TwoFactorController::class, 'verifyChallenge'])->middleware('throttle:10,1');
    Route::get('/register', [AuthController::class, 'registerForm']);
    Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
    Route::get('/forgot-password', [AuthController::class, 'forgotForm']);
    Route::post('/forgot-password', [AuthController::class, 'forgot'])->middleware('throttle:5,1');
    Route::get('/reset-password/{token}', [AuthController::class, 'resetForm'])->name('password.reset');
    Route::post('/reset-password', [AuthController::class, 'reset'])->middleware('throttle:5,1');
});
Route::middleware(['auth', 'auth.session', 'company'])->group(function () {
    Route::get('/', [CompanyController::class, 'landing']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/dashboard', DashboardController::class)->middleware('permission:dashboard.view');
    Route::post('/companies/{company}/switch', [CompanyController::class, 'switch']);
    Route::get('/companies/{company}/logo', [CompanyLogoController::class, 'show'])->whereNumber('company');
    Route::get('/profile', [ProfileController::class, 'edit']);
    Route::put('/profile', [ProfileController::class, 'update']);
    Route::put('/profile/password', [ProfileController::class, 'password']);
    Route::post('/profile/two-factor/begin', [TwoFactorController::class, 'begin']);
    Route::post('/profile/two-factor/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:10,1');
    Route::post('/profile/two-factor/cancel', [TwoFactorController::class, 'cancelSetup']);
    Route::post('/profile/two-factor/recovery-codes', [TwoFactorController::class, 'regenerateRecoveryCodes']);
    Route::delete('/profile/two-factor', [TwoFactorController::class, 'disable']);
    Route::get('/payslips', [PayrollController::class, 'payslips']);
    Route::get('/payslips/{line}/pdf', [PayrollController::class, 'payslip'])->whereNumber('line')->middleware('throttle:60,1');
    Route::prefix('payroll')->middleware('permission:payroll.view')->group(function () {
        Route::get('/', [PayrollController::class, 'index']);
        Route::prefix('bank-files')->middleware('permission:payroll.bank')->group(function () {
            Route::get('/', [PayrollBankFileController::class, 'index']);
            Route::post('/layout', [PayrollBankFileController::class, 'configure']);
            Route::put('/beneficiary/{employee}', [PayrollBankFileController::class, 'saveBeneficiary'])->whereNumber('employee');
            Route::post('/', [PayrollBankFileController::class, 'prepare'])->middleware('posting.idempotent');
            Route::get('/{file}', [PayrollBankFileController::class, 'show'])->whereNumber('file');
            Route::post('/{file}/review', [PayrollBankFileController::class, 'decide'])->whereNumber('file');
            Route::post('/{file}/download', [PayrollBankFileController::class, 'download'])->whereNumber('file')->middleware('throttle:12,1');
            Route::post('/{file}/void', [PayrollBankFileController::class, 'requestVoid'])->whereNumber('file');
            Route::post('/{file}/void/review', [PayrollBankFileController::class, 'decideVoid'])->whereNumber('file');
        });
        Route::get('/settlements', [PayrollSettlementController::class, 'index']);
        Route::post('/settlements', [PayrollSettlementController::class, 'store'])->middleware(['permission:payroll.prepare', 'posting.idempotent']);
        Route::get('/settlements/{settlement}', [PayrollSettlementController::class, 'show'])->whereNumber('settlement');
        Route::post('/settlements/{settlement}/return', [PayrollSettlementController::class, 'recordReturn'])->whereNumber('settlement')
            ->middleware(['permission:payroll.prepare', 'posting.idempotent']);
        Route::post('/settlements/{settlement}/review', [PayrollSettlementController::class, 'decide'])->whereNumber('settlement')->middleware('permission:payroll.post');
        Route::get('/employees', [PayrollController::class, 'employees']);
        Route::post('/employees', [PayrollController::class, 'saveEmployee'])->middleware('permission:payroll.manage');
        Route::put('/employees/{employee}', [PayrollController::class, 'saveEmployee'])->whereNumber('employee')->middleware('permission:payroll.manage');
        Route::post('/controls', [PayrollController::class, 'configure'])->middleware('permission:accounting.manage');
        Route::post('/runs', [PayrollController::class, 'submit'])->middleware(['permission:payroll.prepare', 'posting.idempotent']);
        Route::get('/runs/{run}', [PayrollController::class, 'show'])->whereNumber('run');
        Route::post('/runs/{run}/review', [PayrollController::class, 'decide'])->whereNumber('run')->middleware('permission:payroll.post');
        Route::post('/runs/{run}/reversal', [PayrollController::class, 'requestReversal'])->whereNumber('run')->middleware('permission:payroll.prepare');
        Route::post('/runs/{run}/reversal/review', [PayrollController::class, 'decideReversal'])->whereNumber('run')->middleware('permission:payroll.post');
    });
    Route::get('/transactions/export.xlsx', [TransactionController::class, 'xlsx'])->middleware(['permission:transactions.view', 'permission:reports.export', 'audit.export:transactions.xlsx']);
    Route::get('/transactions/export.pdf', [TransactionController::class, 'pdf'])->middleware(['permission:transactions.view', 'permission:reports.export', 'audit.export:transactions.pdf']);
    Route::get('/intake', [IntakeController::class, 'index'])->middleware('permission:intake.view');
    Route::post('/intake', [IntakeController::class, 'capture'])->middleware(['permission:intake.create', 'throttle:6,1']);
    Route::put('/intake/{item}', [IntakeController::class, 'save'])->whereNumber('item')->middleware('permission:intake.review');
    Route::post('/intake/{item}/approve', [IntakeController::class, 'approve'])->whereNumber('item')->middleware('permission:intake.review');
    Route::post('/intake/{item}/reject', [IntakeController::class, 'reject'])->whereNumber('item')->middleware('permission:intake.review');
    Route::get('/intake/sources/{source}', [IntakeController::class, 'source'])->whereNumber('source')->middleware('permission:intake.view');
    Route::get('/transactions', [TransactionController::class, 'index'])->middleware('permission:transactions.view');
    Route::get('/transactions/{transaction}', [TransactionController::class, 'show'])->whereNumber('transaction')->middleware('permission:transactions.view');
    Route::post('/transactions/{transaction}/post', [TransactionController::class, 'postDraft'])->whereNumber('transaction')->middleware(['permission:transactions.post', 'posting.idempotent']);
    Route::post('/transactions/{transaction}/reverse', [TransactionController::class, 'reverse'])->whereNumber('transaction')->middleware(['permission:transactions.reverse', 'posting.idempotent']);
    Route::post('/transactions', [TransactionController::class, 'store'])->middleware(['permission:transactions.post', 'posting.idempotent']);
    Route::post('/transactions/drafts', [TransactionController::class, 'storeDraft'])->middleware(['permission:transactions.view', 'permission:transactions.prepare', 'posting.idempotent']);
    Route::prefix('staff-expenses')->middleware('permission:staff_expenses.view')->group(function () {
        Route::get('/', [StaffExpenseController::class, 'index']);
        Route::post('/', [StaffExpenseController::class, 'prepare'])->middleware(['permission:staff_expenses.submit', 'posting.idempotent']);
        Route::post('/policy', [StaffExpenseController::class, 'configure'])->middleware('permission:accounting.manage');
        Route::get('/{expense}', [StaffExpenseController::class, 'show'])->whereNumber('expense');
        Route::post('/{expense}/submit', [StaffExpenseController::class, 'submit'])->whereNumber('expense')->middleware('permission:staff_expenses.submit');
        Route::post('/{expense}/withdraw', [StaffExpenseController::class, 'withdraw'])->whereNumber('expense')->middleware('permission:staff_expenses.submit');
        Route::post('/{expense}/correct', [StaffExpenseController::class, 'correct'])->whereNumber('expense')
            ->middleware(['permission:staff_expenses.submit', 'posting.idempotent']);
        Route::post('/{expense}/review', [StaffExpenseController::class, 'review'])->whereNumber('expense')->middleware('permission:staff_expenses.review');
        Route::post('/{expense}/post', [StaffExpenseController::class, 'post'])->whereNumber('expense')
            ->middleware(['permission:staff_expenses.post', 'permission:journals.post', 'posting.idempotent']);
    });
    Route::get('/document-drafts/{uuid}', [DocumentRecoveryController::class, 'show'])->middleware('permission:documents.create');
    Route::put('/document-drafts/{uuid}', [DocumentRecoveryController::class, 'update'])->middleware(['permission:documents.create', 'throttle:60,1']);
    Route::post('/documents/view/{document}/revise', [DocumentRevisionController::class, 'store'])->middleware(['permission:documents.view', 'permission:documents.create', 'throttle:20,1']);
    Route::get('/documents/view/{document}/revisions/{revision}/pdf', [DocumentRevisionController::class, 'pdf'])->whereNumber('revision')->middleware(['permission:documents.view', 'audit.export:document_revision.pdf']);
    Route::post('/documents/view/{document}/approve', [DocumentActionController::class, 'approve'])->middleware(['permission:documents.view', 'permission:documents.approve', 'posting.idempotent']);
    Route::post('/documents/{type}/preview.pdf', [DocumentController::class, 'previewPdf'])->whereIn('type', ['invoice', 'bill', 'quote', 'proforma'])->middleware('permission:documents.create');
    Route::post('/documents/view/{document}/preview.pdf', [DocumentController::class, 'previewDraftPdf'])->middleware(['permission:documents.create', 'permission:documents.view']);
    Route::post('/documents/{type}/preview', [DocumentController::class, 'preview'])->whereIn('type', ['invoice', 'bill', 'quote', 'proforma', 'sales_credit', 'purchase_credit'])->middleware('permission:documents.create');
    Route::post('/documents/view/{document}/sign-review', [DocumentActionController::class, 'reviewSignature'])->middleware(['permission:documents.view', 'permission:documents.sign']);
    Route::post('/documents/view/{document}/sign', [DocumentActionController::class, 'sign'])->middleware(['permission:documents.view', 'permission:documents.sign', 'posting.idempotent']);
    Route::post('/documents/view/{document}/record-payment', [DocumentActionController::class, 'payment'])->middleware(['permission:documents.view', 'posting.idempotent']);
    Route::post('/documents/view/{document}/cancel', [DocumentActionController::class, 'cancel'])->middleware(['permission:documents.view', 'permission:documents.cancel']);
    Route::get('/documents/view/{document}/edit', [DocumentController::class, 'edit'])->middleware(['permission:documents.create', 'permission:documents.view']);
    Route::put('/documents/view/{document}', [DocumentController::class, 'update'])->middleware(['permission:documents.create', 'permission:documents.view']);
    Route::post('/documents/view/{document}/preview', [DocumentController::class, 'previewDraft'])->middleware(['permission:documents.create', 'permission:documents.view']);
    Route::get('/documents/view/{document}/preview', [DocumentController::class, 'previewSaved'])->middleware('permission:documents.view');
    Route::get('/documents/view/{document}/pdf', [DocumentController::class, 'pdf'])->middleware(['permission:documents.view', 'audit.export:document.pdf']);
    Route::post('/documents/view/{document}/duplicate', [DocumentController::class, 'duplicate'])->middleware(['permission:documents.create', 'permission:documents.view', 'posting.idempotent']);
    Route::post('/documents/view/{document}/convert', [DocumentController::class, 'convert'])->middleware(['permission:documents.create', 'permission:documents.view', 'posting.idempotent']);
    Route::get('/documents/{type}', [DocumentSearchController::class, 'index'])->whereIn('type', ['invoice', 'bill', 'quote', 'proforma', 'sales_credit', 'purchase_credit'])->middleware('permission:documents.view');
    Route::get('/documents/catalog/search', [DocumentController::class, 'catalog'])->middleware(['permission:documents.create', 'throttle:90,1']);
    Route::get('/documents/{type}/create', [DocumentController::class, 'create'])->whereIn('type', ['invoice', 'bill', 'quote', 'proforma', 'sales_credit', 'purchase_credit'])->middleware('permission:documents.create');
    Route::post('/documents/{type}', [DocumentController::class, 'store'])->middleware(['permission:documents.create', 'posting.idempotent']);
    Route::get('/documents/view/{document}', [DocumentController::class, 'show'])->middleware('permission:documents.view');
    Route::post('/documents/view/{document}/post', [DocumentController::class, 'post'])->middleware('permission:documents.post');
    Route::get('/payments', [PaymentController::class, 'index'])->middleware('permission:payments.view');
    Route::prefix('/payments/supplier-recoveries')->middleware('permission:payments.view')->group(function () {
        Route::get('/', [\App\Http\Controllers\SupplierRecoveryController::class, 'index']);
        Route::post('/policy', [\App\Http\Controllers\SupplierRecoveryController::class, 'configure']);
        Route::get('/{recovery}', [\App\Http\Controllers\SupplierRecoveryController::class, 'show'])->whereNumber('recovery');
        Route::post('/{recovery}/settlements', [\App\Http\Controllers\SupplierRecoveryController::class, 'prepare'])->whereNumber('recovery')->middleware('posting.idempotent');
        Route::post('/{recovery}/settlements/{settlement}/review', [\App\Http\Controllers\SupplierRecoveryController::class, 'review'])->whereNumber(['recovery', 'settlement']);
    });
    Route::post('/payments', [PaymentController::class, 'store'])->middleware('posting.idempotent');
    Route::get('/payments/review', [PaymentReviewController::class, 'index']);
    Route::post('/payments/review/{review}/approve', [PaymentReviewController::class, 'approve'])->middleware(['permission:payments.post', 'posting.idempotent']);
    Route::post('/payments/review/{review}/decline', [PaymentReviewController::class, 'decline'])->middleware('posting.idempotent');
    Route::get('/contacts', [ContactController::class, 'index'])->middleware('permission:contacts.view');
    Route::put('/contacts/{contact}', [ContactController::class, 'update'])->middleware('permission:contacts.manage');
    Route::post('/contacts', [ContactController::class, 'store'])->middleware('permission:contacts.manage');
    Route::get('/banking', [BankingController::class, 'index'])->middleware('permission:banking.view');
    Route::get('/banking/ledger-cutovers', [BankLedgerCutoverController::class, 'index'])->middleware('permission:banking.view');
    Route::post('/banking/ledger-cutovers/accounts/{source}', [BankLedgerCutoverController::class, 'store'])
        ->whereNumber('source')->middleware(['permission:banking.view', 'permission:banking.manage', 'posting.idempotent']);
    Route::post('/banking/ledger-cutovers/{cutover}/review', [BankLedgerCutoverController::class, 'review'])
        ->whereNumber('cutover')->middleware(['permission:banking.view', 'permission:banking.reconcile', 'permission:journals.post']);
    Route::post('/banking/accounts', [BankingController::class, 'storeBank'])->middleware('permission:banking.manage');
    Route::post('/banking/transfers', [BankingController::class, 'transfer'])->middleware(['permission:banking.reconcile', 'permission:journals.post', 'posting.idempotent']);
    Route::post('/banking/{bank}/import', [BankingController::class, 'import'])->middleware('permission:banking.import');
    Route::post('/banking/{bank}/reconcile', [BankingController::class, 'reconcile'])->middleware('permission:banking.reconcile');
    Route::post('/banking/{bank}/revalue', [BankingController::class, 'revalue'])->middleware(['permission:banking.reconcile', 'permission:journals.post', 'posting.idempotent']);
    Route::put('/banking/{bank}/statement/{transaction}/match', [BankingController::class, 'matchStatement'])->middleware('permission:banking.reconcile');
    Route::delete('/banking/{bank}/statement/{transaction}/match', [BankingController::class, 'unmatchStatement'])->middleware('permission:banking.reconcile');
    Route::get('/accounting', [AccountingController::class, 'index'])->middleware('permission:accounting.view');
    Route::get('/accounting/budgets', [FinancialBudgetController::class, 'index'])->middleware('permission:accounting.view');
    Route::post('/accounting/budgets', [FinancialBudgetController::class, 'publish'])->middleware('permission:accounting.manage');
    Route::put('/accounting/budgets/cost-code-policy', [FinancialBudgetController::class, 'policy'])->middleware('permission:accounting.manage');
    Route::post('/accounting/budgets/catalog/{kind}', [FinancialBudgetController::class, 'catalog'])
        ->whereIn('kind', ['department', 'cost_centre', 'cost_code'])->middleware('permission:accounting.manage');
    Route::put('/accounting/budgets/catalog/{kind}/{id}', [FinancialBudgetController::class, 'catalog'])
        ->whereIn('kind', ['department', 'cost_centre', 'cost_code'])->whereNumber('id')->middleware('permission:accounting.manage');
    Route::post('/accounting/accounts', [AccountingController::class, 'account'])->middleware('permission:accounting.manage');
    Route::post('/accounting/journals', [AccountingController::class, 'journal'])->middleware(['permission:journals.post', 'posting.idempotent']);
    Route::post('/accounting/journals/{journal}/reverse', [AccountingController::class, 'reverse'])->middleware(['permission:journals.post', 'posting.idempotent']);
    Route::get('/accounting/close', [AccountingController::class, 'close'])->middleware('permission:periods.manage');
    Route::post('/accounting/close/{period}/foreign-bank-valuations', [AccountingController::class, 'revalueBanks'])
        ->middleware(['permission:periods.manage', 'permission:banking.reconcile', 'permission:journals.post', 'posting.idempotent']);
    Route::post('/accounting/close/{period}/lock', [AccountingController::class, 'lock'])->middleware('permission:periods.lock');
    Route::post('/accounting/close/{period}/reopen', [AccountingController::class, 'reopen'])->middleware(['permission:periods.lock', 'posting.idempotent']);
    Route::get('/accounting/action-review', [AccountingActionReviewController::class, 'index']);
    Route::post('/accounting/action-review/{review}/approve', [AccountingActionReviewController::class, 'approve'])->middleware(['permission:accounting.actions.approve', 'posting.idempotent']);
    Route::post('/accounting/action-review/{review}/decline', [AccountingActionReviewController::class, 'decline'])->middleware('posting.idempotent');
    Route::get('/reports', [ReportController::class, 'index'])->middleware('permission:reports.view');
    Route::get('/reports/accounts/{account}', AccountLedgerController::class)->whereNumber('account')->middleware('permission:reports.view');
    Route::get('/reports/business', BusinessAnalysisController::class)->middleware(['permission:reports.view', 'permission:documents.view']);
    Route::get('/reports/cash-forecast', [CashForecastController::class, 'index'])->middleware(['permission:reports.view', 'permission:documents.view']);
    Route::post('/reports/cash-forecast/scenario', [CashForecastController::class, 'scenario'])->middleware(['permission:reports.view', 'permission:documents.view']);
    Route::get('/reports/project-profitability', ProjectProfitabilityController::class)
        ->middleware(['permission:reports.view', 'permission:projects.view', 'permission:contacts.view']);
    Route::get('/reports/contract-revenue', ContractRevenueReportController::class)->middleware('permission:reports.view');
    Route::get('/reports/management.pdf', [ReportController::class, 'pdf'])->middleware(['permission:reports.export', 'audit.export:management.pdf']);
    Route::get('/reports/management.xlsx', [ReportController::class, 'xlsx'])->middleware(['permission:reports.export', 'audit.export:management.xlsx']);
    Route::get('/reports/management.csv', [ReportController::class, 'csv'])->middleware(['permission:reports.export', 'audit.export:trial_balance.csv']);
    Route::get('/migration', [MigrationController::class, 'index'])->middleware('permission:migration.view');
    Route::post('/migration', [MigrationController::class, 'upload'])->middleware('permission:migration.create');
    Route::get('/migration/{uuid}', [MigrationController::class, 'show'])->middleware('permission:migration.view');
    Route::put('/migration/items/{item}', [MigrationController::class, 'map'])->middleware('permission:migration.map');
    Route::post('/migration/{uuid}/import', [MigrationController::class, 'import'])->middleware('permission:migration.post');
    Route::get('/projects', [ProjectController::class, 'index'])->middleware('permission:projects.view');
    Route::prefix('recurring-invoices')->middleware('permission:billing.view')->group(function () {
        Route::get('/', [RecurringInvoiceController::class, 'index']);
        Route::post('/', [RecurringInvoiceController::class, 'store'])->middleware(['permission:billing.prepare', 'posting.idempotent']);
        Route::get('/{schedule}', [RecurringInvoiceController::class, 'show'])->whereNumber('schedule');
        Route::post('/{schedule}/decide', [RecurringInvoiceController::class, 'decide'])->whereNumber('schedule')->middleware('permission:billing.review');
        Route::post('/{schedule}/generate', [RecurringInvoiceController::class, 'generate'])->whereNumber('schedule')->middleware('permission:billing.prepare');
        Route::post('/{schedule}/skip', [RecurringInvoiceController::class, 'skip'])->whereNumber('schedule')->middleware('permission:billing.review');
    });
    Route::prefix('service-contracts')->middleware('permission:contracts.view')->group(function () {
        Route::get('/{contract}/advances', [ContractAdvanceController::class, 'show'])->whereNumber('contract');
        Route::post('/{contract}/advances', [ContractAdvanceController::class, 'store'])->whereNumber('contract')->middleware(['permission:contracts.prepare', 'posting.idempotent']);
        Route::post('/{contract}/advances/{review}/review', [ContractAdvanceController::class, 'review'])->whereNumber(['contract', 'review'])->middleware('permission:contracts.review');
        Route::get('/{contract}/costs', [ContractFulfilmentController::class, 'show'])->whereNumber('contract');
        Route::post('/{contract}/costs/account', [ContractFulfilmentController::class, 'configure'])->whereNumber('contract');
        Route::post('/{contract}/costs', [ContractFulfilmentController::class, 'store'])->whereNumber('contract')->middleware(['permission:contracts.prepare', 'posting.idempotent']);
        Route::post('/{contract}/costs/{review}/review', [ContractFulfilmentController::class, 'review'])->whereNumber(['contract', 'review'])->middleware('permission:contracts.review');
        Route::get('/', [ContractAccountingController::class, 'index']);
        Route::post('/controls', [ContractAccountingController::class, 'configure'])->middleware('permission:accounting.manage');
        Route::post('/', [ContractAccountingController::class, 'store'])->middleware(['permission:contracts.prepare', 'posting.idempotent']);
        Route::get('/{contract}', [ContractAccountingController::class, 'show'])->whereNumber('contract');
        Route::post('/{contract}/review', [ContractAccountingController::class, 'review'])->whereNumber('contract')->middleware('permission:contracts.review');
        Route::post('/{contract}/performance', [ContractAccountingController::class, 'performance'])->whereNumber('contract')->middleware(['permission:contracts.prepare', 'posting.idempotent']);
        Route::post('/{contract}/amendments', [ContractAccountingController::class, 'amend'])
            ->whereNumber('contract')->middleware(['permission:contracts.prepare', 'posting.idempotent']);
        Route::post('/{contract}/amendments/{amendment}/review', [ContractAccountingController::class, 'reviewAmendment'])
            ->whereNumber(['contract', 'amendment'])->middleware('permission:contracts.review');
        Route::post('/{contract}/performance/{movement}/review', [ContractAccountingController::class, 'reviewPerformance'])
            ->whereNumber(['contract', 'movement'])->middleware('permission:contracts.review');
    });
    Route::prefix('timesheets')->middleware('permission:timesheets.view')->group(function () {
        Route::get('/', [TimesheetController::class, 'index']);
        Route::post('/', [TimesheetController::class, 'submit'])->middleware(['permission:timesheets.record', 'posting.idempotent']);
        Route::post('/{timesheet}/review', [TimesheetController::class, 'review'])->whereNumber('timesheet')->middleware('permission:timesheets.review');
        Route::get('/allocations', [TimesheetController::class, 'allocations']);
        Route::post('/allocations', [TimesheetController::class, 'prepareAllocation'])->middleware(['permission:timesheets.allocate', 'posting.idempotent']);
        Route::post('/allocations/{allocation}/review', [TimesheetController::class, 'reviewAllocation'])->whereNumber('allocation')->middleware('permission:timesheets.post');
        Route::post('/allocations/{allocation}/reverse', [TimesheetController::class, 'requestReversal'])->whereNumber('allocation')->middleware('permission:timesheets.allocate');
        Route::post('/allocations/{allocation}/reversal-review', [TimesheetController::class, 'reviewReversal'])->whereNumber('allocation')->middleware('permission:timesheets.post');
    });
    Route::get('/projects/create', [ProjectController::class, 'form'])->middleware('permission:projects.manage');
    Route::post('/projects', [ProjectController::class, 'save'])->middleware('permission:projects.manage');
    Route::get('/projects/{project}/edit', [ProjectController::class, 'form'])->whereNumber('project')->middleware('permission:projects.manage');
    Route::put('/projects/{project}', [ProjectController::class, 'save'])->whereNumber('project')->middleware('permission:projects.manage');
    Route::get('/projects/{project}/changes', [ProjectChangeOrderController::class, 'index'])->whereNumber('project')->middleware('permission:projects.view');
    Route::post('/projects/{project}/changes', [ProjectChangeOrderController::class, 'store'])->whereNumber('project')
        ->middleware(['permission:projects.view', 'permission:projects.manage', 'posting.idempotent']);
    Route::post('/projects/{project}/changes/{order}/review', [ProjectChangeOrderController::class, 'review'])->whereNumber(['project', 'order'])
        ->middleware(['permission:projects.view', 'permission:projects.approve_changes']);
    Route::put('/projects/{project}/purchase-budget', [ProjectController::class, 'budgetControl'])->whereNumber('project')->middleware('permission:projects.manage');
    Route::delete('/projects/{project}', [ProjectController::class, 'destroy'])->whereNumber('project')->middleware('permission:projects.manage');
    Route::get('/projects/{project}', [ProjectController::class, 'show'])->whereNumber('project')->middleware('permission:projects.view');
    Route::get('/assets', [AssetRegisterController::class, 'index'])->middleware('permission:assets.view');
    Route::prefix('assets/leases')->middleware(['permission:assets.view', 'permission:accounting.view'])->group(function () {
        Route::get('/', [CompanyLeaseController::class, 'index']);
        Route::post('/', [CompanyLeaseController::class, 'store'])->middleware('permission:assets.manage');
        Route::get('/{lease}', [CompanyLeaseController::class, 'show'])->whereNumber('lease');
        Route::post('/{lease}/review', [CompanyLeaseController::class, 'review'])->whereNumber('lease')->middleware('permission:assets.post');
        Route::post('/{lease}/accrue', [CompanyLeaseController::class, 'accrue'])->whereNumber('lease')->middleware('permission:assets.post');
        Route::post('/{lease}/payments', [CompanyLeaseController::class, 'preparePayment'])->whereNumber('lease')->middleware('permission:payments.prepare');
        Route::post('/{lease}/payments/{payment}/review', [CompanyLeaseController::class, 'reviewPayment'])->whereNumber(['lease', 'payment'])->middleware('permission:payments.post');
    });
    Route::get('/assets/software', [SoftwareIntangibleController::class, 'index'])->middleware('permission:assets.view');
    Route::post('/assets/software', [SoftwareIntangibleController::class, 'store'])->middleware(['permission:assets.view', 'permission:assets.manage', 'permission:accounting.view']);
    Route::get('/assets/software/{asset}', [SoftwareIntangibleController::class, 'show'])->whereNumber('asset')->middleware('permission:assets.view');
    Route::post('/assets/software/{asset}/review', [SoftwareIntangibleController::class, 'review'])->whereNumber('asset')->middleware(['permission:assets.view', 'permission:assets.post', 'permission:accounting.view']);
    Route::post('/assets/software/{asset}/amortise', [SoftwareIntangibleController::class, 'amortise'])->whereNumber('asset')->middleware(['permission:assets.view', 'permission:assets.post', 'permission:accounting.view']);
    Route::post('/assets/software/{asset}/actions', [SoftwareIntangibleController::class, 'prepareAction'])->whereNumber('asset')->middleware(['permission:assets.view', 'permission:assets.manage', 'permission:accounting.view']);
    Route::post('/assets/software/{asset}/actions/{action}/review', [SoftwareIntangibleController::class, 'reviewAction'])->whereNumber(['asset', 'action'])->middleware(['permission:assets.view', 'permission:assets.post', 'permission:accounting.view']);
    Route::get('/assets/{asset}/custody', [AssetRegisterController::class, 'custody'])->whereNumber('asset')->middleware('permission:assets.view');
    Route::post('/assets/{asset}/custody', [AssetRegisterController::class, 'recordCustody'])->whereNumber('asset')->middleware(['permission:assets.view', 'permission:assets.manage']);
    Route::post('/assets', [AssetRegisterController::class, 'create'])->middleware(['permission:assets.manage', 'posting.idempotent']);
    Route::post('/assets/{a}/depreciate', [ProjectAssetController::class, 'depreciate'])->middleware('permission:assets.post');
    Route::post('/assets/policies', [AssetRegisterController::class, 'policy'])->middleware('permission:assets.manage');
    Route::post('/assets/{asset}/dispose', [AssetRegisterController::class, 'dispose'])->whereNumber('asset')->middleware(['permission:assets.post', 'posting.idempotent']);
    Route::post('/assets/{asset}/archive', [AssetRegisterController::class, 'archive'])->whereNumber('asset')->middleware('permission:assets.manage');
    Route::post('/assets/{asset}/link', [AssetRegisterController::class, 'link'])->whereNumber('asset')->middleware(['permission:assets.manage', 'permission:accounting.view']);
    Route::post('/tax/calculations', [TaxController::class, 'calculate'])->middleware(['permission:tax.view', 'permission:tax.manage']);
    Route::post('/tax/calculations/{return}/current-tax', [CurrentTaxPostingController::class, 'prepare'])
        ->whereNumber('return')->middleware(['permission:tax.view', 'permission:tax.manage']);
    Route::post('/tax/current-tax/{posting}/correct', [CurrentTaxPostingController::class, 'correct'])
        ->whereNumber('posting')->middleware(['permission:tax.view', 'permission:tax.manage']);
    Route::post('/tax/current-tax/{posting}/review', [CurrentTaxPostingController::class, 'review'])
        ->whereNumber('posting')->middleware(['permission:tax.view', 'permission:tax.manage', 'permission:journals.post']);
    Route::post('/tax/current-tax/{posting}/settlements', [CurrentTaxSettlementController::class, 'prepare'])
        ->whereNumber('posting')->middleware(['permission:tax.view', 'permission:tax.manage']);
    Route::post('/tax/current-tax-settlements/{settlement}/correct', [CurrentTaxSettlementController::class, 'correct'])
        ->whereNumber('settlement')->middleware(['permission:tax.view', 'permission:tax.manage']);
    Route::post('/tax/current-tax-settlements/{settlement}/review', [CurrentTaxSettlementController::class, 'review'])
        ->whereNumber('settlement')->middleware(['permission:tax.view', 'permission:tax.manage', 'permission:journals.post']);
    Route::get('/tax/calculations/{return}/download', [TaxController::class, 'download'])->whereNumber('return')->middleware(['permission:tax.view', 'audit.export:tax.calculation']);
    Route::get('/tax/calculations/{return}', [TaxController::class, 'show'])->whereNumber('return')->middleware('permission:tax.view');
    Route::get('/tax', [TaxController::class, 'index'])->middleware('permission:tax.view');
    Route::get('/tax/deferred', [DeferredTaxController::class, 'index'])->middleware('permission:tax.view');
    Route::post('/tax/deferred', [DeferredTaxController::class, 'prepare'])->middleware(['permission:tax.view', 'permission:tax.manage']);
    Route::get('/tax/deferred/{review}', [DeferredTaxController::class, 'show'])->whereNumber('review')->middleware('permission:tax.view');
    Route::get('/tax/deferred/{review}/download', [DeferredTaxController::class, 'download'])->whereNumber('review')
        ->middleware(['permission:tax.view', 'audit.export:tax.deferred']);
    Route::post('/tax/deferred/{review}/review', [DeferredTaxController::class, 'review'])->whereNumber('review')
        ->middleware(['permission:tax.view', 'permission:tax.manage', 'permission:journals.post']);
    Route::get('/tax/monthly', [MonthlyTaxScheduleController::class, 'show'])->middleware('permission:tax.view');
    Route::get('/tax/filing', [TaxFilingController::class, 'index'])->middleware('permission:tax.view');
    Route::post('/tax/filing', [TaxFilingController::class, 'prepare'])->middleware(['permission:tax.view', 'permission:tax.manage']);
    Route::get('/tax/filing/{pack}', [TaxFilingController::class, 'show'])->whereNumber('pack')->middleware('permission:tax.view');
    Route::get('/tax/filing/{pack}/download', [TaxFilingController::class, 'download'])->whereNumber('pack')
        ->middleware(['permission:tax.view', 'permission:reports.export', 'audit.export:tax.filing_workbook']);
    Route::post('/tax/filing/{pack}/review', [TaxFilingController::class, 'review'])->whereNumber('pack')
        ->middleware(['permission:tax.view', 'permission:tax.manage', 'permission:journals.post']);
    Route::post('/tax/filing/{pack}/receipt', [TaxFilingController::class, 'receipt'])->whereNumber('pack')
        ->middleware(['permission:tax.view', 'permission:tax.manage', 'permission:journals.post']);
    Route::get('/tax/monthly/download', [MonthlyTaxScheduleController::class, 'download'])->middleware(['permission:tax.view', 'audit.export:tax.monthly_schedule']);
    Route::post('/tax/monthly/vat-remittances', [MonthlyTaxScheduleController::class, 'prepare'])->middleware(['permission:tax.view', 'permission:tax.manage']);
    Route::post('/tax/monthly/vat-remittances/{review}/review', [MonthlyTaxScheduleController::class, 'review'])->whereNumber('review')
        ->middleware(['permission:tax.view', 'permission:tax.manage', 'permission:journals.post']);
    Route::get('/tax/withholding', [WithholdingController::class, 'index'])->middleware('permission:tax.view');
    Route::post('/tax/withholding/rules', [WithholdingController::class, 'publish'])->middleware(['permission:tax.view', 'permission:tax.manage']);
    Route::put('/tax/withholding/rules/{rule}/end', [WithholdingController::class, 'end'])->middleware(['permission:tax.view', 'permission:tax.manage']);
    Route::post('/tax/withholding/remittances', [WithholdingController::class, 'remit'])->middleware(['permission:tax.view', 'permission:tax.manage', 'permission:journals.post', 'posting.idempotent']);
    Route::post('/tax/withholding/remittances/{remittance}/returns', [WithholdingController::class, 'prepareReturn'])
        ->whereNumber('remittance')->middleware(['permission:tax.view', 'permission:tax.manage', 'posting.idempotent']);
    Route::post('/tax/withholding/remittance-returns/{record}/review', [WithholdingController::class, 'reviewReturn'])
        ->whereNumber('record')->middleware(['permission:tax.view', 'permission:tax.manage', 'permission:journals.post']);
    Route::prefix('procurement')->middleware('permission:procurement.view')->group(function () {
        Route::get('/licenses', [OemLicenseController::class, 'index']);
        Route::post('/licenses', [OemLicenseController::class, 'store'])->middleware(['permission:procurement.request', 'posting.idempotent']);
        Route::get('/licenses/{license}', [OemLicenseController::class, 'show'])->whereNumber('license');
        Route::post('/licenses/{license}/renewals', [OemLicenseController::class, 'submit'])
            ->whereNumber('license')->middleware(['permission:procurement.request', 'posting.idempotent']);
        Route::post('/licenses/{license}/renewals/{term}/review', [OemLicenseController::class, 'review'])
            ->whereNumber(['license', 'term'])->middleware('permission:procurement.approve');
        Route::get('/rfqs', [ProcurementRfqController::class, 'index']);
        Route::post('/rfqs', [ProcurementRfqController::class, 'store'])->middleware(['permission:procurement.request', 'posting.idempotent']);
        Route::get('/rfqs/{rfq}', [ProcurementRfqController::class, 'show'])->whereNumber('rfq');
        Route::get('/rfqs/{rfq}/scope', [ProcurementRfqController::class, 'scope'])->whereNumber('rfq');
        Route::post('/rfqs/{rfq}/quotes', [ProcurementRfqController::class, 'record'])->whereNumber('rfq')
            ->middleware(['permission:procurement.request', 'posting.idempotent']);
        Route::post('/rfqs/{rfq}/selection', [ProcurementRfqController::class, 'select'])->whereNumber('rfq')->middleware('permission:procurement.approve');
        Route::post('/rfqs/{rfq}/reopen', [ProcurementRfqController::class, 'reopen'])->whereNumber('rfq')->middleware('permission:procurement.approve');
        Route::post('/rfqs/{rfq}/requisition', [ProcurementRfqController::class, 'requisition'])->whereNumber('rfq')
            ->middleware(['permission:procurement.request', 'posting.idempotent']);
        Route::get('/', [ProcurementController::class, 'index']);
        Route::get('/requests/{requisition}', [ProcurementController::class, 'showRequest']);
        Route::get('/orders/{order}', [ProcurementController::class, 'showOrder']);
        Route::post('/requests', [ProcurementController::class, 'submit'])->middleware(['permission:procurement.request', 'posting.idempotent']);
        Route::post('/requests/{requisition}/review', [ProcurementController::class, 'review'])->middleware('permission:procurement.approve');
        Route::post('/requests/{requisition}/order', [ProcurementController::class, 'issue'])->middleware(['permission:procurement.order', 'posting.idempotent']);
        Route::post('/requests/{requisition}/withdraw', [ProcurementController::class, 'withdraw'])->middleware('permission:procurement.order');
        Route::post('/orders/{order}/receive', [ProcurementController::class, 'receive'])->middleware(['permission:procurement.receive', 'posting.idempotent']);
        Route::post('/orders/{order}/amendments', [ProcurementController::class, 'amend'])->whereNumber('order')
            ->middleware(['permission:procurement.request', 'posting.idempotent']);
        Route::post('/orders/{order}/receipt-corrections', [ProcurementController::class, 'prepareReceiptCorrection'])
            ->whereNumber('order')->middleware(['permission:procurement.receive', 'posting.idempotent']);
        Route::post('/orders/{order}/receipt-corrections/{correction}/review', [ProcurementController::class, 'reviewReceiptCorrection'])
            ->whereNumber(['order', 'correction'])->middleware('permission:procurement.approve');
        Route::post('/orders/{order}/match', [ProcurementController::class, 'match'])->middleware(['permission:procurement.match', 'permission:documents.view', 'permission:documents.create', 'posting.idempotent']);
        Route::get('/orders/{order}/match-invoice', [ProcurementController::class, 'matchInvoice'])->whereNumber('order')
            ->middleware(['permission:procurement.match', 'permission:documents.view', 'permission:documents.create']);
        Route::post('/orders/{order}/close', [ProcurementController::class, 'close'])->middleware('permission:procurement.order');
        Route::put('/policy', [ProcurementController::class, 'policy'])->middleware('permission:accounting.manage');
        Route::put('/limits/{role}', [ProcurementController::class, 'limit'])->middleware('permission:accounting.manage');
    });
    Route::prefix('inventory')->middleware('permission:inventory.view')->group(function () {
        Route::get('/', [InventoryController::class, 'index']);
        Route::get('/accounting', [InventoryAccountingController::class, 'show'])->middleware('permission:accounting.view');
        Route::get('/accounting/nrv', [InventoryNrvController::class, 'index'])->middleware('permission:accounting.view');
        Route::get('/accounting/nrv/{nrv}', [InventoryNrvController::class, 'show'])->whereNumber('nrv')->middleware('permission:accounting.view');
        Route::post('/accounting/nrv', [InventoryNrvController::class, 'prepare'])->middleware(['permission:accounting.view', 'permission:inventory.prepare', 'posting.idempotent']);
        Route::post('/accounting/nrv/{nrv}/review', [InventoryNrvController::class, 'review'])->whereNumber('nrv')
            ->middleware(['permission:accounting.view', 'permission:inventory.review', 'permission:journals.post']);
        Route::post('/accounting', [InventoryAccountingController::class, 'activate'])->middleware(['permission:accounting.view', 'permission:accounting.manage']);
        Route::post('/accounting/identified-products', [InventoryAccountingController::class, 'identify'])
            ->middleware(['permission:accounting.view', 'permission:accounting.manage']);
        Route::get('/products/{product}', [InventoryController::class, 'product']);
        Route::get('/dispatches', [InventoryDispatchController::class, 'index']);
        Route::get('/dispatches/{dispatch}', [InventoryDispatchController::class, 'show'])->whereNumber('dispatch');
        Route::get('/dispatches/{dispatch}/waybill', [InventoryDispatchController::class, 'waybill'])->whereNumber('dispatch');
        Route::post('/dispatches', [InventoryDispatchController::class, 'prepare'])
            ->middleware(['permission:inventory.prepare', 'posting.idempotent']);
        Route::post('/dispatches/{dispatch}/review', [InventoryDispatchController::class, 'review'])
            ->whereNumber('dispatch')->middleware('permission:inventory.review');
        Route::get('/movements/{operation}', [InventoryController::class, 'movement']);
        Route::get('/movements/{operation}/waybill', [InventoryController::class, 'waybill']);
        Route::post('/products', [InventoryController::class, 'saveProduct'])->middleware('permission:inventory.manage');
        Route::put('/products/{product}', [InventoryController::class, 'saveProduct'])->middleware('permission:inventory.manage');
        Route::post('/warehouses', [InventoryController::class, 'saveWarehouse'])->middleware('permission:inventory.manage');
        Route::put('/warehouses/{warehouse}', [InventoryController::class, 'saveWarehouse'])->middleware('permission:inventory.manage');
        Route::post('/products/{product}/movements', [InventoryController::class, 'prepare'])->middleware(['permission:inventory.prepare', 'posting.idempotent']);
        Route::post('/movements/{operation}/review', [InventoryController::class, 'review'])->middleware('permission:inventory.review');
        Route::post('/movements/{operation}/supplier-credit', [InventoryController::class, 'supplierCredit'])
            ->middleware(['permission:documents.view', 'permission:documents.create', 'posting.idempotent']);
        Route::post('/movements/{operation}/recognize-cost', [InventoryAccountingController::class, 'recognize'])
            ->middleware(['permission:inventory.review', 'permission:journals.post', 'posting.idempotent']);
    });
    Route::get('/ai', [AIController::class, 'index'])->middleware('permission:ai.chat');
    Route::post('/ai', [AIController::class, 'ask'])->middleware(['permission:ai.chat', 'throttle:10,1']);
    Route::get('/admin/settings/finance', [FinanceControlsController::class, 'index'])->middleware('permission:accounting.view');
    Route::post('/admin/settings/finance/tax-codes', [FinanceControlsController::class, 'taxCode'])->middleware('permission:tax.manage');
    Route::put('/admin/settings/finance/tax-codes/{code}', [FinanceControlsController::class, 'taxCode'])->whereNumber('code')->middleware('permission:tax.manage');
    Route::put('/admin/settings/finance/defaults', [FinanceControlsController::class, 'defaults'])->middleware(['permission:settings.manage', 'permission:accounting.manage']);
    Route::put('/admin/settings/finance/document-approval', [FinanceControlsController::class, 'documentApproval'])->middleware(['permission:settings.manage', 'permission:accounting.manage']);
    Route::put('/admin/settings/finance/transaction-review', [FinanceControlsController::class, 'transactionReview'])->middleware(['permission:settings.manage', 'permission:accounting.manage']);
    Route::put('/admin/settings/finance/accounting-action-review', [FinanceControlsController::class, 'accountingActionReview'])->middleware(['permission:settings.manage', 'permission:accounting.manage']);
    Route::put('/admin/settings/finance/payment-review', [FinanceControlsController::class, 'paymentReview'])->middleware(['permission:settings.manage', 'permission:accounting.manage']);
    Route::get('/admin/users', [AdminController::class, 'users'])->middleware('permission:users.manage');
    Route::get('/admin/audit', [AuditController::class, 'company'])->middleware('permission:audit.view');
    Route::get('/admin/roles', [RoleController::class, 'index'])->middleware(['permission:roles.manage', 'permission:users.manage']);
    Route::post('/admin/roles', [RoleController::class, 'save'])->middleware('permission:roles.manage');
    Route::put('/admin/roles/{role}', [RoleController::class, 'save'])->whereNumber('role')->middleware('permission:roles.manage');
    Route::put('/admin/members/{member}/roles', [RoleController::class, 'assign'])->whereNumber('member')->middleware(['permission:roles.manage', 'permission:users.manage']);
    Route::get('/collaboration/{type}/{id}', [AnnotationController::class, 'index'])->whereIn('type', ['documents', 'transactions', 'projects'])->whereNumber('id');
    Route::post('/collaboration/{type}/{id}', [AnnotationController::class, 'store'])->whereIn('type', ['documents', 'transactions', 'projects'])->whereNumber('id')->middleware('throttle:30,1');
    Route::patch('/collaboration/annotations/{annotation}', [AnnotationController::class, 'status'])->whereNumber('annotation');
    Route::post('/admin/users', [AdminController::class, 'user'])->middleware('permission:users.manage');
    Route::put('/admin/users/{u}/status', [AdminController::class, 'status'])->middleware('permission:users.manage');
    Route::put('/admin/users/{u}/two-factor-required', [TwoFactorController::class, 'updateUserRequirement'])->whereNumber('u')->middleware('permission:users.manage');
    Route::delete('/admin/users/{u}/two-factor', [TwoFactorController::class, 'adminResetUser'])->whereNumber('u')->middleware('permission:users.manage');
    Route::get('/help', [HelpController::class, 'index']);
    Route::get('/help/{topic}', [HelpController::class, 'show']);
    Route::patch('/profile/help-preferences', [HelpController::class, 'preferences']);
    Route::get('/admin/settings/documents', [DocumentSettingsController::class, 'index'])->middleware('permission:settings.manage');
    Route::put('/admin/settings/documents/company', [DocumentSettingsController::class, 'updateCompany'])->middleware('permission:settings.manage');
    Route::put('/admin/settings/documents/defaults', [DocumentSettingsController::class, 'updateDefaults'])->middleware('permission:settings.manage');
    Route::put('/admin/settings/documents/templates/{template}', [DocumentSettingsController::class, 'updateTemplate'])->middleware('permission:settings.manage');
    Route::post('/admin/settings/documents/templates', [DocumentSettingsController::class, 'storeTemplate'])->middleware('permission:settings.manage');
    Route::post('/admin/settings/documents/rates', [DocumentSettingsController::class, 'storeRate'])->middleware('permission:settings.manage');
    Route::put('/admin/settings/documents/currencies', [DocumentSettingsController::class, 'updateCurrencies'])->middleware('permission:settings.manage');
    Route::post('/admin/settings/documents/banks', [DocumentSettingsController::class, 'storeBank'])->middleware('permission:settings.manage');
    Route::put('/admin/settings/documents/banks/{bank}', [DocumentSettingsController::class, 'updateBank'])->middleware('permission:settings.manage');
    Route::post('/admin/settings/documents/signatories', [DocumentSettingsController::class, 'storeSignatory'])->middleware('permission:settings.manage');
    Route::post('/admin/settings/documents/signatories/{signatory}', [DocumentSettingsController::class, 'updateSignatory'])->middleware('permission:settings.manage');
    Route::put('/admin/settings/documents/signatories/{signatory}', [DocumentSettingsController::class, 'updateSignatory'])->middleware('permission:settings.manage');
    Route::get('/admin/settings/documents/signatories/{signatory}/signature', [DocumentSettingsController::class, 'signature']);
    Route::get('/admin/settings/documents/letterhead', [DocumentSettingsController::class, 'letterhead']);
    Route::post('/admin/settings/documents/letterhead', [DocumentSettingsController::class, 'uploadLetterhead'])->middleware('permission:settings.manage');
    Route::delete('/admin/settings/documents/letterhead', [DocumentSettingsController::class, 'removeLetterhead'])->middleware('permission:settings.manage');
    Route::put('/admin/settings/documents/numbering/{sequence}', [DocumentSettingsController::class, 'updateNumbering'])->middleware('permission:settings.manage');
    Route::get('/admin/settings/portability', [PortabilityController::class, 'index']);
    Route::post('/admin/settings/portability/exports', [PortabilityController::class, 'createExport'])->middleware('throttle:6,1');
    Route::get('/admin/settings/portability/exports/{artifact}/download', [PortabilityController::class, 'download'])->whereUuid('artifact')->middleware('audit.export:portability.zip');
    Route::post('/admin/settings/portability/inspections', [PortabilityController::class, 'inspect'])->middleware('throttle:6,1');
    Route::get('/admin/settings/portability/inspections/{artifact}', [PortabilityController::class, 'index'])->whereUuid('artifact');
    Route::get('/admin/settings/portability/inspections/{artifact}/report.json', [PortabilityController::class, 'report'])->whereUuid('artifact')->middleware('audit.export:portability.inspection');
    Route::post('/admin/settings/portability/inspections/{artifact}/plan', [PortabilityController::class, 'plan'])->whereUuid('artifact');
    Route::post('/admin/settings/portability/inspections/{artifact}/plan/check', [PortabilityController::class, 'check'])->whereUuid('artifact');
    Route::get('/admin/settings/portability/inspections/{artifact}/mapping', [RestoreExecutionController::class, 'rows'])->whereUuid('artifact');
    Route::put('/admin/settings/portability/inspections/{artifact}/mapping', [RestoreExecutionController::class, 'save'])->whereUuid('artifact');
    Route::post('/admin/settings/portability/inspections/{artifact}/execution-plan', [RestoreExecutionController::class, 'prepare'])->whereUuid('artifact')->middleware('throttle:10,1');
    Route::post('/admin/settings/portability/inspections/{artifact}/execute', [RestoreExecutionController::class, 'execute'])->whereUuid('artifact')->middleware('throttle:120,1');
    Route::get('/admin/settings/portability/inspections/{artifact}/import-report.json', [RestoreExecutionController::class, 'report'])->whereUuid('artifact')->middleware('audit.export:portability.import_report');
    Route::get('/admin/settings', [AdminController::class, 'settings'])->middleware('permission:settings.manage');
    Route::get('/admin/settings/integrations', [IntegrationKeyController::class, 'index'])->middleware('permission:settings.manage');
    Route::post('/admin/settings/integrations', [IntegrationKeyController::class, 'store'])->middleware(['permission:settings.manage', 'throttle:10,1']);
    Route::delete('/admin/settings/integrations/{key}', [IntegrationKeyController::class, 'destroy'])->whereNumber('key')->middleware('permission:settings.manage');
    Route::get('/admin/settings/integrations/webhooks', [IntegrationWebhookController::class, 'index'])->middleware('permission:settings.manage');
    Route::post('/admin/settings/integrations/webhooks', [IntegrationWebhookController::class, 'store'])->middleware(['permission:settings.manage', 'throttle:10,1']);
    Route::delete('/admin/settings/integrations/webhooks/{webhook}', [IntegrationWebhookController::class, 'destroy'])->whereNumber('webhook')->middleware('permission:settings.manage');
    Route::put('/admin/settings', [AdminController::class, 'save'])->middleware('permission:settings.manage');
    Route::post('/admin/settings/company-logo', [CompanyLogoController::class, 'store'])->middleware('permission:settings.manage');
    Route::delete('/admin/settings/company-logo', [CompanyLogoController::class, 'destroy'])->middleware('permission:settings.manage');
    Route::post('/admin/settings/portal-logo', [PortalBrandingController::class, 'storeLogo'])->middleware('permission:settings.manage');
    Route::delete('/admin/settings/portal-logo', [PortalBrandingController::class, 'destroyLogo'])->middleware('permission:settings.manage');
    Route::put('/admin/settings/portal-branding', [PortalBrandingController::class, 'update'])->middleware('permission:settings.manage');
    Route::put('/admin/settings/two-factor', [TwoFactorController::class, 'updatePolicy'])->middleware('permission:settings.manage');
    Route::put('/admin/settings/ocr', [AdminController::class, 'ocr'])->middleware('permission:settings.manage');
    Route::put('/admin/settings/ai', [AdminController::class, 'ai'])->middleware('permission:ai.manage');
    Route::put('/admin/settings/registration', [AdminController::class, 'registration'])->middleware('permission:auth.manage');
});
Route::middleware(['auth', 'auth.session', 'company'])->group(function () {
    Route::post('/accounting/fiscal-years/{year}/close', [FiscalYearController::class, 'close'])->middleware('permission:periods.lock');
    Route::get('/accounting/fiscal-years/{year}/close-report', [FiscalYearController::class, 'report'])->middleware(['permission:periods.manage', 'audit.export:fiscal_close.json']);
    Route::get('/reports/explain', LedgerEvidenceController::class)->middleware('permission:reports.view');
    Route::post('/accounting/fiscal-years', [FiscalYearController::class, 'store'])->middleware('permission:periods.manage');
    Route::put('/accounting/close/{period}/checklist', [AccountingController::class, 'checklist'])->middleware('permission:periods.manage');
    Route::post('/attachments/{type}/{id}', [AttachmentController::class, 'store'])->whereIn('type', ['documents', 'transactions', 'staff-expenses', 'procurement-quotes'])->whereNumber('id');
    Route::get('/attachments/{attachment}/download', [AttachmentController::class, 'download'])->whereNumber('attachment')->middleware('audit.export:attachment.download');
});
