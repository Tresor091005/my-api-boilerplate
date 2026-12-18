<?php

declare(strict_types=1);

namespace Lahatre\Customer\Tests\Concerns;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Lahatre\Sentinel\Facades\Sentinel;

trait InteractsWithCustomerTenantContext
{
    protected function initializeCustomerTenantContext(): void
    {
        $this->organizationId = Str::uuid7()->toString();
        $this->otherOrganizationId = Str::uuid7()->toString();
        $now = now();
        $ownerId = (config('auth.providers.users.model'))::factory()->create()->getKey();

        DB::table('organization_organizations')->insert([
            [
                'id'                       => $this->organizationId,
                'name'                     => 'Customer Test Organization',
                'owner_id'                 => $ownerId,
                'functional_currency_code' => 'XOF',
                'created_at'               => $now,
                'updated_at'               => $now,
                'deleted_at'               => null,
            ],
            [
                'id'                       => $this->otherOrganizationId,
                'name'                     => 'Customer Other Organization',
                'owner_id'                 => $ownerId,
                'functional_currency_code' => 'XOF',
                'created_at'               => $now,
                'updated_at'               => $now,
                'deleted_at'               => null,
            ],
        ]);

        Sentinel::setTeam($this->organizationId);
    }
}
