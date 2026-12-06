<?php

namespace Tests\Unit;

use App\Services\Portability\PortableSchema;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/** Pure schema tests deliberately require no Laravel application or database. */
class PortableSchemaTest extends TestCase
{
    public function test_registry_has_complete_core_inventory_and_child_ownership_dependencies(): void
    {
        $entities = PortableSchema::entities();
        foreach (['companies', 'actors', 'accounts', 'contacts', 'projects', 'fixed_assets', 'business_documents', 'business_document_lines',
            'quick_transactions', 'journal_entries', 'journal_lines', 'payments', 'payment_allocations', 'bank_accounts', 'bank_transactions',
            'bank_reconciliations', 'tax_codes', 'tax_returns', 'currency_rates', 'signatories', 'attachments', 'settings', 'number_sequences',
            'migration_jobs', 'migration_items', 'migration_imports', 'employees', 'payroll_runs', 'payroll_lines', 'products', 'stock_movements'] as $name) {
            self::assertArrayHasKey($name, $entities);
        }
        self::assertSame(['business_document_id', 'business_documents'], $entities['business_document_lines']['owner']);
        self::assertSame(['payment_id', 'payments'], $entities['payment_allocations']['owner']);
        self::assertSame('business_documents', $entities['payment_allocations']['refs']['business_document_id']);
        self::assertSame('actors', $entities['business_documents']['refs']['created_by']);
        foreach ($entities as $definition) {
            self::assertSame([], array_intersect($definition['fields'], $definition['json']));
            foreach ($definition['refs'] as $target) {
                self::assertArrayHasKey($target, $entities);
            }
        }
    }

    public function test_actor_descriptors_never_export_authentication_or_unrelated_personal_fields(): void
    {
        self::assertSame(['id' => 7, 'name' => 'Synthetic Actor', 'display_name' => 'Synthetic'], PortableSchema::sanitize('actors', [
            'id' => 7, 'name' => 'Synthetic Actor', 'display_name' => 'Synthetic', 'email' => 'private@example.test', 'phone' => '123',
            'password' => 'synthetic-password-hash', 'remember_token' => 'synthetic-token', 'preferences' => ['secret' => 'synthetic-secret'],
            'avatar_path' => 'private/avatar.png', 'company_id' => 99, 'created_at' => '2026-10-22',
        ]));
        self::assertArrayNotHasKey('users', PortableSchema::entities());
    }

    public function test_company_and_attachment_paths_and_unknown_fields_are_stripped(): void
    {
        $company = PortableSchema::sanitize('companies', ['id' => 1, 'name' => 'Synthetic', 'base_currency' => 'NGN',
            'logo_path' => 'companies/1/branding/private.png', 'APP_KEY' => 'synthetic-private-key']);
        self::assertSame(['id' => 1, 'name' => 'Synthetic', 'base_currency' => 'NGN'], $company);
        $attachment = PortableSchema::sanitize('attachments', ['id' => 3, 'company_id' => 1, 'attachable_type' => 'App\\Models\\BusinessDocument',
            'attachable_id' => 2, 'original_name' => 'synthetic.pdf', 'mime_type' => 'application/pdf', 'size' => 10, 'sha256' => str_repeat('a', 64),
            'disk' => 'local', 'path' => '../../.env', 'password' => 'synthetic']);
        self::assertArrayNotHasKey('disk', $attachment);
        self::assertArrayNotHasKey('path', $attachment);
        self::assertSame(2, $attachment['attachable_id']);
    }

    public function test_settings_exclude_global_encrypted_mail_ai_auth_and_unknown_rows(): void
    {
        foreach ([['company_id' => null, 'key' => 'default_theme'], ['company_id' => 1, 'key' => 'default_theme', 'encrypted' => true],
            ['company_id' => 1, 'key' => 'smtp_password'], ['company_id' => 1, 'key' => 'smtp_host'], ['company_id' => 1, 'key' => 'ai_mode'],
            ['company_id' => 1, 'key' => 'registration_enabled'], ['company_id' => 1, 'key' => 'unknown']] as $row) {
            self::assertSame([], PortableSchema::sanitize('settings', $row + ['value' => 'synthetic-sensitive']));
        }
        $theme = PortableSchema::sanitize('settings', ['id' => 1, 'company_id' => 1, 'group' => 'general', 'key' => 'default_theme', 'value' => 'dark', 'encrypted' => false]);
        self::assertSame('dark', $theme['value']);
        self::assertArrayNotHasKey('encrypted', $theme);
    }

