<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\AIActivity;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Services\AIFinancialContextBuilder;
use App\Services\JournalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\CreatesSyntheticCompany;
use Tests\TestCase;

class FreeTierAiAssistantTest extends TestCase
{
    use CreatesSyntheticCompany, RefreshDatabase;

    public function test_admin_can_configure_encrypted_gemini_free_key_and_ask_with_read_only_financial_context(): void
    {
        [$company, $owner] = $this->companyFixture();
        config(['services.ntk_ai.mode' => 'assist', 'services.ntk_ai.allow_paid_fallback' => false]);

        // Post one real revenue entry so the read-only financial snapshot has real numbers
        $cash = Account::where('company_id', $company->id)->where('code', '1000')->firstOrFail();
        $sales = Account::where('company_id', $company->id)->where('code', '4000')->firstOrFail();
        app(JournalService::class)->post($company->id, $company->localNow()->toDateString(), 'Test sale', [
            ['account_id' => $cash->id, 'debit_minor' => 250000, 'credit_minor' => 0],
            ['account_id' => $sales->id, 'debit_minor' => 0, 'credit_minor' => 250000],
        ], 'manual_journal', null, $owner->id);

        $this->put('/admin/settings/ai', [
            'ai_mode' => 'assist',
            'ai_chat_enabled' => true,
            'ai_provider' => 'gemini',
            'ai_model' => 'gemini-2.5-flash',
            'ai_api_key' => 'AIza-synthetic-free-gemini-key',
        ])->assertRedirect()->assertSessionHasNoErrors();

        // Key is encrypted at rest and never exposed in Admin Settings Inertia props
        $row = Setting::where('company_id', $company->id)->where('key', 'ai_api_key')->sole();
        $this->assertTrue($row->encrypted);
        $this->assertNotSame('AIza-synthetic-free-gemini-key', $row->value);

        $this->get('/admin/settings')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('settings.ai_provider', 'gemini')
            ->where('settings.ai_model', 'gemini-2.5-flash')
            ->where('settings.ai_api_key_configured', true)
            ->missing('settings.ai_api_key')
            ->where('aiPolicy.provider_configured', true)
        );

        Http::fake([
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent' => Http::response([
                'candidates' => [[
                    'content' => ['parts' => [['text' => 'Your posted revenue this month is NGN 2,500.00 with zero expenses.']]],
                ]],
            ], 200),
        ]);

        $this->post('/ai', ['message' => 'Summarize this month profit'])
            ->assertRedirect()
            ->assertSessionHasNoErrors()
            ->assertSessionHas('ai_response', fn ($resp) => is_array($resp)
                && str_contains($resp['answer'], '2,500.00')
                && $resp['provider'] === 'Google Gemini (Free Tier)'
                && $resp['model'] === 'gemini-2.5-flash'
                && $resp['paid'] === false
                && $resp['untrusted'] === true
            );

        // API key sent strictly via header (never query string) and financial snapshot included
        Http::assertSent(function ($request) {
            $body = $request->data();
            $promptText = $body['contents'][0]['parts'][0]['text'] ?? '';

            return $request->hasHeader('x-goog-api-key', 'AIza-synthetic-free-gemini-key')
                && ! str_contains($request->url(), 'AIza-synthetic-free-gemini-key')
                && str_contains($promptText, '2500.00');
        });

        // No additional journal entries were created by AI; activity logged as non-paid
        $this->assertDatabaseCount('journal_entries', 1);
        $activity = AIActivity::where('company_id', $company->id)->latest('id')->firstOrFail();
        $this->assertSame('success', $activity->status);
        $this->assertFalse((bool) $activity->paid);
    }

    public function test_groq_and_openrouter_free_tier_work_and_paid_openrouter_models_are_rejected(): void
    {
        [$company] = $this->companyFixture();
        config(['services.ntk_ai.mode' => 'chat', 'services.ntk_ai.allow_paid_fallback' => false]);

        // Paid OpenRouter model rejected (and plaintext key never flashed to session)
        $this->put('/admin/settings/ai', [
            'ai_mode' => 'chat',
            'ai_chat_enabled' => true,
            'ai_provider' => 'openrouter_free',
            'ai_model' => 'openai/gpt-4o',
            'ai_api_key' => 'sk-or-never-flash-secret',
        ])->assertRedirect()->assertSessionHasErrors(['ai_model']);
        $this->assertStringNotContainsString('sk-or-never-flash-secret', json_encode(session()->all()));

        // Approved Groq free model succeeds
        $this->put('/admin/settings/ai', [
            'ai_mode' => 'chat',
            'ai_chat_enabled' => true,
            'ai_provider' => 'groq',
            'ai_model' => 'llama-3.3-70b-versatile',
            'ai_api_key' => 'gsk-synthetic-free-groq-key',
        ])->assertRedirect()->assertSessionHasNoErrors();

        Http::fake([
            'https://api.groq.com/openai/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Advisory reply from Groq free tier.']]],
            ], 200),
            'https://openrouter.ai/api/v1/chat/completions' => Http::response([
                'choices' => [['message' => ['content' => 'Advisory reply from OpenRouter :free model.']]],
            ], 200),
        ]);

        $this->post('/ai', ['message' => 'Explain trial balance'])
            ->assertRedirect()
            ->assertSessionHas('ai_response', fn ($r) => $r['provider'] === 'Groq (Free Tier)' && $r['paid'] === false);

        // Switch to OpenRouter :free model
        $this->put('/admin/settings/ai', [
            'ai_mode' => 'chat',
            'ai_chat_enabled' => true,
            'ai_provider' => 'openrouter_free',
            'ai_model' => 'meta-llama/llama-3.3-70b-instruct:free',
            'ai_api_key' => 'sk-or-synthetic-free-key',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->post('/ai', ['message' => 'Explain cash flow'])
            ->assertRedirect()
            ->assertSessionHas('ai_response', fn ($r) => $r['provider'] === 'OpenRouter (Free Tier)' && $r['paid'] === false);

        // Clearing API key removes stored key cleanly
        $this->put('/admin/settings/ai', [
            'ai_mode' => 'off',
            'ai_chat_enabled' => false,
            'ai_provider' => 'openrouter_free',
            'clear_ai_api_key' => true,
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->get('/admin/settings')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('settings.ai_api_key_configured', false)
            ->where('aiPolicy.provider_configured', false)
        );
    }

    public function test_financial_context_respects_user_permissions(): void
    {
        [$company] = $this->companyFixture();
        $restricted = User::create([
            'name' => 'Limited User',
            'username' => 'limited_ai_user',
            'email' => 'limited-ai@example.test',
            'password' => 'StrongPass123!',
            'status' => 'active',
        ]);
        $company->users()->attach($restricted->id, ['status' => 'active', 'is_default' => true]);
        $role = Role::create(['company_id' => $company->id, 'name' => 'AI Only', 'slug' => 'ai-only']);
        $aiPerm = Permission::where('slug', 'ai.use')->first();
        if ($aiPerm) {
            $role->permissions()->attach($aiPerm->id);
        }
        $restricted->roles()->attach($role->id, ['company_id' => $company->id]);

        $ctx = app(AIFinancialContextBuilder::class)->build($company, $restricted);
        $this->assertSame([], $ctx['scopes']);
        $this->assertArrayNotHasKey('this_month', $ctx['snapshot']);
        $this->assertArrayNotHasKey('receivables', $ctx['snapshot']);
        $this->assertArrayNotHasKey('vat_position', $ctx['snapshot']);
    }
}
