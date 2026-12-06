<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Project;
use App\Models\Timesheet;
use App\Models\User;
use DomainException;
use Illuminate\Support\Facades\DB;

final class TimesheetWorkflow
{
    public function __construct(private AuditService $audit, private FinancialDimensions $dimensions) {}

    public function submit(Company $company, User $actor, array $data): Timesheet
    {
        abort_unless($actor->hasPermission($company->id, 'timesheets.view') && $actor->hasPermission($company->id, 'timesheets.record'), 403);

        return DB::transaction(function () use ($company, $actor, $data) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            if ($data['worked_on'] > $company->localNow()->toDateString() || array_sum(array_column($data['lines'], 'minutes')) > 1440) {
                throw new DomainException('Record today or a past work date, with at most 24 hours for the day.');
            }
            if (Timesheet::where('company_id', $company->id)->where('user_id', $actor->id)->where('active_day', $data['worked_on'])->lockForUpdate()->first(['id'])) {
                throw new DomainException('This work date already has a submitted or reviewed timesheet.');
            }
            $lines = [];
            foreach ($data['lines'] as $input) {
                $project = isset($input['project_id']) ? Project::where('company_id', $company->id)->where('status', 'active')->findOrFail($input['project_id']) : null;
                $code = $this->dimensions->attributes($company->id, ['cost_code_id' => $input['cost_code_id'] ?? null])['cost_code_id'];
                if ((bool) $project !== ($code !== null)) {
                    throw new DomainException('Choose a cost code for project work. General time has no project or cost code.');
                }
                $lines[] = ['project_id' => $project?->id, 'cost_code_id' => $code, 'minutes' => (int) $input['minutes'], 'activity' => trim($input['activity'])];
            }
            $sheet = Timesheet::create(['company_id' => $company->id, 'user_id' => $actor->id, 'status' => 'pending',
                'worked_on' => $data['worked_on'], 'active_day' => $data['worked_on']]);
            $sheet->lines()->createMany($lines);
            $this->audit->record('timesheet.submitted', $sheet, after: ['worked_on' => $data['worked_on']], companyId: $company->id, userId: $actor->id);

            return $sheet;
        }, 3);
    }

    public function review(Company $company, User $actor, Timesheet $sheet, bool $approve, ?string $note): void
    {
        abort_unless($actor->hasPermission($company->id, 'timesheets.view') && $actor->hasPermission($company->id, 'timesheets.review'), 403);
        DB::transaction(function () use ($company, $actor, $sheet, $approve, $note) {
            Company::whereKey($company->id)->lockForUpdate()->firstOrFail();
            $sheet = Timesheet::where('company_id', $company->id)->lockForUpdate()->findOrFail($sheet->id);
            abort_if($sheet->user_id === $actor->id, 403, 'A different reviewer must review the timesheet.');
            if ($sheet->status !== 'pending') {
                throw new DomainException('This timesheet has already been reviewed.');
            }
            if ($approve && $this->insideAllocatedPeriod($sheet)) {
                throw new DomainException('Payroll for this staff member and date is allocated. Reverse the allocation before approving late time.');
            }
            $status = $approve ? 'approved' : 'declined';
            $sheet->update(['status' => $status, 'active_day' => $approve ? $sheet->worked_on->toDateString() : null,
                'review_note' => $note, 'reviewed_by' => $actor->id, 'reviewed_at' => now()]);
            $this->audit->record('timesheet.'.$status, $sheet, ['status' => 'pending'], ['status' => $status], companyId: $company->id, userId: $actor->id);
        }, 3);
    }

    private function insideAllocatedPeriod(Timesheet $sheet): bool
    {
        $date = $sheet->worked_on->toDateString();

        return DB::table('timesheets as worked')->join('timesheet_lines as time', 'time.timesheet_id', '=', 'worked.id')
            ->join('labour_allocations as allocation', 'allocation.id', '=', 'time.labour_allocation_id')
            ->where('worked.company_id', $sheet->company_id)->where('allocation.company_id', $sheet->company_id)
            ->where('worked.user_id', $sheet->user_id)->where('allocation.status', 'posted')
            ->where('allocation.starts_on', '<=', $date)->where('allocation.ends_on', '>=', $date)->lockForUpdate()->first(['allocation.id']) !== null;
    }
}