    public function test_document_snapshots_keep_exact_historical_values_images_and_only_known_nested_fields(): void
    {
        $image = 'data:image/png;base64,'.base64_encode('synthetic-image-bytes');
        $clean = PortableSchema::sanitize('business_documents', ['id' => 2, 'company_id' => 1, 'number' => 'INV-000002', 'exchange_rate' => '1500.12345678',
            'customer_snapshot' => ['name' => 'Saved Buyer', 'tax_id' => 'SYNTHETIC-TAX', 'password' => 'synthetic-private'],
            'presentation_snapshot' => ['schema_version' => 1, 'company' => ['name' => 'Historical Company', 'tin' => 'SYNTHETIC-TIN', 'logo_path' => 'private'],
                'banks' => [['id' => 3, 'name' => 'Saved Account', 'account_number' => '0000000011', 'ledger_account_id' => 8]],
                'signatories' => [['id' => 4, 'name' => 'Saved Signer', 'signature_data' => $image, 'signature_path' => 'private']],
                'logo_data' => $image, 'payment_schedule' => [['label' => 'Advance', 'percentage' => '70.00', 'amount_minor' => 7001]], 'secret' => 'synthetic-private'],
            'signature_confirmation' => ['version' => 1, 'kind' => 'facsimile_presentation', 'user_id' => 7, 'review_sha256' => str_repeat('b', 64),
                'signatory' => ['id' => 4, 'name' => 'Saved Signer', 'authorized_user_id' => 7], 'token' => 'synthetic-private'],
            'metadata' => ['base_total_minor' => 15001235, 'base_details' => ['8' => 15001235], 'detail_subtotals' => ['8' => 10000],
                'customer_saved_from_document' => true, 'api_key' => 'synthetic-private']]);
        self::assertSame('1500.12345678', $clean['exchange_rate']);
        self::assertSame($image, $clean['presentation_snapshot']['signatories'][0]['signature_data']);
        self::assertSame('0000000011', $clean['presentation_snapshot']['banks'][0]['account_number']);
        self::assertSame(7, $clean['signature_confirmation']['user_id']);
        self::assertSame(['8' => 15001235], $clean['metadata']['base_details']);
        self::assertStringNotContainsString('synthetic-private', json_encode($clean));
        self::assertArrayNotHasKey('ledger_account_id', $clean['presentation_snapshot']['banks'][0]);
    }

    public function test_known_line_tax_custom_columns_and_document_defaults_are_sanitized_without_recalculation(): void
    {
        $line = PortableSchema::sanitize('business_document_lines', ['metadata' => json_encode(['tax' => ['code' => 'VAT7.5', 'name' => 'Historic VAT', 'rate' => '0.075000', 'secret' => 'private'],
            'custom_values' => ['serial' => 'SYNTHETIC-001'], 'token' => 'private']), 'unit_price_minor' => 12345]);
        self::assertSame('0.075000', $line['metadata']['tax']['rate']);
        self::assertSame(['serial' => 'SYNTHETIC-001'], $line['metadata']['custom_values']);
        $setting = PortableSchema::sanitize('settings', ['company_id' => 1, 'group' => 'documents', 'key' => 'document_defaults', 'value' => json_encode([
            'currency' => 'NGN', 'bank_account_ids' => [3], 'payment_terms' => ['mode' => 'percentage', 'stages' => [['label' => 'Full', 'percentage' => '100', 'token' => 'private']]],
            'presentation' => ['schema_version' => 1, 'reference_visible' => false, 'columns' => [['key' => 'description', 'label' => 'Item', 'visible' => true, 'css' => 'unsafe']]],
            'smtp_password' => 'private'])]);
        self::assertSame([3], $setting['value']['bank_account_ids']);
        self::assertFalse($setting['value']['presentation']['reference_visible']);
        self::assertStringNotContainsString('private', json_encode($setting));
        self::assertArrayNotHasKey('css', $setting['value']['presentation']['columns'][0]);
    }

