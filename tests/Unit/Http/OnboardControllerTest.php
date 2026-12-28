<?php

use Fleetbase\Expansions\Str as StrExpansion;
use Fleetbase\Http\Controllers\Internal\v1\OnboardController;
use Fleetbase\Http\Requests\OnboardRequest;
use Fleetbase\Models\Company;
use Fleetbase\Models\User;
use Fleetbase\Models\VerificationCode;
use Illuminate\Contracts\Config\Repository as ConfigRepositoryContract;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str as SupportStr;

if (!function_exists('Fleetbase\\Http\\Controllers\\Internal\\v1\\event')) {
    eval('namespace Fleetbase\\Http\\Controllers\\Internal\\v1; function event($event = null) { return $event; }');
}

// Shared event shim — see the note in OAuthIdentityServiceTest. Must stay identical
// across every file that declares it: the first one Pest loads wins, and a
// non-recording variant loading first would blind another file's event assertions.
if (!function_exists('oauth_test_record_event')) {
    function oauth_test_record_event(object $event): void
    {
        $GLOBALS['oauth_test_events'][] = $event;
    }

    /**
     * @return array<int, object>
     */
    function oauth_test_events(): array
    {
        return $GLOBALS['oauth_test_events'] ?? [];
    }

    function oauth_test_reset_events(): void
    {
        $GLOBALS['oauth_test_events'] = [];
    }
}

if (!function_exists('Fleetbase\\Services\\OAuth\\event')) {
    eval('namespace Fleetbase\\Services\\OAuth; function event($event = null) { if (is_object($event)) { \\oauth_test_record_event($event); } return $event; }');
}

class OnboardControllerTaggedCacheFake
{
    public function tags(array|string $tags): self
    {
        return $this;
    }

    public function store(?string $name = null): self
    {
        return $this;
    }

    public function flush(): bool
    {
        return true;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $default;
    }

    public function put(string $key, mixed $value, mixed $ttl = null): bool
    {
        return true;
    }

    public function delete(string $key): bool
    {
        return true;
    }

    public function forget(string $key): bool
    {
        return true;
    }

    public function rememberForever(string $key, Closure $callback): mixed
    {
        return $callback();
    }
}

class OnboardControllerResponseCacheFake
{
    public function clear(): void
    {
    }
}

class OnboardControllerHashFake
{
    public function make(mixed $value, array $options = []): string
    {
        return password_hash((string) $value, PASSWORD_BCRYPT);
    }

    public function check(mixed $value, string $hashedValue, array $options = []): bool
    {
        return password_verify((string) $value, $hashedValue);
    }
}

