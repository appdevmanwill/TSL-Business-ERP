<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AuditEvent;
use App\Models\Company;
use App\Models\Contact;
use App\Models\IntakeItem;
use App\Models\IntakeSource;
use App\Models\Project;
use App\Models\QuickTransaction;
use App\Models\TaxCode;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

class QuickTransactionService
{
    public function __construct(private SequenceService $seq, private JournalService $journals, private FinanceReviewSettings $reviewSettings) {}

    public function requiresReview(int $companyId, bool $lock = false): bool
    {
        return $this->reviewSettings->enabled($companyId, FinanceReviewSettings::QUICK_TRANSACTIONS, $lock);
    }

    public function post(int $companyId, array $data, ?int $userId = null): QuickTransaction
    {
        return $this->record($companyId, $data, $userId);
    }

    public function createDraft(int $companyId, array $data, ?int $userId = null, bool $fromIntake = false): QuickTransaction
    {
        return $this->record($companyId, $data, $userId, draftOnly: true, fromIntake: $fromIntake);
    }

    public function reviewBlocker(QuickTransaction $draft, int $actorId, bool $lock = false): ?string
    {
        if (! $draft->created_by) {
            return 'This draft has no recorded preparer. Ask Finance to prepare a replacement before posting.';
        }
        if ((int) $draft->created_by === $actorId) {
            return 'Ask a colleague who did not prepare this draft to review and post it.';
        }
        $evidence = $draft->attachments()->where('company_id', $draft->company_id)->where('uploaded_by', $actorId);
        if (($lock ? $evidence->sharedLock() : $evidence)->first(['id'])) {
            return 'Ask a colleague who did not supply this draft’s evidence to review and post it.';
        }

        $audit = AuditEvent::where('company_id', $draft->company_id);
        $intakeId = $draft->metadata['intake_item'] ?? null;
        if ($intakeId) {
            $itemQuery = IntakeItem::where('company_id', $draft->company_id)->where('target_type', 'transactions')->where('target_id', $draft->id);
            $item = ($lock ? $itemQuery->sharedLock() : $itemQuery)->find($intakeId);
            if (! $item || ! $item->reviewed_by) {
                return 'Review Inbox attribution is missing. Ask Finance to check the source before posting.';
            }
            $sourceQuery = IntakeSource::where('company_id', $draft->company_id)->whereKey($item->source_id);
            $uploader = ($lock ? $sourceQuery->sharedLock() : $sourceQuery)->value('created_by');
            if (! $uploader) {
                return 'Review Inbox attribution is missing. Ask Finance to check the source before posting.';
            }
            $edits = $audit->where('event', 'intake.review_saved')
                ->where('auditable_type', IntakeItem::class)->where('auditable_id', $item->id)->where('user_id', $actorId);
            if ((int) $uploader === $actorId || (int) $item->reviewed_by === $actorId || ($lock ? $edits->sharedLock() : $edits)->first(['id'])) {
                return 'Ask a colleague who did not prepare the Review Inbox item to review and post it.';
            }
        } else {
            $creation = $audit->where('event', 'transaction.draft_created')
                ->where('auditable_type', QuickTransaction::class)->where('auditable_id', $draft->id)
                ->where('user_id', $draft->created_by);
            $origin = ($lock ? $creation->sharedLock() : $creation)->first(['after']);
            if (($origin?->after['source'] ?? null) !== 'manual') {
                return 'This draft has no verified preparation history. Ask Finance to prepare a replacement before posting.';
            }
        }

        return null;
    }

