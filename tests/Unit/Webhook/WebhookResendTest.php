<?php

namespace Illuminate\Foundation\Bus {
    if (!trait_exists(Dispatchable::class)) {
        trait Dispatchable
        {
        }
    }

    if (!class_exists(PendingDispatch::class)) {
        class PendingDispatch
        {
            public function __construct(public mixed $job)
            {
            }
        }
    }
}

namespace Fleetbase\Webhook {
    if (!function_exists('Fleetbase\\Webhook\\dispatch')) {
        function dispatch(mixed $job): \Illuminate\Foundation\Bus\PendingDispatch
        {
            app('bus')->dispatch($job);

            return new \Illuminate\Foundation\Bus\PendingDispatch($job);
        }
    }
}

namespace Fleetbase\Http\Controllers\Internal\v1 {
    if (!function_exists('Fleetbase\\Http\\Controllers\\Internal\\v1\\logger')) {
        function logger(): mixed
        {
            return app('log');
        }
    }
}

namespace {
    use Fleetbase\Attributes\SkipAuthorizationCheck;
    use Fleetbase\Http\Controllers\Internal\v1\WebhookRequestLogController;
    use Fleetbase\Models\WebhookEndpoint;
    use Fleetbase\Webhook\CallWebhookJob;
    use Fleetbase\Webhook\Signer\DefaultSigner;
    use Fleetbase\Webhook\Signer\EndpointSignature;
    use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
    use Illuminate\Database\Capsule\Manager as Capsule;
    use Illuminate\Database\Eloquent\Model as EloquentModel;
    use Illuminate\Events\Dispatcher;
    use Illuminate\Support\Facades\Facade;

    class WebhookResendBusFake
    {
        public array $jobs = [];

        public function dispatch(mixed $job): mixed
        {
            $this->jobs[] = $job;

            return $job;
        }
    }

    class WebhookResendCacheFake
    {
        public array $values = [];

        public function tags(array|string $tags): self
        {
            return $this;
        }

        public function get(string $key, mixed $default = null): mixed
        {
            return $this->values[$key] ?? $default;
        }

        public function has(string $key): bool
        {
            return array_key_exists($key, $this->values);
        }

        public function add(string $key, mixed $value, mixed $ttl = null): bool
        {
            if (array_key_exists($key, $this->values)) {
                return false;
            }
            $this->values[$key] = $value;

            return true;
        }

        public function put(string $key, mixed $value, mixed $ttl = null): bool
        {
            $this->values[$key] = $value;

            return true;
        }

        public function rememberForever(string $key, Closure $callback): mixed
        {
            return $this->values[$key] ??= $callback();
        }

        public function forget(string $key): bool
        {
            unset($this->values[$key]);

            return true;
        }

        public function increment(string $key, int $value = 1): int
        {
            return $this->values[$key] = (int) ($this->values[$key] ?? 0) + $value;
        }

        public function flush(): bool
        {
            $this->values = [];

            return true;
        }
    }

    /** No one is signed in through a guard: the session decides who the user is. */
    class WebhookResendAuthFake
    {
        public function user(): mixed
        {
            return null;
        }

        public function guard(mixed $name = null): self
        {
            return $this;
        }
    }

    /** The controller with its permission check decided by the test. */
    class WebhookResendPermittedController extends WebhookRequestLogController
    {
        public bool $denied = false;

        protected function cannotResend(): bool
        {
            return $this->denied;
        }
    }