function onboard_controller_database(): Capsule
{
    EloquentModel::clearBootedModels();

    if (!SupportStr::hasMacro('humanize')) {
        $strExpansion = new StrExpansion();
        SupportStr::macro('humanize', $strExpansion->humanize());
    }

    $connection = [
        'driver'   => 'sqlite',
        'database' => ':memory:',
        'prefix'   => '',
    ];

    $container = bind_test_container([
        'app.key'                                      => 'base64:' . base64_encode(str_repeat('a', 32)),
        'api.cache.enabled'                            => false,
        'activitylog.enabled'                          => false,
        'auth.defaults.guard'                          => 'sanctum',
        'auth.guards.sanctum.driver'                   => 'sanctum',
        'auth.guards.sanctum.provider'                 => 'users',
        'cache.default'                                => 'array',
        'cache.stores.array.driver'                    => 'array',
        'database.default'                             => 'mysql',
        'database.connections.mysql'                   => $connection,
        'fleetbase.connection.db'                      => 'mysql',
        'permission.models.permission'                 => Fleetbase\Models\Permission::class,
        'permission.models.role'                       => Fleetbase\Models\Role::class,
        'permission.cache.key'                         => 'spatie.permission.cache',
        'permission.cache.store'                       => 'default',
        'permission.column_names.model_morph_key'      => 'model_uuid',
        'permission.column_names.permission_pivot_key' => 'permission_id',
        'permission.column_names.role_pivot_key'       => 'role_id',
        'permission.table_names.model_has_permissions' => 'model_has_permissions',
        'permission.table_names.model_has_roles'       => 'model_has_roles',
        'permission.table_names.permissions'           => 'permissions',
        'permission.table_names.role_has_permissions'  => 'role_has_permissions',
        'permission.table_names.roles'                 => 'roles',
        'sanctum.expiration'                           => null,
    ]);

    $cache        = new OnboardControllerTaggedCacheFake();
    $cacheManager = new Illuminate\Cache\CacheManager($container);
    $container->instance('cache', $cache);
    $container->instance('cache.store', $cache);
    $container->instance(Illuminate\Cache\CacheManager::class, $cacheManager);
    $container->instance('hash', new OnboardControllerHashFake());
    $container->instance('responsecache', new OnboardControllerResponseCacheFake());
    Cache::swap($cache);

    $capsule = new Capsule($container);
    $capsule->addConnection($connection, 'mysql');
    $capsule->setEventDispatcher(new Dispatcher($container));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();

    $databaseManager = $capsule->getDatabaseManager();
    $databaseManager->setDefaultConnection('mysql');
    $container->instance('db', $databaseManager);
    $container->instance(ConfigRepositoryContract::class, $container->make('config'));
    Facade::clearResolvedInstance('db');

    $schema = $capsule->getConnection('mysql')->getSchemaBuilder();
    $schema->create('companies', function ($table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable();
        $table->string('name')->nullable();
        $table->string('slug')->nullable();
        $table->string('owner_uuid')->nullable();
        $table->timestamp('onboarding_completed_at')->nullable();
        $table->string('onboarding_completed_by_uuid')->nullable();
        $table->timestamp('deleted_at')->nullable();
        $table->timestamps();
    });
    $schema->create('users', function ($table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable();
        $table->string('company_id')->nullable();
        $table->string('company_uuid')->nullable();
        $table->string('name')->nullable();
        $table->string('username')->nullable();
        $table->string('email')->nullable();
        $table->string('password')->nullable();
        $table->string('phone')->nullable();
        $table->string('slug')->nullable();
        $table->string('type')->nullable();
        $table->string('timezone')->nullable();
        $table->text('meta')->nullable();
        $table->string('country')->nullable();
        $table->string('ip_address')->nullable();
        $table->string('status')->nullable();
        $table->timestamp('email_verified_at')->nullable();
        $table->timestamp('phone_verified_at')->nullable();
        $table->timestamp('last_login')->nullable();
        $table->timestamp('deleted_at')->nullable();
        $table->timestamps();
    });
    $schema->create('verification_codes', function ($table) {
        $table->string('uuid')->primary();
        $table->string('subject_uuid')->nullable()->index();
        $table->string('subject_type')->nullable();
        $table->string('code')->nullable();
        $table->string('for')->nullable();
        $table->timestamp('expires_at')->nullable();
        $table->text('meta')->nullable();
        $table->string('status')->nullable();
        $table->timestamp('deleted_at')->nullable();
        $table->timestamps();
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
    $schema->create('company_users', function ($table) {
        $table->string('uuid')->nullable();
        $table->string('company_uuid')->nullable();
        $table->string('user_uuid')->nullable();
        $table->string('status')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    $schema->create('roles', function ($table) {
        $table->string('id')->primary();
        $table->string('name');
        $table->string('guard_name');
        $table->string('service')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    $schema->create('permissions', function ($table) {
        $table->string('id')->primary();
        $table->string('name');
        $table->string('guard_name');
        $table->timestamps();
    });
    $schema->create('role_has_permissions', function ($table) {
        $table->string('permission_id')->nullable();
        $table->string('role_id')->nullable();
    });
    $schema->create('model_has_permissions', function ($table) {
        $table->string('permission_id')->nullable();
        $table->string('model_type')->nullable();
        $table->string('model_uuid')->nullable();
    });
    $schema->create('model_has_roles', function ($table) {
        $table->string('role_id')->nullable();
        $table->string('model_type')->nullable();
        $table->string('model_uuid')->nullable();
    });
    $schema->create('settings', function ($table) {
        $table->increments('id');
        $table->string('key')->nullable()->index();
        $table->text('value')->nullable();
        $table->timestamps();
    });

    $capsule->getConnection('mysql')->table('roles')->insert([
        'id'         => 'role-admin',
        'name'       => 'Administrator',
        'guard_name' => 'sanctum',
        'service'    => 'iam',
        'created_at' => '2026-07-18 00:00:00',
        'updated_at' => '2026-07-18 00:00:00',
    ]);

    return $capsule;
}

function onboard_controller_seed_user(Capsule $capsule, array $user = [], array $company = []): void
{
    $now = '2026-07-18 00:00:00';
    $capsule->getConnection('mysql')->table('companies')->insert(array_merge([
        'uuid'                         => 'company-1',
        'public_id'                    => 'company_1',
        'name'                         => 'Acme Logistics',
        'owner_uuid'                   => '11111111-1111-4111-8111-111111111111',
        'onboarding_completed_at'      => null,
        'onboarding_completed_by_uuid' => null,
        'deleted_at'                   => null,
        'created_at'                   => $now,
        'updated_at'                   => $now,
    ], $company));
    $capsule->getConnection('mysql')->table('users')->insert(array_merge([
        'uuid'              => '11111111-1111-4111-8111-111111111111',
        'public_id'         => 'user_1',
        'company_id'        => 'company-1',
        'company_uuid'      => 'company-1',
        'name'              => 'Ada Lovelace',
        'username'          => 'ada',
        'email'             => 'ada@example.test',
        'phone'             => '+15555550123',
        'type'              => 'user',
        'timezone'          => 'UTC',
        'status'            => 'pending',
        'email_verified_at' => null,
        'phone_verified_at' => null,
        'last_login'        => null,
        'deleted_at'        => null,
        'created_at'        => $now,
        'updated_at'        => $now,
    ], $user));
}

function onboard_controller_seed_code(Capsule $capsule, array $attributes = []): void
{
    $capsule->getConnection('mysql')->table('verification_codes')->insert(array_merge([
        'uuid'         => 'verification-code-1',
        'subject_uuid' => '11111111-1111-4111-8111-111111111111',
        'subject_type' => User::class,
        'code'         => '123456',
        'for'          => 'email_verification',
        'expires_at'   => '2026-07-18 12:00:00',
        'meta'         => json_encode([]),
        'status'       => 'active',
        'deleted_at'   => null,
        'created_at'   => '2026-07-18 00:00:00',
        'updated_at'   => '2026-07-18 00:00:00',
    ], $attributes));
}

function onboard_controller(): OnboardController
{
    return new OnboardController();
}

function onboard_request(array $input = [], ?User $user = null): Request
{
    $request = Request::create('/int/v1/onboard/verify-email', 'POST', $input);
    if ($user) {
        $request->setUserResolver(fn () => $user);
    }

    return $request;
}

function onboard_create_account_request(array $input = []): OnboardRequest
{
    $request = OnboardRequest::create('/int/v1/onboard/create-account', 'POST', array_merge([
        'name'              => 'Grace Hopper',
        'email'             => 'grace@example.test',
        'phone'             => '+15555550124',
        'timezone'          => 'UTC',
        'password'          => 'correct horse battery staple',
        'organization_name' => 'Compiler Logistics',
    ], $input));
    $request->server->set('REMOTE_ADDR', '127.0.0.1');

    return $request;
}

afterEach(function () {
    Carbon::setTestNow();
    session()->flush();
    config([
        'api.cache.enabled'       => null,
        'database.default'        => null,
        'database.connections'    => [],
        'fleetbase.connection.db' => null,
    ]);
    EloquentModel::clearBootedModels();
    Facade::clearResolvedInstances();
});

test('onboard controller reports whether first organization setup is required', function () {
    $capsule = onboard_controller_database();

    $empty = onboard_controller()->shouldOnboard();
    onboard_controller_seed_user($capsule);
    $existing = onboard_controller()->shouldOnboard();

    expect($empty->getStatusCode())->toBe(200)
        ->and($empty->getData(true))->toBe(['should_onboard' => true, 'hosted_routing' => true])
        ->and($existing->getStatusCode())->toBe(200)
        ->and($existing->getData(true))->toBe(['should_onboard' => false, 'hosted_routing' => false]);
});

test('onboard controller offers hosted routing only when it is turned on and no own server is set', function () {
    $capsule = onboard_controller_database();

    config(['fleetbase.hosted_routing.auto_register' => false]);
    $disabled = onboard_controller()->shouldOnboard()->getData(true);

    config(['fleetbase.hosted_routing.auto_register' => true]);
    Fleetbase\Models\Setting::configure('valhalla', ['api_host' => 'https://valhalla.internal.acme.test']);
    $ownServer = onboard_controller()->shouldOnboard()->getData(true);
    config(['fleetbase.hosted_routing' => null]);

    expect($disabled)->toBe(['should_onboard' => true, 'hosted_routing' => false])
        ->and($ownServer)->toBe(['should_onboard' => true, 'hosted_routing' => false]);
});

function onboard_controller_bus(): object
{
    $bus = new class {
        public array $dispatched = [];

        public function dispatchAfterResponse($job): void
        {
            $this->dispatched[] = $job;
        }
    };
    app()->instance(Illuminate\Bus\Dispatcher::class, $bus);

    return $bus;
}

test('the first admin who keeps hosted routing on is registered after the response', function () {
    onboard_controller_database();
    $bus = onboard_controller_bus();

    onboard_controller()->createAccount(onboard_create_account_request(['hosted_routing' => true]));

    expect($bus->dispatched)->toHaveCount(1)
        ->and($bus->dispatched[0])->toBeInstanceOf(Fleetbase\Jobs\RegisterHostedRouting::class)
        ->and($bus->dispatched[0]->email)->toBe('grace@example.test')
        ->and($bus->dispatched[0]->domain)->toBe('http://localhost');
    app()->forgetInstance(Illuminate\Bus\Dispatcher::class);
});

test('hosted routing is not registered without consent, for later accounts or when turned off', function () {
    $capsule = onboard_controller_database();
    $bus     = onboard_controller_bus();

    // Unchecked (or an older console that never sends the field).
    onboard_controller()->createAccount(onboard_create_account_request(['hosted_routing' => false]));
    // A later account is never the first admin.
    onboard_controller()->createAccount(onboard_create_account_request(['email' => 'ada@example.test', 'phone' => '+15555550125', 'hosted_routing' => true]));

    expect($bus->dispatched)->toBeEmpty();

    // Turned off on a fresh install.
    $capsule = onboard_controller_database();
    $bus     = onboard_controller_bus();
    config(['fleetbase.hosted_routing.auto_register' => false]);
    onboard_controller()->createAccount(onboard_create_account_request(['hosted_routing' => true]));
    config(['fleetbase.hosted_routing' => null]);

    expect($bus->dispatched)->toBeEmpty();
    app()->forgetInstance(Illuminate\Bus\Dispatcher::class);
});

test('onboard controller creates the first account as an administrator and completes setup', function () {
    $capsule = onboard_controller_database();
    Carbon::setTestNow(Carbon::parse('2026-07-18 11:00:00', 'UTC'));

    $response = onboard_controller()->createAccount(onboard_create_account_request());
    $payload  = $response->getData(true);
    $user     = User::where('email', 'grace@example.test')->first();
    $company  = Company::where('name', 'Compiler Logistics')->first();
    $pivot    = $capsule->getConnection('mysql')->table('company_users')->where('user_uuid', $user->uuid)->first();

    expect($response->getStatusCode())->toBe(200)
        ->and($payload['status'])->toBe('success')
        ->and(base64_decode($payload['session']))->toBe($user->uuid)
        ->and($payload['token'])->toContain('|')
        ->and($payload['skipVerification'])->toBeTrue()
        ->and($user->type)->toBe('admin')
        ->and($user->status)->toBe('active')
        ->and($user->timezone)->toBe('UTC')
        ->and($user->last_login->toDateTimeString())->toBe('2026-07-18 11:00:00')
        ->and($user->company_uuid)->toBe($company->uuid)
        ->and($company->owner_uuid)->toBe($user->uuid)
        ->and($company->onboarding_completed_by_uuid)->toBe($user->uuid)
        ->and($pivot->company_uuid)->toBe($company->uuid)
        ->and($pivot->status)->toBe('active')
        ->and($capsule->getConnection('mysql')->table('model_has_roles')->where('model_uuid', $pivot->uuid)->where('role_id', 'role-admin')->exists())->toBeTrue()
        ->and($capsule->getConnection('mysql')->table('personal_access_tokens')->count())->toBe(1);
});

test('onboard controller creates later accounts without returning an admin token', function () {
    $capsule = onboard_controller_database();
    Carbon::setTestNow(Carbon::parse('2026-07-18 12:00:00', 'UTC'));
    onboard_controller_seed_user($capsule);

    $response = onboard_controller()->createAccount(onboard_create_account_request([
        'name'              => 'Katherine Johnson',
        'email'             => 'katherine@example.test',
        'organization_name' => 'Orbital Logistics',
    ]));
    $payload = $response->getData(true);
    $user    = User::where('email', 'katherine@example.test')->first();
    $company = Company::where('name', 'Orbital Logistics')->first();

    expect($response->getStatusCode())->toBe(200)
        ->and($payload['status'])->toBe('success')
        ->and(base64_decode($payload['session']))->toBe($user->uuid)
        ->and($payload['token'])->toBeNull()
        ->and($payload['skipVerification'])->toBeFalse()
        ->and($user->type)->toBe('user')
        ->and($user->last_login)->toBeNull()
        ->and($company->owner_uuid)->toBe($user->uuid)
        ->and($company->onboarding_completed_by_uuid)->toBe($user->uuid)
        ->and($capsule->getConnection('mysql')->table('personal_access_tokens')->count())->toBe(1);
});

test('onboard controller validates verification resend session identity before creating codes', function () {
    $capsule = onboard_controller_database();
    onboard_controller_seed_user($capsule);

    $emailMismatch = onboard_controller()->sendVerificationEmail(onboard_request([
        'session' => base64_encode('11111111-1111-4111-8111-111111111111'),
        'email'   => 'other@example.test',
    ]));
    $emailMissing = onboard_controller()->sendVerificationEmail(onboard_request([
        'session' => base64_encode('99999999-9999-4999-8999-999999999999'),
        'email'   => 'missing@example.test',
    ]));
    $smsMismatch = onboard_controller()->sendVerificationSms(onboard_request([
        'session' => base64_encode('11111111-1111-4111-8111-111111111111'),
        'phone'   => '+15555550999',
    ]));
    $smsMissing = onboard_controller()->sendVerificationSms(onboard_request([
        'session' => base64_encode('99999999-9999-4999-8999-999999999999'),
        'phone'   => '+15555550999',
    ]));

    expect($emailMismatch->getStatusCode())->toBe(400)
        ->and($emailMismatch->getData(true))->toBe(['errors' => ['Email address provided does not match for this verification session.']])
        ->and($emailMissing->getStatusCode())->toBe(400)
        ->and($emailMissing->getData(true))->toBe(['errors' => ['No user found with provided email address.']])
        ->and($smsMismatch->getStatusCode())->toBe(400)
        ->and($smsMismatch->getData(true))->toBe(['errors' => ['Phone number provided does not match for this verification session.']])
        ->and($smsMissing->getStatusCode())->toBe(400)
        ->and($smsMissing->getData(true))->toBe(['errors' => ['This verification session has expired. Sign in again to get a new one.']])
        ->and($capsule->getConnection('mysql')->table('verification_codes')->count())->toBe(0);
});

test('onboard controller resends email and sms verification codes for matching sessions', function () {
    $capsule = onboard_controller_database();
    onboard_controller_seed_user($capsule, [
        'email' => null,
        'phone' => null,
    ]);

    $emailResponse = onboard_controller()->sendVerificationEmail(onboard_request([
        'session' => base64_encode('11111111-1111-4111-8111-111111111111'),
        'email'   => null,
    ]));
    $smsResponse = onboard_controller()->sendVerificationSms(onboard_request([
        'session' => base64_encode('11111111-1111-4111-8111-111111111111'),
        'phone'   => null,
    ]));

    $codes = $capsule->getConnection('mysql')
        ->table('verification_codes')
        ->orderBy('for')
        ->get()
        ->map(fn ($code) => [
            'subject_uuid' => $code->subject_uuid,
            'for'          => $code->for,
            'status'       => $code->status,
        ])
        ->all();

    expect($emailResponse->getStatusCode())->toBe(200)
        ->and($emailResponse->getData(true))->toBe(['status' => 'ok'])
        ->and($smsResponse->getStatusCode())->toBe(200)
        ->and($smsResponse->getData(true))->toBe(['status' => 'ok'])
        ->and($codes)->toBe([
            [
                'subject_uuid' => '11111111-1111-4111-8111-111111111111',
                'for'          => 'email_verification',
                'status'       => 'active',
            ],
            [
                'subject_uuid' => '11111111-1111-4111-8111-111111111111',
                'for'          => 'phone_verification',
                'status'       => 'pending',
            ],
        ]);
});

test('onboard controller rejects missing sessions invalid codes and missing users during verification', function () {
    $capsule = onboard_controller_database();
    onboard_controller_seed_user($capsule);
    onboard_controller_seed_code($capsule);

    $missingSession = onboard_controller()->verifyEmail(onboard_request([
        'session' => 'not-base64-or-uuid',
        'code'    => '123456',
    ]));
    $invalidCode = onboard_controller()->verifyEmail(onboard_request([
        'session' => base64_encode('11111111-1111-4111-8111-111111111111'),
        'code'    => '000000',
    ]));
    $capsule->getConnection('mysql')
        ->table('verification_codes')
        ->where('uuid', 'verification-code-1')
        ->update(['expires_at' => '2099-07-18 12:00:00']);
    $capsule->getConnection('mysql')->table('users')->delete();
    $missingUser = onboard_controller()->verifyEmail(onboard_request([
        'session' => base64_encode('11111111-1111-4111-8111-111111111111'),
        'code'    => '123456',
    ]));

    expect($missingSession->getStatusCode())->toBe(400)
        ->and($missingSession->getData(true))->toBe(['errors' => ['No session to verify email for.']])
        ->and($invalidCode->getStatusCode())->toBe(400)
        ->and($invalidCode->getData(true))->toBe(['errors' => ['Invalid verification code.']])
        ->and($missingUser->getStatusCode())->toBe(400)
        ->and($missingUser->getData(true))->toBe(['errors' => ['No user found using this email.']]);
});

test('onboard controller verifies email creates token updates login and completes onboarding', function () {
    $capsule = onboard_controller_database();
    Carbon::setTestNow(Carbon::parse('2026-07-18 09:30:00', 'UTC'));
    onboard_controller_seed_user($capsule);
    onboard_controller_seed_code($capsule);

    $response = onboard_controller()->verifyEmail(onboard_request([
        'session' => base64_encode('11111111-1111-4111-8111-111111111111'),
        'code'    => '123456',
    ]));

    $payload = $response->getData(true);
    $user    = $capsule->getConnection('mysql')->table('users')->where('uuid', '11111111-1111-4111-8111-111111111111')->first();
    $company = $capsule->getConnection('mysql')->table('companies')->where('uuid', 'company-1')->first();

    expect($response->getStatusCode())->toBe(200)
        ->and($payload['status'])->toBe('ok')
        ->and($payload['verified_at'])->toBe('2026-07-18T09:30:00.000000Z')
        ->and($payload['token'])->toContain('|')
        ->and($user->email_verified_at)->toBe('2026-07-18 09:30:00')
        ->and($user->phone_verified_at)->toBeNull()
        ->and($user->status)->toBe('active')
        ->and($user->last_login)->toBe('2026-07-18 09:30:00')
        ->and($company->onboarding_completed_at)->toBe('2026-07-18 09:30:00')
        ->and($company->onboarding_completed_by_uuid)->toBe('11111111-1111-4111-8111-111111111111')
        ->and($capsule->getConnection('mysql')->table('personal_access_tokens')->count())->toBe(1);
});

test('onboard controller verifies phone codes without overwriting completed onboarding', function () {
    $capsule = onboard_controller_database();
    Carbon::setTestNow(Carbon::parse('2026-07-18 10:30:00', 'UTC'));
    onboard_controller_seed_user(
        $capsule,
        [],
        ['onboarding_completed_at' => '2026-07-17 08:00:00', 'onboarding_completed_by_uuid' => '22222222-2222-4222-8222-222222222222']
    );
    onboard_controller_seed_code($capsule, [
        'uuid' => 'verification-code-2',
        'code' => '654321',
        'for'  => 'phone_verification',
    ]);

    $response = onboard_controller()->verifyEmail(onboard_request([
        'session' => '11111111-1111-4111-8111-111111111111',
        'code'    => '654321',
    ]));

    $user    = $capsule->getConnection('mysql')->table('users')->where('uuid', '11111111-1111-4111-8111-111111111111')->first();
    $company = $capsule->getConnection('mysql')->table('companies')->where('uuid', 'company-1')->first();

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true)['status'])->toBe('ok')
        ->and($user->email_verified_at)->toBeNull()
        ->and($user->phone_verified_at)->toBe('2026-07-18 10:30:00')
        ->and($company->onboarding_completed_at)->toBe('2026-07-17 08:00:00')
        ->and($company->onboarding_completed_by_uuid)->toBe('22222222-2222-4222-8222-222222222222');
});

function onboard_controller_code_row(Capsule $capsule, string $uuid = 'verification-code-1'): object
{
    return $capsule->getConnection('mysql')->table('verification_codes')->where('uuid', $uuid)->first();
}

function onboard_controller_token_count(Capsule $capsule): int
{
    return $capsule->getConnection('mysql')->table('personal_access_tokens')->count();
}

test('onboard verification refuses a code or session that is not a string', function (mixed $code, mixed $session) {
    $capsule = onboard_controller_database();
    Carbon::setTestNow(Carbon::parse('2026-07-18 09:30:00', 'UTC'));
    onboard_controller_seed_user($capsule);
    onboard_controller_seed_code($capsule);

    $response = onboard_controller()->verifyEmail(onboard_request(['session' => $session, 'code' => $code]));

    expect($response->getStatusCode())->toBe(400)
        ->and(onboard_controller_token_count($capsule))->toBe(0)
        ->and(json_decode(onboard_controller_code_row($capsule)->meta, true))->toBe([])
        ->and(onboard_controller_code_row($capsule)->status)->toBe('active');
})->with([
    'integer code'    => [123456, '11111111-1111-4111-8111-111111111111'],
    'zero code'       => [0, '11111111-1111-4111-8111-111111111111'],
    'boolean code'    => [true, '11111111-1111-4111-8111-111111111111'],
    'array code'      => [['123456'], '11111111-1111-4111-8111-111111111111'],
    'empty code'      => ['  ', '11111111-1111-4111-8111-111111111111'],
    'integer session' => ['123456', 0],
    'array session'   => ['123456', ['11111111-1111-4111-8111-111111111111']],
]);

test('onboard verification locks a code after the allowed wrong attempts', function () {
    $capsule = onboard_controller_database();
    Carbon::setTestNow(Carbon::parse('2026-07-18 09:30:00', 'UTC'));
    onboard_controller_seed_user($capsule);
    onboard_controller_seed_code($capsule);

    $session = '11111111-1111-4111-8111-111111111111';
    foreach (range(1, VerificationCode::MAX_ATTEMPTS - 1) as $attempt) {
        $wrong = onboard_controller()->verifyEmail(onboard_request(['session' => $session, 'code' => '000000']));
        expect($wrong->getData(true))->toBe(['errors' => ['Invalid verification code.']]);
    }

    $last  = onboard_controller()->verifyEmail(onboard_request(['session' => $session, 'code' => '000000']));
    $right = onboard_controller()->verifyEmail(onboard_request(['session' => $session, 'code' => '123456']));
    $row   = onboard_controller_code_row($capsule);

    expect($last->getData(true))->toBe(['errors' => ['Too many wrong codes. Request a new code.']])
        ->and($row->status)->toBe(VerificationCode::STATUS_LOCKED)
        ->and(json_decode($row->meta, true)['attempts'])->toBe(VerificationCode::MAX_ATTEMPTS)
        // The right code no longer verifies once the code is locked, and says what to do next.
        ->and($right->getData(true))->toBe(['errors' => ['Too many wrong codes. Request a new code.']])
        ->and($capsule->getConnection('mysql')->table('users')->where('uuid', $session)->value('email_verified_at'))->toBeNull()
        ->and(onboard_controller_token_count($capsule))->toBe(0);
});

test('onboard verification refuses used and locked codes and marks a redeemed code used', function () {
    $capsule = onboard_controller_database();
    Carbon::setTestNow(Carbon::parse('2026-07-18 09:30:00', 'UTC'));
    onboard_controller_seed_user($capsule);
    onboard_controller_seed_code($capsule, ['status' => VerificationCode::STATUS_USED]);
    onboard_controller_seed_code($capsule, ['uuid' => 'verification-code-2', 'status' => VerificationCode::STATUS_LOCKED]);

    $session = '11111111-1111-4111-8111-111111111111';
    $refused = onboard_controller()->verifyEmail(onboard_request(['session' => $session, 'code' => '123456']));

    // An sms code is written with the status "pending", which is still live.
    onboard_controller_seed_code($capsule, ['uuid' => 'verification-code-3', 'for' => 'phone_verification', 'code' => '654321', 'status' => 'pending']);
    $accepted = onboard_controller()->verifyEmail(onboard_request(['session' => $session, 'code' => '654321']));

    // The used code is gone; the locked one is reported as such, so the user asks for a new one.
    expect($refused->getData(true))->toBe(['errors' => ['Too many wrong codes. Request a new code.']])
        ->and($accepted->getStatusCode())->toBe(200)
        ->and(onboard_controller_code_row($capsule, 'verification-code-3')->status)->toBe(VerificationCode::STATUS_USED);
});

test('onboard verification issues no token to an account that is already verified', function (array $user) {
    $capsule = onboard_controller_database();
    Carbon::setTestNow(Carbon::parse('2026-07-18 09:30:00', 'UTC'));
    onboard_controller_seed_user($capsule, $user);
    onboard_controller_seed_code($capsule);

    $response = onboard_controller()->verifyEmail(onboard_request([
        'session' => base64_encode('11111111-1111-4111-8111-111111111111'),
        'code'    => '123456',
    ]));

    expect($response->getStatusCode())->toBe(400)
        ->and($response->getData(true))->toBe(['errors' => ['This account is already verified. Sign in with your email and password.']])
        ->and(onboard_controller_token_count($capsule))->toBe(0)
        ->and(onboard_controller_code_row($capsule)->status)->toBe('active');
})->with([
    'verified email' => [['email_verified_at' => '2026-07-17 08:00:00']],
    'verified phone' => [['phone_verified_at' => '2026-07-17 08:00:00']],
    'administrator'  => [['type' => 'admin']],
]);

test('onboard verification verifies a driver but gives them no console token', function () {
    $capsule = onboard_controller_database();
    Carbon::setTestNow(Carbon::parse('2026-07-18 09:30:00', 'UTC'));
    onboard_controller_seed_user($capsule, ['type' => 'driver']);
    onboard_controller_seed_code($capsule);

    $response = onboard_controller()->verifyEmail(onboard_request([
        'session' => '11111111-1111-4111-8111-111111111111',
        'code'    => '123456',
    ]));
    $user = $capsule->getConnection('mysql')->table('users')->where('uuid', '11111111-1111-4111-8111-111111111111')->first();

    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true)['token'])->toBeNull()
        ->and($user->email_verified_at)->toBe('2026-07-18 09:30:00')
        ->and($user->status)->toBe('active')
        ->and($user->last_login)->toBeNull()
        ->and(onboard_controller_token_count($capsule))->toBe(0);
});

test('onboard verification verifies the subject of the code rather than the caller', function () {
    $capsule = onboard_controller_database();
    Carbon::setTestNow(Carbon::parse('2026-07-18 09:30:00', 'UTC'));
    onboard_controller_seed_user($capsule);
    onboard_controller_seed_code($capsule);
    $capsule->getConnection('mysql')->table('users')->insert([
        'uuid'       => '22222222-2222-4222-8222-222222222222',
        'public_id'  => 'user_2',
        'name'       => 'Other Caller',
        'email'      => 'caller@example.test',
        'type'       => 'user',
        'created_at' => '2026-07-18 00:00:00',
        'updated_at' => '2026-07-18 00:00:00',
    ]);
    $caller = User::where('uuid', '22222222-2222-4222-8222-222222222222')->first();

    $response = onboard_controller()->verifyEmail(onboard_request([
        'session' => '11111111-1111-4111-8111-111111111111',
        'code'    => '123456',
    ], $caller));

    expect($response->getStatusCode())->toBe(200)
        ->and(User::where('uuid', '11111111-1111-4111-8111-111111111111')->first()->email_verified_at)->not->toBeNull()
        ->and(User::where('uuid', '22222222-2222-4222-8222-222222222222')->first()->email_verified_at)->toBeNull();
});

test('onboard endpoints resolve the opaque session of a verification session', function () {
    $capsule = onboard_controller_database();
    Carbon::setTestNow(Carbon::parse('2026-07-18 09:30:00', 'UTC'));
    onboard_controller_seed_user($capsule);
    onboard_controller_seed_code($capsule);

    $token = str_repeat('a', 40);
    $redis = new class($token) {
        public array $asked = [];

        public function __construct(private string $token)
        {
        }

        public function get(string $key): ?string
        {
            $this->asked[] = $key;

            return match ($key) {
                $this->token         => json_encode(['email' => 'ada@example.test', 'user_uuid' => '11111111-1111-4111-8111-111111111111']),
                str_repeat('b', 40)  => json_encode(['user_uuid' => ['not-a-string']]),
                default              => null,
            };
        }
    };
    app()->instance('redis', $redis);
    Facade::clearResolvedInstance('redis');

    $session       = base64_encode($token);
    $emailMismatch = onboard_controller()->sendVerificationEmail(onboard_request(['session' => $session, 'email' => 'other@example.test']));
    $smsMismatch   = onboard_controller()->sendVerificationSms(onboard_request(['session' => $session, 'phone' => '+15555550999']));
    $malformed     = onboard_controller()->verifyEmail(onboard_request(['session' => base64_encode(str_repeat('b', 40)), 'code' => '123456']));
    $expired       = onboard_controller()->verifyEmail(onboard_request(['session' => base64_encode(str_repeat('c', 40)), 'code' => '123456']));
    // Not the shape of a session token, so this must never become a Redis key.
    $otherKey      = onboard_controller()->verifyEmail(onboard_request(['session' => base64_encode('fleetbase_database_queues:default'), 'code' => '123456']));
    $verified      = onboard_controller()->verifyEmail(onboard_request(['session' => $session, 'code' => '123456']));

    expect($emailMismatch->getData(true))->toBe(['errors' => ['Email address provided does not match for this verification session.']])
        ->and($smsMismatch->getData(true))->toBe(['errors' => ['Phone number provided does not match for this verification session.']])
        ->and($malformed->getData(true))->toBe(['errors' => ['No session to verify email for.']])
        ->and($expired->getData(true))->toBe(['errors' => ['No session to verify email for.']])
        ->and($otherKey->getData(true))->toBe(['errors' => ['No session to verify email for.']])
        ->and($verified->getStatusCode())->toBe(200)
        ->and($verified->getData(true)['token'])->toContain('|')
        ->and($redis->asked)->not->toContain('fleetbase_database_queues:default');

    app()->forgetInstance('redis');
    Facade::clearResolvedInstance('redis');
});

/**
 * Add the OAuth tables and bind the services Support\OAuth resolves.
 *
 * Kept out of onboard_controller_database() so the password-signup tests keep
 * exercising a schema with no OAuth tables at all — which is what a self-hosted
 * install that has never enabled OAuth actually looks like.
 */
function onboard_controller_oauth_setup(Capsule $capsule): void
{
    $schema = $capsule->getConnection('mysql')->getSchemaBuilder();

    $schema->create('oauth_identities', function ($table) {
        $table->string('uuid')->primary();
        $table->string('user_uuid');
        $table->string('provider', 40);
        $table->string('provider_user_id', 191);
        $table->string('provider_email')->nullable();
        $table->boolean('email_verified')->default(false);
        $table->text('meta')->nullable();
        $table->timestamp('last_login_at')->nullable();
        $table->timestamps();
        $table->unique(['provider', 'provider_user_id']);
    });
    $schema->create('oauth_states', function ($table) {
        $table->string('uuid')->primary();
        $table->string('purpose', 24);
        $table->string('token_hash', 64)->unique();
        $table->string('provider', 40)->nullable();
        $table->string('intent', 16)->nullable();
        $table->string('user_uuid')->nullable();
        $table->text('payload')->nullable();
        $table->string('ip_hash', 64)->nullable();
        $table->timestamp('expires_at')->nullable();
        $table->timestamp('consumed_at')->nullable();
        $table->timestamps();
    });

    config(['oauth.ttl' => ['registration_intent' => 900], 'oauth.providers' => []]);

    $encrypter = new OnboardControllerOAuthEncrypterFake();
    app()->instance(Fleetbase\Services\OAuth\OAuthStateService::class, new Fleetbase\Services\OAuth\OAuthStateService($encrypter));
    app()->instance(Fleetbase\Services\OAuth\OAuthIdentityService::class, new Fleetbase\Services\OAuth\OAuthIdentityService());
    app()->instance(Fleetbase\Services\OAuth\OAuthConfigRepository::class, new Fleetbase\Services\OAuth\OAuthConfigRepository($encrypter));
}

class OnboardControllerOAuthEncrypterFake implements Illuminate\Contracts\Encryption\Encrypter
{
    public function getAllKeys(): array
    {
        return [];
    }

    public function getPreviousKeys(): array
    {
        return [];
    }

    public function encrypt($value, $serialize = true)
    {
        return 'enc:' . base64_encode($serialize ? serialize($value) : (string) $value);
    }

    public function decrypt($payload, $unserialize = true)
    {
        $value = base64_decode(substr((string) $payload, 4), true);

        return $unserialize ? unserialize((string) $value) : (string) $value;
    }

    public function getKey()
    {
        return 'test-key';
    }
}

function onboard_controller_intent(array $overrides = []): string
{
    return Fleetbase\Support\OAuth::issueRegistrationIntent(new Fleetbase\Auth\OAuth\OAuthUserProfile(
        $overrides['provider'] ?? 'google',
        $overrides['providerUserId'] ?? 'subject-1',
        $overrides['email'] ?? 'katherine@example.test',
        $overrides['emailVerified'] ?? true,
        $overrides['name'] ?? 'Katherine Johnson'
    ));
}

test('onboard controller creates an oauth account identical to a password account', function () {
    $capsule = onboard_controller_database();
    onboard_controller_oauth_setup($capsule);
    Carbon::setTestNow(Carbon::parse('2026-07-18 12:00:00', 'UTC'));
    onboard_controller_seed_user($capsule);

    $intent = onboard_controller_intent();

    $response = onboard_controller()->createAccount(onboard_create_account_request([
        'name'              => 'Katherine Johnson',
        'email'             => 'katherine@example.test',
        'organization_name' => 'Orbital Logistics',
        'password'          => null,
        'oauth_intent'      => $intent,
    ]));

    $user    = User::where('email', 'katherine@example.test')->first();
    $company = Company::where('name', 'Orbital Logistics')->first();
    $pivot   = $capsule->getConnection('mysql')->table('company_users')->where('user_uuid', $user->uuid)->first();

    // Every side effect of a password signup must still be present: company created
    // first, owner set, pivot row, Administrator role.
    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true)['status'])->toBe('success')
        ->and($user->type)->toBe('user')
        ->and($user->status)->toBe('active')
        ->and($user->company_uuid)->toBe($company->uuid)
        ->and($company->owner_uuid)->toBe($user->uuid)
        ->and($pivot->company_uuid)->toBe($company->uuid)
        ->and($pivot->status)->toBe('active')
        ->and($capsule->getConnection('mysql')->table('model_has_roles')->where('model_uuid', $pivot->uuid)->where('role_id', 'role-admin')->exists())->toBeTrue();
});

