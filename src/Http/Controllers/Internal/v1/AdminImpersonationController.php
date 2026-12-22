<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\AdminAuditLog;
use Fleetbase\Models\CompanyUser;
use Fleetbase\Support\AdminImpersonations;
use Fleetbase\Support\AdminOrganizations;
use Fleetbase\Support\AdminSecurityPolicy;
use Fleetbase\Support\AdminUsers;
use Fleetbase\Support\Auth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Impersonation (int/v1/admin/impersonations).
 *
 * - POST (system admins, re-confirmed): start one; returns the user's token for the console to
 *   swap its session to, as `auth/impersonate` does.
 * - GET current / DELETE current: called with the impersonation token (the console's swapped
 *   session) or with the admin's own token; they live outside the AdminGuard group for that.
 */
class AdminImpersonationController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $policy = AdminSecurityPolicy::impersonation();
        if (!$policy['enabled']) {
            return response()->error('Impersonation is turned off in the security policy.', 403, ['code' => 'impersonation_disabled']);
        }

        if (AdminImpersonations::forRequest($request)) {
            return response()->error('End the current impersonation first.', 422);
        }

        $input = $request->validate([
            'user'        => ['required', 'string'],
            'reason'      => [$policy['reason_required'] ? 'required' : 'nullable', 'string', 'max:2000'],
            'minutes'     => ['sometimes', 'integer', 'min:15', 'max:' . max(15, $policy['max_minutes'])],
            'notify_user' => ['sometimes', 'boolean'],
            'company'     => ['nullable', 'string'],
        ]);

        $admin = $request->user();
        $user  = AdminUsers::find($input['user']);
        if (!$user) {
            return response()->error('User not found.', 404);
        }

        if ($user->uuid === $admin?->uuid) {
            return response()->error('You cannot impersonate yourself.', 422);
        }
        if ($user->isAdmin()) {
            return response()->error('System admins cannot be impersonated.', 422);
        }
        if (AdminUsers::isSuspended($user)) {
            return response()->error('This account is suspended.', 422);
        }
        if ($denied = Auth::denyConsoleSession($user)) {
            return $denied;
        }
        $company = null;
        if (filled($input['company'] ?? null)) {
            $company = AdminOrganizations::find($input['company']);
            if (!$company || !CompanyUser::where(['company_uuid' => $company->uuid, 'user_uuid' => $user->uuid])->exists()) {
                return response()->error('The user is not a member of that organization.', 422);
            }
        }

        $started = AdminImpersonations::start($admin, $user, [
            'reason'      => $input['reason'] ?? null,
            'minutes'     => $input['minutes'] ?? $policy['default_minutes'],
            'notify_user' => $request->boolean('notify_user'),
            'company'     => $company,
        ], $request);

        return response()->json([
            'impersonation' => $started['impersonation']->toImpersonationArray(),
            'token'         => $started['token'],
            'audit_log'     => $started['audit_log'] ? AdminAuditLog::toAuditArrays([$started['audit_log']])[0] : null,
        ]);
    }

    public function current(Request $request): JsonResponse
    {
        $impersonation = $this->resolveCurrent($request);

        return response()->json(['impersonation' => $impersonation?->toImpersonationArray()]);
    }

    public function destroy(Request $request): JsonResponse
    {
        $impersonation = $this->resolveCurrent($request);
        if (!$impersonation) {
            return response()->error('There is no impersonation to end.', 404);
        }

        $log = AdminImpersonations::end($impersonation, 'ended', $impersonation->admin()->first(), $request);

        return response()->json([
            'impersonation' => $impersonation->refresh()->toImpersonationArray(),
            'audit_log'     => $log ? AdminAuditLog::toAuditArrays([$log])[0] : null,
        ]);
    }

    /**
     * The live impersonation this request's token belongs to, or, for a system admin's own
     * token, the admin's live impersonation.
     */
    protected function resolveCurrent(Request $request): ?\Fleetbase\Models\AdminImpersonation
    {
        $impersonation = AdminImpersonations::forRequest($request);
        if ($impersonation) {
            return $impersonation->isActive() ? $impersonation : null;
        }

        $user = $request->user();

        return $user && $user->isAdmin() ? AdminImpersonations::activeFor($user) : null;
    }
}