    public function test_audit_and_migration_exports_have_no_raw_payloads_paths_or_provenance(): void
    {
        $audit = PortableSchema::sanitize('audit_events', ['id' => 1, 'company_id' => 2, 'user_id' => 3, 'event' => 'document.posted', 'auditable_type' => 'App\\Models\\BusinessDocument',
            'auditable_id' => 4, 'created_at' => '2026-10-22T12:00:00Z', 'ip_address' => '127.0.0.1', 'user_agent' => 'Synthetic',
            'before' => ['password' => 'private'], 'after' => ['path' => 'private'], 'metadata' => ['token' => 'private']]);
        self::assertSame(['id', 'company_id', 'created_at', 'user_id', 'event', 'auditable_type', 'auditable_id'], array_keys($audit));
        $migration = PortableSchema::sanitize('migration_jobs', ['id' => 1, 'source_sha256' => str_repeat('c', 64), 'source_path' => 'private', 'summary' => ['text_preview' => 'private'], 'detected_periods' => '[2025,2026]']);
        self::assertSame([2025, 2026], $migration['detected_periods']);
        self::assertArrayNotHasKey('source_path', $migration);
        self::assertArrayNotHasKey('summary', $migration);
        self::assertArrayNotHasKey('provenance', PortableSchema::sanitize('migration_items', ['source_label' => 'Synthetic balance', 'provenance' => ['path' => 'private']]));
    }

    public function test_portable_reference_rows_validate_without_authoritative_numeric_id_assumptions(): void
    {
        $row = ['ref' => 'business_documents:7', 'company_ref' => 'companies:1', 'type' => 'invoice', 'number' => 'INV-7', 'status' => 'posted',
            'contact_id' => 'contacts:2', 'created_by' => 'actors:3', 'issue_date' => '2026-10-22', 'currency' => 'NGN', 'exchange_rate' => '1.00000000',
            'subtotal_minor' => 10000, 'tax_minor' => 750, 'total_minor' => 10750, 'source_document_id' => null,
            'metadata' => ['base_details' => ['accounts:4' => 10000]],
            'signature_confirmation' => ['user_id' => 'actors:3', 'signatory' => ['id' => 'signatories:5', 'name' => 'Synthetic']]];
        self::assertSame([], PortableSchema::validateRow('business_documents', $row));
        self::assertSame([], PortableSchema::validateRow('journal_entries', ['ref' => 'journal_entries:1', 'company_ref' => 'companies:1', 'source_id' => 'source:'.str_repeat('a', 64)]));
        self::assertNotEmpty(PortableSchema::validateRow('business_documents', array_replace($row, ['contact_id' => 'actors:2'])));
        self::assertSame([], PortableSchema::validateRow('contacts', ['ref' => 'contacts:opaque_Buyer-32', 'company_ref' => 'companies:sourceHash']));
        self::assertSame(['accounts:opaque_ledger' => 10000], PortableSchema::sanitize('business_documents', ['metadata' => ['base_details' => ['accounts:opaque_ledger' => 10000]]])['metadata']['base_details']);
        self::assertSame('1500.12345678', PortableSchema::sanitize('business_documents', ['exchange_rate' => 1500.12345678])['exchange_rate']);
        self::assertSame('0.00000001', PortableSchema::sanitize('currency_rates', ['rate' => 0.00000001])['rate']);
    }

