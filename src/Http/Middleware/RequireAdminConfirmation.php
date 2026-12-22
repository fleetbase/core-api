<?php

namespace Fleetbase\Http\Middleware;

use Fleetbase\Support\AdminAudit;
use Fleetbase\Support\AdminConfirmation;
use Illuminate\Http\Request;

/**
 * `admin.confirmed`: the route needs a live re-confirm token (POST int/v1/admin/confirm) in the
 * `X-Admin-Confirm` header. Without one it answers 428 with `confirmation_required: true`, and
 * the console asks the admin for their 2FA code and retries.
 *
 * Audit entries recorded on a confirmed request carry `meta.confirmed = true`.
 */
class RequireAdminConfirmation
{
    public function handle(Request $request, \Closure $next)
    {
        $token = $request->header(AdminConfirmation::HEADER);

        if (!AdminConfirmation::isValid(is_string($token) ? $token : null, $request->user())) {
            return response()->error(
                $token ? 'Your confirmation has expired. Confirm with your two-factor code again.' : 'Confirm with your two-factor code to continue.',
                428,
                ['confirmation_required' => true]
            );
        }

        $request->attributes->set(AdminAudit::CONFIRMED_ATTRIBUTE, true);

        return $next($request);
    }
}
