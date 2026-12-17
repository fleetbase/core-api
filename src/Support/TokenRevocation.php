<?php

namespace Fleetbase\Support;

use Fleetbase\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Why a person's token stopped working, so an app that is suddenly refused can tell its
 * user what happened instead of a bare "Unauthenticated".
 *
 * Before a token is deleted, the reason is remembered for 30 days under the token's hash
 * (the same sha256 Sanctum stores), never under its plain id: only someone holding the
 * token can learn why it ended. The 401 a refused request gets then carries the reason as
 * a top-level `code`. A reason that is not known adds nothing.
 */
class TokenRevocation
{
    public const PASSWORD_CHANGED          = 'password_changed';
    public const REMOVED_FROM_ORGANIZATION = 'removed_from_organization';
    public const ACCOUNT_DELETED           = 'account_deleted';
    public const ACCOUNT_DEACTIVATED       = 'account_deactivated';
    public const SESSION_EXPIRED           = 'session_expired';
    public const ACCOUNT_SUSPENDED         = 'account_suspended';
    public const ORGANIZATION_SUSPENDED    = 'organization_suspended';
    public const SIGNED_OUT_BY_ADMIN       = 'signed_out_by_admin';

    public const REASONS = [
        self::PASSWORD_CHANGED,
        self::REMOVED_FROM_ORGANIZATION,
        self::ACCOUNT_DELETED,
        self::ACCOUNT_DEACTIVATED,
        self::SESSION_EXPIRED,
        self::ACCOUNT_SUSPENDED,
        self::ORGANIZATION_SUSPENDED,
        self::SIGNED_OUT_BY_ADMIN,
    ];

    public const TTL_DAYS = 30;

    protected const CACHE_PREFIX = 'token-revocation:';

    /**
     * Delete every token of the user, except one, remembering why.
     *
     * @return int how many tokens were deleted
     */
    public static function revokeAll(User $user, string $reason, ?int $exceptTokenId = null): int
    {
        $query = $user->tokens();
        if ($exceptTokenId !== null) {
            $query->where('id', '!=', $exceptTokenId);
        }

        $tokens = $query->get(['id', 'token']);
        static::remember($tokens, $reason);

        if ($tokens->isEmpty()) {
            return 0;
        }

        return PersonalAccessToken::whereIn('id', $tokens->pluck('id')->all())->delete();
    }

    /**
     * Remember why these tokens (rows with their `token` hash) are going away.
     */
    public static function remember(iterable $tokens, string $reason): void
    {
        if (!in_array($reason, static::REASONS, true)) {
            return;
        }

        foreach ($tokens as $token) {
            $hash = data_get($token, 'token');
            if (!is_string($hash) || $hash === '') {
                continue;
            }

            try {
                Cache::put(static::CACHE_PREFIX . $hash, $reason, now()->addDays(static::TTL_DAYS));
            } catch (\Throwable $e) {
                // A missing reason only makes the 401 plainer; revoking must not fail over it.
            }
        }
    }

    /**
     * Why the bearer token of this request no longer works, or null when that is not known.
     */
    public static function reasonFor(?Request $request = null): ?string
    {
        $request = $request ?? request();
        if (!$request instanceof Request) {
            return null;
        }

        return static::reasonForToken($request->bearerToken());
    }

    public static function reasonForToken(?string $plainToken): ?string
    {
        if (!is_string($plainToken) || $plainToken === '') {
            return null;
        }

        $id     = null;
        $secret = $plainToken;
        if (str_contains($plainToken, '|')) {
            [$id, $secret] = explode('|', $plainToken, 2);
        }
        $hash = hash('sha256', $secret);

        try {
            $reason = Cache::get(static::CACHE_PREFIX . $hash);
            if (is_string($reason) && in_array($reason, static::REASONS, true)) {
                return $reason;
            }

            // The token still exists but no longer signs anyone in.
            $query = PersonalAccessToken::where('token', $hash);
            if ($id !== null && ctype_digit((string) $id)) {
                $query->where('id', (int) $id);
            }
            $token = $query->first();
            if (!$token) {
                return null;
            }

            if ($token->expires_at && $token->expires_at->isPast()) {
                return static::SESSION_EXPIRED;
            }

            if ($token->tokenable_type === User::class || is_a((string) $token->tokenable_type, User::class, true)) {
                $user = User::withTrashed()->where((new User())->getKeyName(), $token->tokenable_id)->first();
                if ($user && $user->trashed()) {
                    // Deleting their own account deletes the tokens first (remembered above), so a
                    // live token of a deleted user means the organization removed them.
                    return static::REMOVED_FROM_ORGANIZATION;
                }
            }
        } catch (\Throwable $e) {
            return null;
        }

        return null;
    }

    /**
     * `['code' => reason]` for an error body, or nothing when the reason is not known.
     */
    public static function errorData(?Request $request = null): array
    {
        $reason = static::reasonFor($request);

        return $reason ? ['code' => $reason] : [];
    }
}
