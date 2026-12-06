<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class ClassificationDefaults
{
    public function values(int $company): array
    {
        $stored = app(SettingService::class)->get($company, 'classification_defaults', []);
        $result = [];
        foreach (['income', 'expense', 'invoice', 'bill'] as $key) {
            $types = in_array($key, ['income', 'invoice'], true) ? ['income', 'other_income'] : ['expense', 'cost_of_sales'];
            $candidate = $stored[$key] ?? null;
            $result[$key] = $candidate && Account::where('company_id', $company)->where('active', true)->whereIn('type', $types)->whereKey($candidate)->exists() ? (int) $candidate : (int) Account::where('company_id', $company)->where('code', in_array($key, ['income', 'invoice'], true) ? '4000' : '6000')->value('id');
        }

        return $result;
    }

    public function save(Company $c, User $actor, array $input): void
    {
        abort_unless($actor->hasPermission($c->id, 'settings.manage') && $actor->hasPermission($c->id, 'accounting.manage'), 403);
        $d = validator($input, ['income' => 'required|integer', 'expense' => 'required|integer', 'invoice' => 'required|integer', 'bill' => 'required|integer', 'confirmed' => 'required|accepted'])->validate();
        unset($d['confirmed']);
        foreach ($d as $key => $id) {
            Account::where('company_id', $c->id)->where('active', true)->whereIn('type', in_array($key, ['income', 'invoice'], true) ? ['income', 'other_income'] : ['expense', 'cost_of_sales'])->findOrFail($id);
        }DB::transaction(function () use ($c, $actor, $d) {
            $before = $this->values($c->id);
            app(SettingService::class)->set($c->id, 'accounting', 'classification_defaults', $d);
            app(AuditService::class)->record('classification.defaults_changed', null, $before, $d, [], $c->id, $actor->id);
        });
    }
}