    public function postDraft(QuickTransaction $draft, int $userId, string $expectedRevision, array $budgetConfirmation = []): QuickTransaction
    {
        return DB::transaction(function () use ($draft, $userId, $expectedRevision, $budgetConfirmation) {
            if ($draft->type === 'expense') {
                AnnualFinancialBudget::lockCompany($draft->company_id);
            }
            $draft = QuickTransaction::where('company_id', $draft->company_id)->lockForUpdate()->findOrFail($draft->id);
            if ($draft->status !== 'draft') {
                throw new DomainException('Only a pending transaction draft can be posted.');
            }
            if (! hash_equals($draft->revision(lockEvidence: true), $expectedRevision)) {
                throw new DomainException('This draft changed. Reload and review it.');
            }
            $reviewRequired = $this->requiresReview($draft->company_id, lock: true);
            if ($reviewRequired) {
                abort_unless(User::find($userId)?->hasPermission($draft->company_id, 'transactions.post'), 403);
                $blocker = $this->reviewBlocker($draft, $userId, lock: true);
                abort_if($blocker !== null, 403, $blocker ?? 'Independent review is required.');
            }

            $posted = $this->record($draft->company_id, $draft->getAttributes() + $budgetConfirmation, $userId, draft: $draft);
            if ($reviewRequired) {
                app(AuditService::class)->record('transaction.independently_reviewed', $posted, ['status' => 'draft'],
                    ['status' => 'posted', 'prepared_by' => $draft->created_by, 'review_sha256' => $expectedRevision], [], $draft->company_id, $userId);
            }

            return $posted;
        });
    }