    function webhook_resend_boot(): array
    {
        EloquentModel::clearBootedModels();

        $connection = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
        $container  = bind_test_container([
            'database.default'                     => 'mysql',
            'database.connections.mysql'           => $connection,
            'fleetbase.connection.db'              => 'mysql',
            'activitylog.enabled'                  => false,
            'api.cache.enabled'                    => false,
            'webhook-server.webhook_job'           => CallWebhookJob::class,
            'webhook-server.queue'                 => 'webhooks',
            'webhook-server.http_verb'             => 'post',
            'webhook-server.tries'                 => 3,
            'webhook-server.timeout_in_seconds'    => 10,
            'webhook-server.signer'                => DefaultSigner::class,
            'webhook-server.signature_header_name' => 'Signature',
            'webhook-server.headers'               => ['Content-Type' => 'application/json'],
        ]);
        $container->instance(Illuminate\Contracts\Config\Repository::class, $container->make('config'));

        $bus   = new WebhookResendBusFake();
        $cache = new WebhookResendCacheFake();
        $container->instance('bus', $bus);
        $container->instance(BusDispatcher::class, $bus);
        $container->instance('cache', $cache);
        $container->instance('auth', new WebhookResendAuthFake());
        $container->instance('responsecache', new class {
            public function clear(array $tags = []): bool
            {
                return true;
            }
        });
        Facade::clearResolvedInstances();

        $capsule = new Capsule($container);
        $capsule->addConnection($connection, 'mysql');
        $capsule->setEventDispatcher(new Dispatcher($container));
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $capsule->getDatabaseManager()->setDefaultConnection('mysql');
        $container->instance('db', $capsule->getDatabaseManager());

        $schema = $capsule->getConnection('mysql')->getSchemaBuilder();
        $schema->create('webhook_endpoints', function ($table) {
            $table->increments('id');
            $table->string('uuid')->nullable();
            $table->string('_key')->nullable();
            $table->string('company_uuid')->nullable();
            $table->string('created_by_uuid')->nullable();
            $table->string('updated_by_uuid')->nullable();
            $table->string('api_credential_uuid')->nullable();
            $table->string('url')->nullable();
            $table->string('mode')->nullable();
            $table->string('version')->nullable();
            $table->text('secret')->nullable();
            $table->string('description')->nullable();
            $table->text('events')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        $schema->create('api_events', function ($table) {
            $table->string('uuid')->primary();
            $table->string('public_id')->nullable();
            $table->string('company_uuid')->nullable();
            $table->string('api_credential_uuid')->nullable();
            $table->unsignedBigInteger('access_token_id')->nullable();
            $table->string('event')->nullable();
            $table->string('source')->nullable();
            $table->text('data')->nullable();
            $table->string('description')->nullable();
            $table->string('method')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        $schema->create('webhook_request_logs', function ($table) {
            $table->string('uuid')->nullable();
            $table->string('public_id')->nullable();
            $table->string('_key')->nullable();
            $table->string('company_uuid')->nullable();
            $table->string('webhook_uuid')->nullable();
            $table->string('api_credential_uuid')->nullable();
            $table->unsignedBigInteger('access_token_id')->nullable();
            $table->string('api_event_uuid')->nullable();
            $table->string('method')->nullable();
            $table->integer('status_code')->nullable();
            $table->string('reason_phrase')->nullable();
            $table->float('duration')->nullable();
            $table->text('url')->nullable();
            $table->integer('attempt')->nullable();
            $table->text('response')->nullable();
            $table->string('status')->nullable();
            $table->text('headers')->nullable();
            $table->text('meta')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        $schema->create('api_credentials', function ($table) {
            $table->string('uuid')->primary();
            $table->string('company_uuid')->nullable();
            $table->string('key')->nullable();
            $table->string('secret')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        session()->flush();
        session(['company' => 'company-1']);

        $db       = $capsule->getConnection('mysql');
        $endpoint = WebhookEndpoint::create(['company_uuid' => 'company-1', 'url' => 'https://hooks.example.test/current', 'mode' => 'live', 'status' => 'enabled']);
        WebhookEndpoint::create(['company_uuid' => 'company-1', 'url' => 'https://hooks.example.test/sandbox', 'mode' => 'test', 'status' => 'enabled', 'uuid' => 'endpoint-test']);
        WebhookEndpoint::create(['company_uuid' => 'company-2', 'url' => 'https://hooks.example.test/other', 'mode' => 'live', 'status' => 'enabled', 'uuid' => 'endpoint-other']);

        $db->table('api_credentials')->insert(['uuid' => 'credential-1', 'company_uuid' => 'company-1', 'key' => 'flb_live_key', 'secret' => 'credential-secret']);
        $db->table('api_events')->insert([
            ['uuid' => 'event-1', 'public_id' => 'event_1', 'company_uuid' => 'company-1', 'event' => 'order.dispatched', 'data' => json_encode(['id' => 'event_1', 'event' => 'order.dispatched', 'data' => ['id' => 'order_1']])],
            ['uuid' => 'event-2', 'public_id' => 'event_2', 'company_uuid' => 'company-2', 'event' => 'order.created', 'data' => json_encode(['id' => 'event_2'])],
        ]);

        $log = fn (array $row) => array_merge(['company_uuid' => 'company-1', 'webhook_uuid' => $endpoint->uuid, 'api_event_uuid' => 'event-1', 'method' => 'POST', 'url' => 'https://hooks.example.test/old', 'attempt' => 3, 'meta' => json_encode(['api_key' => 'flb_live_key'])], $row);
        // One row at a time: the rows carry different columns
        foreach ([
            $log(['uuid' => 'log-failed', 'public_id' => 'webhook_failed', 'status_code' => 500, 'reason_phrase' => 'Server Error', 'status' => 'failed', 'api_credential_uuid' => 'credential-1']),
            $log(['uuid' => 'log-timeout', 'public_id' => 'webhook_timeout', 'status_code' => null, 'reason_phrase' => 'ERR', 'status' => 'failed']),
            $log(['uuid' => 'log-ok', 'public_id' => 'webhook_ok', 'status_code' => 204, 'reason_phrase' => 'No Content', 'status' => 'successful']),
            $log(['uuid' => 'log-sandbox', 'public_id' => 'webhook_sandbox', 'webhook_uuid' => 'endpoint-test', 'status_code' => 500, 'status' => 'failed']),
            $log(['uuid' => 'log-other', 'public_id' => 'webhook_other', 'company_uuid' => 'company-2', 'webhook_uuid' => 'endpoint-other', 'api_event_uuid' => 'event-2', 'status_code' => 500, 'status' => 'failed']),
        ] as $row) {
            $db->table('webhook_request_logs')->insert($row);
        }

        return ['bus' => $bus, 'cache' => $cache, 'endpoint' => $endpoint];
    }

    afterEach(function () {
        Facade::clearResolvedInstances();
    });

    test('resend skips the generic log guard and asks for the webhook update permission itself', function () {
        $method = new ReflectionMethod(WebhookRequestLogController::class, 'resend');

        expect($method->getAttributes(SkipAuthorizationCheck::class))->toHaveCount(1);

        // No signed-in user: the real check refuses, and nothing is queued
        ['bus' => $bus] = webhook_resend_boot();
        $controller     = (new ReflectionClass(WebhookRequestLogController::class))->newInstanceWithoutConstructor();
        $response       = $controller->resend('log-failed');

        expect($response->getStatusCode())->toBe(403)
            ->and($bus->jobs)->toBe([]);
    });

    test('a user without permission cannot resend', function () {
        ['bus' => $bus]     = webhook_resend_boot();
        $controller         = (new ReflectionClass(WebhookResendPermittedController::class))->newInstanceWithoutConstructor();
        $controller->denied = true;

        expect($controller->resend('log-failed')->getStatusCode())->toBe(403)
            ->and($bus->jobs)->toBe([]);
    });

    test('another company\'s delivery, an unknown one and one from the other environment are not found', function () {
        ['bus' => $bus] = webhook_resend_boot();
        $controller     = (new ReflectionClass(WebhookResendPermittedController::class))->newInstanceWithoutConstructor();

        expect($controller->resend('log-other')->getStatusCode())->toBe(404)
            ->and($controller->resend('webhook_other')->getStatusCode())->toBe(404)
            ->and($controller->resend('missing')->getStatusCode())->toBe(404)
            // A live console session cannot resend to a test endpoint
            ->and($controller->resend('log-sandbox')->getStatusCode())->toBe(404);

        // ...and a sandbox session cannot resend to a live one
        session(['is_sandbox' => true]);
        expect($controller->resend('log-failed')->getStatusCode())->toBe(404);

        session(['company' => null]);
        expect($controller->resend('log-failed')->getStatusCode())->toBe(404)
            ->and($bus->jobs)->toBe([]);
    });

    test('a delivered webhook is rejected with a 422', function () {
        ['bus' => $bus] = webhook_resend_boot();
        $controller     = (new ReflectionClass(WebhookResendPermittedController::class))->newInstanceWithoutConstructor();

        $response = $controller->resend('log-ok');
        expect($response->getStatusCode())->toBe(422)
            ->and(json_encode($response->getData(true)))->toContain('Only failed deliveries can be resent')
            ->and($bus->jobs)->toBe([]);
    });

    test('a failed delivery queues the original payload to the endpoint\'s current url, signed with its current secrets', function () {
        ['bus' => $bus, 'endpoint' => $endpoint] = webhook_resend_boot();
        $controller                              = (new ReflectionClass(WebhookResendPermittedController::class))->newInstanceWithoutConstructor();

        $response = $controller->resend('webhook_failed');
        expect($response->getStatusCode())->toBe(202)
            ->and($response->getData(true))->toBe(['status' => 'queued', 'resent_from' => 'log-failed', 'webhook' => $endpoint->uuid])
            ->and($bus->jobs)->toHaveCount(1);

        $job     = $bus->jobs[0];
        $payload = ['id' => 'event_1', 'event' => 'order.dispatched', 'data' => ['id' => 'order_1']];
        expect($job)->toBeInstanceOf(CallWebhookJob::class)
            ->and($job->webhookUrl)->toBe('https://hooks.example.test/current')
            ->and($job->payload)->toBe($payload)
            ->and($job->queue)->toBe('webhooks')
            ->and($job->headers['Signature'])->toBe(hash_hmac('sha256', json_encode($payload), 'credential-secret'))
            ->and(EndpointSignature::verify(json_encode($payload), $job->headers[EndpointSignature::HEADER], $endpoint->fresh()->signingSecret()))->toBeTrue()
            ->and($job->meta)->toMatchArray([
                'resent_from'    => 'log-failed',
                'webhook_uuid'   => $endpoint->uuid,
                'api_event_uuid' => 'event-1',
                'company_uuid'   => 'company-1',
                'db_connection'  => 'mysql',
                'is_sandbox'     => false,
            ]);
    });

    test('a delivery that got no response can be resent, signed as internal without an api key', function () {
        ['bus' => $bus] = webhook_resend_boot();
        $controller     = (new ReflectionClass(WebhookResendPermittedController::class))->newInstanceWithoutConstructor();

        expect($controller->resend('log-timeout')->getStatusCode())->toBe(202)
            ->and($bus->jobs[0]->headers['Signature'])->toBe(hash_hmac('sha256', json_encode($bus->jobs[0]->payload), 'internal'));
    });

    test('resending the same delivery again at once is throttled', function () {
        ['bus' => $bus, 'cache' => $cache] = webhook_resend_boot();
        $controller                        = (new ReflectionClass(WebhookResendPermittedController::class))->newInstanceWithoutConstructor();

        expect($controller->resend('log-failed')->getStatusCode())->toBe(202)
            ->and($controller->resend('log-failed')->getStatusCode())->toBe(429)
            ->and($controller->resend('log-timeout')->getStatusCode())->toBe(202)
            ->and($bus->jobs)->toHaveCount(2);

        // Once the lock lapses it can go again
        unset($cache->values['webhook-request-log:resend:log-failed']);
        expect($controller->resend('log-failed')->getStatusCode())->toBe(202)
            ->and($bus->jobs)->toHaveCount(3);
    });

    test('a delivery whose event was deleted cannot be resent', function () {
        ['bus' => $bus, 'endpoint' => $endpoint] = webhook_resend_boot();
        app('db')->connection('mysql')->table('webhook_request_logs')->insert(['uuid' => 'log-orphan', 'public_id' => 'webhook_orphan', 'company_uuid' => 'company-1', 'webhook_uuid' => $endpoint->uuid, 'api_event_uuid' => 'event-deleted', 'status_code' => 500, 'status' => 'failed']);
        $controller = (new ReflectionClass(WebhookResendPermittedController::class))->newInstanceWithoutConstructor();

        $response = $controller->resend('log-orphan');

        expect($response->getStatusCode())->toBe(422)
            ->and($response->getData(true)['errors'])->toBe(['The event this delivery sent no longer exists.'])
            ->and($bus->jobs)->toBe([]);
    });

    test('a resend that cannot be queued answers 500 and can be tried again at once', function () {
        ['cache' => $cache] = webhook_resend_boot();
        app()->instance('bus', new class {
            public function dispatch(mixed $job): mixed
            {
                throw new RuntimeException('Connection refused [tcp://redis:6379]');
            }
        });
        $controller = (new ReflectionClass(WebhookResendPermittedController::class))->newInstanceWithoutConstructor();

        $response = $controller->resend('log-failed');

        expect($response->getStatusCode())->toBe(500)
            ->and($response->getData(true)['errors'])->toBe(['The delivery could not be queued. Try again.'])
            // The throttle lock is released, so the next click is not refused.
            ->and($cache->has('webhook-request-log:resend:log-failed'))->toBeFalse()
            ->and(app('log')->entries)->toContain(['error', 'Webhook resend failed to queue: Connection refused [tcp://redis:6379]', ['webhook_request_log_uuid' => 'log-failed']]);
    });

    test('a delivery sent with a personal access token is signed with that token again', function () {
        ['bus' => $bus, 'endpoint' => $endpoint] = webhook_resend_boot();
        $db                                      = app('db')->connection('mysql');
        $db->getSchemaBuilder()->create('personal_access_tokens', function ($table) {
            $table->id();
            $table->string('name')->nullable();
            $table->string('token', 64)->unique();
            $table->timestamps();
        });
        $tokenId = $db->table('personal_access_tokens')->insertGetId(['name' => 'console', 'token' => 'hashed-personal-token']);
        $db->table('webhook_request_logs')->insert(['uuid' => 'log-token', 'public_id' => 'webhook_token', 'company_uuid' => 'company-1', 'webhook_uuid' => $endpoint->uuid, 'api_event_uuid' => 'event-1', 'access_token_id' => $tokenId, 'status_code' => 502, 'status' => 'failed']);
        $controller = (new ReflectionClass(WebhookResendPermittedController::class))->newInstanceWithoutConstructor();

        expect($controller->resend('log-token')->getStatusCode())->toBe(202)
            ->and($bus->jobs[0]->headers['Signature'])->toBe(hash_hmac('sha256', json_encode($bus->jobs[0]->payload), 'hashed-personal-token'))
            ->and($bus->jobs[0]->meta['access_token_id'])->toBe($tokenId);
    });

    test('an endpoint secret that cannot be decrypted leaves the resend with only the legacy signature', function () {
        ['bus' => $bus, 'endpoint' => $endpoint] = webhook_resend_boot();
        // Written under another app key: the encrypted cast cannot read it.
        app('db')->connection('mysql')->table('webhook_endpoints')->where('uuid', $endpoint->uuid)->update(['secret' => 'eyJpdiI6Im90aGVyLWtleSJ9']);
        $controller = (new ReflectionClass(WebhookResendPermittedController::class))->newInstanceWithoutConstructor();

        expect($controller->resend('log-failed')->getStatusCode())->toBe(202)
            ->and($bus->jobs[0]->headers)->toHaveKey('Signature')
            ->and($bus->jobs[0]->headers)->not->toHaveKey(EndpointSignature::HEADER)
            ->and(app('log')->entries[0][0])->toBe('warning')
            ->and(app('log')->entries[0][1])->toStartWith('Webhook endpoint signing secret unavailable: ')
            ->and(app('log')->entries[0][2])->toBe(['webhook_uuid' => $endpoint->uuid]);
    });
}
