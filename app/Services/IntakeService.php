<?php

namespace App\Services;

use App\Models\Account;
use App\Models\BusinessDocument;
use App\Models\Company;
use App\Models\Contact;
use App\Models\IntakeItem;
use App\Models\IntakeSource;
use App\Models\QuickTransaction;
use App\Models\User;
use DomainException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** Review queue owns extraction state, never ledger authority. Existing domain services own drafts/posting. */
class IntakeService
{
    public function capture(Company $company, User $actor, array $files, string $mode, array $clientOcr = []): string
    {
        abort_unless($actor->hasPermission($company->id, 'intake.create'), 403);
        validator(['files' => $files, 'mode' => $mode], ['files' => 'required|array|min:1|max:10', 'files.*' => 'required|file|max:10240|mimes:pdf,png,jpg,jpeg,webp,txt,csv,xlsx,xls,docx', 'mode' => 'required|in:expense,income,bill'])->validate();
        if (array_sum(array_map(fn ($file) => $file->getSize(), $files)) > 25 * 1024 * 1024) {
            throw new DomainException('Keep each batch within 25 MiB.');
        }
        $batch = (string) Str::uuid();
        $paths = [];
        $staged = [];
        $candidateCount = 0;
        $deadline = hrtime(true) / 1e9 + IntakeExtractor::NATIVE_SECONDS_PER_BATCH;
        $extractor = app(IntakeExtractor::class);
        $suggestion = app(ClassificationDefaults::class)->values($company->id)[$mode === 'income' ? 'income' : 'expense'];
        try {
            foreach (array_values($files) as $index => $file) {
                $extension = strtolower($file->getClientOriginalExtension());
                $path = $file->storeAs("companies/{$company->id}/intake", Str::uuid().'.'.$extension, 'local');
                if (! $path) {
                    throw new DomainException('Unable to retain this source.');
                }
                $paths[] = $path;
                $retained = Storage::disk('local')->path($path);
                $ocrPayload = isset($clientOcr[$index]) && is_array($clientOcr[$index]) ? $clientOcr[$index] : null;
                $result = $ocrPayload !== null
                    ? $extractor->extract($retained, $extension, $deadline, $ocrPayload)
                    : $extractor->extract($retained, $extension, $deadline);
                $candidateCount += count($result['items']);
                if ($candidateCount > 500) {
                    throw new DomainException('Split this capture into batches of at most 500 review candidates across all files.');
                }
                $name = mb_substr(preg_replace('/[\x00-\x1f\x7f]/u', '', basename(str_replace('\\', '/', $file->getClientOriginalName()))) ?: 'Source', 0, 200);
                $staged[] = ['items' => $result['items'], 'source' => ['batch_uuid' => $batch, 'company_id' => $company->id, 'created_by' => $actor->id,
                    'original_name' => $name, 'path' => $path, 'sha256' => hash_file('sha256', $retained), 'mime' => $file->getMimeType(),
                    'size' => $file->getSize(), 'method' => $result['method'], 'text_preview' => $result['text'], 'warnings' => $result['warnings']]];
            }
            DB::transaction(function () use ($company, $actor, $staged, $mode, $batch, $suggestion) {
                foreach ($staged as $entry) {
                    $source = IntakeSource::create($entry['source']);
                    foreach ($entry['items'] as $index => $fields) {
                        $typeAdvice = $fields['suggested_mode'] ?? '';
                        unset($fields['suggested_mode']);
                        $candidateWarnings = ['Account suggestion is a default, not an accounting decision.', 'Missing or ambiguous values must be corrected before creating a draft.'];
                        if (in_array($typeAdvice, ['income', 'expense'], true)) {
                            $candidateWarnings[] = "Source columns suggest {$typeAdvice}; selected purpose is {$mode}. Review and change the purpose if appropriate. Transfers and settlements must use their normal accounting workflows.";
                        }
                        $fields += ['category_account_id' => $suggestion, 'cash_account_id' => null, 'contact_id' => null, 'project_id' => null, 'tax_code_id' => null, 'exchange_rate' => $fields['currency'] === $company->base_currency ? '1' : ''];
                        IntakeItem::create(['company_id' => $company->id, 'source_id' => $source->id, 'row_number' => $index + 1, 'mode' => $mode, 'fields' => $fields, 'warnings' => $candidateWarnings, 'duplicates' => $this->duplicates($company->id, $source, $fields)] + IntakeFingerprint::keys($fields));
                    }
                }
                app(AuditService::class)->record('intake.captured', null, [], ['files' => count($staged), 'mode' => $mode], ['batch_uuid' => $batch], $company->id, $actor->id);
            });
        } catch (\Throwable $e) {
            foreach ($paths as $path) {
                Storage::disk('local')->delete($path);
            }throw $e;
        }

        return $batch;
    }

