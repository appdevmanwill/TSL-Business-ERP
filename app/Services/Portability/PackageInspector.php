<?php

namespace App\Services\Portability;

use DateTimeImmutable;
use DomainException;
use Generator;
use JsonException;
use Throwable;
use ZipArchive;

/** Data-only, bounded ZIP inspection. This class never extracts files or writes business records. */
final class PackageInspector
{
    private const MANIFEST_KEYS = ['format', 'schema_version', 'export_version', 'package_id', 'generated_at',
        'application', 'source_company', 'scope', 'subject_actor_ref', 'sections', 'counts', 'files',
        'excluded_sections', 'accounting_policy'];

    private const DEFAULTS = ['max_files' => 1000, 'max_expanded_bytes' => 104857600, 'max_file_bytes' => 20971520,
        'max_record_bytes' => 8388608, 'max_records' => 20000, 'max_archive_bytes' => 26214400,
        'max_ratio' => 200, 'max_seconds' => 30];

    private const MIME_TYPES = [
        'pdf' => ['application/pdf'], 'png' => ['image/png'], 'jpg' => ['image/jpeg'], 'webp' => ['image/webp'],
        'txt' => ['text/plain'], 'csv' => ['text/plain', 'text/csv', 'application/csv'],
        'xls' => ['application/vnd.ms-excel', 'application/x-ole-storage', 'application/CDFV2'],
        'xlsx' => ['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip'],
        'docx' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
    ];

    /** @return array{manifest: array, counts: array, attachment_inventory: array, warnings: array} */
    public function inspect(string $path): array
    {
        $started = microtime(true);
        $zip = $this->open($path);
        try {
            $entries = $this->entries($zip, $started);
            if (! isset($entries['manifest.json'])) {
                $this->fail('The backup is missing manifest.json.');
            }
            if ($entries['manifest.json']['size'] > 1048576) {
                $this->fail('The backup manifest exceeds 1 MiB.');
            }
            $expanded = 0;
            $manifestBytes = '';
            $this->stream($zip, $entries['manifest.json'], function (string $chunk) use (&$manifestBytes): void {
                $manifestBytes .= $chunk;
            }, $expanded, $started);
            $manifest = $this->decode($manifestBytes, 'manifest');
            $files = $this->manifest($manifest, $entries);
            $schemas = PortableSchema::entities();
            $references = [];
            $counts = array_fill_keys($manifest['sections'], 0);
            $records = 0;
            foreach ($files as $name => $descriptor) {
                if ($descriptor['kind'] === 'records') {
                    $entity = $descriptor['entity'];
                    $this->recordStream($zip, $entries[$name], $descriptor, function (array $row) use ($entity, $manifest, &$references, &$counts, &$records): void {
                        $this->record($entity, $row, $manifest['source_company']['ref']);
                        if ($entity === 'companies' && (($row['name'] ?? null) !== $manifest['source_company']['name']
                            || ($row['base_currency'] ?? null) !== $manifest['source_company']['base_currency'])) {
                            $this->fail('The source company record does not match its manifest descriptor.');
                        }
                        if (isset($references[$row['ref']])) {
                            $this->fail('The backup contains a duplicate portable record reference.');
                        }
                        $references[$row['ref']] = true;
                        $counts[$entity]++;
                        if (++$records > $this->limit('max_records')) {
                            $this->fail('The backup exceeds the supported record count.');
                        }
                    }, $expanded, $started);
                    if ($counts[$entity] !== $descriptor['records'] || $counts[$entity] !== $manifest['counts'][$entity]) {
                        $this->fail('The backup record counts do not match the manifest.');
                    }
                } else {
                    $prefix = '';
                    $this->stream($zip, $entries[$name], function (string $chunk) use (&$prefix): void {
                        if (strlen($prefix) < 1048576) {
                            $prefix .= substr($chunk, 0, 1048576 - strlen($prefix));
                        }
                    }, $expanded, $started, $descriptor);
                    $this->binaryType($descriptor, $prefix);
                }
            }
            if (($counts['companies'] ?? 0) !== 1 || ! isset($references[$manifest['source_company']['ref']])) {
                $this->fail('The backup must contain exactly one matching source company record.');
            }

            // A second bounded pass checks forward references without retaining large record bodies or edge lists.
            $graphBytes = 0;
            foreach ($files as $name => $descriptor) {
                if ($descriptor['kind'] !== 'records') {
                    $target = $descriptor['record_ref'] ?? null;
                    if ($target !== null && $target !== $manifest['source_company']['ref'] && ! isset($references[$target])) {
                        $this->fail('An attachment or branding file refers to a missing record.');
                    }

                    continue;
                }
                $entity = $descriptor['entity'];
                $this->recordStream($zip, $entries[$name], $descriptor, function (array $row) use ($schemas, $entity, $references, $manifest): void {
                    foreach ($schemas[$entity]['refs'] as $field => $target) {
                        if (! array_key_exists($field, $row) || $row[$field] === null) {
                            continue;
                        }
                        if (! $this->reference($row[$field], $target) || ! isset($references[$row[$field]])) {
                            $this->fail('A record has an unresolved or incorrectly typed portable reference: '.$entity.'.'.$field.'.');
                        }
                    }
                    $this->dynamicReferences($entity, $row, $references, $manifest['schema_version']);
                }, $graphBytes, $started);
            }
            if ($manifest['subject_actor_ref'] !== null && ! isset($references[$manifest['subject_actor_ref']])) {
                $this->fail('The selected export actor is missing from the backup.');
            }
            $this->clock($started);

            return ['manifest' => $manifest, 'counts' => $counts,
                'attachment_inventory' => array_values(array_filter($files, fn (array $file): bool => $file['kind'] !== 'records')),
                'warnings' => ['Checksums verify package integrity; they do not authenticate its author.',
                    'Inspection does not import records, grant permissions or post accounting entries.']];
        } catch (DomainException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new DomainException('The backup could not be inspected safely. Check the ZIP format and supported limits.', previous: $exception);
        } finally {
            $zip->close();
        }
    }

