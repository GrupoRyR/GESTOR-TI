<?php

namespace Database\Seeders;

use App\Models\Company;
use Illuminate\Database\Seeder;

class CompanySeeder extends Seeder
{
    /**
     * Idempotent: matches by slug and never touches `tenant_id`, which is
     * filled in later when Microsoft sign-in is configured.
     */
    public function run(): void
    {
        $companies = [
            ['slug' => 'segurex', 'name' => 'Segurex', 'legal_name' => 'Segurex LATAM S.A.S.'],
            ['slug' => 'derivados', 'name' => 'Derivados', 'legal_name' => 'Soluciones y Derivados de Colombia S.A.S.'],
        ];

        foreach ($companies as $company) {
            Company::query()->updateOrCreate(
                ['slug' => $company['slug']],
                ['name' => $company['name'], 'legal_name' => $company['legal_name']],
            );
        }
    }
}
