<?php

declare(strict_types=1);

namespace Lahatre\Iam\Auth;

use Lahatre\Iam\Enums\AuthenticationMethod;
use Lahatre\Iam\Models\MemberRole;

/**
 * The keys of a sign-in token's metadata, and the only way to build them.
 * The SQL in SessionService reads the session paths directly: keep them in step.
 */
final class TokenMetadata
{
    public const string PLATFORM = 'platform';

    public const string ORGANIZATION_ID = 'organization_id';

    public const string MEMBER_ID = 'member_id';

    public const string MEMBER_ROLE_ID = 'member_role_id';

    public const string ROLE_ID = 'role_id';

    public const string SESSION = 'session';

    public const string AUTHENTICATION_METHOD = 'session.authentication_method';

    public const string ENRICHMENT_KEY = 'session.enrichment_key';

    public const string LAST_REQUEST = 'session.last_request';

    /**
     * The metadata of a new token: no organization yet, and its session.
     *
     * @param  array<string, mixed>  $lastRequest
     * @return array<string, mixed>
     */
    public static function issued(AuthenticationMethod $method, string $enrichmentKey, array $lastRequest): array
    {
        return [
            ...self::context(platform: false),
            self::SESSION => [
                'authentication_method' => $method->value,
                'enrichment_key'        => $enrichmentKey,
                'last_request'          => $lastRequest,
            ],
        ];
    }

    /**
     * Point the token at a member role, keeping its session.
     *
     * @param  array<string, mixed>|null  $metadata
     * @return array<string, mixed>
     */
    public static function withMemberRole(?array $metadata, MemberRole $memberRole): array
    {
        return array_replace($metadata ?? [], self::context(platform: false, memberRole: $memberRole));
    }

    /**
     * Move the token to the platform level, keeping its session.
     *
     * @param  array<string, mixed>|null  $metadata
     * @return array<string, mixed>
     */
    public static function withPlatform(?array $metadata): array
    {
        return array_replace($metadata ?? [], self::context(platform: true));
    }

    /** @return array{platform: bool, organization_id: ?string, member_id: ?string, member_role_id: ?string, role_id: ?string} */
    private static function context(bool $platform, ?MemberRole $memberRole = null): array
    {
        return [
            self::PLATFORM        => $platform,
            self::ORGANIZATION_ID => $memberRole?->organization_id,
            self::MEMBER_ID       => $memberRole?->member_id,
            self::MEMBER_ROLE_ID  => $memberRole?->id,
            self::ROLE_ID         => $memberRole?->role_id,
        ];
    }
}
