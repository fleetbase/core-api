<?php

namespace Fleetbase\Http\Middleware;

use Fleetbase\Models\Comment;
use Fleetbase\Models\File;
use Fleetbase\Support\Auth;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What a person's own token may do on the public API.
 *
 * A person (a driver in the Navigator app, a customer) signs in and gets a Sanctum
 * token for their user. On the public API that token is accepted where an
 * organization's API key is, so without this gate it could do everything the
 * organization's key can. It acts only as that person instead:
 *
 *   - the gates extensions register are asked first: an extension knows its own
 *     routes and records (FleetOps decides what a driver's token may do on its
 *     routes, and on the subject of a comment or a file);
 *   - then core's own routes: webhook endpoints are managed with the organization's
 *     key only; a comment or a file is read, changed or deleted by its author or
 *     uploader only, and is not listed wholesale.
 *
 * Requests signed with an organization's API key are never touched here.
 */
class GatePersonalAccessToken
{
    /** @var array<string, callable(Request): ?Response> */
    protected static array $gates = [];

    /**
     * Add a gate. It is called for every public API request signed with a person's own
     * token and answers a response to refuse the request, or null to let it through.
     * Registering again under the same name replaces the gate.
     */
    public static function register(string $name, callable $gate): void
    {
        static::$gates[$name] = $gate;
    }

    public function handle(Request $request, \Closure $next)
    {
        if (!Auth::isPersonalAccessTokenRequest($request)) {
            return $next($request);
        }

        foreach (static::$gates as $gate) {
            $response = $gate($request);
            if ($response instanceof Response) {
                return $response;
            }
        }

        $refusal = $this->coreRefusal($request);
        if ($refusal) {
            return $refusal;
        }

        return $next($request);
    }

    /** A 403 in the API's error shape. */
    public static function refuse(string $message): Response
    {
        return response()->apiError($message, 403);
    }

    /** The controller and method a request is routed to, e.g. `Fleetbase\Http\Controllers\Api\v1\FileController@find`. */
    public static function actionOf(Request $request): ?string
    {
        $route = $request->route();
        if (!$route || !is_string($route->getActionName()) || $route->getActionName() === 'Closure') {
            return null;
        }

        return ltrim($route->getActionName(), '\\');
    }

    protected function coreRefusal(Request $request): ?Response
    {
        $action = static::actionOf($request);
        if (!$action || !str_starts_with($action, 'Fleetbase\\Http\\Controllers\\Api\\v1\\')) {
            return null;
        }

        [$controller, $method] = array_pad(explode('@', class_basename($action)), 2, null);
        $user                  = session('user');

        switch ($controller) {
            case 'WebhookEndpointController':
                return static::refuse('Webhook endpoints are managed with the organization\'s API key, not a personal sign-in.');

            case 'CommentController':
                if ($method === 'query') {
                    return static::refuse('Comments are read through what they are on (for example an order\'s comments), not listed.');
                }
                if (in_array($method, ['find', 'update', 'delete'], true)) {
                    $comment = $this->findInCompany(Comment::class, (string) $request->route('id'));
                    if ($comment && $comment->author_uuid !== $user) {
                        return static::refuse('Only the person who wrote this comment can ' . ($method === 'find' ? 'open it here.' : 'change or delete it.'));
                    }
                }

                return null;

            case 'FileController':
                if ($method === 'query') {
                    return static::refuse('Files are not listed for a personal sign-in.');
                }
                if (in_array($method, ['find', 'download', 'update', 'delete'], true)) {
                    $file = $this->findInCompany(File::class, (string) $request->route('id'));
                    if ($file && $file->uploader_uuid !== $user) {
                        return static::refuse('Only the person who uploaded this file can ' . (in_array($method, ['find', 'download'], true) ? 'open it here.' : 'change or delete it.'));
                    }
                }

                return null;
        }

        return null;
    }

    /** A record of the session's company by public id or uuid; null when there is none (the controller answers 404). */
    protected function findInCompany(string $class, string $id)
    {
        if ($id === '') {
            return null;
        }

        return $class::where('company_uuid', session('company'))
            ->where(function ($query) use ($id) {
                $query->where('public_id', $id)->orWhere('uuid', $id);
            })
            ->first();
    }
}
