<?php

namespace App\Services;

use App\Models\AIActivity;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class AIEngineClient
{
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

    public function ask(int $company, ?int $user, string $mode, string $task, array $context): array
    {
        $mode = $this->effectiveMode($mode);
        if ($mode === 'off') {
            throw new RuntimeException('AI is disabled by company or server policy.');
        }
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
            $result = Http::withToken($token)->acceptJson()->connectTimeout(5)
                ->timeout(min(30, max(1, (int) config('services.ntk_ai.timeout', 15))))
                ->post($url.'/v1/route', [
                    'task_type' => $task, 'mode' => $mode,
                    'routing' => ['policy' => 'free_first', 'allow_paid_fallback' => (bool) config('services.ntk_ai.allow_paid_fallback', false)],
                    'context' => ['message' => (string) ($context['message'] ?? ''), 'company' => ['id' => $company, 'currency' => (string) ($context['company']['currency'] ?? '')]],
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
}
