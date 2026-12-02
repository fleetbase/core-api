<?php

use Fleetbase\Models\User;
use Fleetbase\Support\TokenRevocation;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use Laravel\Sanctum\PersonalAccessToken;

function token_revocation_database(): Capsule
{
    EloquentModel::clearBootedModels();
    EloquentModel::unsetEventDispatcher();
    $connection = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
    $container  = bind_test_container([
        'database.default'           => 'mysql',
        'database.connections.mysql' => $connection,
        'fleetbase.connection.db'    => 'mysql',
        'api.cache.enabled'          => false,
    ]);

    $capsule = new Capsule($container);
    $capsule->addConnection($connection, 'mysql');
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    EloquentModel::unsetEventDispatcher();
    $capsule->getDatabaseManager()->setDefaultConnection('mysql');
    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('cache', new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore()));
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
        $table->string('name')->nullable();
        $table->string('token', 64)->unique();
        $table->text('abilities')->nullable();
        $table->timestamp('last_used_at')->nullable();
        $table->timestamp('expires_at')->nullable();
        $table->timestamps();
    });

    $db = $capsule->getConnection('mysql');
    $db->table('users')->insert([
        ['uuid' => 'user-active', 'name' => 'Active Driver', 'deleted_at' => null],
        ['uuid' => 'user-removed', 'name' => 'Removed Driver', 'deleted_at' => '2026-07-01 00:00:00'],
    ]);
    $morph = (new User())->getMorphClass();
    $db->table('personal_access_tokens')->insert([
        ['id' => 1, 'tokenable_type' => $morph, 'tokenable_id' => 'user-active', 'name' => 'phone', 'token' => hash('sha256', 'secret-phone'), 'expires_at' => null],
        ['id' => 2, 'tokenable_type' => $morph, 'tokenable_id' => 'user-active', 'name' => 'tablet', 'token' => hash('sha256', 'secret-tablet'), 'expires_at' => null],
        ['id' => 3, 'tokenable_type' => $morph, 'tokenable_id' => 'user-active', 'name' => 'old', 'token' => hash('sha256', 'secret-expired'), 'expires_at' => '2020-01-01 00:00:00'],
        ['id' => 4, 'tokenable_type' => $morph, 'tokenable_id' => 'user-removed', 'name' => 'phone', 'token' => hash('sha256', 'secret-removed'), 'expires_at' => null],
        ['id' => 5, 'tokenable_type' => 'Fleetbase\\Models\\Company', 'tokenable_id' => 'company-1', 'name' => 'company', 'token' => hash('sha256', 'secret-company'), 'expires_at' => null],
    ]);

    return $capsule;
}

function token_revocation_request(?string $bearer): Request
{
    $request = Request::create('/v1/orders', 'GET');
    if ($bearer !== null) {
        $request->headers->set('Authorization', 'Bearer ' . $bearer);
    }

    return $request;
}

afterEach(function () {
    Carbon::setTestNow();
    EloquentModel::clearBootedModels();
    Facade::clearResolvedInstances();
});

test('token revocation deletes a person\'s other tokens and remembers why under each token\'s hash', function () {
    token_revocation_database();
    Carbon::setTestNow(Carbon::parse('2026-07-17 10:00:00'));
    $user = User::where('uuid', 'user-active')->first();

    $deleted = TokenRevocation::revokeAll($user, TokenRevocation::PASSWORD_CHANGED, 1);

    expect($deleted)->toBe(2)
        ->and(PersonalAccessToken::where('tokenable_id', 'user-active')->pluck('id')->all())->toBe([1])
        ->and(TokenRevocation::reasonForToken('2|secret-tablet'))->toBe('password_changed')
        ->and(TokenRevocation::reasonForToken('secret-expired'))->toBe('password_changed')
        ->and(TokenRevocation::errorData(token_revocation_request('2|secret-tablet')))->toBe(['code' => 'password_changed'])
        // The token that was kept still signs in, so there is nothing to explain
        ->and(TokenRevocation::reasonForToken('1|secret-phone'))->toBeNull();

    // Nothing left to delete
    expect(TokenRevocation::revokeAll($user, TokenRevocation::ACCOUNT_DEACTIVATED, 1))->toBe(0)
        ->and(TokenRevocation::revokeAll($user, TokenRevocation::ACCOUNT_DEACTIVATED))->toBe(1)
        ->and(TokenRevocation::reasonForToken('secret-phone'))->toBe('account_deactivated');
});

test('token revocation remembers only known reasons and rows that carry a hash', function () {
    token_revocation_database();

    TokenRevocation::remember([['token' => hash('sha256', 'secret-a')]], 'because');
    TokenRevocation::remember([['token' => ''], ['token' => null], (object) ['token' => hash('sha256', 'secret-b')]], TokenRevocation::ACCOUNT_DELETED);

    expect(TokenRevocation::reasonForToken('secret-a'))->toBeNull()
        ->and(TokenRevocation::reasonForToken('secret-b'))->toBe('account_deleted');
});

test('token revocation explains a live token that no longer signs anyone in', function () {
    token_revocation_database();

    expect(TokenRevocation::reasonForToken('3|secret-expired'))->toBe('session_expired')
        ->and(TokenRevocation::reasonForToken('4|secret-removed'))->toBe('removed_from_organization')
        // The id must match the hash it came with
        ->and(TokenRevocation::reasonForToken('1|secret-removed'))->toBeNull()
        ->and(TokenRevocation::reasonForToken('secret-company'))->toBeNull()
        ->and(TokenRevocation::reasonForToken('secret-unknown'))->toBeNull()
        ->and(TokenRevocation::reasonForToken(''))->toBeNull()
        ->and(TokenRevocation::reasonForToken(null))->toBeNull()
        ->and(TokenRevocation::errorData(token_revocation_request(null)))->toBe([])
        ->and(TokenRevocation::errorData(token_revocation_request('secret-phone')))->toBe([]);
});

test('token revocation reads the current request and answers nothing when it cannot look', function () {
    token_revocation_database();
    $container = Container::getInstance();

    $container->instance('request', token_revocation_request('3|secret-expired'));
    expect(TokenRevocation::reasonFor())->toBe('session_expired');

    // No HTTP request at all (a console command or a queued job)
    $container->instance('request', new stdClass());
    expect(TokenRevocation::reasonFor())->toBeNull();

    // A cache that is down neither breaks revoking nor the 401
    $container->instance('cache', new class {
        public function __call(string $method, array $arguments): mixed
        {
            throw new RuntimeException('cache unavailable');
        }
    });
    Facade::clearResolvedInstance('cache');

    TokenRevocation::remember([['token' => hash('sha256', 'secret-phone')]], TokenRevocation::PASSWORD_CHANGED);

    expect(TokenRevocation::reasonForToken('3|secret-expired'))->toBeNull();
});
