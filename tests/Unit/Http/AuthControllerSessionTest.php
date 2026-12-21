<?php

use Fleetbase\Http\Controllers\Internal\v1\AuthController;
use Fleetbase\Models\AdminAuditLog;
use Fleetbase\Models\AdminImpersonation;
use Fleetbase\Models\User;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use Laravel\Sanctum\PersonalAccessToken;

class AuthControllerSessionCacheFake
{
    public array $forgotten = [];

    public array $rememberCalls = [];

    public array $values = [];

    public function remember(string $key, mixed $ttl, Closure $callback): mixed
    {
        $this->rememberCalls[] = [$key, $ttl];

        if (!array_key_exists($key, $this->values)) {
            $this->values[$key] = $callback();
        }

        return $this->values[$key];
    }

    public function forget(string $key): bool
    {
        $this->forgotten[] = $key;
        unset($this->values[$key]);

        return true;
    }
}

class AuthControllerSessionGuardFake
{
    public int $logoutCalls = 0;

    public function logout(): void
    {
        $this->logoutCalls++;
    }
}

function auth_controller_session_fixtures(): array
{
    $container = bind_test_container([
        'app.timezone' => 'UTC',
    ]);
    $cache     = new AuthControllerSessionCacheFake();
    $guard     = new AuthControllerSessionGuardFake();

    $container->instance('cache', $cache);
    $container->instance('auth', $guard);
    Facade::clearResolvedInstance('cache');
    Facade::clearResolvedInstance('auth');
    session()->flush();

    return [$cache, $guard];
}

function auth_controller_session_request(?User $user = null, string $token = 'session-token'): Request
{
    $request = Request::create('/int/v1/auth/session', 'GET', [], [], [], [
        'HTTP_AUTHORIZATION' => 'Bearer ' . $token,
    ]);
    $request->setUserResolver(fn () => $user);

    return $request;
}

function auth_controller_session_user(): User
{
    $user = new User();
    $user->setRawAttributes([
        'uuid'              => '11111111-1111-4111-8111-111111111111',
        'type'              => 'admin',
        'email_verified_at' => '2026-07-18 10:00:00',
        'updated_at'        => Carbon::parse('2026-07-18 12:30:00', 'UTC'),
    ], true);

    return $user;
}

afterEach(function () {
    Carbon::setTestNow();
    session()->flush();
    EloquentModel::unsetConnectionResolver();
    EloquentModel::clearBootedModels();
    Facade::clearResolvedInstances();
});

test('session returns authenticated user metadata with cache validators', function () {
    [$cache] = auth_controller_session_fixtures();
    $user    = auth_controller_session_user();
    $request = auth_controller_session_request($user, 'token-123');
    session(['impersonator' => 'admin-user']);

    Carbon::setTestNow(Carbon::parse('2026-07-18 13:00:00', 'UTC'));

    $response = (new AuthController())->session($request);
    $payload  = $response->getData(true);

    expect($response->getStatusCode())->toBe(200)
        ->and($payload)->toMatchArray([
            'token'        => 'token-123',
            'user'         => '11111111-1111-4111-8111-111111111111',
            'verified'     => true,
            'type'         => 'admin',
            'impersonator' => 'admin-user',
        ])
        ->and($payload)->toHaveKey('last_modified')
        ->and($cache->rememberCalls)->toHaveCount(1)
        ->and($cache->rememberCalls[0][0])->toBe('session_validation_token-123')
        ->and($cache->rememberCalls[0][1]->equalTo(Carbon::parse('2026-07-18 13:05:00', 'UTC')))->toBeTrue()
        ->and($response->headers->get('Cache-Control'))->toContain('private')
        ->and($response->headers->get('Cache-Control'))->toContain('no-cache')
        ->and($response->headers->get('Cache-Control'))->toContain('must-revalidate')
        ->and($response->headers->get('X-Cache-Hit'))->toBe('false')
        ->and($response->getEtag())->toBe('"' . sha1(json_encode($cache->values['session_validation_token-123'])) . '"')
        ->and($response->getLastModified()->format('Y-m-d H:i:s'))->toBe('2026-07-18 12:30:00');
});