    /** Revalidates the package before yielding any records; callers never receive a partially validated archive. */
    public function rows(string $path, array $manifest): Generator
    {
        $inspection = $this->inspect($path);
        if ($inspection['manifest'] !== $manifest) {
            $this->fail('The backup manifest changed. Inspect the package again.');
        }
        $started = microtime(true);
        $zip = $this->open($path);
        try {
            $entries = $this->entries($zip, $started);
            foreach ($manifest['files'] as $file) {
                if ($file['kind'] !== 'records') {
                    continue;
                }
                $entry = $entries[$file['path']] ?? null;
                if (! $entry) {
                    $this->fail('The backup changed. Inspect the package again.');
                }
                $stream = @$zip->getStreamIndex($entry['index']);
                if (! is_resource($stream)) {
                    $this->fail('A backup record file could not be opened.');
                }
                try {
                    $bytes = $count = 0;
                    $hash = hash_init('sha256');
                    while (($line = fgets($stream, $this->limit('max_record_bytes') + 2)) !== false) {
                        $this->clock($started);
                        $bytes += strlen($line);
                        if ($bytes > $file['bytes'] || strlen(rtrim($line, "\r\n")) > $this->limit('max_record_bytes')) {
                            $this->fail('A backup record exceeds the supported size.');
                        }
                        hash_update($hash, $line);
                        if (trim($line) === '') {
                            $this->fail('A backup record file contains an empty line.');
                        }
                        $row = $this->decode($line, 'record');
                        $this->record($file['entity'], $row, $manifest['source_company']['ref']);
                        $count++;
                        yield ['entity' => $file['entity'], 'record' => $row];
                    }
                    if (! feof($stream) || $bytes !== $file['bytes'] || $count !== $file['records'] || ! hash_equals($file['sha256'], hash_final($hash))) {
                        $this->fail('The backup changed while records were being read. Inspect it again.');
                    }
                } finally {
                    fclose($stream);
                }
            }
        } finally {
            $zip->close();
        }
    }

    private function open(string $path): ZipArchive
    {
        clearstatcache(true, $path);
        if (! is_file($path) || is_link($path) || ! is_readable($path) || filesize($path) > $this->limit('max_archive_bytes')) {
            $this->fail('Use a readable ZIP backup within the supported upload size.');
        }
        $zip = new ZipArchive;
        if (@$zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            $this->fail('The backup is not a valid, consistent ZIP archive.');
        }

        return $zip;
    }

    private function entries(ZipArchive $zip, float $started): array
    {
        if ($zip->numFiles < 1 || $zip->numFiles > $this->limit('max_files')) {
            $this->fail('The backup contains an unsupported number of files.');
        }
        $entries = $folded = [];
        $expanded = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $this->clock($started);
            $entry = $zip->statIndex($index);
            if (! is_array($entry) || ! is_string($entry['name'] ?? null)) {
                $this->fail('The backup contains an unreadable ZIP entry.');
            }
            $name = $entry['name'];
            if (! preg_match('#\A(?:manifest\.json|records/[a-z][a-z0-9_]{0,63}\.jsonl|files/[a-fA-F0-9-]{36}\.(?:pdf|png|jpg|webp|txt|csv|xlsx|xls|docx))\z#D', $name)
                || str_contains($name, '..') || str_contains($name, '\\')) {
                $this->fail('The backup contains an unsafe or unsupported file path.');
            }
            if (isset($folded[strtolower($name)])) {
                $this->fail('The backup contains duplicate or case-colliding file paths.');
            }
            $folded[strtolower($name)] = true;
            $system = $attributes = 0;
            if (! $zip->getExternalAttributesIndex($index, $system, $attributes)) {
                $this->fail('The backup file attributes could not be verified.');
            }
            $type = ($attributes >> 16) & 0170000;
            if (($type !== 0 && $type !== 0100000) || ($attributes & 0x10) !== 0) {
                $this->fail('The backup contains a directory, symlink or special file.');
            }
            if (($entry['encryption_method'] ?? 0) !== 0 || ! in_array($entry['comp_method'] ?? null, [ZipArchive::CM_STORE, ZipArchive::CM_DEFLATE], true)) {
                $this->fail('Encrypted backups or unsupported ZIP compression are not supported.');
            }
            foreach (['size', 'comp_size', 'crc'] as $key) {
                if (! is_int($entry[$key] ?? null) || $entry[$key] < 0) {
                    $this->fail('The backup contains invalid file sizes or checksums.');
                }
            }
            $expanded += $entry['size'];
            if ($entry['size'] > $this->limit('max_file_bytes') || $expanded > $this->limit('max_expanded_bytes')) {
                $this->fail('The expanded backup exceeds the supported file or package size.');
            }
            if ($this->limit('max_ratio') < $entry['size'] / max(1, $entry['comp_size'])) {
                $this->fail('The backup compression ratio exceeds the supported safety limit.');
            }
            $entries[$name] = $entry + ['index' => $index];
        }