    private function record(int $companyId, array $data, ?int $userId, bool $draftOnly = false, ?QuickTransaction $draft = null, bool $fromIntake = false): QuickTransaction
    {
        return DB::transaction(function () use ($companyId, $data, $userId, $draftOnly, $draft, $fromIntake) {
            $annual = app(AnnualBudgetControl::class);
            $spending = ! $draftOnly && ($data['type'] ?? null) === 'expense';
            $company = $spending && ! $draft ? AnnualFinancialBudget::lockCompany($companyId) : Company::findOrFail($companyId);
            if (! $draftOnly && ! $draft && $this->requiresReview($companyId, lock: true)) {
                throw new DomainException('Save this transaction for review. An independent reviewer must post it.');
            }
            if (! in_array($data['currency'], app(DocumentSettingsService::class)->enabledCurrencies($companyId), true)) {
                throw new DomainException('Enable this currency in Currency & Exchange Rates before creating a new transaction.');
            }
            Money::assertCurrencyRate($company->base_currency, $data['currency'], $data['exchange_rate'] ?? '1');
            if (! in_array($data['type'] ?? '', ['income', 'expense'], true) || ! is_int($data['subtotal_minor'] ?? null) || $data['subtotal_minor'] <= 0 || $data['subtotal_minor'] > Money::MAX_MINOR) {
                throw new DomainException('A quick transaction requires a positive amount and an income or expense type.');
            }
            if (! empty($data['contact_id'])) {
                Contact::where('company_id', $companyId)->findOrFail($data['contact_id']);
            }
            if (! empty($data['project_id'])) {
                $project = ! $draftOnly && $data['type'] === 'expense'
                    ? app(ProjectPurchaseBudget::class)->lockProject($companyId, $data['project_id'])
                    : Project::where('company_id', $companyId)->findOrFail($data['project_id']);
                if (in_array($project->status, ['archived', 'cancelled'], true)) {
                    throw new DomainException('Reactivate the project before recording new income or costs against it.');
                }
            }
            $cash = Account::where('company_id', $companyId)->where('active', true)->findOrFail($data['cash_account_id']);
            $category = Account::where('company_id', $companyId)->where('active', true)->findOrFail($data['category_account_id']);
            if ($cash->type !== 'asset' || ! in_array($cash->subtype, ['cash', 'bank'], true)) {
                throw new DomainException('An active cash or bank asset account is required.');
            }
            $categoryTypes = $data['type'] === 'income' ? ['income', 'other_income'] : ['expense', 'cost_of_sales'];
            if (! in_array($category->type, $categoryTypes, true)) {
                throw new DomainException('The category account does not match the transaction type.');
            }
            $classification = app(FinancialDimensions::class);
            $dimensions = $classification->forDraft($companyId, $data, $draft);
            if (! $draftOnly && ($data['type'] === 'expense' || ! empty($data['project_id']))) {
                $classification->assertRequired($companyId, $data['project_id'] ?? null, $dimensions['cost_code_id'], $category->type === 'cost_of_sales');
            }
            if (! $draftOnly && $data['type'] === 'income' && ! empty($data['project_id'])) {
                app(ContractAccounting::class)->assertQuickIncomeAllowed($companyId, (int) $data['project_id'], $data['transaction_date']);
            }
            $tax = 0;
            $taxCode = null;
            if (! empty($data['tax_code_id'])) {
                $taxCode = TaxCode::where('company_id', $companyId)->where('active', true)->findOrFail($data['tax_code_id']);
                app(TaxCodeService::class)->assertUsable($taxCode, substr((string) $data['transaction_date'], 0, 10), $data['type']);
                if (Money::fromDecimal($taxCode->rate, 6) < 0 || Money::fromDecimal($taxCode->rate, 6) > 1000000) {
                    throw new DomainException('Tax rate must be between zero and one.');
                }
                $tax = Money::multiply($data['subtotal_minor'], (string) $taxCode->rate);
            }
            $total = $data['subtotal_minor'] + $tax;
            if ($total > Money::MAX_MINOR) {
                throw new DomainException('Transaction total exceeds the supported monetary range.');
            }
            if ($draft && ($draft->tax_minor !== $tax || $draft->total_minor !== $total)) {
                throw new DomainException('Tax configuration changed since the draft was prepared. Review a replacement draft before posting.');
            }
            $attributes = $dimensions + [
                'company_id' => $companyId,
                'contact_id' => $data['contact_id'] ?? null,
                'project_id' => $data['project_id'] ?? null,
                'cash_account_id' => $cash->id,
                'category_account_id' => $category->id,
                'tax_code_id' => $taxCode?->id,
                'transaction_no' => $draft?->transaction_no ?? $this->seq->next($companyId, 'transaction', 'TXN-'),
                'type' => $data['type'],
                'transaction_date' => $data['transaction_date'],
                'currency' => $data['currency'],
                'exchange_rate' => $data['exchange_rate'] ?? '1',
                'subtotal_minor' => $data['subtotal_minor'],
                'tax_minor' => $tax,
                'total_minor' => $total,
                'description' => $data['description'],
                'reference' => $data['reference'] ?? null,
                'status' => $draftOnly ? 'draft' : 'posted',
                'created_by' => $draft?->created_by ?? $userId,
                'posted_at' => $draftOnly ? null : now(),
            ];
            if ($draft) {
                $draft->update($attributes);
                $transaction = $draft;
            } else {
                $transaction = QuickTransaction::create($attributes);
            }
            if ($draftOnly) {
                app(AuditService::class)->record('transaction.draft_created', $transaction, [], ['source' => $fromIntake ? 'reviewed_intake' : 'manual'], [], $companyId, $userId);

                return $transaction;
            }
            $baseTotal = Money::baseAmount($total, $transaction->exchange_rate);
            $baseTax = Money::baseAmount($tax, $transaction->exchange_rate);
            $baseSubtotal = $baseTotal - $baseTax;
            $income = $transaction->type === 'income';
            $lines = [];
            if ($baseTotal > 0) {
                $lines[] = ['account_id' => $cash->id, 'debit_minor' => $income ? $baseTotal : 0, 'credit_minor' => $income ? 0 : $baseTotal];
            }
            if ($baseSubtotal > 0) {
                $lines[] = ['account_id' => $category->id, 'debit_minor' => $income ? 0 : $baseSubtotal, 'credit_minor' => $income ? $baseSubtotal : 0] + $dimensions;
            }
            if ($baseTax > 0) {
                $taxAccountId = $income ? $taxCode->output_account_id : $taxCode->input_account_id;
                $taxAccount = Account::where('company_id', $companyId)->where('active', true)->findOrFail($taxAccountId);
                $lines[] = ['account_id' => $taxAccount->id, 'debit_minor' => $income ? 0 : $baseTax, 'credit_minor' => $income ? $baseTax : 0];
            }
            if ($spending) {
                $annual->authorizePosting($company, $transaction, $transaction->transaction_date->toDateString(), $lines, $userId,
                    (bool) ($data['budget_acknowledged'] ?? false), $data['budget_reason'] ?? null);
            }
            $this->journals->post($companyId, $transaction->transaction_date->toDateString(), 'Quick '.$transaction->type.' '.$transaction->transaction_no, $lines, 'quick_transaction', $transaction->id, $userId,
                bankMovements: [$cash->id => ['currency' => $transaction->currency, 'amount_minor' => $income ? $total : -$total]]);

            app(AuditService::class)->record('transaction.posted', $transaction, [], ['transaction_no' => $transaction->transaction_no, 'source' => isset($draft?->metadata['intake_item']) ? 'reviewed_intake' : 'manual'], [], $companyId, $userId);

            return $transaction;
        });
    }
}
