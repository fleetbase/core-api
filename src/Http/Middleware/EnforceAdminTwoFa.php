<?php

namespace Fleetbase\Http\Middleware;

use Fleetbase\Support\AdminSecurityPolicy;
use Fleetbase\Support\Auth;
use Illuminate\Http\Request;

/**
 * `admin.two_fa`: once an admin's grace period under the security policy's
 * `admin_two_fa_required` has passed without 2FA, the admin routes answer 403
 * `admin_two_fa_required` until they set it up.
 */
class EnforceAdminTwoFa
{
    public const CODE = 'admin_two_fa_required';

    public function handle(Request $request, \Closure $next)
    {
        $user = Auth::getUserFromSession($request);

        if ($user && AdminSecurityPolicy::isBlocked($user)) {
            return response()->error(
                'Set up two-factor authentication on your account to keep using system admin.',
                403,
                ['code' => static::CODE, static::CODE => true]
            );
        }

        return $next($request);
    }
}
