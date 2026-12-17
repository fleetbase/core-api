<?php

namespace Fleetbase\Http\Middleware;

use Fleetbase\Support\AdminAudit;
use Fleetbase\Support\AdminImpersonations;
use Fleetbase\Support\AdminUsers;
use Illuminate\Http\Request;

/**
 * Runs on every console (`fleetbase.protected`) request after the session is set up.
 *
 * - A suspended account (users.status `suspended`) gets 403 `account_suspended`.
 * - A request made with an impersonation token: an ended or expired impersonation gets 401
 *   `impersonation_ended` (and its token is deleted); a live one is tagged with its uuid
 *   (AdminAudit::IMPERSONATION_ATTRIBUTE), acts in the impersonation's organization, and, when
 *   impersonation is read-only, account-changing routes answer 403 `impersonation_read_only`.
 *
 * Requests with any other token cost nothing beyond reading the token's name.
 */
class GuardImpersonation
{
    public function handle(Request $request, \Closure $next)
    {
        $user = $request->user();

        if (AdminUsers::isSuspended($user)) {
            return response()->error('This account has been suspended.', 403, ['code' => 'account_suspended']);
        }

        $impersonation = AdminImpersonations::forRequest($request);
        if (!$impersonation) {
            return $next($request);
        }

        if (!$impersonation->isActive()) {
            AdminImpersonations::end($impersonation, $impersonation->ended_at ? 'ended' : 'expired', null, $request);

            return response()->error('The impersonation has ended.', 401, ['code' => 'impersonation_ended']);
        }

        $request->attributes->set(AdminAudit::IMPERSONATION_ATTRIBUTE, $impersonation->uuid);

        if ($impersonation->company_uuid && session('company') !== $impersonation->company_uuid) {
            session(['company' => $impersonation->company_uuid]);
        }

        if ($impersonation->read_only && AdminImpersonations::isAccountChange($request)) {
            return response()->error('This change is not allowed while impersonating.', 403, ['code' => 'impersonation_read_only', 'impersonation_read_only' => true]);
        }

        return $next($request);
    }
}
