<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\CompanyContext;
use App\Support\HelpTopicRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

final class HelpController extends Controller
{
    public function index(Request $request, CompanyContext $context)
    {
        return $this->render($request, $context);
    }

    public function show(Request $request, CompanyContext $context, string $topic)
    {
        abort_unless(HelpTopicRegistry::find($topic), 404);

        return $this->render($request, $context, $topic);
    }

    /** Merge a bounded personal preference, never arbitrary profile or company data. */
    public function preferences(Request $request)
    {
        $data = $request->validate([
            'tour_id' => ['required', 'string', Rule::in(HelpTopicRegistry::TOURS)],
            'status' => ['required', Rule::in(['completed', 'dismissed'])],
        ]);
        DB::transaction(function () use ($request, $data) {
            $user = User::lockForUpdate()->findOrFail($request->user()->id);
            $preferences = $user->preferences ?? [];
            $tours = is_array($preferences['help_tours'] ?? null) ? $preferences['help_tours'] : [];
            $tours[$data['tour_id']] = ['status' => $data['status'], 'updated_at' => now()->toIso8601String()];
            $preferences['help_tours'] = $tours;
            $user->update(['preferences' => $preferences]);
        });

        return back();
    }

    private function render(Request $request, CompanyContext $context, ?string $selectedTopic = null)
    {
        $company = $context->current($request);
        $topics = array_map(function (array $topic) use ($request, $company) {
            if (collect(explode(',', $topic['permission']))->contains(fn ($permission) => ! $request->user()->hasPermission($company->id, $permission))) {
                $topic['screenHref'] = null;
            }
            unset($topic['permission']);

            return $topic;
        }, HelpTopicRegistry::all());

        return Inertia::render('Help/Index', compact('topics', 'selectedTopic'));
    }
}
