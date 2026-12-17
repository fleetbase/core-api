<?php

namespace Fleetbase\Support;

use Fleetbase\Models\Setting;
use Fleetbase\Models\User;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * The system admin security policy (Admin → Security policy), stored in the
 * `system.security_policy` setting.
 *
 * - `admin_two_fa_required` / `admin_two_fa_grace_days`: system admins must set up 2FA. Each
 *   admin's grace period starts when the policy is turned on, or when they were made an admin
 *   if that is later (user meta `admin_granted_at`, ISO). Once it has passed, the admin routes
 *   answer 403 `admin_two_fa_required` until they set it up ({@see twoFaStatus()}).
 * - `session_lifetime_minutes`: stored for the console; not enforced by core yet.
 * - `impersonation`: the limits impersonation (PR B) reads through {@see impersonation()}.
 */
class AdminSecurityPolicy
{
    public const SETTING_KEY = 'system.security_policy';

    /** Internal: when `admin_two_fa_required` was last switched on (ISO). Never part of the public policy. */
    public const REQUIRED_SINCE = 'admin_two_fa_required_since';

    /** User meta key an admin grant sets (ISO), so the grace period starts from it. */
    public const ADMIN_GRANTED_AT_META = 'admin_granted_at';

    public static function defaults(): array
    {
        return [
            'admin_two_fa_required'    => false,
            'admin_two_fa_grace_days'  => 7,
            'session_lifetime_minutes' => null,
            'impersonation'            => [
                'enabled'           => true,
                'default_minutes'   => 30,
                'max_minutes'       => 60,
                'reason_required'   => true,
                'notify_user'       => true,
                'read_only_account' => true,
            ],
        ];
    }

