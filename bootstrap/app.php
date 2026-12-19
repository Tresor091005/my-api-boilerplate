<?php

declare(strict_types=1);

use App\Http\Middleware\ForceJsonResponse;
use App\Http\Middleware\SetLocale;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Database\QueryException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Lahatre\ResponseSelection\ResolveResponseSelection;
use Lahatre\Shared\Exceptions\AssertionException;
use Lahatre\Shared\Exceptions\ChildLimitException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        // Proxies come from config/trustedproxy.php. Only the client IP and
        // scheme are taken from them: host, port and prefix stay untrusted so
        // absolute URLs keep the API's own host, not the SPA origin in front.
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO);
        $middleware->prepend(SetLocale::class);

        $middleware->appendToGroup('api', [
            ForceJsonResponse::class,
            ResolveResponseSelection::class,
            'throttle:api',
        ]);

        // Aliases and their priorities come from the module providers (iam, billing).
        $middleware->group('auth.api', [
            'auth:sanctum',
            'iam.profile-complete',
            'iam.session-activity',
            'iam.organization-context',
            'iam.organization-permissions',
            'billing.subscription',
        ]);
        $middleware->group('auth.platform', [
            'auth:sanctum',
            'iam.profile-complete',
            'iam.session-activity',
            'iam.user-context',
            'iam.platform-access',
        ]);
        // Authentication answers first: a logged-out request gets 401, not a 422 for its selection.
        $middleware->appendToPriorityList(AuthenticatesRequests::class, ResolveResponseSelection::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->map(fn (QueryException $e): Throwable => ChildLimitException::fromQueryException($e) ?? $e);

        $exceptions->render(function (AssertionException $e, Request $request): ?JsonResponse {
            if (!$request->expectsJson()) {
                return null;
            }

            return response()->json([
                'message' => $e->getMessage(),
                'code'    => $e->errorCode(),
                'context' => (object) $e->context(),
            ], $e->status());
        });

        $exceptions->render(function (ValidationException $e, Request $request): ?JsonResponse {
            if (!$request->expectsJson()) {
                return null;
            }

            return response()->json([
                'message' => __('shared::validation.failed'),
                'code'    => 'validation_failed',
                'errors'  => $e->errors(),
            ], $e->status);
        });

        $exceptions->render(function (AuthenticationException $e, Request $request): ?JsonResponse {
            if (!$request->expectsJson()) {
                return null;
            }

            return response()->json([
                'message' => __('shared::exceptions.http.unauthenticated'),
                'code'    => 'unauthenticated',
            ], 401);
        });

        // Framework HTTP errors (403, 404, 405, 429...) answer only a message and a code.
        $exceptions->render(function (HttpExceptionInterface $e, Request $request): ?JsonResponse {
            if (!$request->expectsJson()) {
                return null;
            }

            $status = $e->getStatusCode();
            $code = match (true) {
                $status === 403 => 'forbidden',
                $status === 404 => 'not_found',
                $status === 405 => 'method_not_allowed',
                $status === 429 => 'too_many_requests',
                $status >= 500  => 'server_error',
                default         => isset(Response::$statusTexts[$status]) ? Str::slug(Response::$statusTexts[$status], '_') : 'http_error',
            };
            // A policy may deny with its own message; other messages can leak routes or class names.
            $message = match ($code) {
                'forbidden'                                                    => $e->getMessage() !== '' ? $e->getMessage() : __('shared::exceptions.http.forbidden'),
                'not_found', 'method_not_allowed', 'too_many_requests', 'server_error' => __("shared::exceptions.http.{$code}"),
                default                                                        => $e->getMessage() !== '' ? $e->getMessage() : __('shared::exceptions.http.http_error'),
            };

            return response()->json(['message' => $message, 'code' => $code], $status, $e->getHeaders());
        });

        // Anything else is a server error; debug mode keeps Laravel's diagnostic fields.
        $exceptions->render(function (Throwable $e, Request $request): ?JsonResponse {
            if (!$request->expectsJson() || $e instanceof HttpResponseException) {
                return null;
            }

            $debug = config('app.debug') ? [
                'exception' => $e::class,
                'file'      => $e->getFile(),
                'line'      => $e->getLine(),
                'trace'     => collect($e->getTrace())->map(fn (array $frame): array => Arr::except($frame, ['args']))->all(),
            ] : [];

            return response()->json([
                'message' => config('app.debug') ? $e->getMessage() : __('shared::exceptions.http.server_error'),
                'code'    => 'server_error',
                ...$debug,
            ], 500);
        });
    })->create();