test('onboard controller leaves an oauth account passwordless and links the identity', function () {
    $capsule = onboard_controller_database();
    onboard_controller_oauth_setup($capsule);
    onboard_controller_seed_user($capsule);

    $intent = onboard_controller_intent();

    onboard_controller()->createAccount(onboard_create_account_request([
        'name'              => 'Katherine Johnson',
        'email'             => 'katherine@example.test',
        'organization_name' => 'Orbital Logistics',
        'password'          => null,
        'oauth_intent'      => $intent,
    ]));

    $user     = User::where('email', 'katherine@example.test')->first();
    $identity = Fleetbase\Models\OAuthIdentity::query()->first();

    expect($user->password)->toBeEmpty()
        ->and($identity->user_uuid)->toBe($user->uuid)
        ->and($identity->provider)->toBe('google')
        ->and($identity->provider_user_id)->toBe('subject-1')
        // A verified provider address is what lets the signup skip email verification.
        ->and($user->email_verified_at)->not->toBeNull()
        // Single use: the intent is spent.
        ->and(Fleetbase\Support\OAuth::isValidRegistrationIntent($intent))->toBeFalse();
});

test('onboard controller skips verification for an address the provider verified', function () {
    $capsule = onboard_controller_database();
    onboard_controller_oauth_setup($capsule);
    onboard_controller_seed_user($capsule);

    $payload = onboard_controller()->createAccount(onboard_create_account_request([
        'name'              => 'Katherine Johnson',
        'email'             => 'katherine@example.test',
        'organization_name' => 'Orbital Logistics',
        'password'          => null,
        'oauth_intent'      => onboard_controller_intent(),
    ]))->getData(true);

    // Not the first account, so not an admin: verification is skipped only because the
    // provider vouched for the address, and no code was sent to be entered.
    expect($payload['skipVerification'])->toBeTrue()
        ->and($payload['token'])->toBeString()->not->toBeEmpty();
});

