<?php

namespace App\Services\Portability;

use App\Models\Company;
use App\Models\PortabilityArtifact;
use App\Models\User;
use App\Services\AuditService;
use DomainException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ZipArchive;

final class CompanyExport
{
    public function __construct(private CompanyGraph $graph, private PrivateArtifacts $files, private PortabilityAccess $access, private PackageInspector $inspector) {}

    public function create(Company $company, User $actor, string $scope, ?int $subjectId = null): PortabilityArtifact
    {
        $subject = $this->access->export($actor, $company->id, $scope, $subjectId);
        $started = microtime(true);
        $id = (string) Str::uuid();
        $directory = $this->files->directory($company->id, $id);
        $disk = Storage::disk('local');
        $disk->makeDirectory($directory);
        $archive = $disk->path($directory.'/package.zip');
        $temporary = [];
        try {
            return DB::transaction(function () use ($company, $actor, $scope, $subject, $id, $directory, $disk, $archive, $started, &$temporary) {
                $selected = $this->graph->selection($company, $actor, $scope, $subject);
                $manifest = ['format' => 'tsl-business-portability', 'schema_version' => 2, 'export_version' => 1,
                    'package_id' => $id, 'generated_at' => now()->toIso8601String(), 'application' => ['version' => 'FINAL-ENGINEERING', 'revision' => '22c2950de432a30e1d0857352e6566424dc6edda + uncommitted campaign'],
                    'source_company' => ['ref' => CompanyGraph::companyRef($company), 'name' => $company->name, 'base_currency' => $company->base_currency],
                    'scope' => $scope, 'subject_actor_ref' => $scope === 'company' ? null : 'actors:'.$subject,
                    'sections' => [], 'counts' => [], 'files' => [], 'excluded_sections' => array_values(PortableSchema::excludedSections()),
                    'accounting_policy' => 'history-only; no posting authority'];
                $zip = new ZipArchive;
                if ($zip->open($archive, ZipArchive::CREATE | ZipArchive::EXCL) !== true) {
                    throw new DomainException('The private archive could not be prepared.');
                }
                $expanded = 0;
                try {
                    foreach ($selected as $entity => $ids) {
                        if ($ids === []) {
                            continue;
                        }
                        $file = $disk->path($directory.'/'.$entity.'.jsonl');
                        $temporary[] = $file;
                        $handle = fopen($file, 'xb');
                        if (! $handle) {
                            throw new DomainException('The export workspace could not be opened.');
                        }
                        $count = 0;
                        try {
                            foreach (array_chunk(array_keys($ids), $entity === 'business_documents' ? 1 : 100) as $chunk) {
                                foreach ($this->graph->rawRows($entity, $company->id, $chunk) as $raw) {
                                    if ($entity === 'products' && $scope !== 'company' && ! $actor->hasPermission($company->id, 'procurement.view')) {
                                        unset($raw['purchase_price_minor']);
                                    }
                                    if ($entity === 'business_documents' && ((int) ($raw['revision_number'] ?? 1) > 1 || ! empty($raw['revision_requires_signer'])
                                        || DB::table('document_revisions')->where('company_id', $company->id)->where('business_document_id', $raw['id'])->exists())) {
                                        throw new DomainException('This selection includes document revision history. Portable export is not supported for these records yet; use a managed database and private-files backup.');
                                    }
                                    $row = $this->graph->portable($entity, $raw, $company);
                                    if ($scope !== 'company' && $entity === 'business_documents' && isset($row['service_contract_id'])) {
                                        unset($row['service_contract_id']);
                                        $row['metadata']['contract_billing'] = true;
                                    }
                                    if ($row === []) {
                                        continue;
                                    }
                                    $errors = PortableSchema::validateRow($entity, $row);
                                    if ($errors !== []) {
                                        throw new DomainException('A '.$entity.' record needs review before export: '.implode(' ', array_slice($errors, 0, 3)));
                                    }
                                    $line = json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
                                    if (strlen($line) > config('portability.max_record_bytes')) {
                                        throw new DomainException('A business record is too large for this export. Ask your operator for a managed archive.');
                                    }
                                    $expanded += strlen($line);
                                    if ($expanded > config('portability.max_expanded_bytes')) {
                                        throw new DomainException('The selected business data exceeds the export size limit.');
                                    }
                                    if (fwrite($handle, $line) !== strlen($line)) {
                                        throw new DomainException('The export could not be written completely.');
                                    }
                                    $count++;
                                    if ($entity === 'attachments') {
                                        $this->attachment($company, $raw, $row, $zip, $manifest, $expanded);
                                    }
                                    if ($entity === 'signatories' && ! empty($raw['signature_path'])) {
                                        $this->branding($company, $raw['signature_path'], 'documents/signatures', 'signature', $row['ref'], $zip, $manifest, $expanded);
                                    }
                                }
                                if (microtime(true) - $started > config('portability.max_seconds')) {
                                    throw new DomainException('Preparing this archive reached the synchronous work limit. Choose a narrower scope.');
                                }
                            }
                        } finally {
                            fclose($handle);
                        }
                        $bytes = filesize($file);
                        if ($bytes > config('portability.max_file_bytes')) {
                            throw new DomainException('One data section is too large. Choose a narrower export scope.');
                        }
                        $entry = 'records/'.$entity.'.jsonl';
                        $zip->addFile($file, $entry);
                        // Stored JSONL avoids false bomb alerts for legitimate repetitive business rows.
                        $zip->setCompressionName($entry, ZipArchive::CM_STORE);
                        $manifest['sections'][] = $entity;
                        $manifest['counts'][$entity] = $count;
                        $manifest['files'][] = ['path' => $entry, 'kind' => 'records', 'entity' => $entity, 'bytes' => $bytes, 'sha256' => hash_file('sha256', $file), 'records' => $count];
                    }
                    if ($scope === 'company') {
                        if ($company->managedLogoPath()) {
                            $this->branding($company, $company->managedLogoPath(), 'branding', 'logo', CompanyGraph::companyRef($company), $zip, $manifest, $expanded);
                        }
                        $letterhead = DB::table('settings')->where('company_id', $company->id)->where('key', 'document_letterhead_path')->where('encrypted', false)->value('value');
                        if ($letterhead) {
                            $this->branding($company, $letterhead, 'documents/letterhead', 'letterhead', CompanyGraph::companyRef($company), $zip, $manifest, $expanded);
                        }
                    }
                    $zip->addFromString('manifest.json', json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
                    if (count($manifest['files']) + 1 > config('portability.max_files')) {
                        throw new DomainException('This package has too many files. Choose a narrower scope.');
                    }
                } finally {
                    $zip->close();
                }
                if (filesize($archive) > config('portability.max_archive_bytes')) {
                    throw new DomainException('The finished archive exceeds the download size limit.');
                }
                // Our own output must pass the same untrusted-upload contract.
                $this->inspector->inspect($archive);
                app(FinancialHistoryValidator::class)->check($archive, $manifest);
                if (microtime(true) - $started > config('portability.max_seconds')) {
                    throw new DomainException('This archive exceeded the synchronous work limit. Choose a narrower scope or an operator-managed archive.');
                }
                $artifact = PortabilityArtifact::create(['id' => $id, 'company_id' => $company->id, 'user_id' => $actor->id, 'kind' => 'export', 'scope' => $scope,
                    'subject_user_id' => $scope === 'company' ? null : $subject, 'status' => 'ready', 'path' => $directory.'/package.zip',
                    'sha256' => hash_file('sha256', $archive), 'bytes' => filesize($archive), 'summary' => ['counts' => $manifest['counts'], 'format' => $manifest['format'], 'schema_version' => 2],
                    'expires_at' => now()->addHours(config('portability.retention_hours'))]);
                app(AuditService::class)->record('portability.export.created', null, [], ['scope' => $scope, 'counts' => $manifest['counts'], 'schema_version' => 2], ['artifact_id' => $artifact->id], $company->id, $actor->id);

                return $artifact;
            });
        } catch (\Throwable $failure) {
            if (is_file($archive)) {
                unlink($archive);
            }
            app(AuditService::class)->record('portability.export.failed', null, [], [], ['scope' => $scope, 'reason' => 'Export stopped safely; no business data changed.'], $company->id, $actor->id);
            throw $failure;
        } finally {
            foreach ($temporary as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }

    private function attachment(Company $company, array $raw, array $row, ZipArchive $zip, array &$manifest, int &$expanded): void
    {
        if (($raw['disk'] ?? '') !== 'local' || ! in_array($raw['attachable_type'], ['App\\Models\\BusinessDocument', 'App\\Models\\QuickTransaction', 'App\\Models\\StaffExpense', 'App\\Models\\ProcurementQuote'], true)) {
            throw new DomainException('An attachment has unsupported storage or parent ownership.');
        }
        $file = $this->files->ownedFile($company->id, $raw['path'], 'attachments');
        if ((int) filesize($file) !== (int) $raw['size'] || ! hash_equals((string) $raw['sha256'], hash_file('sha256', $file))) {
            throw new DomainException('An attachment no longer matches its recorded size or checksum.');
        }
        $extension = strtolower(pathinfo($raw['original_name'], PATHINFO_EXTENSION));
        $extension = $extension === 'jpeg' ? 'jpg' : $extension;
        if (! in_array($extension, ['pdf', 'png', 'jpg', 'webp', 'txt', 'csv', 'xlsx', 'xls', 'docx'], true)) {
            throw new DomainException('An attachment type cannot be included in a safe business archive.');
        }
        $this->addBinary($file, $extension, (new \finfo(FILEINFO_MIME_TYPE))->file($file), 'attachment', 'evidence', $row['ref'], $zip, $manifest, $expanded);
    }

    private function branding(Company $company, string $path, string $directory, string $role, string $reference, ZipArchive $zip, array &$manifest, int &$expanded): void
    {
        $file = $this->files->ownedFile($company->id, $path, $directory);
        $info = @getimagesize($file);
        $mime = $info['mime'] ?? '';
        $extension = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp'][$mime] ?? null;
        if (! $extension || $info[0] > 4096 || $info[1] > 4096 || filesize($file) > 2 * 1024 * 1024) {
            throw new DomainException('A branding image is invalid or too large.');
        }
        $this->addBinary($file, $extension, $mime, 'branding', $role, $reference, $zip, $manifest, $expanded);
    }

    private function addBinary(string $file, string $extension, string $mime, string $kind, string $role, string $reference, ZipArchive $zip, array &$manifest, int &$expanded): void
    {
        $bytes = filesize($file);
        $expanded += $bytes;
        if ($bytes > config('portability.max_file_bytes') || $expanded > config('portability.max_expanded_bytes')) {
            throw new DomainException('The selected company files exceed the archive size limit.');
        }
        $path = 'files/'.Str::uuid().'.'.$extension;
        $zip->addFile($file, $path);
        $zip->setCompressionName($path, ZipArchive::CM_STORE);
        $manifest['files'][] = ['path' => $path, 'kind' => $kind, 'bytes' => $bytes, 'sha256' => hash_file('sha256', $file), 'mime_type' => $mime, 'record_ref' => $reference, 'role' => $role];
    }
}
