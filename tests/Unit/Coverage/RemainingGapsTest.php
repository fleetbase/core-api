<?php

use Fleetbase\Listeners\RecordTokenLastUsed;
use Fleetbase\Models\Setting;
use Fleetbase\Models\User;
use Fleetbase\Providers\CoreServiceProvider;
use Fleetbase\Support\AdminAudit;
use Fleetbase\Support\Auth;
use Fleetbase\Support\ConsoleSession;
use Fleetbase\Support\EnvironmentMapper;
use Fleetbase\Support\PermissionIndex;
use Fleetbase\Support\QueueHeartbeat;
use Fleetbase\Traits\HasApiModelCache;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use Laravel\Sanctum\Events\TokenAuthenticated;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Activitylog\Models\Activity;

/**
 * Stands in for Laravel's maintenance middleware, which the test install does not ship:
 * records the paths it is told to let through.
 */
class RemainingGapsMaintenanceMiddleware
{
    public static array $except = [];

    public static function except(array|string $uris): void
    {
        static::$except = array_merge(static::$except, (array) $uris);
    }
}

/** Activity logging that is out of order: asking for a logger fails. */
class RemainingGapsBrokenActivityLog extends TestPendingActivityLog
{
    public function useLog(?string $logName): static
    {
        throw new RuntimeException('activity log unavailable');
    }
}

/** A cache that cannot be reached. */
class RemainingGapsUnreachableCache
{
    public function __call(string $method, array $arguments): mixed
    {
        throw new RuntimeException('cache unreachable');
    }
}

class RemainingGapsCachedModel extends EloquentModel
{
    use HasApiModelCache;

    protected $table = 'widgets';
}

function remaining_gaps_database(): Capsule
{
    EloquentModel::clearBootedModels();
    Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'UTC'));

    $connection = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
    $container  = bind_test_container([
        'database.default'                       => 'mysql',
        'database.connections.mysql'             => $connection,
        'fleetbase.connection.db'                => 'mysql',
        'permission.table_names.permissions'     => 'permissions',
        'sanctum.last_used_at'                   => false,
        'sanctum.last_used_at_interval'          => 300,
        'api.cache.enabled'                      => true,
        'auth.defaults.guard'                    => 'sanctum',
    ]);
    $container->instance('cache', new CacheRepository(new ArrayStore()));
    $container->instance('events', new Dispatcher($container));
    Facade::clearResolvedInstances();

    $capsule = new Capsule($container);
    $capsule->addConnection($connection, 'mysql');
    $capsule->setEventDispatcher($container->make('events'));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    $capsule->getDatabaseManager()->setDefaultConnection('mysql');
    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->getConnection('mysql')->getSchemaBuilder());

    $schema = $capsule->getConnection('mysql')->getSchemaBuilder();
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
    $schema->create('settings', function ($table) {
        $table->increments('id');
        $table->string('key')->unique();
        $table->text('value')->nullable();
    });
    $schema->create('permissions', function ($table) {
        $table->string('id')->primary();
        $table->string('name');
        $table->string('guard_name')->nullable();
        $table->timestamps();
    });

    return $capsule;
}

function remaining_gaps_token(?string $lastUsedAt): PersonalAccessToken
{
    $token = new PersonalAccessToken();
    $token->forceFill([
        'tokenable_type' => User::class,
        'tokenable_id'   => 'user-1',
        'name'           => 'user-1',
        'token'          => hash('sha256', 'plain-' . ($lastUsedAt ?? 'never')),
        'last_used_at'   => $lastUsedAt,
    ])->save();

    return $token->fresh();
}

function remaining_gaps_settings_version(): int
{
    return (int) app('cache')->get(EnvironmentMapper::SETTINGS_VERSION_KEY, 0);
}

function remaining_gaps_fetch_settings(array $keys): array
{
    return (fn () => static::fetchSettings($keys))->bindTo(null, EnvironmentMapper::class)();
}

function remaining_gaps_permission(string $id, string $name): void
{
    app('db')->table('permissions')->insert(['id' => $id, 'name' => $name, 'guard_name' => 'sanctum']);
}

afterEach(function () {
    Carbon::setTestNow();
    QueueHeartbeat::reset();
    PermissionIndex::flush();
    RemainingGapsMaintenanceMiddleware::$except = [];
    EloquentModel::clearBootedModels();
    Container::setInstance(new FleetbaseTestContainer());
    Facade::clearResolvedInstances();
});

