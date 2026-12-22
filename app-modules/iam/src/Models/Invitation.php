<?php

declare(strict_types=1);

namespace Lahatre\Iam\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Lahatre\Iam\Database\Factories\InvitationFactory;
use Lahatre\Shared\Traits\SharedTraits;

/**
 * @property string $id
 * @property string $organization_id
 * @property string $email
 * @property string|null $token_hash
 * @property CarbonImmutable|null $expires_at
 * @property CarbonImmutable|null $accepted_at
 * @property string|null $created_by the member role that sent the current invitation
 * @property CarbonImmutable|null $created_at
 * @property CarbonImmutable|null $updated_at
 * @property CarbonImmutable|null $deleted_at
 * @property-read Collection<int, Role> $roles
 * @property-read Collection<int, Role> $organizationRoles
 * @property-read int|null $organization_roles_count
 * @property-read int|null $roles_count
 *
 * @method static InvitationFactory factory($count = null, $state = [])
 * @method static Builder<static>|Invitation newModelQuery()
 * @method static Builder<static>|Invitation newQuery()
 * @method static Builder<static>|Invitation onlyTrashed()
 * @method static Builder<static>|Invitation query()
 * @method static Builder<static>|Invitation whereAcceptedAt($value)
 * @method static Builder<static>|Invitation whereCreatedAt($value)
 * @method static Builder<static>|Invitation whereCreatedBy($value)
 * @method static Builder<static>|Invitation whereDeletedAt($value)
 * @method static Builder<static>|Invitation whereEmail($value)
 * @method static Builder<static>|Invitation whereExpiresAt($value)
 * @method static Builder<static>|Invitation whereId($value)
 * @method static Builder<static>|Invitation whereOrganizationId($value)
 * @method static Builder<static>|Invitation whereTokenHash($value)
 * @method static Builder<static>|Invitation whereUpdatedAt($value)
 * @method static Builder<static>|Invitation withTrashed(bool $withTrashed = true)
 * @method static Builder<static>|Invitation withoutTrashed()
 *
 * @mixin \Eloquent
 */
class Invitation extends Model
{
    use SharedTraits;
    use SoftDeletes;

    protected $table = 'iam_invitations';

    protected $fillable = ['organization_id', 'email', 'token_hash', 'expires_at', 'accepted_at', 'created_by'];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'id'              => 'string',
        'organization_id' => 'string',
        'email'           => 'string',
        'token_hash'      => 'string',
        'expires_at'      => 'immutable_datetime',
        'accepted_at'     => 'immutable_datetime',
        'created_by'      => 'string',
        'created_at'      => 'immutable_datetime',
        'updated_at'      => 'immutable_datetime',
        'deleted_at'      => 'immutable_datetime',
    ];

    /** @return BelongsToMany<Role, $this> */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'iam_invitation_roles')->orderBy('iam_roles.id');
    }

    /**
     * The offered roles that belong to the invitation's organization, the only ones API responses
     * show. The pivot's composite foreign key already ties its organization to the invitation's.
     *
     * @return BelongsToMany<Role, $this>
     */
    public function organizationRoles(): BelongsToMany
    {
        return $this->roles()->whereColumn('iam_roles.team_id', 'iam_invitation_roles.organization_id');
    }
}
