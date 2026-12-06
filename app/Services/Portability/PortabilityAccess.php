<?php

namespace App\Services\Portability;

use App\Models\PortabilityArtifact;
use App\Models\User;

final class PortabilityAccess
{
    public const PERMISSIONS = ['export_own', 'export_user', 'export_company', 'inspect', 'view_report'];

    public function capabilities(User $actor, int $company): array
    {
        $result = [];
        foreach (self::PERMISSIONS as $action) {
            $key = match ($action) {
                'export_own' => 'exportOwn', 'export_user' => 'exportUser', 'export_company' => 'exportCompany', 'view_report' => 'viewReport', default => $action
            };
            $result[$key] = $actor->hasPermission($company, 'portability.'.$action);
        }

        return $result;
    }

    public function export(User $actor, int $company, string $scope, ?int $subject): int
    {
        abort_unless(in_array($scope, ['own', 'user', 'company'], true), 422);
        abort_unless($actor->hasPermission($company, 'portability.export_'.$scope), 403);
        if ($scope === 'company') {
            return $actor->id;
        }
        $subject = $scope === 'own' ? $actor->id : $subject;
        abort_unless($subject && User::whereHas('companies', fn ($query) => $query->where('companies.id', $company))->whereKey($subject)->exists(), 422, 'Choose a member of this company.');

        return $subject;
    }

    public function artifact(User $actor, int $company, PortabilityArtifact $artifact, bool $report = false): void
    {
        // Artifacts remain actor-private even when another administrator can create a company export.
        abort_unless($artifact->company_id === $company && $artifact->user_id === $actor->id && $actor->isCompanyMember($company), 404);
        if ($artifact->kind === 'export') {
            $this->export($actor, $company, $artifact->scope, $artifact->subject_user_id);
        } else {
            abort_unless($actor->hasPermission($company, 'portability.inspect'), 403);
            if ($report) {
                abort_unless($actor->hasPermission($company, 'portability.view_report'), 403);
            }
        }
    }
}
