<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use App\Support\HelpTopicRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

final class HelpFoundationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    private function fixture(bool $withPermissions = true): array
    {
        $user = User::create(['name' => 'Synthetic Help User', 'username' => Str::random(12),
            'email' => Str::random(12).'@example.test', 'password' => 'Synthetic!Password123', 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Help Company', 'slug' => Str::lower(Str::random(12)),
            'base_currency' => 'NGN', 'timezone' => 'Africa/Lagos']);
        if ($withPermissions) {
            app(CompanyBootstrapService::class)->bootstrap($company, $user);
        } else {
            $company->users()->attach($user->id, ['status' => 'active']);
        }

        return [$user, $company];
    }

    public function test_help_and_tour_preferences_require_an_authenticated_company_member(): void
    {
        $this->get('/help')->assertRedirect('/login');
        $this->get('/help/studio')->assertRedirect('/login');
        $this->patch('/profile/help-preferences', ['tour_id' => 'first-document-v1', 'status' => 'completed'])->assertRedirect('/login');
    }

    public function test_registry_has_complete_unique_deep_link_topics_and_safe_screen_links(): void
    {
        $topics = HelpTopicRegistry::all();
        self::assertGreaterThanOrEqual(13, count($topics));
        self::assertCount(count($topics), array_unique(array_column($topics, 'id')));
        foreach ($topics as $topic) {
            self::assertMatchesRegularExpression('/^[a-z][a-z0-9-]+$/', $topic['id']);
            self::assertSame($topic, HelpTopicRegistry::find($topic['id']));
            foreach (['title', 'summary', 'why', 'when', 'example'] as $field) {
                self::assertNotEmpty($topic[$field]);
            }
            self::assertGreaterThanOrEqual(3, count($topic['steps']));
            self::assertStringStartsWith('/', $topic['screenHref']);
            self::assertStringNotContainsString('://', $topic['screenHref']);
        }
        self::assertNull(HelpTopicRegistry::find('unknown'));
    }

    public function test_exact_topic_routes_work_and_unknown_topics_are_not_a_generic_fallback(): void
    {
        [$user, $company] = $this->fixture();
        $this->actingAs($user)->withSession(['company_id' => $company->id]);
        $this->get('/help')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('Help/Index')->where('selectedTopic', null)->has('topics', count(HelpTopicRegistry::all())));
        foreach (['studio', 'customers', 'line-items', 'vat', 'exchange-rates', 'payment-terms', 'banks', 'signatories', 'templates', 'preview-export', 'snapshots', 'document-types', 'document-numbering',
            'backup-basics', 'business-data-export', 'user-scoped-export', 'restore-inspection', 'duplicate-detection', 'conflict-resolution', 'posted-record-protection', 'backup-file-safety', 'synced-folder-backups', 'operator-vs-company-backup'] as $topic) {
            $this->get('/help/'.$topic)->assertOk()->assertInertia(fn (Assert $page) => $page->component('Help/Index')->where('selectedTopic', $topic));
        }
        $this->get('/help/does-not-exist')->assertNotFound();
        self::assertSame(0, DB::table('journal_entries')->count());
    }

    public function test_help_is_available_without_accounting_permissions_but_links_do_not_bypass_them(): void
    {
        [$user, $company] = $this->fixture(false);
        $this->actingAs($user)->withSession(['company_id' => $company->id])->get('/help/exchange-rates')
            ->assertOk()->assertInertia(fn (Assert $page) => $page->component('Help/Index')
            ->where('selectedTopic', 'exchange-rates')->where('topics.4.screenHref', null)
            ->missing('topics.4.permission'));
        $this->get('/admin/settings')->assertForbidden();
    }

    public function test_tour_preference_merge_is_personal_and_preserves_unrelated_preferences(): void
    {
        [$user, $company] = $this->fixture();
        [$other] = $this->fixture();
        $user->update(['preferences' => ['theme' => 'dark', 'experience_mode' => 'simple', 'custom_existing' => ['preserve' => true]]]);
        $other->update(['preferences' => ['theme' => 'light']]);
        $this->actingAs($user)->withSession(['company_id' => $company->id])->from('/documents/quote/create')
            ->patch('/profile/help-preferences', ['tour_id' => 'first-document-v1', 'status' => 'dismissed',
                'user_id' => $other->id, 'preferences' => ['theme' => 'light']])
            ->assertRedirect('/documents/quote/create')->assertSessionHasNoErrors();
        $saved = $user->fresh()->preferences;
        self::assertSame('dark', $saved['theme']);
        self::assertSame('simple', $saved['experience_mode']);
        self::assertSame(['preserve' => true], $saved['custom_existing']);
        self::assertSame('dismissed', $saved['help_tours']['first-document-v1']['status']);
        self::assertNotEmpty($saved['help_tours']['first-document-v1']['updated_at']);
        self::assertSame(['theme' => 'light'], $other->fresh()->preferences);
        $this->patch('/profile/help-preferences', ['tour_id' => 'first-document-v1', 'status' => 'completed'])->assertSessionHasNoErrors();
        self::assertSame('completed', $user->fresh()->preferences['help_tours']['first-document-v1']['status']);
        self::assertSame(0, DB::table('journal_entries')->count());
    }

    public function test_unknown_tour_versions_and_statuses_cannot_write_arbitrary_preferences(): void
    {
        [$user, $company] = $this->fixture();
        $user->update(['preferences' => ['theme' => 'dark']]);
        $this->actingAs($user)->withSession(['company_id' => $company->id]);
        foreach ([['tour_id' => '../../role', 'status' => 'completed'], ['tour_id' => 'first-document-v2', 'status' => 'completed'],
            ['tour_id' => 'first-document-v1', 'status' => 'owner'], ['status' => 'dismissed']] as $payload) {
            $this->patchJson('/profile/help-preferences', $payload)->assertUnprocessable();
            self::assertSame(['theme' => 'dark'], $user->fresh()->preferences);
        }
    }

    public function test_a_foreign_company_session_cannot_change_tour_preferences(): void
    {
        [$user] = $this->fixture();
        [, $foreignCompany] = $this->fixture();
        $this->actingAs($user)->withSession(['company_id' => $foreignCompany->id])
            ->patch('/profile/help-preferences', ['tour_id' => 'first-document-v1', 'status' => 'completed'])->assertForbidden();
        self::assertNull($user->fresh()->preferences);
    }
}