test('onboard controller still asks to verify an address the provider did not', function (array $intent) {
    $capsule = onboard_controller_database();
    onboard_controller_oauth_setup($capsule);
    onboard_controller_seed_user($capsule);

    $payload = onboard_controller()->createAccount(onboard_create_account_request([
        'name'              => 'Katherine Johnson',
        'email'             => 'katherine@example.test',
        'organization_name' => 'Orbital Logistics',
        'password'          => 'Password123!',
        'oauth_intent'      => onboard_controller_intent($intent),
    ]))->getData(true);

    expect($payload['skipVerification'])->toBeFalse()
        ->and($payload['token'])->toBeNull();
})->with([
    'unverified at the provider' => [['emailVerified' => false]],
    'a different address'        => [['email' => 'someone-else@example.test']],
]);

test('onboard controller still sets a password when one is supplied alongside an intent', function () {
    $capsule = onboard_controller_database();
    onboard_controller_oauth_setup($capsule);
    onboard_controller_seed_user($capsule);

    onboard_controller()->createAccount(onboard_create_account_request([
        'name'              => 'Katherine Johnson',
        'email'             => 'katherine@example.test',
        'organization_name' => 'Orbital Logistics',
        'oauth_intent'      => onboard_controller_intent(),
    ]));

    $user = User::where('email', 'katherine@example.test')->first();

    expect($user->password)->not->toBeEmpty()
        ->and(Fleetbase\Models\OAuthIdentity::query()->count())->toBe(1);
});

