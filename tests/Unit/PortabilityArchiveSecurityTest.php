<?php

namespace Tests\Unit;

use App\Services\Portability\PackageInspector;
use DomainException;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZipArchive;

/** Pure ZIP fixtures: no Laravel boot, database connection, extraction or financial records. */
final class PortabilityArchiveSecurityTest extends TestCase
{
    private Container $previousContainer;

    private Repository $configuration;

    private string $directory;

    private bool $databaseTouched = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $container = new Container;
        $this->configuration = new Repository;
        $container->instance('config', $this->configuration);
        $container->bind('db', function (): never {
            $this->databaseTouched = true;
            throw new \LogicException('Archive inspection must never resolve a database.');
        });
        Container::setInstance($container);
        $this->directory = sys_get_temp_dir().'/tsl-portability-unit-'.bin2hex(random_bytes(12));
        mkdir($this->directory, 0700);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->directory);
        Container::setInstance($this->previousContainer);
        self::assertFalse($this->databaseTouched, 'Inspection must not resolve a database.');
        parent::tearDown();
    }

    private function records(): array
    {
        return ['companies' => [['ref' => 'companies:source', 'company_ref' => 'companies:source', 'name' => 'Synthetic Source', 'base_currency' => 'NGN']],
            'actors' => [['ref' => 'actors:owner', 'company_ref' => 'companies:source', 'name' => 'Synthetic Owner', 'display_name' => null]],
            'contacts' => [['ref' => 'contacts:buyer', 'company_ref' => 'companies:source', 'type' => 'customer', 'name' => 'Synthetic Buyer', 'currency' => 'NGN']],
        ];
    }

    private function package(?callable $change = null, ?callable $after = null, ?array $records = null): string
    {
        $files = $inventory = $counts = [];
        foreach ($records ?? $this->records() as $entity => $rows) {
            $name = 'records/'.$entity.'.jsonl';
            $files[$name] = implode('', array_map(fn (array $row): string => json_encode($row, JSON_THROW_ON_ERROR)."\n", $rows));
            $counts[$entity] = count($rows);
            $inventory[] = ['path' => $name, 'kind' => 'records', 'entity' => $entity, 'bytes' => strlen($files[$name]),
                'sha256' => hash('sha256', $files[$name]), 'records' => count($rows)];
        }
        $manifest = ['format' => 'tsl-business-portability', 'schema_version' => 1, 'export_version' => 1,
            'package_id' => '22222222-2222-4222-8222-222222222222', 'generated_at' => '2026-10-22T12:34:56+01:00',
            'application' => ['version' => 'M3', 'revision' => null],
            'source_company' => ['ref' => 'companies:source', 'name' => 'Synthetic Source', 'base_currency' => 'NGN'],
            'scope' => 'company', 'subject_actor_ref' => null, 'sections' => array_keys($counts), 'counts' => $counts,
            'files' => $inventory, 'excluded_sections' => ['credentials', 'execution'], 'accounting_policy' => 'history-only; no posting authority'];
        if ($change) {
            $change($manifest, $files);
        }
        $path = $this->directory.'/'.bin2hex(random_bytes(8)).'.zip';
        $zip = new ZipArchive;
        self::assertTrue($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $zip->addFromString('manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
        foreach ($files as $name => $bytes) {
            $zip->addFromString($name, $bytes);
        }
        if ($after) {
            $after($zip);
        }
        self::assertTrue($zip->close());

        return $path;
    }

    private function reject(string $path, ?string $message = null): void
    {
        try {
            (new PackageInspector)->inspect($path);
            self::fail('Unsafe package was accepted.');
        } catch (DomainException $exception) {
            self::assertNotSame('', $exception->getMessage());
            self::assertStringNotContainsString($this->directory, $exception->getMessage());
            if ($message !== null) {
                self::assertStringContainsString($message, $exception->getMessage());
            }
        }
    }

    public function test_valid_archive_is_completely_validated_and_rows_stream_without_database_or_extraction(): void
    {
        $path = $this->package();
        $before = glob($this->directory.'/*');
        $inspector = new PackageInspector;
        $result = $inspector->inspect($path);
        self::assertSame(['companies' => 1, 'actors' => 1, 'contacts' => 1], $result['counts']);
        self::assertSame([], $result['attachment_inventory']);
        self::assertStringContainsString('do not authenticate', implode(' ', $result['warnings']));
        $rows = iterator_to_array($inspector->rows($path, $result['manifest']));
        self::assertCount(3, $rows);
        self::assertSame('contacts', $rows[2]['entity']);
        self::assertSame('Synthetic Buyer', $rows[2]['record']['name']);
        self::assertSame($before, glob($this->directory.'/*'), 'Inspection must not extract files.');
    }

    public function test_revision_markers_are_rejected_instead_of_silently_discarding_history(): void
    {
        foreach ([['revision_number' => 2], ['revision_requires_signer' => true], ['metadata' => ['revision_history' => []]]] as $marker) {
            $records = $this->records();
            $records['business_documents'] = [['ref' => 'business_documents:revised', 'company_ref' => 'companies:source'] + $marker];
            $this->reject($this->package(records: $records), 'revision history');
        }
    }

    public function test_empty_record_section_and_forward_owned_references_are_supported(): void
    {
        $records = $this->records();
        $records = ['projects' => [['ref' => 'projects:job', 'company_ref' => 'companies:source', 'name' => 'Synthetic Project', 'contact_id' => 'contacts:buyer']], ...$records, 'tax_codes' => []];
        $result = (new PackageInspector)->inspect($this->package(records: $records));
        self::assertSame(1, $result['counts']['projects']);
        self::assertSame(0, $result['counts']['tax_codes']);
    }

    public function test_attachment_inventory_is_owned_hashed_and_content_checked(): void
    {
        $path = $this->package(function (array &$manifest, array &$files): void {
            $name = 'files/11111111-1111-4111-8111-111111111111.txt';
            $files[$name] = 'Synthetic evidence; downloading is not restoring.';
            $manifest['files'][] = ['path' => $name, 'kind' => 'attachment', 'bytes' => strlen($files[$name]), 'sha256' => hash('sha256', $files[$name]),
                'mime_type' => 'text/plain', 'record_ref' => 'contacts:buyer', 'role' => 'evidence'];
        });
        $result = (new PackageInspector)->inspect($path);
        self::assertCount(1, $result['attachment_inventory']);
        self::assertSame('contacts:buyer', $result['attachment_inventory'][0]['record_ref']);
    }

    #[DataProvider('unsafePaths')]
    public function test_unsafe_or_unexpected_zip_paths_are_rejected(string $name): void
    {
        $this->reject($this->package(after: fn (ZipArchive $zip) => $zip->addFromString($name, 'Synthetic payload')), 'file path');
    }

    public static function unsafePaths(): array
    {
        return [['../outside.txt'], ['/absolute.txt'], ['C:/drive.txt'], ['\\\\server\\share.txt'], ['records\\contacts.jsonl'],
            ['records/../contacts.jsonl'], ['records/./contacts.jsonl'], ['records//contacts.jsonl'], ["files/line\nname.txt"],
            ['payload.php'], ['files/11111111-1111-4111-8111-111111111111.exe'], ['records/'], ['.env'], ['archive.zip']];
    }

    public function test_symlinks_and_special_file_attributes_are_rejected(): void
    {
        foreach ([0120777, 0010644, 0040755] as $mode) {
            $path = $this->package(after: function (ZipArchive $zip) use ($mode): void {
                $zip->setExternalAttributesName('records/contacts.jsonl', ZipArchive::OPSYS_UNIX, $mode << 16);
            });
            $this->reject($path, 'symlink or special file');
        }
    }

    public function test_duplicate_zip_entries_are_rejected_even_when_a_library_would_select_only_one(): void
    {
        $path = $this->directory.'/duplicate.zip';
        $this->rawZip($path, [['manifest.json', '{}'], ['manifest.json', '{}']]);
        $this->reject($path);
    }

    public function test_case_colliding_binary_names_are_rejected_before_inventory_lookup(): void
    {
        $path = $this->package(after: function (ZipArchive $zip): void {
            $zip->addFromString('files/aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa.txt', 'Synthetic first');
            $zip->addFromString('files/AAAAAAAA-AAAA-4AAA-8AAA-AAAAAAAAAAAA.txt', 'Synthetic second');
        });
        $this->reject($path, 'case-colliding');
    }

    public function test_missing_manifest_and_malformed_or_truncated_archives_fail_cleanly(): void
    {
        $path = $this->directory.'/invalid.zip';
        file_put_contents($path, 'Synthetic plain text, not a ZIP.');
        $this->reject($path, 'ZIP');
        $this->rawZip($path, [['records/contacts.jsonl', '{}']]);
        $this->reject($path, 'missing manifest');
        $valid = $this->package();
        file_put_contents($path, substr(file_get_contents($valid), 0, -15));
        $this->reject($path, 'ZIP');
    }

    #[DataProvider('badManifestChanges')]
    public function test_manifest_types_versions_inventory_and_unknown_keys_are_strict(string $mutation, string $message): void
    {
        $path = $this->package(function (array &$manifest, array &$files) use ($mutation): void {
            match ($mutation) {
                'version' => $manifest['schema_version'] = 3,
                'stringversion' => $manifest['schema_version'] = '1',
                'format' => $manifest['format'] = 'sql-dump',
                'unknownkey' => $manifest['restore_sql'] = 'SELECT synthetic',
                'count' => $manifest['counts']['contacts'] = '1',
                'extra_count' => $manifest['counts']['users'] = 1,
                'unknownsection' => $manifest['sections'][] = 'users',
                'hash' => $manifest['files'][0]['sha256'] = str_repeat('0', 64),
                'size' => $manifest['files'][0]['bytes']++,
                'recordcount' => $manifest['files'][0]['records']++,
                'uuid' => $manifest['package_id'] = '../package',
                'timestamp' => $manifest['generated_at'] = 'tomorrow',
                'impossible_date' => $manifest['generated_at'] = '2026-02-31T12:34:56Z',
                'companycurrency' => $manifest['source_company']['base_currency'] = 'USD',
                'policy' => $manifest['accounting_policy'] = 'execute posted journals',
                'unknown_file_key' => $manifest['files'][0]['disk'] = 'local',
                'missinginventory' => array_pop($manifest['files']),
                'missingfile' => array_pop($files),
                'scope' => $manifest['scope'] = 'all-users',
                'actor' => $manifest['subject_actor_ref'] = 'actors:missing',
            };
        });
        $this->reject($path, $message);
    }

    public static function badManifestChanges(): array
    {
        return [['version', 'version'], ['stringversion', 'version'], ['format', 'format'], ['unknownkey', 'unsupported fields'],
            ['count', 'counts'], ['extra_count', 'counts'], ['unknownsection', 'unsupported sections'], ['hash', 'integrity'],
            ['size', 'invalid sizes'], ['recordcount', 'record count'], ['uuid', 'identifier'], ['timestamp', 'timestamp'],
            ['impossible_date', 'timestamp'],
            ['companycurrency', 'company record'],
            ['policy', 'accounting policy'], ['unknown_file_key', 'unsupported fields'], ['missinginventory', 'inventory'], ['missingfile', 'inventory'],
            ['scope', 'scope'], ['actor', 'actor']];
    }

    public function test_duplicate_json_fields_including_unicode_escaped_keys_are_rejected(): void
    {
        $path = $this->package(after: function (ZipArchive $zip): void {
            $json = $zip->getFromName('manifest.json');
            $zip->addFromString('manifest.json', str_replace('"scope":"company"', '"scope":"company","sco\\u0070e":"company"', $json));
        });
        $this->reject($path, 'duplicate object field');
        $path = $this->package(function (array &$manifest, array &$files): void {
            $name = 'records/contacts.jsonl';
            $files[$name] = str_replace('"type":"customer"', '"type":"customer","type":"supplier"', $files[$name]);
            foreach ($manifest['files'] as &$file) {
                if ($file['path'] === $name) {
                    $file['bytes'] = strlen($files[$name]);
                    $file['sha256'] = hash('sha256', $files[$name]);
                }
            }
        });
        $this->reject($path, 'duplicate object field');
    }

    #[DataProvider('badRows')]
    public function test_unknown_fields_numeric_ids_tenant_injection_and_bad_types_fail(array $change, string $message): void
    {
        $records = $this->records();
        $records['contacts'][0] = array_replace($records['contacts'][0], $change);
        $this->reject($this->package(records: $records), $message);
    }

    public static function badRows(): array
    {
        return [[['id' => 9], 'identity'], [['company_id' => 99], 'identity'], [['company_ref' => 'companies:foreign'], 'source company'],
            [['ref' => 'users:1'], 'identity'], [['password' => 'synthetic'], 'schema'], [['disk' => 'local'], 'schema'],
            [['metadata' => ['contact_person' => 'Synthetic', 'secret' => 'synthetic']], 'schema'], [['name' => ['nested']], 'schema'],
            [['type' => 'administrator'], 'schema'], [['currency' => 'XXX'], 'schema'], [['name' => null], 'required field']];
    }

    public function test_duplicate_portable_refs_and_unresolved_or_wrong_entity_references_fail(): void
    {
        $records = $this->records();
        $records['contacts'][] = $records['contacts'][0];
        $this->reject($this->package(records: $records), 'duplicate portable');
        foreach (['contacts:missing', 'actors:owner', 1] as $reference) {
            $records = $this->records();
            $records['projects'] = [['ref' => 'projects:job', 'company_ref' => 'companies:source', 'contact_id' => $reference, 'name' => 'Synthetic Project']];
            $this->reject($this->package(records: $records));
        }
    }

    #[DataProvider('dynamicTypes')]
    public function test_known_dynamic_source_references_must_resolve_to_the_exact_entity(string $type, string $target): void
    {
        foreach ([$target.':missing', 'actors:owner', 'source:'.str_repeat('a', 64)] as $reference) {
            $records = $this->records();
            $records['journal_entries'] = [['ref' => 'journal_entries:entry', 'company_ref' => 'companies:source',
                'entry_no' => 'SYNTHETIC-JRN', 'entry_date' => '2026-10-22', 'status' => 'posted', 'source_type' => $type, 'source_id' => $reference]];
            $this->reject($this->package(records: $records), 'source reference');
        }
    }

    public static function dynamicTypes(): array
    {
        return [['business_document', 'business_documents'], ['App\\Models\\BusinessDocument', 'business_documents'],
            ['quick_transaction', 'quick_transactions'], ['payment', 'payments'], ['migration_job', 'migration_jobs'],
            ['journal_reversal', 'journal_entries'], ['App\\Models\\Contact', 'contacts'], ['App\\Models\\Project', 'projects'],
            ['App\\Models\\FixedAsset', 'fixed_assets']];
    }

    public function test_unknown_composite_sources_are_provenance_only_and_cannot_claim_resolvable_records(): void
    {
        $records = $this->records();
        $records['journal_entries'] = [['ref' => 'journal_entries:entry', 'company_ref' => 'companies:source',
            'entry_no' => 'SYNTHETIC-JRN', 'entry_date' => '2026-10-22', 'status' => 'posted', 'source_type' => 'fixed_asset_depreciation',
            'source_id' => 'source:'.str_repeat('a', 64)]];
        self::assertSame(1, (new PackageInspector)->inspect($this->package(records: $records))['counts']['journal_entries']);
        $records['journal_entries'][0]['source_id'] = 'contacts:buyer';
        $this->reject($this->package(records: $records), 'non-authoritative');
    }

    public function test_attachment_morph_parents_and_other_dynamic_fields_are_checked(): void
    {
        foreach ([['App\\Models\\Contact', 'contacts:buyer'], ['App\\Models\\BusinessDocument', 'business_documents:missing'],
            ['App\\Models\\QuickTransaction', 'source:'.str_repeat('a', 64)]] as [$type, $reference]) {
            $records = $this->records();
            $records['attachments'] = [['ref' => 'attachments:evidence', 'company_ref' => 'companies:source', 'attachable_type' => $type,
                'attachable_id' => $reference, 'original_name' => 'synthetic.txt', 'mime_type' => 'text/plain', 'size' => 0, 'sha256' => hash('sha256', '')]];
            $this->reject($this->package(records: $records));
        }
        $records = $this->records();
        $records['audit_events'] = [['ref' => 'audit_events:event', 'company_ref' => 'companies:source', 'event' => 'synthetic.created',
            'auditable_type' => 'App\\Models\\Contact', 'auditable_id' => 'contacts:buyer']];
        self::assertSame(1, (new PackageInspector)->inspect($this->package(records: $records))['counts']['audit_events']);
        $records['audit_events'][0]['auditable_id'] = 'contacts:missing';
        $this->reject($this->package(records: $records), 'source reference');
        $records = $this->records();
        $records['bank_accounts'] = [['ref' => 'bank_accounts:bank', 'company_ref' => 'companies:source', 'name' => 'Synthetic Bank']];
        $records['bank_transactions'] = [['ref' => 'bank_transactions:row', 'company_ref' => 'companies:source', 'bank_account_id' => 'bank_accounts:bank',
            'matched_type' => 'quick_transaction', 'matched_id' => 'quick_transactions:missing']];
        $this->reject($this->package(records: $records), 'source reference');
    }

    private function document(): array
    {
        return ['ref' => 'business_documents:invoice', 'company_ref' => 'companies:source', 'type' => 'invoice', 'number' => 'SYNTHETIC-INV',
            'status' => 'posted', 'issue_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1.00000000',
            'subtotal_minor' => 10000, 'tax_minor' => 750, 'total_minor' => 10750, 'balance_minor' => 10750];
    }

    public function test_nested_numeric_ids_and_account_bucket_keys_are_not_import_identifiers(): void
    {
        foreach ([['presentation' => ['bank_account_ids' => [9]]], ['presentation' => ['signatory_ids' => ['actors:owner']]],
            ['metadata' => ['base_details' => ['9' => 10000]]], ['presentation_snapshot' => ['banks' => [['id' => 9, 'name' => 'Historical Bank']]]],
            ['presentation_snapshot' => ['banks' => [['id' => 'unknown:9', 'name' => 'Historical Bank']]]]] as $change) {
            $records = $this->records();
            $records['business_documents'] = [array_replace($this->document(), $change)];
            $this->reject($this->package(records: $records));
        }
    }

    public function test_historical_raster_bytes_are_checked_and_snapshot_master_refs_may_outlive_masters(): void
    {
        $records = $this->records();
        $image = 'data:image/png;base64,'.base64_encode(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII='));
        $records['business_documents'] = [$this->document() + ['presentation_snapshot' => ['schema_version' => 1, 'logo_data' => $image,
            'banks' => [['id' => 'bank_accounts:archived', 'name' => 'Historical Bank']]]]];
        $inspector = new PackageInspector;
        $path = $this->package(records: $records);
        $result = $inspector->inspect($path);
        $roundTrip = array_values(array_filter(iterator_to_array($inspector->rows($path, $result['manifest'])), fn (array $row): bool => $row['entity'] === 'business_documents'));
        self::assertSame($image, $roundTrip[0]['record']['presentation_snapshot']['logo_data']);
        self::assertSame('1.00000000', $roundTrip[0]['record']['exchange_rate']);
        self::assertSame('bank_accounts:archived', $roundTrip[0]['record']['presentation_snapshot']['banks'][0]['id']);
        $records['business_documents'][0]['presentation_snapshot']['logo_data'] = 'data:image/png;base64,'.base64_encode('Synthetic non-image content');
        $this->reject($this->package(records: $records), 'snapshot image');
    }

    public function test_unknown_attachment_owner_and_executable_content_disguised_as_text_fail(): void
    {
        foreach (['owner', 'content', 'mime'] as $variant) {
            $path = $this->package(function (array &$manifest, array &$files) use ($variant): void {
                $name = 'files/11111111-1111-4111-8111-111111111111.txt';
                $files[$name] = $variant === 'content' ? '<?php echo "Synthetic";' : 'Synthetic evidence';
                $manifest['files'][] = ['path' => $name, 'kind' => 'attachment', 'bytes' => strlen($files[$name]), 'sha256' => hash('sha256', $files[$name]),
                    'mime_type' => $variant === 'mime' ? 'application/x-httpd-php' : 'text/plain',
                    'record_ref' => $variant === 'owner' ? 'contacts:missing' : 'contacts:buyer'];
            });
            $this->reject($path);
        }
    }

    #[DataProvider('limits')]
    public function test_archive_file_record_count_and_expansion_limits_fail_before_unbounded_work(string $key, int $limit): void
    {
        $this->configuration->set('portability.'.$key, $limit);
        $this->reject($this->package());
    }

    public static function limits(): array
    {
        return [['max_archive_bytes', 100], ['max_files', 2], ['max_expanded_bytes', 100], ['max_file_bytes', 100],
            ['max_record_bytes', 50], ['max_records', 2]];
    }

    public function test_compression_ratio_bombs_and_oversized_json_lines_are_rejected(): void
    {
        $this->configuration->set('portability.max_ratio', 3);
        $this->reject($this->package(records: ['contacts' => array_fill(0, 30, $this->records()['contacts'][0])]), 'compression ratio');
        $this->configuration->set('portability.max_ratio', 200);
        $this->configuration->set('portability.max_record_bytes', 300);
        $records = $this->records();
        $records['contacts'][0]['name'] = str_repeat('Synthetic ', 150);
        $this->reject($this->package(records: $records), 'record exceeds');
    }

    public function test_encrypted_entries_are_rejected_without_requesting_a_password(): void
    {
        $path = $this->package(after: function (ZipArchive $zip): void {
            self::assertTrue($zip->setEncryptionName('records/contacts.jsonl', ZipArchive::EM_AES_256, 'Synthetic archive password'));
        });
        $this->reject($path, 'Encrypted');
    }

    public function test_crc_corruption_and_manifest_substitution_are_rejected_before_rows_are_yielded(): void
    {
        $path = $this->directory.'/crc.zip';
        $this->rawZip($path, [['manifest.json', '{}']], corrupt: true);
        $this->reject($path);
        $path = $this->package();
        $inspector = new PackageInspector;
        $manifest = $inspector->inspect($path)['manifest'];
        $manifest['source_company']['name'] = 'Substituted Source';
        $yielded = false;
        try {
            foreach ($inspector->rows($path, $manifest) as $row) {
                $yielded = true;
            }
            self::fail('Substituted manifest was accepted.');
        } catch (DomainException $exception) {
            self::assertStringContainsString('manifest changed', $exception->getMessage());
        }
        self::assertFalse($yielded);
    }

    public function test_malformed_json_blank_lines_and_excessive_depth_fail_even_with_recomputed_hashes(): void
    {
        foreach (["{invalid}\n", "\n", '{"ref":"contacts:buyer","metadata":'.str_repeat('[', 40).'0'.str_repeat(']', 40)."}\n"] as $payload) {
            $path = $this->package(function (array &$manifest, array &$files) use ($payload): void {
                $name = 'records/contacts.jsonl';
                $files[$name] = $payload;
                foreach ($manifest['files'] as &$file) {
                    if ($file['path'] === $name) {
                        $file['bytes'] = strlen($payload);
                        $file['sha256'] = hash('sha256', $payload);
                    }
                }
            });
            $this->reject($path);
        }
    }

    public function test_actual_record_count_and_structural_json_bombs_cannot_hide_behind_valid_checksums(): void
    {
        foreach (['count', 'structure'] as $variant) {
            $path = $this->package(function (array &$manifest, array &$files) use ($variant): void {
                $name = 'records/contacts.jsonl';
                $files[$name] = $variant === 'count'
                    ? $files[$name].str_replace('contacts:buyer', 'contacts:second', $files[$name])
                    : '{"values":['.implode(',', array_fill(0, 20002, '0'))."]}\n";
                foreach ($manifest['files'] as &$file) {
                    if ($file['path'] === $name) {
                        $file['bytes'] = strlen($files[$name]);
                        $file['sha256'] = hash('sha256', $files[$name]);
                    }
                }
            }, after: function (ZipArchive $zip): void {
                $zip->setCompressionName('records/contacts.jsonl', ZipArchive::CM_STORE);
            });
            $this->reject($path, $variant === 'count' ? 'record counts' : 'too many fields');
        }
    }

    public function test_manifest_has_its_own_one_mebibyte_limit(): void
    {
        $path = $this->package(after: function (ZipArchive $zip): void {
            $zip->addFromString('manifest.json', $zip->getFromName('manifest.json').str_repeat(' ', 1048576));
            $zip->setCompressionName('manifest.json', ZipArchive::CM_STORE);
        });
        $this->reject($path, 'manifest exceeds 1 MiB');
    }

    private function rawZip(string $path, array $entries, bool $corrupt = false): void
    {
        $body = $directory = '';
        foreach ($entries as [$name, $content]) {
            $crc = crc32($content);
            $size = strlen($content);
            $offset = strlen($body);
            $payload = $corrupt ? str_repeat('X', $size) : $content;
            $body .= pack('VvvvvvVVVvv', 0x04034B50, 20, 0, 0, 0, 0, $crc, $size, $size, strlen($name), 0).$name.$payload;
            $directory .= pack('VvvvvvvVVVvvvvvVV', 0x02014B50, 20, 20, 0, 0, 0, 0, $crc, $size, $size, strlen($name), 0, 0, 0, 0, 0, $offset).$name;
        }
        file_put_contents($path, $body.$directory.pack('VvvvvVVv', 0x06054B50, 0, 0, count($entries), count($entries), strlen($directory), strlen($body), 0));
    }
}
