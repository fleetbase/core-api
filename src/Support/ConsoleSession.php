<?php

namespace Fleetbase\Support;

use Fleetbase\Models\AdminImpersonation;
use Fleetbase\Models\Invite;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The personal access tokens that are a sign-in to the console (or the customer portal),
 * as opposed to those made for something else: a driver's or customer's app, an integration.
 *
 * They are told apart by the name the token was issued under.
 */
class ConsoleSession
{
    /**
     * Whether the token was issued by signing in:
     * - named after its user: sign-in, sign-up, 2FA, single sign-on;
     * - `impersonation:<uuid>`: a system admin signed in as the user;
     * - named after an invitation's code: the user joined by accepting it.
     */
    public static function isSession(PersonalAccessToken $token): bool
    {
        $name = (string) $token->name;
        if ($name === '') {
            return false;
        }

        return $name === (string) $token->tokenable_id
            || AdminImpersonation::uuidFromTokenName($name) !== null
            || static::isInviteCode($name);
    }

    /**
     * End the sign-in a token stands for by deleting the token. An impersonation is closed and
     * logged too. A token that is not a sign-in is kept.
     *
     * @return bool whether the token was a sign-in, and is now gone
     */
    public static function end(PersonalAccessToken $token, ?Request $request = null): bool
    {
        if (!static::isSession($token)) {
            return false;
        }

        $token->delete();

        $impersonationUuid = AdminImpersonation::uuidFromTokenName($token->name);
        $impersonation     = $impersonationUuid ? AdminImpersonation::query()->where('uuid', $impersonationUuid)->first() : null;
        if ($impersonation) {
            AdminImpersonations::end($impersonation, $impersonation->isActive() ? 'ended' : 'expired', null, $request);
        }

        return true;
    }

    /**
     * Accepting an invitation deletes it, so deleted ones count. The format is checked first:
     * the code column has no index.
     */
    protected static function isInviteCode(string $name): bool
    {
        return preg_match('/^[A-Z0-9]{7}$/', $name) === 1
            && Invite::withoutGlobalScopes()->where('code', $name)->exists();
    }
}
