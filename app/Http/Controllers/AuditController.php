<?php

namespace App\Http\Controllers;

use App\Models\AuditEvent;
use App\Services\CompanyContext;
use Illuminate\Http\Request;
use Inertia\Inertia;

final class AuditController extends Controller
{
    private const CATEGORIES = [
        'access' => ['auth.', 'access.', 'member.', 'role.'],
        'exports' => ['data.export_', 'portability.export.'],
        'master' => ['account.', 'company.', 'contact.', 'project.', 'tax_code.', 'classification.', 'financial_dimensions.', 'fiscal_year.created'],
        'finance' => ['document.', 'journal.', 'payment.', 'transaction.', 'accounting.', 'period.', 'fiscal_year.closed', 'asset.', 'financial_budget.', 'staff_expense.', 'procurement.', 'supplier_recovery.', 'timesheet.', 'labour_allocation.', 'contract.', 'invoice_schedule.', 'payroll.'],
    ];

    public function company(Request $request, CompanyContext $context)
    {
        return $this->page($request, $context->current($request)->id);
    }

    public function platform(Request $request)
    {
        abort_unless($request->user()->isPlatformAdministrator(), 403);

        return $this->page($request, null);
    }

    private function page(Request $request, ?int $companyId)
    {
        $filters = $request->validate([
            'category' => 'nullable|in:all,access,exports,master,finance',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from') ? ['after_or_equal:from'] : [])],
        ]);
        $category = $filters['category'] ?? 'all';
        $query = AuditEvent::where('company_id', $companyId)->with('actor:id,name');
        if (isset(self::CATEGORIES[$category])) {
            $query->where(function ($events) use ($category) {
                foreach (self::CATEGORIES[$category] as $prefix) {
                    $events->orWhereRaw("event LIKE ? ESCAPE '!'", [str_replace('_', '!_', $prefix).'%']);
                }
            });
        }
        if (! empty($filters['from'])) {
            $query->whereDate('created_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('created_at', '<=', $filters['to']);
        }

        $events = $query->latest('id')->paginate(30, ['id', 'event', 'auditable_id', 'user_id', 'metadata', 'created_at'])->withQueryString()
            ->through(fn (AuditEvent $event) => [
                'id' => $event->id, 'event' => $event->event, 'actor' => $event->actor?->name,
                'record_id' => $event->auditable_id, 'created_at' => $event->created_at?->toIso8601String(),
                'details' => $this->details($event),
            ]);

        return Inertia::render('Admin/Audit', [
            'events' => $events, 'category' => $category, 'from' => $filters['from'] ?? '', 'to' => $filters['to'] ?? '',
            'timeZone' => config('app.timezone'),
            'platform' => $companyId === null,
            'canViewPlatform' => $request->user()->isPlatformAdministrator(),
            'canViewCompany' => $companyId !== null || $this->canViewCompany($request),
        ]);
    }

    private function details(AuditEvent $event): array
    {
        $keys = match ($event->event) {
            'access.denied' => ['route', 'method', 'permission', 'outcome'],
            'auth.login.failed' => ['outcome'],
            'data.export_prepared' => ['export', 'route', 'records'],
            default => [],
        };

        return array_intersect_key($event->metadata ?? [], array_flip($keys));
    }

    private function canViewCompany(Request $request): bool
    {
        $selected = (int) $request->session()->get('company_id');
        if ($selected) {
            return $request->user()->hasPermission($selected, 'audit.view');
        }
        $company = app(CompanyContext::class)->defaultCompany($request->user());

        return $company && $request->user()->hasPermission($company->id, 'audit.view');
    }
}
