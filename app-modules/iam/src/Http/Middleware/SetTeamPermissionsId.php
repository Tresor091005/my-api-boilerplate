<?php

declare(strict_types=1);

namespace Lahatre\Iam\Http\Middleware;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Lahatre\Sentinel\Facades\Sentinel;
use Symfony\Component\HttpFoundation\Response;

class SetTeamPermissionsId
{
    /**
     * Handle an incoming request.
     *
     * @param  Closure(Request):Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (!authContext()->organization() || !authContext()->memberRole()) {
            throw new AuthorizationException(__('iam::exceptions.auth.invalid_session_context'));
        }

        Sentinel::setTeam(authContext()->organization()->getKey());

        return $next($request);
    }
}
