<?php

declare(strict_types=1);

namespace Lahatre\Sale\Services\Concerns;

use Closure;
use Illuminate\Support\Facades\DB;
use Lahatre\Sale\Models\Sale;

/** Gestures on what belongs to a sale run one at a time, so the counters of its lines stay exact. */
trait LocksSale
{
    /**
     * @template T
     *
     * @param  Closure(Sale, string): T  $apply
     * @return T
     */
    private function withLockedSale(Sale $sale, Closure $apply): mixed
    {
        $organizationId = currentOrganizationId();

        return DB::transaction(function () use ($sale, $apply, $organizationId): mixed {
            /** @var Sale $lockedSale */
            $lockedSale = Sale::query()
                ->where('organization_id', $organizationId)
                ->whereKey($sale->id)
                ->lockForUpdate()
                ->firstOrFail();

            return $apply($lockedSale, $organizationId);
        });
    }

    private function currentMemberRoleId(): ?string
    {
        $memberRoleId = authContext()->memberRole()?->getKey();

        return $memberRoleId === null ? null : (string) $memberRoleId;
    }
}
