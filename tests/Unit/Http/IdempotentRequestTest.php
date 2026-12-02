<?php

use Fleetbase\Http\Middleware\IdempotentRequest;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Sleep;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Waits no time for a duplicate, keeps only small bodies, and can pretend the first copy finished while it waited. */
class IdempotentRequestHarness extends IdempotentRequest
{
    protected int $waitSeconds  = 0;
    protected int $maxBodyBytes = 64;

    /** How many replay lookups answer nothing before the kept copy is looked up for real. */
    public int $missesBeforeReplay = 0;

    protected function replay(string $cacheKey): ?Symfony\Component\HttpFoundation\Response
    {
        if ($this->missesBeforeReplay > 0) {
            $this->missesBeforeReplay--;

            return null;
        }

        return parent::replay($cacheKey);
    }
}

function idempotent_request_fixture(array $session = ['company' => 'company-1', 'user' => 'user-1']): CacheRepository
{
    $container = bind_test_container();
    $cache     = new CacheRepository(new ArrayStore());
    $container->instance('cache', $cache);
    Facade::clearResolvedInstance('cache');

    session()->flush();
    if ($session) {
        session($session);
    }

    return $cache;
}

function idempotent_request(string $method = 'POST', ?string $key = 'offline-replay-1', string $path = '/v1/fuel-reports'): Request
{
    $request = Request::create($path, $method);
    if ($key !== null) {
        $request->headers->set(IdempotentRequest::HEADER, $key);
    }

    return $request;
}

/** Runs the request through the middleware, counting how often the action itself runs. */
function idempotent_request_run(IdempotentRequest $middleware, Request $request, Closure $respond, int &$runs)
{
    return $middleware->handle($request, function () use ($respond, &$runs) {
        $runs++;

        return $respond();
    });
}

afterEach(function () {
    session()->flush();
    Facade::clearResolvedInstances();
});

test('idempotent requests pass reads, requests without a usable key and unauthenticated callers through', function () {
    $middleware = new IdempotentRequestHarness();
    $respond    = fn () => new JsonResponse(['created' => true], 201);
    $runs       = 0;

    idempotent_request_fixture();
    idempotent_request_run($middleware, idempotent_request('GET'), $respond, $runs);
    idempotent_request_run($middleware, idempotent_request('GET'), $respond, $runs);
    idempotent_request_run($middleware, idempotent_request('POST', null), $respond, $runs);
    idempotent_request_run($middleware, idempotent_request('POST', null), $respond, $runs);
    idempotent_request_run($middleware, idempotent_request('POST', '   '), $respond, $runs);
    idempotent_request_run($middleware, idempotent_request('POST', str_repeat('k', 256)), $respond, $runs);
    idempotent_request_run($middleware, idempotent_request('POST', str_repeat('k', 256)), $respond, $runs);

    idempotent_request_fixture([]);
    idempotent_request_run($middleware, idempotent_request(), $respond, $runs);
    idempotent_request_run($middleware, idempotent_request(), $respond, $runs);

    expect($runs)->toBe(9);
});

test('idempotent requests answer a repeat of the same key from the kept response', function () {
    idempotent_request_fixture();
    $middleware = new IdempotentRequestHarness();
    $runs       = 0;
    $respond    = function () {
        $response = new JsonResponse(['id' => 'fuel_report_1'], 201);
        $response->headers->set('Location', '/v1/fuel-reports/fuel_report_1');
        $response->headers->set('X-Not-Kept', 'yes');

        return $response;
    };

    $first  = idempotent_request_run($middleware, idempotent_request(), $respond, $runs);
    $repeat = idempotent_request_run($middleware, idempotent_request(), $respond, $runs);

    expect($runs)->toBe(1)
        ->and($first->getStatusCode())->toBe(201)
        ->and($first->headers->has('Idempotent-Replayed'))->toBeFalse()
        ->and($repeat)->toBeInstanceOf(Response::class)
        ->and($repeat->getStatusCode())->toBe(201)
        ->and($repeat->getContent())->toBe('{"id":"fuel_report_1"}')
        ->and($repeat->headers->get('Content-Type'))->toBe('application/json')
        ->and($repeat->headers->get('Location'))->toBe('/v1/fuel-reports/fuel_report_1')
        ->and($repeat->headers->has('X-Not-Kept'))->toBeFalse()
        ->and($repeat->headers->get('Idempotent-Replayed'))->toBe('true');

    // The key is the caller's own: another method, path, user or test mode runs again
    idempotent_request_run($middleware, idempotent_request('PUT'), $respond, $runs);
    idempotent_request_run($middleware, idempotent_request('POST', 'offline-replay-1', '/v1/comments'), $respond, $runs);
    session(['user' => 'user-2']);
    idempotent_request_run($middleware, idempotent_request(), $respond, $runs);
    session(['api_test_mode' => true]);
    idempotent_request_run($middleware, idempotent_request(), $respond, $runs);

    expect($runs)->toBe(5);
});

test('idempotent requests keep nothing that should run again or cannot be kept', function () {
    $middleware = new IdempotentRequestHarness();

    $responses = [
        'server error' => fn () => new JsonResponse(['errors' => ['Down']], 500),
        'try again'    => fn () => new JsonResponse(['errors' => ['Busy']], 429),
        'too big'      => fn () => new JsonResponse(['body' => str_repeat('x', 100)], 201),
        'streamed'     => fn () => new StreamedResponse(fn () => null, 200),
        'not a reply'  => fn () => 'a plain string',
    ];

    foreach ($responses as $name => $respond) {
        idempotent_request_fixture();
        $runs = 0;
        idempotent_request_run($middleware, idempotent_request(), $respond, $runs);
        idempotent_request_run($middleware, idempotent_request(), $respond, $runs);

        expect($runs)->toBe(2, $name . ' should run again');
    }
});

test('idempotent requests refuse a duplicate while the first still runs and answer one that waited from the kept copy', function () {
    $cache      = idempotent_request_fixture();
    $middleware = new IdempotentRequestHarness();
    $respond    = fn () => new JsonResponse(['id' => 'comment_1'], 201);
    $runs       = 0;
    Sleep::fake();

    // Work out the lock the middleware takes by running once and then forgetting the kept copy
    idempotent_request_run($middleware, idempotent_request('POST', 'running-key'), $respond, $runs);
    $keptKey = collect((fn () => array_keys($this->storage))->call($cache->getStore()))->first();
    $cache->forget($keptKey);

    $firstCopy = Cache::lock($keptKey . ':lock', 180);
    $firstCopy->get();

    $duplicate = idempotent_request_run($middleware, idempotent_request('POST', 'running-key'), $respond, $runs);

    expect($duplicate->getStatusCode())->toBe(409)
        ->and($duplicate->getData(true))->toBe(['errors' => ['A request with this Idempotency-Key is already being processed.']])
        ->and($runs)->toBe(1);

    // The first copy finishes while the duplicate waits for the lock
    $firstCopy->release();
    $cache->put($keptKey, ['status' => 201, 'body' => '{"id":"comment_1"}', 'headers' => []], 60);
    $middleware->missesBeforeReplay = 1;

    $waited = idempotent_request_run($middleware, idempotent_request('POST', 'running-key'), $respond, $runs);

    expect($runs)->toBe(1)
        ->and($waited->getContent())->toBe('{"id":"comment_1"}')
        ->and($waited->headers->get('Idempotent-Replayed'))->toBe('true');

    Sleep::fake(false);
});
