<?php

namespace App\Http\Controllers;

use App\Models\AIActivity;
use App\Services\AIEngineClient;
use App\Services\CompanyContext;
use App\Services\SettingService;
use Illuminate\Http\Request;
use Inertia\Inertia;
use RuntimeException;

class AIController extends Controller
{
    public function index(Request $request, CompanyContext $context, SettingService $settings, AIEngineClient $ai)
    {
        $company = $context->current($request);
        $enabled = (bool) $settings->get($company->id, 'ai_chat_enabled', true);

        return Inertia::render('AI/Index', [
            'mode' => $enabled ? $ai->effectiveMode($settings->get($company->id, 'ai_mode', 'off')) : 'off',
            'activity' => AIActivity::where('company_id', $company->id)->latest()->limit(30)
                ->get(['id', 'mode', 'task_type', 'model', 'provider', 'paid', 'status', 'created_at']),
        ]);
    }

    public function ask(Request $request, CompanyContext $context, SettingService $settings, AIEngineClient $ai)
    {
        $company = $context->current($request);
        $data = $request->validate(['message' => 'required|string|max:10000']);
        $mode = (bool) $settings->get($company->id, 'ai_chat_enabled', true)
            ? $ai->effectiveMode($settings->get($company->id, 'ai_mode', 'off')) : 'off';
        if ($mode === 'off') {
            return back()->withErrors(['message' => 'AI is disabled. Manual accounting remains available.']);
        }
        try {
            $result = $ai->ask($company->id, $request->user()->id, $mode, 'accounting_chat', [
                'message' => $data['message'], 'company' => ['currency' => $company->base_currency],
            ]);

            return back()->with('ai_response', $result);
        } catch (RuntimeException) {
            return back()->withErrors(['message' => 'The optional AI service is unavailable. Manual accounting remains available.']);
        }
    }
}
