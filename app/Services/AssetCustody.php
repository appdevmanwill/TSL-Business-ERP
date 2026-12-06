<?php

namespace App\Services;

use App\Models\AssetCustodyEvent;
use App\Models\Company;
use App\Models\Employee;
use App\Models\FixedAsset;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AssetCustody
{
    public function __construct(private AuditService $audit) {}

    public function record(Company $company, FixedAsset $asset, User $actor, array $input): AssetCustodyEvent
    {
        abort_unless($asset->company_id === $company->id, 404);
        abort_unless($actor->hasPermission($company->id, 'assets.manage'), 403);
        $data = validator($input, [
            'action' => 'required|in:assign,return',
            'employee_id' => 'required_if:action,assign|prohibited_if:action,return|nullable|integer|min:1',
            'expected_event_id' => 'present|nullable|integer|min:1',
            'occurred_on' => 'required|date_format:Y-m-d',
            'location' => 'required|string|max:150',
            'reference' => 'required|string|max:255',
        ])->validate();

        return DB::transaction(function () use ($company, $asset, $actor, $data) {
            $asset = FixedAsset::where('company_id', $company->id)->lockForUpdate()->findOrFail($asset->id);
            $previous = $asset->custodyEvents()->latest('id')->lockForUpdate()->first();
            if ((int) $data['expected_event_id'] !== (int) $previous?->id) {
                throw ValidationException::withMessages(['custody' => 'Custody changed since you opened this asset. Review the latest entry before trying again.']);
            }
            $earliest = $previous?->occurred_on ?? $asset->acquired_on;
            if ($data['occurred_on'] < $earliest->toDateString() || $data['occurred_on'] > $company->localNow()->toDateString()) {
                throw ValidationException::withMessages(['occurred_on' => 'Use a date on or after the acquisition or latest custody event, and on or before today.']);
            }
            $employee = null;
            if ($data['action'] === 'assign') {
                if ($asset->status !== 'active') {
                    throw ValidationException::withMessages(['custody' => 'Only an active asset can be assigned.']);
                }
                $employee = Employee::where('company_id', $company->id)->where('active', true)
                    ->lockForUpdate()->find($data['employee_id']);
                if (! $employee) {
                    throw ValidationException::withMessages(['employee_id' => 'Choose an active employee of this company.']);
                }
                if ($previous?->employee_id === $employee->id && $asset->location === $data['location']) {
                    throw ValidationException::withMessages(['custody' => 'This employee already holds the asset at that location.']);
                }
            } elseif (blank($asset->custodian)) {
                throw ValidationException::withMessages(['custody' => 'This asset has no custodian to return it.']);
            }

            $before = ['custodian' => $asset->custodian, 'employee_number' => $previous?->employee_number, 'location' => $asset->location];
            $after = ['custodian' => $employee?->name, 'employee_number' => $employee?->employee_no, 'location' => $data['location']];
            $event = $asset->custodyEvents()->create($after + [
                'employee_id' => $employee?->id, 'recorded_by' => $actor->id, 'action' => $data['action'],
                'occurred_on' => $data['occurred_on'], 'reference' => $data['reference'],
                'previous_custodian' => $before['custodian'], 'previous_employee_number' => $before['employee_number'],
                'previous_location' => $before['location'],
            ]);
            $asset->update(['custodian' => $after['custodian'], 'location' => $after['location']]);
            $this->audit->record('asset.custody_recorded', $asset, $before, $after, [
                'custody_event_id' => $event->id, 'action' => $data['action'],
                'occurred_on' => $data['occurred_on'], 'reference' => $data['reference'],
            ], $company->id, $actor->id);

            return $event;
        }, 3);
    }
}
