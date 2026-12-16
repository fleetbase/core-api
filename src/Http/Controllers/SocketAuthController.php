<?php

namespace Fleetbase\Http\Controllers;

use Fleetbase\Models\User;
use Fleetbase\Support\Auth;
use Fleetbase\Support\SocketCluster\ChannelAuthorizer;
use Fleetbase\Support\SocketCluster\ChannelDecision;
use Fleetbase\Support\SocketCluster\SocketChannelRegistry;
use Fleetbase\Support\SocketCluster\SocketPrincipal;
use Fleetbase\Support\SocketCluster\SocketSettings;
use Fleetbase\Support\SocketCluster\SocketToken;
use Fleetbase\Support\Utils;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Socket token minting for console and API clients, and the channel authorize and config
 * endpoints the socket server calls. Every token action answers 404 while
 * SOCKETCLUSTER_AUTH_KEY is unset, which clients read as "connect anonymously".
 *
 * No route mints a system token: a system principal may follow every channel of every
 * company, and the only credential a platform route asks for is the platform token that
 * ships inside client apps.
 */
class SocketAuthController extends Controller
{
    /**
     * POST int/v1/socket/token: a user token for the signed-in console session.
     *
     * Only staff accounts get the company-wide user principal. A driver, customer or contact
     * session (a customer portal, for one) gets the narrow principal a registered resolver
     * claims for it, or no token at all.
     */
    public function token(Request $request)
    {
        if (!SocketToken::enabled()) {
            return static::disabled();
        }

        $user = $request->user();

        if (!$user instanceof User) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        $principal = $user->canAccessConsole()
            ? SocketPrincipal::forUser($user)
            : app(SocketChannelRegistry::class)->resolvePrincipal($request, $user);

        if ($principal === null) {
            return static::noPrincipal();
        }

        // The console's sandbox toggle reads and writes the sandbox database.
        if (Utils::isTrue($request->header('Access-Console-Sandbox'))) {
            $principal = $principal->with(['env' => 'test']);
        }

        return response()->json(SocketToken::issue($principal));
    }

    /**
     * POST v1/socket/token: an api token for an API credential; for a Sanctum user token,
     * the principal a registered resolver claims (a driver or customer, for FleetOps), else a
     * company-wide user token for a staff account. A driver, customer or contact account that
     * no resolver claims gets no token: it must never read the whole company.
     */
    public function apiToken(Request $request)
    {
        if (!SocketToken::enabled()) {
            return static::disabled();
        }

        $bearer              = $request->bearerToken();
        $personalAccessToken = $bearer ? PersonalAccessToken::findToken($bearer) : null;

        if ($personalAccessToken !== null && $personalAccessToken->tokenable instanceof User) {
            $user      = $personalAccessToken->tokenable;
            $principal = app(SocketChannelRegistry::class)->resolvePrincipal($request, $user)
                ?? ($user->canAccessConsole() ? SocketPrincipal::forUser($user, $user->company_uuid) : null);

            if ($principal === null) {
                return static::noPrincipal();
            }

            return response()->json(SocketToken::issue($principal));
        }

        $credential = Auth::getApiKey();

        if ($credential === null) {
            return response()->json(['error' => 'Unauthenticated.'], 401);
        }

        return response()->json(SocketToken::issue(SocketPrincipal::forApiCredential($credential)));
    }

    /**
     * POST int/v1/socket/authorize: the socket server asks whether a token may subscribe to a channel.
     *
     * The token is verified here again; nothing the socket server derived from it is trusted.
     */
    public function authorizeChannel(Request $request)
    {
        $token     = $request->input('token');
        $channel   = $request->input('channel');
        $hasToken  = is_string($token) && $token !== '';
        $principal = $hasToken ? SocketToken::verify($token) : null;
        $decision  = app(ChannelAuthorizer::class)->authorize($principal, is_string($channel) ? $channel : '');

        if ($hasToken && $principal === null && !$decision->allow) {
            $decision = ChannelDecision::denied('invalid_token');
        }

        return response()->json($decision->toArray());
    }

    /**
     * GET int/v1/socket/config: the effective socket settings the socket server applies at runtime.
     *
     * Signed with the authorize key and answered while the switch is off, so the socket
     * server learns when an administrator switches socket authentication on.
     */
    public function config(Request $request)
    {
        $settings = SocketSettings::effective();

        return response()->json([
            'enabled'    => $settings['enabled'],
            'mode'       => $settings['mode'],
            'origins'    => $settings['origins'],
            'updated_at' => SocketSettings::updatedAt(),
        ]);
    }

    /**
     * A signed-in account that no rule gives realtime access: say so plainly, so an app can
     * stop asking and keep working without live updates.
     */
    protected static function noPrincipal()
    {
        return response()->json([
            'error' => 'This account cannot receive live updates: only staff accounts, and drivers and customers of this organization, can get a socket token.',
            'code'  => 'socket_principal_unavailable',
        ], 403);
    }

    protected static function disabled()
    {
        return response()->json(['error' => 'Not Found'], 404);
    }
}