    public function test_contact_tax_profile_is_optional_and_validated_in_portable_rows(): void
    {
        $legacy = ['ref' => 'contacts:opaque_Buyer-32', 'company_ref' => 'companies:sourceHash', 'type' => 'customer', 'name' => 'Synthetic buyer'];
        self::assertSame(PortableSchema::sanitize('contacts', $legacy), PortableSchema::sanitize('contacts',
            $legacy + ['registration_number' => null, 'entity_type' => null, 'token' => 'excluded']));
        $profile = $legacy + ['registration_number' => '0000042', 'entity_type' => 'company'];
        self::assertSame([], PortableSchema::validateRow('contacts', $profile));
        self::assertSame('0000042', PortableSchema::sanitize('contacts', $profile)['registration_number']);
        foreach ([['entity_type' => 'unrecognized'], ['registration_number' => 42],
            ['registration_number' => "BN\n000042"], ['registration_number' => ' RC 000042'],
            ['registration_number' => str_repeat('X', 101)]] as $invalid) {
            self::assertNotEmpty(PortableSchema::validateRow('contacts', $legacy + $invalid));
        }
    }

    public function test_validation_rejects_unknown_fields_bad_dates_currencies_decimals_and_unsafe_images(): void
    {
        foreach ([['password' => 'synthetic'], ['issue_date' => '2026-02-30'], ['currency' => 'XXX'], ['total_minor' => '9007199254740992'],
            ['exchange_rate' => '1e3'], ['exchange_rate' => '0'], ['status' => 'sent'], ['contact_id' => '../1'],
            ['presentation_snapshot' => ['logo_data' => 'data:image/svg+xml;base64,AAAA']],
            ['presentation_snapshot' => ['company' => ['name' => 'Synthetic', 'password' => 'unsafe']]]] as $row) {
            self::assertNotEmpty(PortableSchema::validateRow('business_documents', $row), json_encode($row));
        }
    }

    public function test_unrecognized_entities_and_oversized_nested_collections_are_rejected(): void
    {
        self::assertNotEmpty(PortableSchema::excludedSections());
        self::assertNotEmpty(PortableSchema::validateRow('users', ['name' => 'Synthetic']));
        try {
            PortableSchema::sanitize('users', []);
            self::fail('Unknown table accepted.');
        } catch (InvalidArgumentException) {
            self::assertTrue(true);
        }
        $this->expectException(InvalidArgumentException::class);
        PortableSchema::sanitize('document_templates', ['schema' => ['columns' => array_fill(0, 12, ['key' => 'description'])]]);
    }

    public function test_document_adjustments_approval_artwork_and_multiline_description_are_portable(): void
    {
        $row = ['metadata' => ['approval' => ['user_id' => 'actors:1', 'at' => '2026-10-24T10:00:00Z', 'review_sha256' => str_repeat('a', 64)],
            'document_adjustments' => ['input' => ['account_id' => 'accounts:4', 'tax_code_id' => 'tax_codes:2', 'sales_category' => 'Services', 'discount_type' => 'percentage', 'discount_value' => '10'], 'discount_minor' => 100]],
            'presentation' => ['layout' => ['header_mode' => 'artwork_replace', 'tin_visible' => true, 'vat_visible' => false]]];
        self::assertSame([], PortableSchema::validateRow('business_documents', $row));
        $unsafe = $row;
        $unsafe['metadata']['document_adjustments']['input']['account_id'] = 'actors:4';
        self::assertNotEmpty(PortableSchema::validateRow('business_documents', $unsafe));
        $clean = PortableSchema::sanitize('business_documents', ['metadata' => ['approval' => ['user_id' => 1, 'at' => '2026-10-24T10:00:00Z', 'review_sha256' => str_repeat('a', 64), 'secret' => 'unsafe']]]);
        self::assertArrayNotHasKey('secret', $clean['metadata']['approval']);
        self::assertSame([], PortableSchema::validateRow('business_document_lines', ['description' => str_repeat('x', 4000)]));
        self::assertSame([], PortableSchema::validateRow('business_document_lines', ['description' => str_repeat('ọ', 4000)]));
        self::assertNotEmpty(PortableSchema::validateRow('business_document_lines', ['description' => str_repeat('x', 4001)]));
    }
}
