<?php

namespace Fleetbase\Http\Middleware;

use Fleetbase\Support\Auth;
use Illuminate\Http\Request;

/**
 * System admins only. Guards the int/v1/admin/ group; anyone else gets 403.
 */
class AdminGuard
{
    /**
     * Handle an incoming request.
     */
    public function handle(Request $request, \Closure $next)
    {
        /** @var \Fleetbase\Models\User|null $user */
        $user = Auth::getUserFromSession($request);

        if ($user && $user->isAdmin()) {
            return $next($request);
        }

        return response()->error('User is not authorized to access this resource.', 403);
    }
}