    public function duplicates(int $company, IntakeSource $source, array $fields, ?int $itemId = null): array
    {
        $signals = [];
        if (IntakeSource::where('company_id', $company)->where('id', '!=', $source->id)->where('sha256', $source->sha256)->exists()) {
            $signals[] = 'An identical source file is already in the inbox.';
        }
        if (DB::table('attachments')->where('company_id', $company)->where('sha256', $source->sha256)->exists()) {
            $signals[] = 'This source hash is already retained as business evidence.';
        }
        $reference = trim($fields['reference'] ?? '');
        if ($reference !== '') {
            if (BusinessDocument::where('company_id', $company)->where('type', 'bill')->where('reference', $reference)->exists() || QuickTransaction::where('company_id', $company)->where('reference', $reference)->exists()) {
                $signals[] = 'This supplier/document reference already occurs in business records.';
            }

        }
        $keys = IntakeFingerprint::keys($fields);
        foreach (['identity_sha256' => 'The same vendor and normalised reference occur in another review candidate.', 'amount_sha256' => 'The same vendor, date, currency and total occur in another review candidate.'] as $key => $message) {
            if ($keys[$key] && IntakeItem::where('company_id', $company)->where('id', '!=', $itemId ?? 0)->whereIn('status', ['review', 'draft_created'])->where($key, $keys[$key])->exists()) {
                $signals[] = $message;
            }
        }
        if (! empty($fields['date']) && ! empty($fields['total']) && ! empty($fields['currency'])) {
            try {
                $amount = Money::fromDecimal($fields['total']);
                if (BusinessDocument::where('company_id', $company)->where('type', 'bill')->whereDate('issue_date', $fields['date'])->where('currency', $fields['currency'])->where('total_minor', $amount)->exists()) {
                    $signals[] = 'A bill has the same date, currency and total. Compare its vendor and evidence.';
                }
            } catch (\Throwable) {
            }
        }

        return array_values(array_unique($signals));
    }

    public function save(IntakeItem $item, User $actor, array $input): IntakeItem
    {
        abort_unless($actor->hasPermission($item->company_id, 'intake.review'), 403);
        $data = validator($input, ['revision' => 'required|integer|min:1', 'included' => 'required|boolean', 'mode' => 'required|in:expense,income,bill', 'fields' => 'required|array:vendor,reference,date,due_date,currency,subtotal,tax,total,description,lines,category_account_id,cash_account_id,contact_id,project_id,tax_code_id,exchange_rate,quantity,unit_price',
            'fields.vendor' => 'nullable|string|max:255', 'fields.reference' => 'nullable|string|max:100', 'fields.date' => 'nullable|date_format:Y-m-d', 'fields.due_date' => 'nullable|date_format:Y-m-d', 'fields.currency' => 'nullable|string|size:3', 'fields.exchange_rate' => 'nullable|numeric|min:0.00000001',
            'fields.subtotal' => 'nullable|numeric|min:0', 'fields.tax' => 'nullable|numeric|min:0', 'fields.total' => 'nullable|numeric|min:0', 'fields.description' => 'nullable|string|max:255',
            'fields.lines' => 'required|array|max:100', 'fields.lines.*' => 'array:description,quantity,unit_price', 'fields.lines.*.description' => 'nullable|string|max:255', 'fields.lines.*.quantity' => 'nullable|numeric|min:0.0001', 'fields.lines.*.unit_price' => 'nullable|numeric|min:0',
            'fields.category_account_id' => 'nullable|integer', 'fields.cash_account_id' => 'nullable|integer', 'fields.contact_id' => 'nullable|integer', 'fields.project_id' => 'nullable|integer', 'fields.tax_code_id' => 'nullable|integer'])->validate();

        return DB::transaction(function () use ($item, $actor, $data) {
            $item = IntakeItem::where('company_id', $item->company_id)->lockForUpdate()->findOrFail($item->id);
            if ($item->status !== 'review' || $item->revision !== $data['revision']) {
                throw new DomainException('This candidate changed or has already been resolved. Reload before reviewing it.');
            }
            $item->update(['fields' => $data['fields'], 'mode' => $data['mode'], 'included' => $data['included'], 'duplicates' => $this->duplicates($item->company_id, $item->source, $data['fields'], $item->id), 'revision' => $item->revision + 1] + IntakeFingerprint::keys($data['fields']));
            app(AuditService::class)->record('intake.review_saved', $item, [], ['included' => $item->included, 'revision' => $item->revision], [], $item->company_id, $actor->id);

            return $item->fresh();
        });
    }

