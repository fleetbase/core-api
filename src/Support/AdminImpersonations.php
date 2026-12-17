<?php

namespace Fleetbase\Support;

use Fleetbase\Models\AdminAuditLog;
use Fleetbase\Models\AdminImpersonation;
use Fleetbase\Models\Company;
use Fleetbase\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Impersonation (Admin → Users → Sign in as): a system admin signs in as another user for a
 * limited time, with a reason, under the security policy's `impersonation` limits.
 *
 * The admin gets a personal access token of the user named `impersonation:<uuid>` that expires
 * with the impersonation. Requests made with it carry the impersonation's uuid in the request
 * attribute AdminAudit::IMPERSONATION_ATTRIBUTE (so audit entries and activity log entries are
 * tagged with it) and, when the policy makes impersonation read-only, cannot change the account
 * ({@see READ_ONLY_ROUTES}).
 */
class AdminImpersonations
{
    /**
     * Account-changing routes an impersonator cannot use when impersonation is read-only:
     * `METHOD path` patterns under int/v1/ (`*` matches one path segment, `**` the rest).
     */
    public const READ_ONLY_ROUTES = [
        'POST users/change-password',
        'POST users/set-password',
        'POST users/change-email',
        'POST users/*/change-email',
        'POST users/two-fa',
        'POST users/two-fa/**',
        'POST auth/change-user-password',
        'DELETE users/*',
        'POST companies/transfer-ownership',
        'POST companies/leave',
        'DELETE oauth-server/connected-apps/*',
    ];

    /**
     * Start an impersonation. Validation (policy, minutes, target) is the controller's job.
     *
     * @return array{impersonation: AdminImpersonation, token: string, audit_log: ?AdminAuditLog}
     */
    public static function start(User $admin, User $user, array $options, ?Request $request = null): array
    {
        $policy  = AdminSecurityPolicy::impersonation();
        $minutes = (int) ($options['minutes'] ?? $policy['default_minutes']);
        $now     = Carbon::now();
        $notify  = $policy['notify_user'] || (bool) ($options['notify_user'] ?? false);
        $company = $options['company'] ?? null;

        // One impersonation per admin at a time: a new one ends the last.
        foreach (AdminImpersonation::query()->where('admin_uuid', $admin->uuid)->active()->get() as $previous) {
            static::end($previous, 'replaced', $admin, $request);
        }

        $impersonation = AdminImpersonation::create([
            'uuid'         => (string) Str::uuid(),
            'public_id'    => AdminImpersonation::PUBLIC_ID_PREFIX . '_' . Str::lower(Str::random(10)),
            'admin_uuid'   => $admin->uuid,
            'user_uuid'    => $user->uuid,
            'company_uuid' => $company instanceof Company ? $company->uuid : $user->company_uuid,
            'reason'       => $options['reason'] ?? null,
            'minutes'      => $minutes,
            'notify_user'  => $notify,
            'read_only'    => (bool) $policy['read_only_account'],
            'ip_address'   => $request?->ip(),
            'user_agent'   => $request ? Str::limit((string) $request->userAgent(), 490, '') : null,
            'started_at'   => $now,
            'expires_at'   => $now->copy()->addMinutes($minutes),
        ]);

        $token                   = $user->createToken($impersonation->tokenName(), ['*'], $impersonation->expires_at);
        $impersonation->token_id = $token->accessToken->getKey();
        $impersonation->save();

        $log = AdminAudit::record('impersonation.started', [
            'admin'   => $admin,
            'subject' => $user,
            'company' => $impersonation->company_uuid,
            'reason'  => $impersonation->reason,
            'after'   => [
                'minutes'    => $minutes,
                'expires_at' => $impersonation->expires_at->toIso8601String(),
                'read_only'  => $impersonation->read_only,
            ],
            'meta'    => ['impersonation_uuid' => $impersonation->uuid, 'notify_user' => $notify],
            'request' => $request,
        ]);

        if ($notify) {
            AdminNotices::send(
                $user,
                'impersonation_started',
                'A ' . static::appName() . ' administrator signed in to your account',
                [
                    $admin->name . ' (a system administrator) signed in to your account to help with: ' . ($impersonation->reason ?: 'support') . '.',
                    'The access ends by ' . $impersonation->expires_at->toDayDateTimeString() . ' (UTC).',
                    'If you did not expect this, contact your administrator.',
                ]
            );
        }

        return ['impersonation' => $impersonation, 'token' => $token->plainTextToken, 'audit_log' => $log];
    }

