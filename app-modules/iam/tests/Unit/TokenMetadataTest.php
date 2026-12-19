<?php

declare(strict_types=1);

use Lahatre\Iam\Auth\TokenMetadata;
use Lahatre\Iam\Enums\AuthenticationMethod;
use Lahatre\Iam\Models\MemberRole;

it('issues a token with no organization and its session', function (): void {
    $metadata = TokenMetadata::issued(AuthenticationMethod::Google, 'key', ['at' => 'now']);

    expect($metadata)->toBe([
        'platform'        => false,
        'organization_id' => null,
        'member_id'       => null,
        'member_role_id'  => null,
        'role_id'         => null,
        'session'         => ['authentication_method' => 'google', 'enrichment_key' => 'key', 'last_request' => ['at' => 'now']],
    ])->and(data_get($metadata, TokenMetadata::AUTHENTICATION_METHOD))->toBe('google');
});

it('keeps the session when switching to a member role or the platform', function (): void {
    $issued = TokenMetadata::issued(AuthenticationMethod::EmailOtp, 'key', []);
    $memberRole = new MemberRole()->forceFill(['id' => 'mr', 'member_id' => 'm', 'organization_id' => 'o', 'role_id' => 'r']);

    $member = TokenMetadata::withMemberRole($issued, $memberRole);
    $platform = TokenMetadata::withPlatform($member);

    expect($member)->toMatchArray(['platform' => false, 'organization_id' => 'o', 'member_id' => 'm', 'member_role_id' => 'mr', 'role_id' => 'r'])
        ->and($member['session'])->toBe($issued['session'])
        ->and($platform)->toMatchArray(['platform' => true, 'organization_id' => null, 'member_id' => null, 'member_role_id' => null, 'role_id' => null])
        ->and($platform['session'])->toBe($issued['session']);
});