test('onboard controller completes a signup whose intent has already expired', function () {
    $capsule = onboard_controller_database();
    onboard_controller_oauth_setup($capsule);
    onboard_controller_seed_user($capsule);

    // The request-level rule rejects an expired intent before this point; if one ever
    // reaches the controller the account must still be created rather than half-built.
    onboard_controller()->createAccount(onboard_create_account_request([
        'name'              => 'Katherine Johnson',
        'email'             => 'katherine@example.test',
        'organization_name' => 'Orbital Logistics',
        'password'          => null,
        'oauth_intent'      => 'rti_' . str_repeat('z', 64),
    ]));

    $user = User::where('email', 'katherine@example.test')->first();

    expect($user)->not->toBeNull()
        ->and($user->email_verified_at)->toBeNull()
        ->and(Fleetbase\Models\OAuthIdentity::query()->count())->toBe(0);
});

test('onboard controller password signup is unaffected when oauth is not installed', function () {
    $capsule = onboard_controller_database();
    onboard_controller_seed_user($capsule);

    // No OAuth tables, no bindings — a self-hosted install that never enabled OAuth.
    $response = onboard_controller()->createAccount(onboard_create_account_request([
        'name'              => 'Katherine Johnson',
        'email'             => 'katherine@example.test',
        'organization_name' => 'Orbital Logistics',
    ]));

    $user = User::where('email', 'katherine@example.test')->first();

    expect($response->getStatusCode())->toBe(200)
        ->and($user->password)->not->toBeEmpty()
        ->and($user->email_verified_at)->toBeNull();
});