    /**
     * Validation rules for PUT int/v1/admin/security-policy. Every field is optional; what is
     * left out keeps its current value.
     */
    public static function rules(): array
    {
        return [
            'admin_two_fa_required'           => ['sometimes', 'boolean'],
            'admin_two_fa_grace_days'         => ['sometimes', 'integer', 'min:0', 'max:90'],
            'session_lifetime_minutes'        => ['sometimes', 'nullable', 'integer', 'min:5', 'max:525600'],
            'impersonation'                   => ['sometimes', 'array'],
            'impersonation.enabled'           => ['sometimes', 'boolean'],
            'impersonation.default_minutes'   => ['sometimes', 'integer', 'min:15', 'max:1440'],
            'impersonation.max_minutes'       => ['sometimes', 'integer', 'min:15', 'max:1440'],
            'impersonation.reason_required'   => ['sometimes', 'boolean'],
            'impersonation.notify_user'       => ['sometimes', 'boolean'],
            'impersonation.read_only_account' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * The stored policy over the defaults, with the internal fields.
     */
    public static function stored(): array
    {
        try {
            $value = Setting::lookup(static::SETTING_KEY, []);
        } catch (\Throwable $e) {
            $value = [];
        }

        $value  = is_array($value) ? $value : [];
        $policy = array_replace_recursive(static::defaults(), $value);

        $policy['admin_two_fa_required']    = (bool) $policy['admin_two_fa_required'];
        $policy['admin_two_fa_grace_days']  = (int) $policy['admin_two_fa_grace_days'];
        $policy['session_lifetime_minutes'] = $policy['session_lifetime_minutes'] === null ? null : (int) $policy['session_lifetime_minutes'];
        foreach (['enabled', 'reason_required', 'notify_user', 'read_only_account'] as $flag) {
            $policy['impersonation'][$flag] = (bool) $policy['impersonation'][$flag];
        }
        foreach (['default_minutes', 'max_minutes'] as $minutes) {
            $policy['impersonation'][$minutes] = (int) $policy['impersonation'][$minutes];
        }

        return $policy;
    }

    /**
     * The policy as the console reads it.
     */
    public static function get(): array
    {
        return Arr::only(static::stored(), array_keys(static::defaults()));
    }

    /**
     * The impersonation limits.
     *
     * @return array{enabled: bool, default_minutes: int, max_minutes: int, reason_required: bool, notify_user: bool, read_only_account: bool}
     */
    public static function impersonation(): array
    {
        return static::get()['impersonation'];
    }

    /**
     * Merge validated changes into the policy and save it.
     *
     * @return array{before: array, after: array}
     */
    public static function update(array $changes): array
    {
        $stored = static::stored();
        $before = Arr::only($stored, array_keys(static::defaults()));

        $changes = Arr::only($changes, array_keys(static::defaults()));
        if (isset($changes['impersonation']) && is_array($changes['impersonation'])) {
            $changes['impersonation'] = array_merge($stored['impersonation'], Arr::only($changes['impersonation'], array_keys(static::defaults()['impersonation'])));
        }

        $next = array_replace($stored, $changes);

        // The default can never exceed the maximum.
        $next['impersonation']['default_minutes'] = min((int) $next['impersonation']['default_minutes'], (int) $next['impersonation']['max_minutes']);

        $wasRequired = (bool) $stored['admin_two_fa_required'];
        $isRequired  = (bool) $next['admin_two_fa_required'];
        if ($isRequired && (!$wasRequired || empty($stored[static::REQUIRED_SINCE]))) {
            $next[static::REQUIRED_SINCE] = Carbon::now()->toIso8601String();
        } elseif (!$isRequired) {
            $next[static::REQUIRED_SINCE] = null;
        }

        Setting::configureSystem('security_policy', $next);

        return ['before' => $before, 'after' => static::get()];
    }

    /**
     * The `admin_two_fa` block for a system admin, `null` for anyone else.
     *
     * @return array{required: bool, enabled: bool, grace_ends_at: ?string, blocked: bool}|null
     */
    public static function twoFaStatus(User $user): ?array
    {
        if (!$user->isAdmin()) {
            return null;
        }

        $policy   = static::stored();
        $required = (bool) $policy['admin_two_fa_required'];
        $enabled  = static::hasTwoFa($user);

        $graceEndsAt = null;
        if ($required && !$enabled) {
            $start = static::graceStart($user, $policy);
            if ($start) {
                $graceEndsAt = $start->copy()->addDays((int) $policy['admin_two_fa_grace_days']);
            }
        }

        return [
            'required'      => $required,
            'enabled'       => $enabled,
            'grace_ends_at' => $graceEndsAt?->toIso8601String(),
            'blocked'       => $graceEndsAt !== null && Carbon::now()->greaterThanOrEqualTo($graceEndsAt),
        ];
    }

    /**
     * Whether a system admin is past their grace period without 2FA.
     */
    public static function isBlocked(User $user): bool
    {
        return (bool) (static::twoFaStatus($user)['blocked'] ?? false);
    }

    /**
     * Whether the user has 2FA on. Reads the user's 2FA setting without creating it (unlike
     * TwoFactorAuth::isEnabled), since this runs on reads such as users/me.
     */
    public static function hasTwoFa(User $user): bool
    {
        try {
            $setting = Setting::getByKey('user.' . $user->uuid . '.2fa');
        } catch (\Throwable $e) {
            return false;
        }

        return $setting instanceof Setting && $setting->getBoolean('enabled');
    }

    protected static function graceStart(User $user, array $policy): ?Carbon
    {
        $since = static::parseDate($policy[static::REQUIRED_SINCE] ?? null);
        if (!$since) {
            return null;
        }

        $granted = null;
        try {
            $granted = static::parseDate($user->getMeta(static::ADMIN_GRANTED_AT_META));
        } catch (\Throwable $e) {
            $granted = null;
        }

        return $granted && $granted->greaterThan($since) ? $granted : $since;
    }

    protected static function parseDate(mixed $value): ?Carbon
    {
        if (blank($value) || !is_string($value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
