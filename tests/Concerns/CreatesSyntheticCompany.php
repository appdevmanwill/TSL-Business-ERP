<?php

namespace Tests\Concerns;

use App\Models\Company;
use App\Models\User;
use App\Services\CompanyBootstrapService;
use Illuminate\Support\Str;

trait CreatesSyntheticCompany
{
    private function companyFixture(): array
    {
        $this->withoutVite();
        $actor = User::create(['name' => 'Synthetic Campaign Owner', 'username' => Str::random(15), 'email' => Str::random(15).'@example.test', 'password' => Str::random(40), 'status' => 'active']);
        $company = Company::create(['name' => 'Synthetic Completion Company', 'slug' => Str::lower(Str::random(15)), 'base_currency' => 'NGN']);
        app(CompanyBootstrapService::class)->bootstrap($company, $actor);
        $this->actingAs($actor)->withSession(['company_id' => $company->id, 'password_hash_web' => $actor->getAuthPassword()]);

        return [$company, $actor];
    }
}