test('onboard request accepts either a password or an intent but not neither', function () {
    onboard_controller_database();

    $translator = new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader(), 'en');
    $factory    = new Illuminate\Validation\Factory($translator);

    // Only the credential rules matter here; the rest of the request is unchanged.
    $rules = [
        'password'              => ['required_without:oauth_intent', 'nullable', 'string'],
        'password_confirmation' => ['required_with:password', 'nullable'],
        'oauth_intent'          => ['required_without:password', 'nullable', 'string'],
    ];

    expect($factory->make(['password' => 'pw', 'password_confirmation' => 'pw'], $rules)->fails())->toBeFalse()
        ->and($factory->make(['oauth_intent' => 'rti_abc'], $rules)->fails())->toBeFalse()
        ->and($factory->make([], $rules)->fails())->toBeTrue()
        // A password without its confirmation is still rejected.
        ->and($factory->make(['password' => 'pw'], $rules)->fails())->toBeTrue();
});

test('an oauth signup cannot create a second account with an email that is already taken', function () {
    $capsule = onboard_controller_database();
    onboard_controller_oauth_setup($capsule);
    onboard_controller_seed_user($capsule, ['email' => 'taken@example.test']);

    // EmailDomainExcluded reads its disposable-domain list through base_path(), which the
    // unit container does not define; point it at a copy laid out the way an install is.
    $base = sys_get_temp_dir() . '/onboard-base-' . getmypid();
    @mkdir($base . '/vendor/fleetbase/core-api/storage', 0777, true);
    copy(__DIR__ . '/../../../storage/disposable_emails.txt', $base . '/vendor/fleetbase/core-api/storage/disposable_emails.txt');
    $GLOBALS['onboard_test_base_path'] = $base;
    if (!function_exists('Fleetbase\\Rules\\base_path')) {
        eval('namespace Fleetbase\\Rules; function base_path($path = "") { return $GLOBALS["onboard_test_base_path"] . "/" . ltrim($path, "/"); }');
    }

    $translator = new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader(), 'en');
    $factory    = new Illuminate\Validation\Factory($translator);
    $factory->setPresenceVerifier(new Illuminate\Validation\DatabasePresenceVerifier(app('db')));

    // The real email rule, exactly as a signup meets it. A provider identity stands in
    // for the password only; it never relaxes the email rule.
    $rules = ['email' => (new OnboardRequest())->rules()['email']];
    $data  = ['email' => 'taken@example.test', 'oauth_intent' => onboard_controller_intent(['email' => 'taken@example.test'])];

    $validator = $factory->make($data, $rules, (new OnboardRequest())->messages());

    expect($validator->fails())->toBeTrue()
        ->and($validator->errors()->first('email'))->toBe('An account with this email address already exists')
        // The same address is free once its account is deleted.
        ->and((function () use ($capsule, $factory, $data, $rules) {
            $capsule->getConnection('mysql')->table('users')->where('email', 'taken@example.test')->update(['deleted_at' => '2026-07-18 00:00:00']);

            return $factory->make($data, $rules)->fails();
        })())->toBeFalse();
});

