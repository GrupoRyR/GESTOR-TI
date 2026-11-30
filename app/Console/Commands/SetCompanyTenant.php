<?php

namespace App\Console\Commands;

use App\Actions\AssignCompanyTenant;
use App\Models\Company;
use DomainException;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Sets the Microsoft Entra tenant of a company. A tenant is allowed to sign
 * in only when it is stored here; the seeders never touch it. The admin screen
 * does the same through the same action (App\Actions\AssignCompanyTenant).
 */
#[Signature('companies:set-tenant {slug : Company slug, e.g. segurex or derivados} {tenant_id : Entra tenant id (GUID)}')]
#[Description('Set the Microsoft Entra tenant id that is allowed to sign in for a company')]
class SetCompanyTenant extends Command
{
    public function handle(AssignCompanyTenant $assign): int
    {
        $tenantId = Str::lower(trim((string) $this->argument('tenant_id')));

        if (preg_match(AssignCompanyTenant::GUID, $tenantId) !== 1) {
            return $this->refuse('The tenant id must be a GUID such as 00000000-0000-0000-0000-000000000000.');
        }

        $slug = (string) $this->argument('slug');
        $company = Company::query()->where('slug', $slug)->first();

        if ($company === null) {
            return $this->refuse("Unknown company slug \"{$slug}\".");
        }

        try {
            $assign->handle($company, $tenantId);
        } catch (DomainException $refusal) {
            $holder = AssignCompanyTenant::holder($tenantId, $company);

            return $this->refuse($holder !== null
                ? "That tenant is already assigned to \"{$holder->slug}\"."
                : 'That tenant could not be assigned ('.$refusal->getMessage().').');
        }

        $this->info("Tenant {$tenantId} is now allowed to sign in for \"{$company->slug}\".");

        return self::SUCCESS;
    }

    private function refuse(string $message): int
    {
        $this->error($message);

        return self::FAILURE;
    }
}
