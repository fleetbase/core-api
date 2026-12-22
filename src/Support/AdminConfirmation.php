<?php

namespace Fleetbase\Support;

use Fleetbase\Exceptions\AdminConfirmationException;
use Fleetbase\Models\User;
use Fleetbase\Models\VerificationCode;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Re-confirm with the admin's own 2FA before a destructive action ("sudo").
 *
 * 1. {@see challenge()} sends a code by the admin's 2FA method when it is email or SMS (an
 *    authenticator app needs nothing sent).
 * 2. {@see confirm()} checks the code and issues a token, valid for 10 minutes for this admin only.
 * 3. Routes behind the `admin.confirmed` middleware need the token in `X-Admin-Confirm`
 *    ({@see isValid()}); entries recorded on them carry `meta.confirmed = true`.
 */
class AdminConfirmation
{
    public const HEADER = 'X-Admin-Confirm';

    public const VERIFICATION_PURPOSE = 'admin_confirm';

    /** Token lifetime, seconds. */
    public const TTL = 600;

    /** Wrong codes allowed per challenge (and per 10 minutes for authenticator codes). */
    public const MAX_ATTEMPTS = 5;

    public const METHOD_AUTHENTICATOR = 'authenticator';
    public const METHOD_EMAIL         = 'email';
    public const METHOD_SMS           = 'sms';

    /**
     * The method the admin confirms with: authenticator, email or sms.
     *
     * @throws AdminConfirmationException 409 when the admin has no 2FA
     */
    public static function method(User $user): string
    {
        if (!AdminSecurityPolicy::hasTwoFa($user)) {
            throw new AdminConfirmationException('Set up two-factor authentication on your account before making this change.', 409, 'two_fa_not_set_up');
        }

        if (TwoFactorAuth::usesAuthenticatorApp($user)) {
            return static::METHOD_AUTHENTICATOR;
        }

        $method = TwoFactorAuth::getTwoFaSettingsForUser($user)->getValue('method', 'email');
        if ($method === static::METHOD_SMS && $user->phone) {
            return static::METHOD_SMS;
        }

        if ($user->email) {
            return static::METHOD_EMAIL;
        }

        if ($user->phone) {
            return static::METHOD_SMS;
        }

        throw new AdminConfirmationException('Set up two-factor authentication on your account before making this change.', 409, 'two_fa_not_set_up');
    }

    /**
     * Start a confirmation: send a code when the method is email or SMS.
     *
     * @return array{method: string, destination: ?string}
     *
     * @throws AdminConfirmationException
     */
    public static function challenge(User $user): array
    {
        $method = static::method($user);

        if ($method === static::METHOD_AUTHENTICATOR) {
            return ['method' => $method, 'destination' => null];
        }

        $expiresAt = Carbon::now()->addSeconds(static::TTL);
        $message   = fn ($code) => $code->code . ' is your ' . config('app.name', 'Fleetbase') . ' confirmation code';

        if ($method === static::METHOD_SMS) {
            VerificationCode::generateSmsVerificationFor($user, static::VERIFICATION_PURPOSE, [
                'hashed'          => true,
                'expireAfter'     => $expiresAt,
                'messageCallback' => $message,
                'source'          => 'admin_confirm',
            ]);

            return ['method' => $method, 'destination' => static::maskPhone((string) $user->phone)];
        }

        VerificationCode::generateEmailVerificationFor($user, static::VERIFICATION_PURPOSE, [
            'expireAfter' => $expiresAt,
            'subject'     => $message,
            'content'     => fn ($code) => 'Your code to confirm a system admin change is: ' . $code->code,
        ]);

        return ['method' => $method, 'destination' => static::maskEmail((string) $user->email)];
    }

    /**
     * Check a code and issue a confirm token.
     *
     * @return array{confirm_token: string, expires_at: string}
     *
     * @throws AdminConfirmationException 422 when the code is wrong, expired or used up
     */
    public static function confirm(User $user, mixed $code): array
    {
        $method = static::method($user);
        $code   = is_string($code) || is_int($code) ? trim((string) $code) : '';

        if ($code === '') {
            throw new AdminConfirmationException('Enter the code to confirm.', 422, 'code_required');
        }

        if ($method === static::METHOD_AUTHENTICATOR) {
            $attemptsKey = 'admin_confirm_attempts:' . $user->uuid;
            $attempts    = (int) Cache::get($attemptsKey, 0);
            if ($attempts >= static::MAX_ATTEMPTS) {
                throw new AdminConfirmationException('Too many wrong codes. Wait a few minutes and try again.', 422, 'code_locked');
            }

            if (TwoFactorAuth::verifyAuthenticatorCode($user, $code) === null) {
                Cache::put($attemptsKey, $attempts + 1, static::TTL);

                throw new AdminConfirmationException('That code is not right. Try the current code from your authenticator app.', 422, 'code_invalid');
            }

            Cache::forget($attemptsKey);
        } else {
            $outcome  = null;
            $verified = VerificationCode::attempt(
                VerificationCode::activeForSubjectQuery(static::VERIFICATION_PURPOSE, $user->uuid, true),
                $code,
                static::MAX_ATTEMPTS,
                $outcome
            );

            if (!$verified) {
                if ($outcome === VerificationCode::CHECK_LOCKED) {
                    throw new AdminConfirmationException('Too many wrong codes. Send a new code and try again.', 422, 'code_locked');
                }

                throw new AdminConfirmationException('That code is not right or has expired.', 422, 'code_invalid');
            }

            $verified->consume();
        }

        return static::issue($user, $method);
    }

    /**
     * Issue a confirm token for an admin (after their code was checked).
     *
     * @return array{confirm_token: string, expires_at: string}
     */
    public static function issue(User $user, string $method = 'code'): array
    {
        $token     = Str::random(64);
        $expiresAt = Carbon::now()->addSeconds(static::TTL);

        Cache::put(static::cacheKey($token), [
            'user_uuid'  => $user->uuid,
            'method'     => $method,
            'expires_at' => $expiresAt->toIso8601String(),
        ], static::TTL);

        return ['confirm_token' => $token, 'expires_at' => $expiresAt->toIso8601String()];
    }

    /**
     * Whether a confirm token is live and belongs to this admin.
     */
    public static function isValid(?string $token, ?User $user): bool
    {
        if (blank($token) || !$user instanceof User) {
            return false;
        }

        $payload = Cache::get(static::cacheKey($token));
        if (!is_array($payload) || !hash_equals((string) ($payload['user_uuid'] ?? ''), (string) $user->uuid)) {
            return false;
        }

        try {
            return Carbon::parse($payload['expires_at'])->isFuture();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * End a confirm token early.
     */
    public static function revoke(string $token): void
    {
        Cache::forget(static::cacheKey($token));
    }

    public static function maskEmail(string $email): string
    {
        if (!str_contains($email, '@')) {
            return Str::substr($email, 0, 1) . '***';
        }

        [$local, $domain] = explode('@', $email, 2);

        return Str::substr($local, 0, 1) . '***@' . $domain;
    }

    public static function maskPhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone);
        if (strlen($digits) <= 4) {
            return str_repeat('*', strlen($digits));
        }

        $prefix = str_starts_with(trim($phone), '+') ? '+' : '';

        return $prefix . str_repeat('*', strlen($digits) - 4) . substr($digits, -4);
    }

    protected static function cacheKey(string $token): string
    {
        return 'admin_confirm:' . hash('sha256', $token);
    }
}