    public function approve(IntakeItem $item, User $actor, array $input): IntakeItem
    {
        abort_unless($actor->hasPermission($item->company_id, 'intake.review'), 403);
        $data = validator($input, ['revision' => 'required|integer|min:1', 'confirmed' => 'required|accepted', 'duplicate_confirmed' => 'sometimes|boolean', 'duplicate_reason' => 'nullable|string|max:500'])->validate();
        $newFiles = [];
        try {
            return DB::transaction(function () use ($item, $actor, $data, &$newFiles) {
                Company::whereKey($item->company_id)->lockForUpdate()->firstOrFail();
                $item = IntakeItem::where('company_id', $item->company_id)->lockForUpdate()->findOrFail($item->id);
                abort_unless($item->mode === 'bill'
                    ? $actor->hasPermission($item->company_id, 'documents.create')
                    : $actor->hasPermission($item->company_id, 'transactions.prepare'), 403);
                if ($item->status === 'draft_created') {
                    return $item;
                }
                if ($item->status !== 'review' || ! $item->included || $item->revision !== $data['revision']) {
                    throw new DomainException('Only the current included review candidate can create a draft. Reload and review.');
                }
                $f = $item->fields;
                validator($f, ['vendor' => 'required|string|max:255', 'date' => 'required|date_format:Y-m-d', 'due_date' => 'nullable|date_format:Y-m-d|after_or_equal:date', 'currency' => 'required|string|size:3', 'exchange_rate' => 'required|numeric|min:0.00000001', 'category_account_id' => 'required|integer', 'cash_account_id' => $item->mode !== 'bill' ? 'required|integer' : 'nullable|integer', 'subtotal' => 'required|numeric|min:.01', 'tax' => 'nullable|numeric|min:0', 'total' => 'required|numeric|min:.01', 'description' => 'required|string|max:255', 'lines' => 'required|array|min:1|max:100', 'lines.*.description' => 'required|string|max:255', 'lines.*.quantity' => 'required|numeric|min:0.0001', 'lines.*.unit_price' => 'required|numeric|min:0'])->validate();
                $source = $item->source;
                $path = $this->sourcePath($source);
                $duplicates = $this->duplicates($item->company_id, $source, $f, $item->id);
                if ($duplicates && (empty($data['duplicate_confirmed']) || mb_strlen(trim($data['duplicate_reason'] ?? '')) < 8)) {
                    throw new DomainException('Suspected duplicates require explicit confirmation and a reason of at least eight characters. Compare the source before proceeding.');
                }
                if (! empty($f['contact_id'])) {
                    Contact::where('company_id', $item->company_id)->whereIn('type', $item->mode === 'income' ? ['customer', 'both'] : ['supplier', 'both'])->findOrFail($f['contact_id']);
                }
                $category = Account::where('company_id', $item->company_id)->where('active', true)->whereIn('type', $item->mode === 'income' ? ['income', 'other_income'] : ['expense', 'cost_of_sales'])->findOrFail($f['category_account_id']);
                $lines = array_map(fn ($line) => ['description' => $line['description'], 'quantity' => $line['quantity'], 'unit_price_minor' => Money::fromDecimal($line['unit_price']), 'account_id' => $category->id, 'tax_code_id' => $f['tax_code_id'] ?? null], $f['lines']);
                $calculated = app(DocumentService::class)->calculate($item->company_id, $item->mode === 'income' ? 'invoice' : 'bill', $lines, $f['date']);
                foreach (['subtotal', 'tax', 'total'] as $field) {
                    if ($calculated[$field.'_minor'] !== Money::fromDecimal($f[$field] ?: '0')) {
                        throw new DomainException('Reviewed line amounts and selected TaxCode must reconcile exactly to source subtotal, tax and total. Correct the review before creating a draft.');
                    }
                }
                if ($item->mode === 'bill') {
                    $target = app(DocumentService::class)->create($item->company_id, ['type' => 'bill', 'issue_date' => $f['date'], 'due_date' => $f['due_date'] ?: null, 'currency' => $f['currency'], 'exchange_rate' => $f['exchange_rate'], 'contact_id' => $f['contact_id'] ?? null, 'contact_mode' => empty($f['contact_id']) ? 'manual' : 'existing', 'customer' => ['name' => $f['vendor']], 'project_id' => $f['project_id'] ?? null, 'reference' => $f['reference'] ?? null, 'lines' => $lines], $actor->id);
                    $type = 'documents';
                } else {
                    $target = app(QuickTransactionService::class)->createDraft($item->company_id, ['type' => $item->mode === 'income' ? 'income' : 'expense', 'transaction_date' => $f['date'], 'currency' => $f['currency'], 'exchange_rate' => $f['exchange_rate'], 'cash_account_id' => $f['cash_account_id'], 'category_account_id' => $category->id, 'tax_code_id' => $f['tax_code_id'] ?? null, 'contact_id' => $f['contact_id'] ?? null, 'project_id' => $f['project_id'] ?? null, 'subtotal_minor' => $calculated['subtotal_minor'], 'description' => $f['description'], 'reference' => $f['reference'] ?? null], $actor->id, fromIntake: true);
                    $type = 'transactions';
                    if ($target->total_minor !== $calculated['total_minor'] || $target->tax_minor !== $calculated['tax_minor']) {
                        throw new DomainException('Per-line VAT differs from transaction-level VAT rounding. Use a vendor bill draft to retain the reviewed item-level amounts.');
                    }$target->update(['metadata' => ['intake_item' => $item->id, 'reviewed_vendor' => $f['vendor'], 'source_sha256' => $source->sha256]]);
                }
                $file = new UploadedFile($path, $source->original_name, $source->mime, null, true);
                $attachment = app(AttachmentService::class)->store($item->company_id, $target, $file, $actor->id);
                $newFiles[] = $attachment->path;
                $item->update(['status' => 'draft_created', 'target_type' => $type, 'target_id' => $target->id, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'duplicates' => $duplicates, 'revision' => $item->revision + 1]);
                app(AuditService::class)->record('intake.draft_created', $item, [], ['target_type' => $type, 'target_id' => $target->id, 'source_sha256' => $source->sha256, 'duplicate_reason' => $data['duplicate_reason'] ?? null], [], $item->company_id, $actor->id);

                return $item;
            });
        } catch (\Throwable $e) {
            foreach ($newFiles as $path) {
                Storage::disk('local')->delete($path);
            }throw $e;
        }
    }