test('session returns expired response when request has no authenticated user', function () {
    [$cache] = auth_controller_session_fixtures();

    $response = (new AuthController())->session(auth_controller_session_request(null, 'expired-token'));

    expect($response->getStatusCode())->toBe(401)
        ->and($response->getData(true))->toBe([
            'errors'  => ['Session has expired.'],
            'restore' => false,
        ])
        ->and($cache->rememberCalls)->toHaveCount(1)
        ->and($cache->rememberCalls[0][0])->toBe('session_validation_expired-token')
        ->and($cache->values['session_validation_expired-token'])->toBeNull();
});

/**
 * The session fixtures plus a database holding the user's tokens.
 */
function auth_controller_logout_fixtures(): array
{
    EloquentModel::clearBootedModels();
    $connection = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
    $container  = bind_test_container([
        'app.timezone'               => 'UTC',
        'database.default'           => 'mysql',
        'database.connections.mysql' => $connection,
        'fleetbase.connection.db'    => 'mysql',
        'api.cache.enabled'          => false,
    ]);
    $cache = new AuthControllerSessionCacheFake();
    $guard = new AuthControllerSessionGuardFake();
    $container->instance('cache', $cache);
    $container->instance('auth', $guard);

    $capsule = new Capsule($container);
    $capsule->addConnection($connection, 'mysql');
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    EloquentModel::unsetEventDispatcher();
    $capsule->getDatabaseManager()->setDefaultConnection('mysql');
    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->getConnection('mysql')->getSchemaBuilder());
    Facade::clearResolvedInstances();

    $schema = $capsule->getConnection('mysql')->getSchemaBuilder();
    $schema->create('users', function ($table) {
        $table->increments('id');
        $table->string('uuid')->unique();
        $table->string('name')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    $schema->create('personal_access_tokens', function ($table) {
        $table->increments('id');
        $table->string('tokenable_type');
        $table->string('tokenable_id');
        $table->string('name');
        $table->string('token', 64)->unique();
        $table->text('abilities')->nullable();
        $table->timestamp('last_used_at')->nullable();
        $table->timestamp('expires_at')->nullable();
        $table->timestamps();
    });
    $schema->create('invites', function ($table) {
        $table->increments('id');
        $table->string('uuid')->nullable();
        $table->string('code')->nullable();
        $table->timestamp('expires_at')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    (require __DIR__ . '/../../../migrations/2026_12_17_000001_create_admin_audit_logs_table.php')->up();
    (require __DIR__ . '/../../../migrations/2026_12_17_100002_create_admin_impersonations_table.php')->up();

    $db = $capsule->getConnection('mysql');
    $db->table('users')->insert([
        ['uuid' => 'user-1', 'name' => 'Mia Member'],
        ['uuid' => 'admin-1', 'name' => 'Olive Admin'],
    ]);
    // An accepted invitation is deleted.
    $db->table('invites')->insert(['uuid' => 'invite-1', 'code' => 'AB12CD3', 'deleted_at' => '2026-07-01 00:00:00']);

    $token = fn (int $id, string $owner, string $name, string $secret) => [
        'id'             => $id,
        'tokenable_type' => (new User())->getMorphClass(),
        'tokenable_id'   => $owner,
        'name'           => $name,
        'token'          => hash('sha256', $secret),
    ];
    $db->table('personal_access_tokens')->insert([
        $token(1, 'user-1', 'user-1', 'laptop'),
        $token(2, 'user-1', 'user-1', 'desktop'),
        $token(3, 'user-1', 'Zapier', 'zapier'),
        $token(4, 'user-1', 'driver-1', 'driver-app'),
        $token(5, 'user-1', 'AB12CD3', 'joined'),
        $token(6, 'user-1', 'ZZ99ZZ9', 'looks-like-a-code'),
        $token(7, 'admin-1', 'admin-1', 'admin'),
        $token(8, 'user-1', 'impersonation:imp-1', 'impersonation'),
    ]);

    return [$cache, $guard];
}

function auth_controller_logout(?string $token): Illuminate\Http\JsonResponse
{
    $request = Request::create('/int/v1/auth/logout', 'POST');
    if ($token !== null) {
        $request->headers->set('Authorization', 'Bearer ' . $token);
    }
    app()->instance('request', $request);

    return (new AuthController())->logout($request);
}

function auth_controller_token_ids(): array
{
    return PersonalAccessToken::query()->orderBy('id')->pluck('id')->all();
}

function auth_controller_impersonation(string $expiresAt): void
{
    AdminImpersonation::query()->insert([
        'uuid'       => 'imp-1',
        'public_id'  => 'impersonation_1',
        'admin_uuid' => 'admin-1',
        'user_uuid'  => 'user-1',
        'minutes'    => 30,
        'token_id'   => 8,
        'started_at' => '2026-07-18 09:50:00',
        'expires_at' => $expiresAt,
    ]);
}

test('logout deletes the token it was made with, clears its caches and leaves other devices signed in', function () {
    [$cache, $guard] = auth_controller_logout_fixtures();
    $cache->values   = [
        'session_validation_1|laptop'     => ['user' => 'user-1'],
        'auth_bootstrap_user-1_1|laptop'  => ['session' => []],
        'session_validation_2|desktop'    => ['user' => 'user-1'],
        'auth_bootstrap_user-1_2|desktop' => ['session' => []],
    ];

    $response = auth_controller_logout('1|laptop');

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true))->toBe(['Goodbye'])
        ->and(PersonalAccessToken::findToken('1|laptop'))->toBeNull()
        ->and(PersonalAccessToken::findToken('2|desktop'))->not->toBeNull()
        ->and(auth_controller_token_ids())->toBe([2, 3, 4, 5, 6, 7, 8])
        ->and(array_keys($cache->values))->toBe(['session_validation_2|desktop', 'auth_bootstrap_user-1_2|desktop'])
        ->and($guard->logoutCalls)->toBe(1);
});

test('logout answers the same without a token, with an unknown one and when repeated', function (?string $token) {
    [, $guard] = auth_controller_logout_fixtures();

    $response = auth_controller_logout($token);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true))->toBe(['Goodbye'])
        ->and(auth_controller_token_ids())->toBe([1, 2, 3, 4, 5, 6, 7, 8])
        ->and($guard->logoutCalls)->toBe(1);
})->with([
    'no token'             => [null],
    'unknown token'        => ['nonsense'],
    'token already gone'   => ['99|laptop'],
    'right id, wrong hash' => ['1|desktop'],
    'api credential'       => ['flb_live_abc123'],
]);