/**
 * Records the emails fleetbase:create-admin would send, or fails like a broken mail server.
 */
class FirstAccountNotificationsFake implements Illuminate\Contracts\Notifications\Dispatcher
{
    /** @var array<int, array{0: mixed, 1: object}> */
    public array $sent = [];

    public bool $fail = false;

    public function send($notifiables, $notification)
    {
        if ($this->fail) {
            throw new RuntimeException('mail server down');
        }

        $this->sent[] = [$notifiables, $notification];
    }

    public function sendNow($notifiables, $notification, ?array $channels = null)
    {
        $this->send($notifiables, $notification);
    }
}

function first_account_setup(): array
{
    $capsule = onboard_controller_database();
    config(['fleetbase.console.host' => 'console.fleetbase.test', 'fleetbase.console.secure' => true]);
    $mail = new FirstAccountNotificationsFake();
    app()->instance(Illuminate\Contracts\Notifications\Dispatcher::class, $mail);

    return [$capsule, $mail];
}

function first_account_mail_text(Illuminate\Notifications\Messages\MailMessage $mail): string
{
    return implode("\n", array_merge([$mail->subject, $mail->greeting], $mail->introLines, [$mail->actionText, $mail->actionUrl], $mail->outroLines));
}

test('first account service knows whether an organization or the same admin already exists', function () {
    [$capsule] = first_account_setup();
    $accounts  = new Fleetbase\Services\FirstAccountService();

    expect($accounts->organizationExists())->toBeFalse()
        ->and($accounts->adminExists('ada@example.test'))->toBeFalse();

    onboard_controller_seed_user($capsule, ['type' => 'admin']);

    expect($accounts->organizationExists())->toBeTrue()
        ->and($accounts->adminExists('ada@example.test'))->toBeTrue()
        ->and($accounts->adminExists('someone@example.test'))->toBeFalse();
});

