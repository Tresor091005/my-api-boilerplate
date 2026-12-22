<?php

declare(strict_types=1);

namespace Lahatre\ImportExport\Services;

use Closure;
use Lahatre\Iam\Models\MemberRole;
use Lahatre\ImportExport\Enums\RunFailure;
use Lahatre\ImportExport\Support\RunStopped;
use Lahatre\Sentinel\Facades\Sentinel;

/** Gives a job the organization and the member it acts for, as a request has them. */
final readonly class MemberContext
{
    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     *
     * @throws RunStopped If the member role no longer gives access to the organization.
     *
     * @return TResult
     */
    public function run(string $organizationId, ?string $memberRoleId, Closure $callback): mixed
    {
        $memberRole = MemberRole::query()
            ->with(['organizationMember.organization', 'organizationMember.user', 'role'])
            ->where('organization_id', $organizationId)
            ->whereKey($memberRoleId)
            ->first();
        $member = $memberRole?->organizationMember;
        $user = $member?->user;

        if ($user === null || !$memberRole->hasValidContextFor($user, $member, $memberRole->role)) {
            throw new RunStopped(RunFailure::AccessRevoked);
        }

        $context = authContext();
        $previousUser = $context->user();
        $previousMemberRole = $context->memberRole();

        return Sentinel::withTeam($organizationId, function () use ($callback, $context, $memberRole, $previousMemberRole, $previousUser, $user): mixed {
            try {
                $context->useMemberRole($user, $memberRole);

                return $callback();
            } finally {
                // the `sync` queue runs a job inside the request that asked for it
                if ($previousUser !== null && $previousMemberRole !== null) {
                    $context->useMemberRole($previousUser, $previousMemberRole);
                } else {
                    $context->clear();
                }
            }
        });
    }
}
