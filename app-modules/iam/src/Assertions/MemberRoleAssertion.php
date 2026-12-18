<?php

declare(strict_types=1);

namespace Lahatre\Iam\Assertions;

use Illuminate\Database\Eloquent\Collection;
use Lahatre\Iam\Enums\SysRole;
use Lahatre\Iam\Exceptions\MemberRoleException;
use Lahatre\Iam\Exceptions\OrganizationMemberException;
use Lahatre\Iam\Models\MemberRole;
use Lahatre\Iam\Models\OrganizationMember;
use Lahatre\Iam\Models\Role;
use Lahatre\Organization\Contracts\OrganizationInterface;

final readonly class MemberRoleAssertion
{
    public function __construct(private OrganizationInterface $organizations) {}

    /**
     * Assert that the member's assignments may be revoked, by deletion or deactivation: they belong to the
     * member in the current organization, and none is the owner's Administrator assignment, so that the
     * organization keeps one administrator.
     *
     * The caller owns the transaction and locks the member and assignments.
     *
     * @param  Collection<int, MemberRole>  $assignments
     *
     * @throws OrganizationMemberException If the member is not a live member of the current organization.
     * @throws MemberRoleException If an assignment is not the member's, or one is the owner's Administrator assignment.
     */
    public function assertCanRevoke(OrganizationMember $member, Collection $assignments): void
    {
        $organizationId = currentOrganizationId();
        if ($member->organization_id !== $organizationId || $member->trashed()) {
            throw OrganizationMemberException::unavailable();
        }
        foreach ($assignments as $assignment) {
            if ($assignment->organization_id !== $organizationId || $assignment->member_id !== $member->id || $assignment->trashed()) {
                throw MemberRoleException::assignmentsUnavailable();
            }
        }
        if ($member->user_id === $this->organizations->findOrganizationById($organizationId)->owner_id
            && Role::query()->whereNull('team_id')
                ->where('name', SysRole::Administrator->value)
                ->whereIn('id', $assignments->pluck('role_id'))->exists()) {
            throw MemberRoleException::ownerAdministratorProtected();
        }
    }
}