test('a token\'s last use is written at most once an interval, and only when Sanctum does not write it', function () {
    $capsule    = remaining_gaps_database();
    $listener   = new RecordTokenLastUsed();
    $connection = $capsule->getConnection('mysql');
    $stale      = remaining_gaps_token('2026-12-17 09:50:00');
    $recent     = remaining_gaps_token('2026-12-17 09:58:00');
    $never      = remaining_gaps_token(null);
    $lastUsed   = fn (PersonalAccessToken $token) => $connection->table('personal_access_tokens')->where('id', $token->id)->value('last_used_at');

    // Sanctum writes it itself, or the interval is off: nothing to do here
    config(['sanctum.last_used_at' => true]);
    $listener->handle(new TokenAuthenticated($stale));
    config(['sanctum.last_used_at' => false, 'sanctum.last_used_at_interval' => 0]);
    $listener->handle(new TokenAuthenticated($stale));
    expect($lastUsed($stale))->toBe('2026-12-17 09:50:00');

    config(['sanctum.last_used_at_interval' => 300]);
    $connection->setRecordModificationState(false);
    $listener->handle(new TokenAuthenticated($stale));
    $listener->handle(new TokenAuthenticated($recent));
    $listener->handle(new TokenAuthenticated($never));

    expect($lastUsed($stale))->toBe('2026-12-17 10:00:00')
        ->and($lastUsed($recent))->toBe('2026-12-17 09:58:00')
        ->and($lastUsed($never))->toBe('2026-12-17 10:00:00')
        // The write leaves later reads of the request free to use a read connection
        ->and($connection->hasModifiedRecords())->toBeFalse();
});

test('bulk settings writes through the query advance the settings version', function () {
    remaining_gaps_database();
    app('db')->table('settings')->insert([['key' => 'counter', 'value' => '5'], ['key' => 'gone', 'value' => '"x"']]);

    Setting::query()->upsert([['key' => 'added', 'value' => '"a"']], ['key'], ['value']);
    $afterUpsert = remaining_gaps_settings_version();
    Setting::where('key', 'counter')->increment('value', 3);
    Setting::where('key', 'counter')->decrement('value');
    Setting::where('key', 'gone')->forceDelete();

    $rows = app('db')->table('settings')->orderBy('key')->pluck('value', 'key')->all();

    expect($afterUpsert)->toBe(1)
        ->and(remaining_gaps_settings_version())->toBe(4)
        ->and($rows)->toBe(['added' => '"a"', 'counter' => '7']);
});

test('the settings config is read from the cache until a setting is written or the key list changes', function () {
    remaining_gaps_database();
    app('db')->table('settings')->insert(['key' => 'system.mail.from', 'value' => '"ops@example.test"']);

    $first = remaining_gaps_fetch_settings(['system.mail.from']);
    // Changed behind the cache's back: no version change, so the cached rows answer
    app('db')->table('settings')->where('key', 'system.mail.from')->update(['value' => '"new@example.test"']);
    $cached = remaining_gaps_fetch_settings(['system.mail.from']);
    $other  = remaining_gaps_fetch_settings(['system.mail.from', 'system.queue.driver']);
    EnvironmentMapper::bumpSettingsVersion('mysql');
    $fresh = remaining_gaps_fetch_settings(['system.mail.from']);

    expect($first)->toBe(['system.mail.from' => 'ops@example.test'])
        ->and($cached)->toBe($first)
        ->and($other)->toBe(['system.mail.from' => 'new@example.test'])
        ->and($fresh)->toBe(['system.mail.from' => 'new@example.test'])
        ->and(app('cache')->get(EnvironmentMapper::SETTINGS_CACHE_KEY))->toMatchArray(['version' => 1, 'settings' => $fresh]);
});

test('a finished queue job beats the worker heartbeat with its queue', function () {
    remaining_gaps_database();
    QueueHeartbeat::reset();
    (new CoreServiceProvider(app()))->registerAdminOperations();

    $job = new class {
        public function getQueue(): string
        {
            return 'emails';
        }
    };

    app('events')->dispatch(new JobProcessed('redis', $job));

    expect(QueueHeartbeat::last())->toMatchArray(['at' => '2026-12-17T10:00:00+00:00', 'connection' => 'redis', 'queue' => 'emails']);
});

test('restore endpoints stay reachable in maintenance mode where the maintenance middleware exists', function () {
    remaining_gaps_database();
    $maintenance = 'Illuminate\\Foundation\\Http\\Middleware\\PreventRequestsDuringMaintenance';
    if (!class_exists($maintenance)) {
        class_alias(RemainingGapsMaintenanceMiddleware::class, $maintenance);
    }
    $before = $maintenance::$except ?? [];

    (new CoreServiceProvider(app()))->registerAdminOperations();

    if (property_exists($maintenance, 'except')) {
        expect(array_values(array_diff($maintenance::$except, $before)))->toBe(['int/v1/database-backups/restores*']);
    }
    expect(Fleetbase\Support\MaintenanceMode::reachablePaths())->toBe(['int/v1/database-backups/restores*']);
});