test('logout keeps a token that was not issued by signing in', function (string $token) {
    auth_controller_logout_fixtures();

    expect(auth_controller_logout($token)->getStatusCode())->toBe(200)
        ->and(auth_controller_token_ids())->toBe([1, 2, 3, 4, 5, 6, 7, 8]);
})->with([
    'made for an integration'        => ['3|zapier'],
    'the driver app'                 => ['4|driver-app'],
    'named like an invitation code'  => ['6|looks-like-a-code'],
]);

test('logout deletes the token a user got by accepting an invitation', function () {
    auth_controller_logout_fixtures();

    expect(auth_controller_logout('5|joined')->getStatusCode())->toBe(200)
        ->and(auth_controller_token_ids())->toBe([1, 2, 3, 4, 6, 7, 8]);
});

test('logout while impersonating ends the impersonation and keeps the admin and the user signed in', function (string $expiresAt, string $reason) {
    auth_controller_logout_fixtures();
    Carbon::setTestNow(Carbon::parse('2026-07-18 10:00:00', 'UTC'));
    auth_controller_impersonation($expiresAt);

    expect(auth_controller_logout('8|impersonation')->getStatusCode())->toBe(200)
        ->and(auth_controller_token_ids())->toBe([1, 2, 3, 4, 5, 6, 7])
        ->and(AdminImpersonation::query()->value('end_reason'))->toBe($reason)
        ->and(AdminAuditLog::query()->pluck('action')->all())->toBe(['impersonation.' . $reason])
        ->and(AdminAuditLog::query()->value('admin_uuid'))->toBe('admin-1');
})->with([
    'running' => ['2026-07-18 10:20:00', 'ended'],
    'expired' => ['2026-07-18 09:55:00', 'expired'],
]);
