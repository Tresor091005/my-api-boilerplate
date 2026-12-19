# Authentication with Laravel Sanctum

This document describes the API authentication approach based on Laravel
Sanctum. The project extends Sanctum's basic features to provide a robust,
flexible, and contextual system.

## 1. Philosophy: why Sanctum?

Laravel Sanctum was chosen for its simplicity and effectiveness when managing
API tokens, which is well suited to a stateless API. This implementation uses
the `sanctum` guard for IAM users.

## 2. Token extension: adding metadata

The Sanctum `PersonalAccessToken` model is extended to enrich each token's
context.

### Migration

A migration adds a nullable `jsonb` `metadata` column to
`personal_access_tokens`.

```php
// @app-modules/iam/database/migrations/..._add_metadata_to_personal_access_tokens.php
Schema::table('personal_access_tokens', function (Blueprint $table): void {
    $table->jsonb('metadata')->nullable();
});
```

### Custom model

`Lahatre\Iam\Auth\PersonalAccessToken` extends Sanctum's model. It casts
`metadata` to `json` and adds a `getMeta()` helper.

`Lahatre\Iam\Auth\TokenMetadata` owns the metadata keys and builds them: a
new token's metadata (`issued()`), and the organization context written by a
role or platform switch (`withMemberRole()`, `withPlatform()`), which keeps the
`session` part. Code reads keys through its constants; the session SQL in
`SessionService` uses the same paths literally. The sign-in method is the
`AuthenticationMethod` enum (`email_otp`, `google`, `email_invitation`).

The custom model is registered in `IamServiceProvider`:

```php
// @app-modules/iam/src/Providers/IamServiceProvider.php
public function boot(): void
{
    Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);
}
```

## 3. Login flow

`POST /v1/auth/email-challenges` sends a sign-in code.
`POST /v1/auth/email-challenge-verifications` verifies it and returns a one-day
bearer token, creating a verified user when names are supplied for a new email. Its `organization_id`, `member_id`, `member_role_id`, and
`role_id` metadata are initially null. The response lists the user's member
roles so the client can choose an organization and role.

`POST /v1/auth/switch-member-role` accepts a `member_role_id`. It verifies that
the role belongs to the authenticated user's membership and that the membership
and role refer to the same organization. On success, it stores the selected
organization, member, member role, and role IDs in the current token. A rejected
selection leaves its organization context unchanged. Other session metadata is
preserved; last-request evidence may still be updated. The switch also clears
the token's `platform` marker.

`POST /v1/auth/switch-platform` moves the current token to the platform level:
it answers 403 unless the user is a platform user, then sets `platform` to
`true` and clears the organization fields. A token works at one level only.
See [Platform access](../iam/permissions.md#7-platform-access).

Memberships and member roles use soft deletes. An active member role is unique
for its organization, member, and role; a deleted assignment may be followed
by a new assignment with a new ID.

## 4. Authentication context (`AuthContext`)

To avoid querying the user or its context repeatedly, the application uses a
scoped `AuthContext` resolved for each authenticated request.

1. **The `AuthContext` class** (`Lahatre\Iam\Auth\AuthContext`) holds the
   authenticated user, organization, membership, member role, and role. It is
   registered as scoped in `IamServiceProvider`. For a selected role, it checks
   the token IDs against the active member role and requires the membership to
   belong to both the user and the same organization. An incoherent context
   rejects the request.
2. **The `ResolveAuthContext` middleware** populates the scoped context with
   the current user's information on every authenticated request.
3. **The `authContext()` helper** in `app-modules/shared/src/helpers.php` gives
   the application a readable global access point:

   ```php
   function authContext(): AuthContext
   {
       return app(AuthContext::class);
   }
   ```

   It can then be used as `authContext()->user()`.

## 5. Applying authentication to routes

`bootstrap/app.php` defines an `auth.api` middleware group that applies the
Sanctum guard and the context-resolution middleware together.

```php
$middleware->group('auth.api', [
    'auth:sanctum',
    TrackSessionActivity::class,
    ResolveAuthContext::class,
    SetTeamPermissionsId::class,
]);
```

Tenant-scoped protected routes use this group. The IAM `me`, `logout`, and
`switch-member-role` routes, together with session management, use Sanctum and
`ResolveAuthContext:user`. An invalid organization selection falls back to the
authenticated user rather than preventing account access. Tenant routes retain
strict context validation. See [OTP and sessions](../modules/iam.md#email-otp-and-sessions).

Invalid authentication returns `401`. A valid token whose organization context
is missing, incoherent, deleted, or inactive receives `403` on tenant routes.
Account routes keep their user-only fallback so the user can still inspect
sessions, log out, or select another active context.

## 6. Configuring authenticatable models

The IAM `User` extends the shared `Authenticatable` base class. It:

1. Includes Sanctum's `HasApiTokens`.
2. Holds no roles itself: permissions come from the role of the selected member
   role, see [roles and permissions](../iam/permissions.md).

## 7. Environment configuration

To make Sanctum the default authentication mechanism for API guards, define
the following variable in `.env.example`:

```dotenv
AUTH_GUARD=sanctum
```

Laravel then selects `sanctum` as the default guard. The `web` guard remains
available; the API uses Sanctum bearer tokens.