test('activity written during an impersonation carries its uuid, and activity outside a request is left alone', function () {
    remaining_gaps_database();
    (new CoreServiceProvider(app()))->registerAdminModeration();
    $creating = fn (Activity $activity) => (fn () => $this->fireModelEvent('creating'))->call($activity);

    $plain = new Activity(['properties' => ['field' => 'name']]);
    $creating($plain);

    request()->attributes->set(AdminAudit::IMPERSONATION_ATTRIBUTE, 'impersonation-1');
    $impersonated = new Activity(['properties' => ['field' => 'name']]);
    $creating($impersonated);

    // Outside a request (a queue worker, a console command) there is none to resolve
    app()->bind('request', fn () => throw new RuntimeException('no request'));
    $outside = new Activity(['properties' => ['field' => 'email']]);
    $creating($outside);

    expect($plain->properties->all())->toBe(['field' => 'name'])
        ->and($impersonated->properties->all())->toBe(['field' => 'name', 'impersonation_uuid' => 'impersonation-1'])
        ->and($outside->properties->all())->toBe(['field' => 'email']);
});

test('a sign-in is never failed by the activity log', function () {
    remaining_gaps_database();
    app()->instance(Spatie\Activitylog\PendingActivityLog::class, new RemainingGapsBrokenActivityLog());
    $user = (new User())->forceFill(['uuid' => 'user-1']);

    Auth::logSignIn($user, Request::create('/int/v1/auth/login', 'POST'));

    expect(TestActivityLogger::$logged)->toBe([]);
});

test('the permissions a request requires are resolved once and then answered from the request', function () {
    remaining_gaps_database();
    $resolved = new EloquentCollection([new Fleetbase\Models\Permission(['name' => 'fleet-ops view order'])]);
    $request  = Request::create('/int/v1/orders', 'GET');
    $request->attributes->set('fleetbase.required_permissions', $resolved);

    expect(Auth::resolvePermissionsFromRequest($request))->toBe($resolved);
});

test('a token without a name is no sign-in', function () {
    $named   = (new PersonalAccessToken())->forceFill(['name' => 'user-1', 'tokenable_id' => 'user-1']);
    $unnamed = (new PersonalAccessToken())->forceFill(['name' => '', 'tokenable_id' => '']);

    expect(ConsoleSession::isSession($named))->toBeTrue()
        ->and(ConsoleSession::isSession($unnamed))->toBeFalse();
});

test('the guarded check keeps LIKE wildcards and escapes in resource names', function () {
    remaining_gaps_database();
    remaining_gaps_permission('p1', 'fleet-ops view orderXline');
    remaining_gaps_permission('p2', 'fleet-ops view 100%done');

    expect(PermissionIndex::isResourceGuarded('order_line'))->toBeTrue()
        ->and(PermissionIndex::isResourceGuarded('100\\%done'))->toBeTrue()
        ->and(PermissionIndex::isResourceGuarded('100\\%gone'))->toBeFalse()
        ->and(PermissionIndex::isResourceGuarded('order\\_line'))->toBeFalse();
});

test('the guarded answers a worker remembers are dropped once a thousand pile up', function () {
    remaining_gaps_database();
    remaining_gaps_permission('p1', 'fleet-ops view order');
    PermissionIndex::isResourceGuarded('order');
    $guarded = fn () => (fn () => static::$guarded)->bindTo(null, PermissionIndex::class)();
    (function () {
        static::$guarded = array_fill_keys(array_map(fn ($i) => "resource-$i", range(1, 999)), false) + ['order' => true];
    })->bindTo(null, PermissionIndex::class)();

    expect(PermissionIndex::isResourceGuarded('resource-1'))->toBeFalse()
        ->and($guarded())->toHaveCount(1000)
        ->and(PermissionIndex::isResourceGuarded('driver'))->toBeFalse()
        ->and($guarded())->toBe(['driver' => false])
        ->and(PermissionIndex::isResourceGuarded('order'))->toBeTrue()
        ->and($guarded())->toBe(['driver' => false, 'order' => true]);
});

test('without the cache the permissions are kept in memory for their maximum age', function () {
    remaining_gaps_database();
    app()->instance('cache', new RemainingGapsUnreachableCache());
    Facade::clearResolvedInstance('cache');
    remaining_gaps_permission('p1', 'fleet-ops view order');

    $before = PermissionIndex::findByNames(['fleet-ops view order', 'fleet-ops view driver']);
    remaining_gaps_permission('p2', 'fleet-ops view driver');
    // No version to compare: the copy read a moment ago is still young enough to answer
    $within = PermissionIndex::findByNames(['fleet-ops view order', 'fleet-ops view driver']);

    expect($before->pluck('name')->all())->toBe(['fleet-ops view order'])
        ->and($within->pluck('name')->all())->toBe(['fleet-ops view order']);
});

test('a model does not touch its API cache when caching is off', function () {
    remaining_gaps_database();
    config(['api.cache.enabled' => false]);
    app()->instance('cache', new RemainingGapsUnreachableCache());
    Facade::clearResolvedInstance('cache');

    // Any cache call would throw
    expect(fn () => (new RemainingGapsCachedModel())->forceFill(['company_uuid' => 'company-1'])->invalidateApiCache())->not->toThrow(Throwable::class);
});