test('first account service creates a verified admin with a password and emails a sign-in link', function () {
    [$capsule, $mail] = first_account_setup();
    Carbon::setTestNow(Carbon::parse('2026-12-11 09:00:00', 'UTC'));

    $user    = (new Fleetbase\Services\FirstAccountService())->createFirstAdmin('Ada Lovelace', 'ada@example.test', 'Parcel Co', 'Str0ng!Pass', true, 'Asia/Singapore');
    $company = Company::where('name', 'Parcel Co')->first();

    expect($user->type)->toBe('admin')
        ->and($user->status)->toBe('active')
        ->and($user->timezone)->toBe('Asia/Singapore')
        ->and($user->email_verified_at->toDateTimeString())->toBe('2026-12-11 09:00:00')
        ->and($user->company_uuid)->toBe($company->uuid)
        ->and($company->owner_uuid)->toBe($user->uuid)
        ->and($company->onboarding_completed_at)->not->toBeNull()
        ->and($capsule->getConnection('mysql')->table('verification_codes')->count())->toBe(0)
        ->and($mail->sent)->toHaveCount(1)
        ->and($mail->sent[0][1])->toBeInstanceOf(Fleetbase\Notifications\FirstAdminReady::class);

    $notification = $mail->sent[0][1];
    $text         = first_account_mail_text($notification->toMail($user));

    expect($notification->via($user))->toBe(['mail'])
        ->and($notification->toArray($user))->toBe(['organization' => 'Parcel Co'])
        ->and($text)->toContain('Your Fleetbase is ready')
        ->and($text)->toContain('Hi Ada Lovelace,')
        ->and($text)->toContain('administrator of Parcel Co')
        ->and($text)->toContain('https://console.fleetbase.test/auth/login')
        ->and($text)->not->toContain('Str0ng!Pass');
});

test('first account service emails a link to set a password when none was given', function () {
    [$capsule, $mail] = first_account_setup();
    Carbon::setTestNow(Carbon::parse('2026-12-11 09:00:00', 'UTC'));

    $user = (new Fleetbase\Services\FirstAccountService())->createFirstAdmin('Ada Lovelace', 'ada@example.test', 'Parcel Co', null, true);
    $code = $capsule->getConnection('mysql')->table('verification_codes')->first();

    expect($code->subject_uuid)->toBe($user->uuid)
        ->and($code->for)->toBe('password_reset')
        ->and(Carbon::parse($code->expires_at)->toDateTimeString())->toBe('2026-12-12 09:00:00')
        ->and($mail->sent)->toHaveCount(1)
        ->and($mail->sent[0][1])->toBeInstanceOf(Fleetbase\Notifications\FirstAdminSetPassword::class);

    $notification = $mail->sent[0][1];
    $text         = first_account_mail_text($notification->toMail($user));

    expect($notification->via($user))->toBe(['mail'])
        ->and($notification->toArray($user))->toBe(['code' => $notification->code])
        ->and($notification->verificationCode->code)->toBe(VerificationCode::hashCode($notification->code))
        ->and($notification->url)->toContain('https://console.fleetbase.test/auth/reset-password/' . $code->uuid)
        ->and($text)->toContain('Set your password for Fleetbase')
        ->and($text)->toContain('administrator of Parcel Co')
        ->and($text)->toContain('works for 24 hours')
        ->and($text)->toContain('enter ' . $notification->code);
});

test('first account service sends nothing without notify', function () {
    [, $mail] = first_account_setup();

    $user = (new Fleetbase\Services\FirstAccountService())->createFirstAdmin('Ada Lovelace', 'ada@example.test', 'Parcel Co', 'Str0ng!Pass', false);

    expect($user->type)->toBe('admin')
        ->and($user->timezone)->toBe(date_default_timezone_get())
        ->and($mail->sent)->toBe([]);
});

test('first account service keeps nothing when the email cannot be sent', function () {
    [$capsule, $mail] = first_account_setup();
    $mail->fail       = true;

    expect(fn () => (new Fleetbase\Services\FirstAccountService())->createFirstAdmin('Ada Lovelace', 'ada@example.test', 'Parcel Co', null, true))
        ->toThrow(RuntimeException::class, 'mail server down');

    expect($capsule->getConnection('mysql')->table('companies')->count())->toBe(0)
        ->and($capsule->getConnection('mysql')->table('users')->count())->toBe(0)
        ->and($capsule->getConnection('mysql')->table('verification_codes')->count())->toBe(0);
});
