<?php

namespace App\Services;

use App\Models\AIActivity;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class AIEngineClient
{
    public const FREE_PROVIDERS = [
        'custom_proxy' => [
            'label' => 'Server Default / Custom Proxy',
            'models' => [],
        ],
        'gemini' => [
            'label' => 'Google Gemini (Free Tier)',
            'models' => [
                'gemini-2.5-flash' => 'Gemini 2.5 Flash (Recommended · Free Tier)',
                'gemini-2.5-flash-lite' => 'Gemini 2.5 Flash-Lite (Fastest · Free Tier)',
                'gemini-2.0-flash' => 'Gemini 2.0 Flash (Free Tier)',
            ],
        ],
        'groq' => [
            'label' => 'Groq (Free Tier)',
            'models' => [
                'llama-3.3-70b-versatile' => 'Llama 3.3 70B Versatile (Recommended · Free Tier)',
                'llama-3.1-8b-instant' => 'Llama 3.1 8B Instant (Ultra-Fast · Free Tier)',
            ],
        ],
        'openrouter_free' => [
            'label' => 'OpenRouter (Free :free Models Only)',
            'models' => [
                'meta-llama/llama-3.3-70b-instruct:free' => 'Llama 3.3 70B Instruct (:free)',
                'google/gemma-3-27b-it:free' => 'Gemma 3 27B (:free)',
                'mistralai/mistral-small-3.1-24b-instruct:free' => 'Mistral Small 3.1 24B (:free)',
            ],
        ],
    ];

    private const SYSTEM_PROMPT = 'You are an advisory-only accounting assistant for TSL Business ERP. '
        .'Use ONLY the read-only financial snapshot provided in the prompt when discussing company figures; '
        .'never invent amounts, invoices, or tax rates that are not in the snapshot. '
        .'You cannot create, edit, approve, delete, or post any accounting record or journal entry — '
        .'remind the user to verify all figures against their official ledger and reports. '
        .'Be concise, clear, and helpful for business owners and accountants.';

    /** Server policy is a ceiling. Agent mode has no approved tool registry and is unavailable. */
    public function effectiveMode(mixed $requested): string
    {
        $levels = ['off' => 0, 'chat' => 1, 'assist' => 2];
        $server = (string) config('services.ntk_ai.mode', 'off');
        if (! is_string($requested)) {
            return 'off';
        }
        if (! isset($levels[$server], $levels[$requested ?? '']) || $levels[$requested] > $levels[$server]) {
            return 'off';
        }

        return $requested;
    }

    public function companyProviderConfig(int $companyId): array
    {
        $settings = app(SettingService::class);
        $provider = (string) $settings->get($companyId, 'ai_provider', 'custom_proxy');
        if (! array_key_exists($provider, self::FREE_PROVIDERS)) {
            $provider = 'custom_proxy';
        }
        $model = (string) $settings->get($companyId, 'ai_model', '');
        $apiKey = (string) $settings->get($companyId, 'ai_api_key', '');
        $defaultModel = $this->defaultModelFor($provider);
        if ($model === '' || ($provider !== 'custom_proxy' && ! array_key_exists($model, self::FREE_PROVIDERS[$provider]['models']))) {
            $model = $defaultModel;
        }

        return [
            'provider' => $provider,
            'provider_label' => self::FREE_PROVIDERS[$provider]['label'],
            'model' => $model,
            'api_key_configured' => $apiKey !== '',
            'has_key' => $apiKey !== '',
        ];
    }

    public function defaultModelFor(string $provider): string
    {
        $models = self::FREE_PROVIDERS[$provider]['models'] ?? [];

        return $models ? (string) array_key_first($models) : '';
    }

    public function isProviderConfigured(int $companyId): bool
    {
        $cfg = $this->companyProviderConfig($companyId);
        if ($cfg['provider'] !== 'custom_proxy') {
            return $cfg['api_key_configured'];
        }

        return filled(config('services.ntk_ai.url')) && filled(config('services.ntk_ai.token'));
    }

    public function ask(int $company, ?int $user, string $mode, string $task, array $context): array
    {
        $mode = $this->effectiveMode($mode);
        if ($mode === 'off') {
            throw new RuntimeException('AI is disabled by company or server policy.');
        }

        $settings = app(SettingService::class);
        $provider = (string) $settings->get($company, 'ai_provider', 'custom_proxy');
        if (! array_key_exists($provider, self::FREE_PROVIDERS)) {
            $provider = 'custom_proxy';
        }

        if ($provider !== 'custom_proxy') {
            return $this->askFreeDirectProvider($company, $user, $mode, $task, $provider, $context, $settings);
        }

        return $this->askCustomProxy($company, $user, $mode, $task, $context);
    }

    private function askFreeDirectProvider(
        int $company,
        ?int $user,
        string $mode,
        string $task,
        string $provider,
        array $context,
        SettingService $settings
    ): array {
        $apiKey = trim((string) $settings->get($company, 'ai_api_key', ''));
        $model = (string) $settings->get($company, 'ai_model', '');
        $allowedModels = self::FREE_PROVIDERS[$provider]['models'] ?? [];
        if ($model === '' || ! array_key_exists($model, $allowedModels)) {
            $model = $this->defaultModelFor($provider);
        }
        if ($provider === 'openrouter_free' && ! str_ends_with($model, ':free')) {
            throw new RuntimeException('Only :free models are permitted on OpenRouter.');
        }
        if ($apiKey === '' || $model === '') {
            throw new RuntimeException('No free-tier AI API key is configured for this company. Add one in Settings → AI & Data Governance.');
        }

        $timeout = min(30, max(1, (int) config('services.ntk_ai.timeout', 15)));
        $userPrompt = $this->composePrompt($context);

        try {
            if ($provider === 'gemini') {
                $endpoint = 'https://generativelanguage.googleapis.com/v1beta/models/'.rawurlencode($model).':generateContent';
                $json = Http::withHeaders(['x-goog-api-key' => $apiKey])
                    ->acceptJson()
                    ->connectTimeout(5)
                    ->timeout($timeout)
                    ->post($endpoint, [
                        'systemInstruction' => ['parts' => [['text' => self::SYSTEM_PROMPT]]],
                        'contents' => [['role' => 'user', 'parts' => [['text' => $userPrompt]]]],
                        'generationConfig' => ['temperature' => 0.2, 'maxOutputTokens' => 1024],
                    ])->throw()->json();
                $answer = $json['candidates'][0]['content']['parts'][0]['text'] ?? null;
                $providerName = 'Google Gemini (Free Tier)';
            } else {
                $endpoint = $provider === 'groq'
                    ? 'https://api.groq.com/openai/v1/chat/completions'
                    : 'https://openrouter.ai/api/v1/chat/completions';
                $headers = $provider === 'openrouter_free'
                    ? ['HTTP-Referer' => (string) config('app.url', 'https://tsl-business.local'), 'X-Title' => 'TSL Business ERP']
                    : [];
                $json = Http::withToken($apiKey)
                    ->withHeaders($headers)
                    ->acceptJson()
                    ->connectTimeout(5)
                    ->timeout($timeout)
                    ->post($endpoint, [
                        'model' => $model,
                        'temperature' => 0.2,
                        'max_tokens' => 1024,
                        'messages' => [
                            ['role' => 'system', 'content' => self::SYSTEM_PROMPT],
                            ['role' => 'user', 'content' => $userPrompt],
                        ],
                    ])->throw()->json();
                $answer = $json['choices'][0]['message']['content'] ?? null;
                $providerName = $provider === 'groq' ? 'Groq (Free Tier)' : 'OpenRouter (Free Tier)';
            }

            if (! is_string($answer) || trim($answer) === '') {
                throw new RuntimeException('Invalid AI response.');
            }

            $safe = [
                'answer' => mb_substr(trim($answer), 0, 20000),
                'model' => mb_substr($model, 0, 100),
                'provider' => mb_substr($providerName, 0, 100),
                'paid' => false,
                'untrusted' => true,
                'notice' => 'Advisory explanation from $0 free-tier AI. Verify every figure against your official ledger and reports; no financial changes were made.',
            ];
            AIActivity::create([
                'company_id' => $company,
                'user_id' => $user,
                'mode' => $mode,
                'task_type' => $task,
                'model' => $safe['model'],
                'provider' => $safe['provider'],
                'paid' => false,
                'status' => 'success',
            ]);

            return $safe;
        } catch (\Throwable $exception) {
            AIActivity::create([
                'company_id' => $company,
                'user_id' => $user,
                'mode' => $mode,
                'task_type' => $task,
                'model' => mb_substr($model, 0, 100),
                'provider' => mb_substr(self::FREE_PROVIDERS[$provider]['label'] ?? $provider, 0, 100),
                'paid' => false,
                'status' => 'failed',
                'response_meta' => ['reason' => 'provider_unavailable'],
            ]);
            throw new RuntimeException('The optional AI service is unavailable. Check your free-tier API key/quota or continue with manual accounting.', 0, $exception);
        }
    }

    private function askCustomProxy(int $company, ?int $user, string $mode, string $task, array $context): array
    {
        $url = rtrim((string) config('services.ntk_ai.url'), '/');
        $token = (string) config('services.ntk_ai.token');
        $scheme = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);
        $local = app()->environment(['local', 'testing']) && in_array($host, ['localhost', '127.0.0.1', '::1'], true);
        if (! $url || ! $token || ($scheme !== 'https' && ! ($scheme === 'http' && $local))) {
            throw new RuntimeException('The optional AI service is unavailable.');
        }
        try {
            // No automatic retries: avoid duplicate billable work or ambiguous provider actions.
            $payloadContext = [
                'message' => (string) ($context['message'] ?? ''),
                'company' => ['id' => $company, 'currency' => (string) ($context['company']['currency'] ?? '')],
            ];
            if (! empty($context['financial_snapshot']) && is_array($context['financial_snapshot'])) {
                $payloadContext['financial_snapshot'] = $context['financial_snapshot'];
            }
            $result = Http::withToken($token)->acceptJson()->connectTimeout(5)
                ->timeout(min(30, max(1, (int) config('services.ntk_ai.timeout', 15))))
                ->post($url.'/v1/route', [
                    'task_type' => $task, 'mode' => $mode,
                    'routing' => ['policy' => 'free_first', 'allow_paid_fallback' => (bool) config('services.ntk_ai.allow_paid_fallback', false)],
                    'context' => $payloadContext,
                ])->throw()->json();
            if (! is_array($result) || ! is_string($result['answer'] ?? $result['message'] ?? null)) {
                throw new RuntimeException('Invalid AI response.');
            }
            $safe = [
                'answer' => mb_substr($result['answer'] ?? $result['message'], 0, 20000),
                'model' => mb_substr((string) ($result['model'] ?? ''), 0, 100),
                'provider' => mb_substr((string) ($result['provider'] ?? ''), 0, 100),
                'paid' => (bool) ($result['paid'] ?? false),
                'untrusted' => true,
                'notice' => 'AI explanation only. Verify against source records; no financial changes were made.',
            ];
            AIActivity::create(['company_id' => $company, 'user_id' => $user, 'mode' => $mode, 'task_type' => $task,
                'model' => $safe['model'], 'provider' => $safe['provider'], 'paid' => $safe['paid'], 'status' => 'success']);

            return $safe;
        } catch (\Throwable $exception) {
            // Never persist upstream bodies, URLs, credentials, or exception messages in activity.
            AIActivity::create(['company_id' => $company, 'user_id' => $user, 'mode' => $mode, 'task_type' => $task,
                'status' => 'failed', 'response_meta' => ['reason' => 'provider_unavailable']]);
            throw new RuntimeException('The optional AI service is unavailable. All manual accounting features remain available.', 0, $exception);
        }
    }

    private function composePrompt(array $context): string
    {
        $question = trim((string) ($context['message'] ?? ''));
        $snapshot = $context['financial_snapshot'] ?? null;
        if (! is_array($snapshot) || $snapshot === []) {
            return $question;
        }
        $encoded = json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        return "Read-only company financial snapshot (verified posted figures only):\n```json\n".$encoded."\n```\n\nUser question:\n".$question;
    }
}
