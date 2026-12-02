<?php

namespace Fleetbase\Http\Middleware;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Makes a mutating API request safe to repeat.
 *
 * A client that sends `Idempotency-Key` on a POST, PUT, PATCH or DELETE gets the
 * same answer for every repeat of that key: the first request runs, its response
 * (status, body and the headers that describe the body) is kept for a day, and
 * any later request with the same key, from the same user in the same company,
 * to the same method and path, is answered from that copy without running again.
 *
 * This is what makes a mobile client's offline replay safe. A request that timed
 * out may well have reached the server; when the client sends it again under the
 * same key, the server answers as it did the first time instead of creating a
 * second fuel report, comment or proof.
 *
 * A repeat that arrives while the first is still running waits briefly for it to
 * finish, and is refused with 409 if it does not, so two copies never run side by
 * side. Server errors (5xx) and answers that say "try again" (401, 403, 408, 409,
 * 423, 429) are not kept, so a retry after one of those really does run again.
 *
 * Requests without the header, reads, and requests with no authenticated user or
 * company are passed through untouched.
 */
class IdempotentRequest
{
    public const HEADER = 'Idempotency-Key';

    /** How long a kept response answers repeats. */
    protected int $ttlSeconds = 86400;

    /** How long a running request holds its key against duplicates. */
    protected int $lockSeconds = 180;

    /** How long a concurrent duplicate waits for the first to finish before 409. */
    protected int $waitSeconds = 10;

    /** Bodies larger than this are not kept (the request still runs once). */
    protected int $maxBodyBytes = 1048576;

    /** Statuses that mean "try again", so they are never replayed. */
    protected array $retryableStatuses = [401, 403, 408, 409, 423, 429];

    /** Response headers worth keeping with the body. */
    protected array $keptHeaders = ['Content-Type', 'Location', 'ETag', 'Last-Modified', 'Content-Language'];

    public function handle(Request $request, \Closure $next)
    {
        if (!in_array(strtoupper($request->method()), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        $key = trim((string) $request->header(static::HEADER, ''));
        if ($key === '' || strlen($key) > 255) {
            return $next($request);
        }

        $scope = $this->scope($request);
        if ($scope === null) {
            return $next($request);
        }

        $cacheKey = 'idempotency:http:' . sha1(implode('|', [$scope, strtoupper($request->method()), '/' . ltrim($request->path(), '/'), $key]));

        if ($replay = $this->replay($cacheKey)) {
            return $replay;
        }

        $lock = Cache::lock($cacheKey . ':lock', $this->lockSeconds);
        try {
            $lock->block($this->waitSeconds);
        } catch (LockTimeoutException $e) {
            return response()->json(['errors' => ['A request with this Idempotency-Key is already being processed.']], 409);
        }

        try {
            // The request we waited on may have finished while we waited.
            if ($replay = $this->replay($cacheKey)) {
                return $replay;
            }

            $response = $next($request);
            $this->remember($cacheKey, $response);

            return $response;
        } finally {
            $lock->release();
        }
    }

    /**
     * Who the key belongs to: the company and user of the authenticated session.
     * Keys are only honoured for authenticated callers, so one caller can never
     * read another's kept response.
     */
    protected function scope(Request $request): ?string
    {
        $company = session('company');
        $user    = session('user');
        if (!$company && !$user) {
            return null;
        }

        return implode(':', [(string) $company, (string) $user, session('api_test_mode') ? 'test' : 'live']);
    }

    protected function replay(string $cacheKey): ?Response
    {
        $kept = Cache::get($cacheKey);
        if (!is_array($kept) || !isset($kept['status'])) {
            return null;
        }

        $response = response($kept['body'] ?? '', (int) $kept['status']);
        foreach (($kept['headers'] ?? []) as $name => $value) {
            $response->headers->set($name, $value);
        }
        $response->headers->set('Idempotent-Replayed', 'true');

        return $response;
    }

    protected function remember(string $cacheKey, $response): void
    {
        if (!$response instanceof Response || $response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            return;
        }

        $status = $response->getStatusCode();
        if ($status >= 500 || in_array($status, $this->retryableStatuses, true)) {
            return;
        }

        $body = $response->getContent();
        if (!is_string($body) || strlen($body) > $this->maxBodyBytes) {
            return;
        }

        $headers = [];
        foreach ($this->keptHeaders as $name) {
            if ($response->headers->has($name)) {
                $headers[$name] = $response->headers->get($name);
            }
        }

        Cache::put($cacheKey, ['status' => $status, 'body' => $body, 'headers' => $headers], $this->ttlSeconds);
    }
}