    public function reject(IntakeItem $item, User $actor, string $reason): void
    {
        abort_unless($actor->hasPermission($item->company_id, 'intake.review'), 403);
        if (mb_strlen(trim($reason)) < 5 || mb_strlen($reason) > 500) {
            throw new DomainException('Explain the rejection in 5–500 characters.');
        }
        DB::transaction(function () use ($item, $actor, $reason) {
            $item = IntakeItem::lockForUpdate()->findOrFail($item->id);
            if ($item->status !== 'review') {
                throw new DomainException('Only unresolved candidates can be rejected.');
            }$item->update(['status' => 'rejected', 'included' => false, 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'revision' => $item->revision + 1]);
            app(AuditService::class)->record('intake.rejected', $item, [], ['reason' => $reason], [], $item->company_id, $actor->id);
        });
    }

    public function sourcePath(IntakeSource $source): string
    {
        $path = Storage::disk('local')->path($source->path);
        $root = realpath(Storage::disk('local')->path("companies/{$source->company_id}/intake"));
        $real = realpath($path);
        if (! $root || ! $real || is_link($path) || ! str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $root).'/') || ! hash_equals($source->sha256, hash_file('sha256', $real))) {
            throw new DomainException('Source evidence is missing or changed. Preserve it and upload a verified replacement.');
        }

        return $real;
    }
}