        return $entries;
    }

    private function manifest(array $manifest, array $entries): array
    {
        $this->keys($manifest, self::MANIFEST_KEYS, 'manifest');
        if ($manifest['format'] !== 'tsl-business-portability' || ! in_array($manifest['schema_version'], [1, 2], true) || $manifest['export_version'] !== 1) {
            $this->fail('This backup format or version is not supported.');
        }
        if (! $this->uuid($manifest['package_id']) || ! is_string($manifest['generated_at'])
            || ! preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})\z/D', $manifest['generated_at'])) {
            $this->fail('The backup package identifier or generated timestamp is invalid.');
        }
        try {
            new DateTimeImmutable($manifest['generated_at']);
            $dateErrors = DateTimeImmutable::getLastErrors();
            if ($dateErrors !== false && ($dateErrors['warning_count'] > 0 || $dateErrors['error_count'] > 0)) {
                $this->fail('The backup generated timestamp is invalid.');
            }
        } catch (Throwable) {
            $this->fail('The backup generated timestamp is invalid.');
        }
        if (! is_array($manifest['application']) || ! is_array($manifest['source_company'])) {
            $this->fail('The backup application or source company descriptor is invalid.');
        }
        $this->keys($manifest['application'], ['version', 'revision'], 'application descriptor');
        $this->keys($manifest['source_company'], ['ref', 'name', 'base_currency'], 'source company descriptor');
        if (! $this->text($manifest['application']['version'], 100) || ($manifest['application']['revision'] !== null && ! $this->text($manifest['application']['revision'], 100))
            || ! $this->reference($manifest['source_company']['ref'], 'companies') || ! $this->text($manifest['source_company']['name'], 255)
            || ! is_string($manifest['source_company']['base_currency']) || ! preg_match('/\A[A-Z]{3}\z/D', $manifest['source_company']['base_currency'])) {
            $this->fail('The backup application or source company descriptor is invalid.');
        }
        if (! in_array($manifest['scope'], ['company', 'own', 'user'], true)
            || ($manifest['scope'] === 'company' && $manifest['subject_actor_ref'] !== null)
            || ($manifest['scope'] !== 'company' && ! $this->reference($manifest['subject_actor_ref'], 'actors'))) {
            $this->fail('The backup export scope or selected actor is invalid.');
        }
        if ($manifest['accounting_policy'] !== 'history-only; no posting authority') {
            $this->fail('The backup does not declare the supported history-only accounting policy.');
        }
        $schemas = PortableSchema::entities();
        if (! is_array($manifest['sections']) || ! array_is_list($manifest['sections']) || count($manifest['sections']) > count($schemas)
            || ! is_array($manifest['counts']) || ! is_array($manifest['files']) || ! array_is_list($manifest['files'])) {
            $this->fail('The backup sections, counts or file inventory are invalid.');
        }
        $sections = [];
        $total = 0;
        foreach ($manifest['sections'] as $entity) {
            if (! is_string($entity) || ! isset($schemas[$entity]) || isset($sections[$entity])
                || ! array_key_exists($entity, $manifest['counts']) || ! is_int($manifest['counts'][$entity]) || $manifest['counts'][$entity] < 0) {
                $this->fail('The backup contains unsupported sections or invalid record counts.');
            }
            $sections[$entity] = true;
            $total += $manifest['counts'][$entity];
            if ($total > $this->limit('max_records')) {
                $this->fail('The backup exceeds the supported record count.');
            }
        }
        if (array_diff(array_keys($manifest['counts']), array_keys($sections)) || count($manifest['counts']) !== count($sections)) {
            $this->fail('The backup counts do not match its included sections.');
        }
        if (! is_array($manifest['excluded_sections']) || ! array_is_list($manifest['excluded_sections']) || count($manifest['excluded_sections']) > 100) {
            $this->fail('The backup excluded-section inventory is invalid.');
        }
        foreach ($manifest['excluded_sections'] as $excluded) {
            if (! $this->text($excluded, 2000)) {
                $this->fail('The backup excluded-section description is invalid.');
            }
        }
        if (count($manifest['files']) !== count($entries) - 1) {
            $this->fail('The backup file inventory does not match its ZIP contents.');
        }
        $files = $recordFiles = [];
        foreach ($manifest['files'] as $file) {
            if (! is_array($file) || ! is_string($file['path'] ?? null) || ! is_string($file['kind'] ?? null)) {
                $this->fail('The backup contains an invalid file descriptor.');
            }
            $required = ['path', 'kind', 'bytes', 'sha256'];
            if ($file['kind'] === 'records') {
                $required = [...$required, 'entity', 'records'];
                $optional = [];
            } elseif (in_array($file['kind'], ['attachment', 'branding'], true)) {
                $required[] = 'mime_type';
                $optional = ['record_ref', 'role'];
            } else {
                $this->fail('The backup contains an unsupported file kind.');
            }
            $this->keys($file, $required, 'file descriptor', $optional);
            $name = $file['path'];
            if ($name === 'manifest.json' || isset($files[$name]) || ! isset($entries[$name]) || ! is_int($file['bytes']) || $file['bytes'] < 0
                || $file['bytes'] !== $entries[$name]['size'] || ! is_string($file['sha256']) || ! preg_match('/\A[a-f0-9]{64}\z/D', $file['sha256'])) {
                $this->fail('The backup file inventory has missing files, invalid sizes or checksums.');
            }
            if ($file['kind'] === 'records') {
                $entity = $file['entity'];
                if (! is_string($entity) || ! isset($sections[$entity]) || isset($recordFiles[$entity]) || $name !== 'records/'.$entity.'.jsonl'
                    || ! is_int($file['records']) || $file['records'] !== $manifest['counts'][$entity]) {
                    $this->fail('The backup record file does not match its section and record count.');
                }
                $recordFiles[$entity] = true;
            } else {
                if (! preg_match('#\Afiles/([a-fA-F0-9-]{36})\.(pdf|png|jpg|webp|txt|csv|xlsx|xls|docx)\z#D', $name, $match)
                    || ! $this->uuid($match[1]) || ! is_string($file['mime_type']) || ! in_array($file['mime_type'], self::MIME_TYPES[$match[2]], true)
                    || ($file['kind'] === 'branding' && ! in_array($match[2], ['png', 'jpg', 'webp'], true))) {
                    $this->fail('The backup contains an unsupported attachment or branding file type.');
                }
                if (array_key_exists('record_ref', $file) && ! $this->reference($file['record_ref'])) {
                    $this->fail('The backup file owner reference is invalid.');
                }
                if (array_key_exists('role', $file) && (! in_array($file['role'], ['evidence', 'logo', 'letterhead', 'signature'], true)
                    || ($file['kind'] === 'attachment' && $file['role'] !== 'evidence')
                    || ($file['kind'] === 'branding' && $file['role'] === 'evidence'))) {
                    $this->fail('The backup attachment or branding role is invalid.');
                }
            }
            $files[$name] = $file;
        }
        if (count($recordFiles) !== count($sections)) {
            $this->fail('The backup is missing a declared record section.');
        }

        return $files;
    }

    private function record(string $entity, array $row, string $company): void
    {
        if ($entity === 'business_documents' && (array_key_exists('revision_number', $row) || array_key_exists('revision_requires_signer', $row)
            || isset($row['metadata']['revision_number']) || isset($row['metadata']['revision_requires_signer']) || isset($row['metadata']['revision_history']))) {
            $this->fail('Document revision history is not supported by portable restore. Use a managed backup; history must not be discarded.');
        }
        if (! $this->reference($row['ref'] ?? null, $entity) || ($row['company_ref'] ?? null) !== $company || array_key_exists('id', $row) || array_key_exists('company_id', $row)) {
            $this->fail('A backup record has an invalid identity or source company.');
        }
        $required = match ($entity) {
            'companies' => ['name', 'base_currency'], 'actors' => ['name'], 'contacts' => ['name', 'type'],
            'accounts' => ['code', 'name', 'type'], 'business_documents' => ['type', 'number', 'issue_date', 'currency', 'exchange_rate', 'subtotal_minor', 'tax_minor', 'total_minor', 'balance_minor'],
            'business_document_lines' => ['description', 'quantity', 'unit_price_minor', 'subtotal_minor', 'tax_minor', 'total_minor'],
            'quick_transactions' => ['transaction_no', 'type', 'transaction_date', 'currency', 'exchange_rate', 'subtotal_minor', 'tax_minor', 'total_minor'],
            'payments' => ['payment_no', 'direction', 'payment_date', 'currency', 'exchange_rate', 'amount_minor', 'unallocated_minor'],
            'journal_entries' => ['entry_no', 'entry_date', 'status'], 'journal_lines' => ['account_id', 'debit_minor', 'credit_minor'],
            'vat_remittance_reviews' => ['journal_entry_id', 'cash_account_id', 'period_start', 'paid_on', 'currency', 'amount_minor', 'authority', 'receipt_reference', 'status'],
            'current_tax_postings' => ['tax_return_id', 'basis_start', 'basis_end', 'posting_on', 'currency', 'exchange_rate', 'cit_minor',
                'levy_minor', 'top_up_minor', 'cit_base_minor', 'levy_base_minor', 'top_up_base_minor', 'status'],
            'current_tax_settlements' => ['current_tax_posting_id', 'offset_account_id', 'settled_on', 'kind', 'authority', 'status',
                'source_currency', 'functional_currency', 'source_minor', 'source_base_minor', 'cit_minor', 'levy_minor',
                'top_up_minor', 'cit_base_minor', 'levy_base_minor', 'top_up_base_minor'],
            'deferred_tax_reviews' => ['reported_on', 'currency', 'status'],
            'deferred_tax_items' => ['deferred_tax_review_id', 'code', 'description', 'authority', 'kind', 'attribution', 'book_minor',
                'tax_basis_minor', 'rate_percent', 'difference_minor', 'recognized_basis_minor', 'asset_minor', 'liability_minor', 'unrecognized_minor', 'exception'],
            'payment_allocations' => ['business_document_id', 'document_amount_minor', 'payment_amount_minor', 'base_allocated_minor', 'fx_gain_loss_minor'],
            'cost_codes' => ['code', 'name', 'active'],
            'financial_budget_versions' => ['fiscal_year_id', 'version', 'effective_on', 'amount_minor', 'reference'],
            'staff_expenses' => ['number', 'kind', 'status', 'currency', 'occurred_on', 'amount_minor'],
            'staff_expense_lines' => ['staff_expense_id', 'account_id', 'description', 'amount_minor'],
            'timesheets' => ['user_id', 'worked_on', 'status'],
            'timesheet_lines' => ['timesheet_id', 'minutes', 'activity'],
            'labour_allocations' => ['source_line_id', 'expense_account_id', 'starts_on', 'ends_on', 'posting_on', 'status', 'reference', 'source_minor', 'allocated_minor'],
            'labour_project_costs' => ['labour_allocation_id', 'project_id', 'journal_line_id'],
            'supplier_recovery_policies' => ['account_id', 'reference'],
            'supplier_recoveries' => ['policy_id', 'business_document_id', 'contact_id', 'currency', 'amount_minor', 'base_amount_minor', 'remaining_minor', 'base_remaining_minor'],
            'supplier_recovery_settlements' => ['supplier_recovery_id', 'kind', 'status', 'settled_on', 'reference', 'amount_minor', 'target_minor', 'base_amount_minor', 'target_base_minor'],
            'procurement_rfqs' => ['number', 'purpose', 'status', 'requested_on'],
            'procurement_rfq_lines' => ['account_id', 'description', 'quantity_units'],
            'procurement_quotes' => ['procurement_rfq_id', 'supplier_id', 'reference', 'quoted_on', 'currency', 'exchange_rate', 'total_minor', 'base_total_minor'],
            'procurement_quote_lines' => ['procurement_rfq_line_id', 'unit_price_minor', 'tax_rate'],
            'oem_licenses' => ['supplier_id', 'name', 'entitlement_reference'],
            'oem_license_terms' => ['oem_license_id', 'kind', 'status', 'starts_on', 'ends_on', 'renew_by_on', 'seats', 'evidence_reference'],
            'project_change_orders' => ['project_id', 'number', 'status', 'reference', 'evidence_on', 'scope_change', 'original_terms', 'proposed_terms'],
            'contract_accounting_policies' => ['asset_account_id', 'liability_account_id', 'reference'],
            'service_contracts' => ['policy_id', 'project_id', 'customer_id', 'income_account_id', 'reference', 'price_minor', 'billed_minor', 'earned_minor', 'status'],
            'contract_obligations' => ['service_contract_id', 'description', 'method', 'basis', 'price_minor', 'earned_bps', 'earned_minor'],
            'contract_movements' => ['service_contract_id', 'kind', 'status', 'posting_on', 'amount_minor', 'asset_delta_minor', 'liability_delta_minor'],
            'invoice_schedules' => ['source_document_id', 'reference', 'status', 'interval_months', 'due_days', 'month_end', 'starts_on'],
            'invoice_occurrences' => ['invoice_schedule_id', 'scheduled_on', 'kind'],
            'asset_custody_events' => ['fixed_asset_id', 'action', 'occurred_on', 'location', 'reference'],
            'software_intangibles' => ['name', 'origin', 'status', 'reference', 'available_on', 'useful_life_months', 'asset_account_id',
                'contra_account_id', 'expense_account_id', 'cost_minor', 'amortised_minor'],
            'software_intangible_costs' => ['software_intangible_id', 'source_line_id', 'incurred_on', 'amount_minor'],
            'software_amortisations' => ['software_intangible_id', 'posting_on', 'amount_minor', 'journal_entry_id'],
            'company_leases' => ['name', 'supplier_id', 'category', 'status', 'currency', 'reference', 'discount_percent', 'interest_cash_class',
                'commences_on', 'expires_on', 'rou_account_id', 'contra_account_id', 'liability_account_id', 'interest_account_id',
                'depreciation_account_id', 'initial_liability_minor', 'rou_cost_minor', 'initial_adjustment_minor', 'accrued_interest_minor',
                'depreciation_minor', 'paid_minor'],
            'lease_periods' => ['due_on', 'payment_minor', 'opening_minor', 'interest_minor', 'closing_minor', 'cash_interest_minor', 'paid_minor'],
            'lease_initial_costs' => ['source_line_id', 'incurred_on', 'amount_minor'],
            'lease_accruals' => ['posting_on', 'interest_minor', 'depreciation_minor', 'journal_entry_id'],
            'lease_payments' => ['cash_account_id', 'paid_on', 'reference', 'status', 'amount_minor', 'cash_interest_minor'],
            'lease_payment_allocations' => ['lease_period_id', 'amount_minor', 'cash_interest_minor'],
            'software_asset_actions' => ['software_intangible_id', 'sequence', 'kind', 'status', 'effective_on', 'evidence_reference',
                'schedule_ends_on', 'amortised_before_minor', 'impairment_before_minor', 'impairment_after_minor',
                'carrying_before_minor', 'carrying_after_minor', 'unimpaired_before_minor'],
            'purchase_receipt_corrections' => ['purchase_receipt_line_id', 'quantity_units', 'status', 'reference', 'reason'],
            'attachments' => ['attachable_type', 'attachable_id', 'original_name', 'mime_type', 'size', 'sha256'],
            'settings' => ['group', 'key', 'value'], default => [],
        };
        $owner = PortableSchema::entities()[$entity]['owner'];
        if ($owner !== null) {
            $required[] = $owner[0];
        }
        foreach ($required as $field) {
            if (! array_key_exists($field, $row) || ($row[$field] === null && ! ($entity === 'settings' && $field === 'value'))) {
                $this->fail('A backup record is missing a required field: '.$entity.'.'.$field.'.');
            }
        }
        if ($entity === 'companies' && $row['ref'] !== $company) {
            $this->fail('A backup company record does not match its declared source company.');
        }
        if ($entity === 'journal_lines' && (isset($row['native_currency']) !== isset($row['native_amount_minor']))) {
            $this->fail('A foreign-bank journal line requires both the bank currency and its native amount.');
        }
        if ($entity === 'business_document_lines' && (isset($row['product_id']) !== isset($row['sku_snapshot']) ||
            (isset($row['sku_snapshot']) && (! is_string($row['sku_snapshot']) || trim($row['sku_snapshot']) === '' || mb_strlen($row['sku_snapshot']) > 100)))) {
            $this->fail('A catalog document line requires both its product reference and recorded SKU.');
        }
        $errors = PortableSchema::validateRow($entity, $row);
        if ($errors !== []) {
            $this->fail('A backup record failed its '.$entity.' schema: '.mb_substr(implode(' ', array_slice($errors, 0, 3)), 0, 400));
        }
        $this->deepGuard($row);
    }

    /** Morph references carry no ORM authority; only the fixed application source vocabulary can resolve them. */
    private function dynamicReferences(string $entity, array $row, array $references, int $version): void
    {
        if ($entity === 'business_document_lines') {
            foreach (CompanyGraph::VAT_ACCOUNT_PATHS as $key => $fields) {
                foreach ($fields as $field) {
                    $reference = $row['metadata'][$key][$field] ?? null;
                    if ($reference !== null && (! $this->reference($reference, 'accounts') || ! isset($references[$reference]))) {
                        $this->fail('A recorded VAT line has an unresolved portable account reference.');
                    }
                }
            }
        }
        if ($entity === 'business_documents') {
            $nested = [
                [$row['metadata']['document_adjustments']['input']['account_id'] ?? null, 'accounts'],
                [$row['metadata']['document_adjustments']['input']['tax_code_id'] ?? null, 'tax_codes'],
                [$row['metadata']['approval']['user_id'] ?? null, 'actors'],
            ];
            foreach ($nested as [$reference, $target]) {
                if ($reference !== null && (! $this->reference($reference, $target) || ! isset($references[$reference]))) {
                    $this->fail('Document accounting or approval metadata has an unresolved portable '.$target.' reference.');
                }
            }
        }
        foreach (['source', 'attachable', 'matched', 'auditable'] as $kind) {
            $type = $row[$kind.'_type'] ?? null;
            $reference = $row[$kind.'_id'] ?? null;
            $target = match ($type) {
                'business_document', 'App\\Models\\BusinessDocument' => 'business_documents',
                'quick_transaction', 'quick_transaction_reversal', 'App\\Models\\QuickTransaction' => 'quick_transactions',
                'staff_expense', 'App\\Models\\StaffExpense' => 'staff_expenses',
                'App\\Models\\Timesheet' => 'timesheets',
                'labour_allocation', 'labour_allocation_reversal', 'App\\Models\\LabourAllocation' => 'labour_allocations',
                'App\\Models\\ServiceContract' => 'service_contracts',
                'App\\Models\\ContractAmendment' => 'contract_amendments',
                'App\\Models\\InvoiceSchedule' => 'invoice_schedules',
                'contract_recognition' => 'contract_movements',
                'App\\Models\\SupplierRecovery' => 'supplier_recoveries',
                'supplier_recovery_settlement', 'App\\Models\\SupplierRecoverySettlement' => 'supplier_recovery_settlements',
                'App\\Models\\ProcurementRfq' => 'procurement_rfqs',
                'App\\Models\\ProcurementQuote' => 'procurement_quotes',
                'App\\Models\\OemLicense' => 'oem_licenses',
                'App\\Models\\OemLicenseTerm' => 'oem_license_terms',
                'App\\Models\\ProjectChangeOrder' => 'project_change_orders',
                'App\\Models\\PurchaseReceiptCorrection' => 'purchase_receipt_corrections',
                'payment', 'App\\Models\\Payment' => 'payments',
                'migration_job', 'App\\Models\\MigrationJob' => 'migration_jobs',
                'journal_reversal', 'bank_transfer_reversal', 'App\\Models\\JournalEntry' => 'journal_entries',
                'journal_line' => 'journal_lines', 'App\\Models\\BankTransaction' => 'bank_transactions',
                'withholding_remittance', 'App\\Models\\WithholdingRemittance' => 'withholding_remittances',
                'App\\Models\\WithholdingRule' => 'withholding_rules', 'App\\Models\\WithholdingEntry' => 'withholding_entries',
                'inventory_operation', 'App\\Models\\InventoryOperation' => 'inventory_operations',
                'App\\Models\\InventoryDispatch' => 'inventory_dispatches',
                'inventory_dispatch_release' => 'inventory_dispatch_releases',
                'inventory_nrv_review', 'App\\Models\\InventoryNrvReview' => 'inventory_nrv_reviews',
                'App\\Models\\InventoryAccountingPolicy' => 'inventory_accounting_policies',
                'App\\Models\\CostCode' => 'cost_codes', 'App\\Models\\FinancialBudgetVersion' => 'financial_budget_versions',
                'App\\Models\\Contact' => 'contacts', 'App\\Models\\Project' => 'projects',
                'fixed_asset_acquisition','fixed_asset_disposal','fixed_asset_depreciation','App\\Models\\FixedAsset' => 'fixed_assets',
                'software_recognition', 'App\\Models\\SoftwareIntangible' => 'software_intangibles',
                'software_amortisation' => 'software_amortisations',
                'software_impairment', 'software_impairment_reversal', 'software_disposal' => 'software_asset_actions',
                'lease_recognition', 'App\\Models\\CompanyLease' => 'company_leases',
                'lease_accrual' => 'lease_accruals',
                'lease_payment' => 'lease_payments', default => null,
            };
            if ($version === 1 && in_array($type, ['fixed_asset_acquisition', 'fixed_asset_disposal', 'fixed_asset_depreciation'], true)) {
                $target = null;
            }
            if ($entity === 'attachments' && $kind === 'attachable' && ! in_array($type, ['App\\Models\\BusinessDocument', 'App\\Models\\QuickTransaction', 'App\\Models\\StaffExpense', 'App\\Models\\ProcurementQuote'], true)) {
                $this->fail('An evidence attachment has an unsupported parent type.');
            }
            if ($target !== null) {
                if (! $this->reference($reference, $target) || ! isset($references[$reference])) {
                    $this->fail('A record has an unresolved or incorrectly typed source reference: '.$entity.'.'.$kind.'_id.');
                }
            } elseif ($reference !== null && (! is_string($reference) || ! preg_match('/\Asource:[a-f0-9]{64}\z/D', $reference))) {
                $this->fail('An unsupported source may contain only non-authoritative source provenance.');
            }
        }
    }

    private function deepGuard(array $value): void
    {
        foreach ($value as $key => $item) {
            $field = strtolower((string) $key);
            if (preg_match('/(?:password|secret|token|credential|api_key|app_key|private_key|session|csrf)/', $field)
                || in_array($field, ['disk', 'path', 'company_id'], true) || str_ends_with($field, '_path')) {
                $this->fail('A backup record contains a prohibited credential or storage field.');
            }
            if ($item !== null && $field !== 'tax_id' && ($field === 'id' || str_ends_with($field, '_id') || str_ends_with($field, '_by'))
                && ! $this->reference($item) && ! (in_array($field, ['source_id', 'attachable_id', 'matched_id', 'auditable_id'], true)
                    && is_string($item) && preg_match('/\Asource:[a-f0-9]{64}\z/D', $item))) {
                $this->fail('Backup identifiers must be portable references, never local numeric IDs.');
            }
            if ($item !== null && str_ends_with($field, '_ids')) {
                if (! is_array($item) || ! array_is_list($item)) {
                    $this->fail('Backup identifier collections must contain portable references.');
                }
                $target = match ($field) {
                    'bank_account_ids' => 'bank_accounts', 'signatory_ids' => 'signatories', default => null,
                };
                foreach ($item as $reference) {
                    if (! $this->reference($reference, $target)) {
                        $this->fail('Backup identifier collections must contain portable references.');
                    }
                }
            }
            if (in_array($field, ['base_details', 'detail_subtotals'], true) && is_array($item)) {
                foreach (array_keys($item) as $account) {
                    if (! $this->reference($account, 'accounts')) {
                        $this->fail('Historical account buckets must use portable account references.');
                    }
                }
            }
            if (is_array($item)) {
                $this->deepGuard($item);
            } elseif (in_array($field, ['logo_data', 'letterhead_data', 'signature_data'], true) && $item !== null) {
                if (! is_string($item) || ! preg_match('#\Adata:(image/(?:png|jpeg|webp));base64,([A-Za-z0-9+/]*={0,2})\z#D', $item, $match)
                    || strlen($item) > 3 * 1024 * 1024) {
                    $this->fail('A historical snapshot contains an unsupported image.');
                }
                $bytes = base64_decode($match[2], true);
                $image = $bytes === false ? false : @getimagesizefromstring($bytes);
                if (! $image || ($image['mime'] ?? '') !== $match[1] || $image[0] < 1 || $image[1] < 1 || $image[0] > 4096 || $image[1] > 4096) {
                    $this->fail('A historical snapshot image has invalid content or dimensions.');
                }
            }
        }
    }

    private function recordStream(ZipArchive $zip, array $entry, array $descriptor, callable $receive, int &$expanded, float $started): void
    {
        $buffer = '';
        $this->stream($zip, $entry, function (string $chunk) use (&$buffer, $receive): void {
            $buffer .= $chunk;
            while (($end = strpos($buffer, "\n")) !== false) {
                if ($end > $this->limit('max_record_bytes')) {
                    $this->fail('A backup JSONL record exceeds the supported size.');
                }
                $line = substr($buffer, 0, $end);
                $buffer = substr($buffer, $end + 1);
                if (trim($line) === '') {
                    $this->fail('A backup record file contains an empty line.');
                }
                $receive($this->decode($line, 'record'));
            }
            if (strlen($buffer) > $this->limit('max_record_bytes')) {
                $this->fail('A backup JSONL record exceeds the supported size.');
            }
        }, $expanded, $started, $descriptor);
        if ($buffer !== '') {
            if (trim($buffer) === '') {
                $this->fail('A backup record file contains an empty line.');
            }
            $receive($this->decode($buffer, 'record'));
        }
    }

    /** Stream decompressed bytes; declared ZIP sizes alone never establish safety or integrity. */
    private function stream(ZipArchive $zip, array $entry, callable $receive, int &$expanded, float $started, ?array $descriptor = null): void
    {
        $stream = @$zip->getStreamIndex($entry['index']);
        if (! is_resource($stream)) {
            $this->fail('A backup file could not be read.');
        }
        $bytes = 0;
        $hash = hash_init('sha256');
        $crc = hash_init('crc32b');
        try {
            while (! feof($stream)) {
                $this->clock($started);
                $chunk = @fread($stream, 65536);
                if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                    $this->fail('A backup file is truncated or unreadable.');
                }
                $bytes += strlen($chunk);
                $expanded += strlen($chunk);
                if ($bytes > $entry['size'] || $bytes > $this->limit('max_file_bytes') || $expanded > $this->limit('max_expanded_bytes')) {
                    $this->fail('The expanded backup exceeds the supported size.');
                }
                hash_update($hash, $chunk);
                hash_update($crc, $chunk);
                $receive($chunk);
            }
            $actualHash = hash_final($hash);
            if ($bytes !== $entry['size'] || strtolower(hash_final($crc)) !== sprintf('%08x', $entry['crc'])
                || ($descriptor && ($bytes !== $descriptor['bytes'] || ! hash_equals($descriptor['sha256'], $actualHash)))) {
                $this->fail('A backup file failed its size, CRC or SHA-256 integrity check.');
            }
        } finally {
            fclose($stream);
        }
    }

    private function binaryType(array $file, string $prefix): void
    {
        $extension = pathinfo($file['path'], PATHINFO_EXTENSION);
        $actual = (new \finfo(FILEINFO_MIME_TYPE))->buffer($prefix);
        if (! is_string($actual) || ! in_array($actual, self::MIME_TYPES[$extension], true)) {
            $this->fail('An attachment or branding file does not match its supported content type.');
        }
        if (in_array($extension, ['png', 'jpg', 'webp'], true)) {
            $image = @getimagesizefromstring($prefix);
            if (! $image || ! in_array($image['mime'] ?? '', self::MIME_TYPES[$extension], true)
                || $image[0] > 4096 || $image[1] > 4096 || $image[0] < 1 || $image[1] < 1) {
                $this->fail('A backup raster image has invalid or unsupported dimensions.');
            }
        }
    }

    private function decode(string $json, string $kind): array
    {
        try {
            // Bound structural overhead before json_decode allocates associative arrays.
            // Large raster strings remain supported; huge collections of tiny JSON values do not.
            $this->duplicateJsonKeys($json);
            $value = json_decode($json, true, 32, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $exception) {
            throw new DomainException('The backup '.$kind.' contains malformed JSON or unsupported nesting.', previous: $exception);
        }
        if (! is_array($value) || ! str_starts_with(ltrim($json), '{')) {
            $this->fail('The backup '.$kind.' must be a JSON object.');
        }

        return $value;
    }

    /** json_decode accepts duplicate keys; reject them before they can hide conflicting manifest/record values. */
    private function duplicateJsonKeys(string $json): void
    {
        $stack = [];
        $length = strlen($json);
        $structures = 0;
        for ($index = 0; $index < $length; $index++) {
            $character = $json[$index];
            if (in_array($character, ['{', '[', ','], true) && ++$structures > 20000) {
                $this->fail('The backup JSON contains too many fields or collection items.');
            }
            if ($character === '{') {
                if (count($stack) >= 32) {
                    $this->fail('The backup JSON exceeds the supported nesting depth.');
                }
                $stack[] = ['object' => true, 'key' => true, 'keys' => []];
            } elseif ($character === '[') {
                if (count($stack) >= 32) {
                    $this->fail('The backup JSON exceeds the supported nesting depth.');
                }
                $stack[] = ['object' => false];
            } elseif ($character === '}' || $character === ']') {
                array_pop($stack);
            } elseif ($character === ',' && $stack) {
                $last = count($stack) - 1;
                if ($stack[$last]['object']) {
                    $stack[$last]['key'] = true;
                }
            } elseif ($character === '"') {
                $start = $index++;
                while ($index < $length) {
                    if ($json[$index] === '\\') {
                        $index += 2;
                    } elseif ($json[$index] === '"') {
                        break;
                    } else {
                        $index++;
                    }
                }
                $last = count($stack) - 1;
                if ($last >= 0 && $stack[$last]['object'] && $stack[$last]['key']) {
                    $key = json_decode(substr($json, $start, $index - $start + 1), true, 32, JSON_THROW_ON_ERROR);
                    if (isset($stack[$last]['keys'][$key])) {
                        $this->fail('The backup JSON contains a duplicate object field.');
                    }
                    $stack[$last]['keys'][$key] = true;
                    $stack[$last]['key'] = false;
                }
            }
        }
    }

    private function keys(array $value, array $required, string $description, array $optional = []): void
    {
        if (array_diff($required, array_keys($value)) || array_diff(array_keys($value), [...$required, ...$optional])) {
            $this->fail('The backup '.$description.' has missing or unsupported fields.');
        }
    }

    private function reference(mixed $value, ?string $entity = null): bool
    {
        if (! is_string($value) || preg_match('/\A'.($entity === null ? '[a-z][a-z0-9_]{0,63}' : preg_quote($entity, '/')).':[A-Za-z0-9_-]{1,128}\z/D', $value) !== 1) {
            return false;
        }

        return $entity !== null || isset(PortableSchema::entities()[strstr($value, ':', true)]);
    }

    private function uuid(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/Di', $value) === 1;
    }

    private function text(mixed $value, int $maximum): bool
    {
        return is_string($value) && trim($value) !== '' && mb_strlen($value) <= $maximum && ! preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value);
    }

    private function limit(string $key): int
    {
        $value = config('portability.'.$key, self::DEFAULTS[$key]);

        return is_int($value) && $value > 0 ? $value : self::DEFAULTS[$key];
    }

    private function clock(float $started): void
    {
        if (microtime(true) - $started > $this->limit('max_seconds')) {
            $this->fail('Backup inspection exceeded its time limit. Use a smaller package.');
        }
    }

    private function fail(string $message): never
    {
        throw new DomainException($message);
    }
}