    /**
     * End an impersonation: its token is deleted and the end recorded.
     */
    public static function end(AdminImpersonation $impersonation, string $reason = 'ended', ?User $actor = null, ?Request $request = null): ?AdminAuditLog
    {
        if ($impersonation->ended_at !== null) {
            return null;
        }

        $impersonation->ended_at   = Carbon::now();
        $impersonation->end_reason = $reason;
        $impersonation->save();

        if ($impersonation->token_id) {
            try {
                PersonalAccessToken::query()->whereKey($impersonation->token_id)->delete();
            } catch (\Throwable $e) {
                // the token expires on its own
            }
        }

        $user = $impersonation->user()->first();

        return AdminAudit::record($reason === 'expired' ? 'impersonation.expired' : 'impersonation.ended', [
            'admin'        => $actor ?? $impersonation->admin()->first() ?? ['uuid' => $impersonation->admin_uuid, 'name' => null],
            'subject_type' => 'user',
            'subject_uuid' => $impersonation->user_uuid,
            'subject_name' => $user?->name,
            'company'      => $impersonation->company_uuid,
            'after'        => ['ended_at' => $impersonation->ended_at->toIso8601String(), 'end_reason' => $reason],
            'meta'         => ['impersonation_uuid' => $impersonation->uuid],
            'request'      => $request,
        ]);
    }

    /**
     * The impersonation a request's token belongs to (ended or not), or null.
     */
    public static function forRequest(Request $request): ?AdminImpersonation
    {
        $user  = $request->user();
        $token = $user && method_exists($user, 'currentAccessToken') ? $user->currentAccessToken() : null;
        $uuid  = $token instanceof PersonalAccessToken ? AdminImpersonation::uuidFromTokenName($token->name) : null;

        if (!$uuid) {
            return null;
        }

        try {
            return AdminImpersonation::query()->where('uuid', $uuid)->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The admin's own impersonation that is still running, or null.
     */
    public static function activeFor(User $admin): ?AdminImpersonation
    {
        try {
            return AdminImpersonation::query()->where('admin_uuid', $admin->uuid)->active()->latest('started_at')->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * End impersonations past their expiry that nothing has closed yet.
     *
     * @return int how many were closed
     */
    public static function closeExpired(): int
    {
        $closed = 0;
        foreach (AdminImpersonation::query()->whereNull('ended_at')->where('expires_at', '<=', Carbon::now())->get() as $impersonation) {
            static::end($impersonation, 'expired');
            $closed++;
        }

        return $closed;
    }

    /**
     * Whether a request is one an impersonator cannot make in read-only mode.
     */
    public static function isAccountChange(Request $request): bool
    {
        $method = strtoupper($request->method());
        if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true)) {
            return false;
        }

        $path = trim($request->path(), '/');
        $path = preg_replace('#^(.*?/)?int/v1/#', '', $path);

        foreach (static::READ_ONLY_ROUTES as $route) {
            [$routeMethod, $pattern] = explode(' ', $route, 2);
            if ($routeMethod !== $method) {
                continue;
            }

            $regex = '#^' . str_replace(['\*\*', '\*'], ['.+', '[^/]+'], preg_quote($pattern, '#')) . '$#';
            if (preg_match($regex, $path)) {
                return true;
            }
        }

        return false;
    }

    protected static function appName(): string
    {
        try {
            return (string) config('app.name', 'Fleetbase');
        } catch (\Throwable $e) {
            return 'Fleetbase';
        }
    }
}
