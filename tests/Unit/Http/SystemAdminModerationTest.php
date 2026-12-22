<?php

use Fleetbase\Console\Commands\ExpireAdminAccess;
use Fleetbase\Console\Commands\PurgeArchivedOrganizations;
use Fleetbase\Http\Controllers\Internal\v1\AdminImpersonationController;
use Fleetbase\Http\Controllers\Internal\v1\AdminOrganizationController;
use Fleetbase\Http\Controllers\Internal\v1\AdminUserController;
use Fleetbase\Http\Middleware\GuardImpersonation;
use Fleetbase\Models\AdminAuditLog;
use Fleetbase\Models\AdminImpersonation;
use Fleetbase\Models\Company;
use Fleetbase\Models\Setting;
use Fleetbase\Models\User;
use Fleetbase\Notifications\AdminActionNotice;
use Fleetbase\Notifications\UserForgotPassword;
use Fleetbase\Providers\CoreServiceProvider;
use Fleetbase\Support\AdminAudit;
use Fleetbase\Support\AdminCapabilities;
use Fleetbase\Support\AdminImpersonations;
use Fleetbase\Support\AdminOrganizations;
use Fleetbase\Support\AdminRetention;
use Fleetbase\Support\AdminSecurityPolicy;
use Fleetbase\Support\AdminUsers;
use Fleetbase\Support\Auth;
use Fleetbase\Support\Sms\SmsPolicy;
use Fleetbase\Support\TokenRevocation;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as ValidationFactory;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class SystemAdminModerationNotifier implements Illuminate\Contracts\Notifications\Dispatcher
{
    public array $sent = [];

    public function send($notifiables, $notification): void
    {
        foreach (is_iterable($notifiables) ? $notifiables : [$notifiables] as $notifiable) {
            $this->sent[] = [$notifiable, $notification];
        }
    }

    public function sendNow($notifiables, $notification, ?array $channels = null): void
    {
        $this->send($notifiables, $notification);
    }

    public function to(string $uuid): array
    {
        return array_values(array_map(fn ($sent) => $sent[1], array_filter($this->sent, fn ($sent) => $sent[0]->uuid === $uuid)));
    }
}

function moderation_fixture(): Capsule
{
    EloquentModel::clearBootedModels();
    Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'UTC'));

    $connection = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];

    $container = bind_test_container([
        'app.name'                   => 'Fleetbase',
        'app.key'                    => 'test-app-key',
        'app.url'                    => 'http://fleetbase.test',
        'fleetbase.console.host'     => 'console.fleetbase.test',
        'database.default'           => 'mysql',
        'database.connections.mysql' => $connection,
        'fleetbase.connection.db'    => 'mysql',
        'api.throttle.max_attempts'  => 120,
    ]);
    $container->instance('cache', new CacheRepository(new ArrayStore()));
    $container->instance('hash', new class {
        public function make(string $value): string
        {
            return 'hashed:' . $value;
        }

        public function check(string $value, ?string $hashed): bool
        {
            return $hashed === 'hashed:' . $value;
        }
    });
    $container->instance(Illuminate\Contracts\Notifications\Dispatcher::class, new SystemAdminModerationNotifier());
    Facade::clearResolvedInstances();

    $capsule = new Capsule($container);
    $capsule->addConnection($connection, 'mysql');
    $capsule->setEventDispatcher(new Dispatcher($container));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    EloquentModel::unsetEventDispatcher();
    $capsule->getDatabaseManager()->setDefaultConnection('mysql');
    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->getConnection('mysql')->getSchemaBuilder());
    Facade::clearResolvedInstance('db');
    Facade::clearResolvedInstance('db.schema');

    $schema = $capsule->getConnection('mysql')->getSchemaBuilder();
    $schema->create('settings', function ($table) {
        $table->increments('id');
        $table->string('key')->unique();
        $table->text('value')->nullable();
    });
    $schema->create('companies', function ($table) {
        $table->increments('id');
        $table->string('uuid')->unique();
        $table->string('public_id')->nullable();
        $table->string('name')->nullable();
        $table->string('owner_uuid')->nullable();
        $table->string('slug')->nullable();
        $table->string('status')->nullable();
        $table->string('phone')->nullable();
        $table->string('country')->nullable();
        $table->string('currency')->nullable();
        $table->string('timezone')->nullable();
        $table->text('options')->nullable();
        $table->text('meta')->nullable();
        $table->timestamp('onboarding_completed_at')->nullable();
        $table->string('onboarding_completed_by_uuid')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    $schema->create('users', function ($table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable();
        $table->string('company_uuid')->nullable();
        $table->string('name')->nullable();
        $table->string('email')->nullable();
        $table->string('phone')->nullable();
        $table->string('type')->nullable();
        $table->string('status')->nullable();
        $table->string('password')->nullable();
        $table->string('slug')->nullable();
        $table->string('username')->nullable();
        $table->string('avatar_uuid')->nullable();
        $table->string('timezone')->nullable();
        $table->string('country')->nullable();
        $table->text('meta')->nullable();
        $table->text('options')->nullable();
        $table->timestamp('email_verified_at')->nullable();
        $table->timestamp('phone_verified_at')->nullable();
        $table->timestamp('last_login')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    $schema->create('company_users', function ($table) {
        $table->string('uuid')->nullable();
        $table->string('company_uuid');
        $table->string('user_uuid');
        $table->string('status')->nullable();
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
    $schema->create('user_devices', function ($table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable();
        $table->string('user_uuid');
        $table->string('company_uuid')->nullable();
        $table->string('name')->nullable();
        $table->string('model')->nullable();
        $table->string('platform')->nullable();
        $table->string('os_version')->nullable();
        $table->string('app_version')->nullable();
        $table->string('status')->nullable();
        $table->string('token')->nullable();
        $table->timestamp('last_seen_at')->nullable();
        $table->timestamp('signed_out_at')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    $schema->create('verification_codes', function ($table) {
        // nullable: the harness runs without model events, so HasUuid does not fill it
        $table->string('uuid')->nullable();
        $table->string('subject_uuid')->nullable();
        $table->string('subject_type')->nullable();
        $table->string('code')->nullable();
        $table->string('for')->nullable();
        $table->timestamp('expires_at')->nullable();
        $table->text('meta')->nullable();
        $table->string('status')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    $schema->create('activity_log', function ($table) {
        $table->increments('id');
        $table->string('log_name')->nullable();
        $table->text('description');
        $table->string('subject_type')->nullable();
        $table->string('subject_id')->nullable();
        $table->string('causer_type')->nullable();
        $table->string('causer_id')->nullable();
        $table->string('event')->nullable();
        $table->text('properties')->nullable();
        $table->timestamps();
    });
    $schema->create('api_credentials', function ($table) {
        $table->string('uuid')->primary();
        $table->string('company_uuid')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    $schema->create('webhook_endpoints', function ($table) {
        $table->string('uuid')->primary();
        $table->string('company_uuid')->nullable();
        $table->string('status')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    $schema->create('files', function ($table) {
        $table->string('uuid')->primary();
        $table->string('company_uuid')->nullable();
        $table->integer('file_size')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });

    // The package migrations themselves.
    (require __DIR__ . '/../../../migrations/2026_12_17_000001_create_admin_audit_logs_table.php')->up();
    (require __DIR__ . '/../../../migrations/2026_12_17_100001_add_moderation_columns_to_companies_table.php')->up();
    (require __DIR__ . '/../../../migrations/2026_12_17_100002_create_admin_impersonations_table.php')->up();

    $db  = $capsule->getConnection('mysql');
    $now = '2026-12-01 10:00:00';
    $db->table('companies')->insert([
        ['uuid' => 'company-acme', 'public_id' => 'company_acme', 'name' => 'Acme', 'owner_uuid' => 'owner-1', 'status' => null, 'onboarding_completed_at' => $now, 'options' => null, 'created_at' => $now, 'updated_at' => $now],
        ['uuid' => 'company-beta', 'public_id' => 'company_beta', 'name' => 'Beta Haulage', 'owner_uuid' => 'owner-2', 'status' => 'suspended', 'onboarding_completed_at' => $now, 'options' => null, 'created_at' => '2026-11-01 10:00:00', 'updated_at' => $now],
        ['uuid' => 'company-new', 'public_id' => 'company_new', 'name' => 'Newco', 'owner_uuid' => null, 'status' => null, 'onboarding_completed_at' => null, 'options' => null, 'created_at' => '2026-11-20 10:00:00', 'updated_at' => $now],
        ['uuid' => 'company-old', 'public_id' => 'company_old', 'name' => 'Oldco', 'owner_uuid' => 'owner-2', 'status' => 'archived', 'onboarding_completed_at' => $now, 'options' => null, 'created_at' => '2026-01-01 10:00:00', 'updated_at' => $now],
        ['uuid' => 'company-idle', 'public_id' => 'company_idle', 'name' => 'Idle Ltd', 'owner_uuid' => 'owner-2', 'status' => null, 'onboarding_completed_at' => $now, 'options' => json_encode(['scheduled_deletion_at' => '2026-12-30 00:00:00', 'warning_email_count' => 1]), 'created_at' => '2026-02-01 10:00:00', 'updated_at' => $now],
    ]);
    $db->table('users')->insert([
        ['uuid' => 'admin-1', 'public_id' => 'user_admin1', 'company_uuid' => 'company-acme', 'name' => 'Olive Admin', 'email' => 'olive@x.test', 'phone' => null, 'type' => 'admin', 'status' => 'active', 'meta' => null, 'email_verified_at' => $now, 'created_at' => $now, 'updated_at' => $now],
        ['uuid' => 'admin-2', 'public_id' => 'user_admin2', 'company_uuid' => 'company-acme', 'name' => 'Second Admin', 'email' => 'second@x.test', 'phone' => null, 'type' => 'admin', 'status' => 'active', 'meta' => null, 'email_verified_at' => $now, 'created_at' => $now, 'updated_at' => $now],
        ['uuid' => 'owner-1', 'public_id' => 'user_owner1', 'company_uuid' => 'company-acme', 'name' => 'Acme Owner', 'email' => 'owner@acme.test', 'phone' => '+6591230001', 'type' => 'user', 'status' => 'active', 'meta' => null, 'email_verified_at' => $now, 'created_at' => '2026-11-02 10:00:00', 'updated_at' => $now],
        ['uuid' => 'member-1', 'public_id' => 'user_member1', 'company_uuid' => 'company-acme', 'name' => 'Mia Member', 'email' => 'mia@acme.test', 'phone' => '+6591230002', 'type' => 'user', 'status' => 'inactive', 'meta' => null, 'email_verified_at' => null, 'created_at' => '2026-11-03 10:00:00', 'updated_at' => $now],
        ['uuid' => 'owner-2', 'public_id' => 'user_owner2', 'company_uuid' => 'company-beta', 'name' => 'Beta Owner', 'email' => 'boss@beta.test', 'phone' => null, 'type' => 'user', 'status' => 'active', 'meta' => null, 'email_verified_at' => $now, 'created_at' => '2026-11-04 10:00:00', 'updated_at' => $now],
        ['uuid' => 'customer-1', 'public_id' => 'user_customer1', 'company_uuid' => 'company-acme', 'name' => 'Carl Customer', 'email' => 'carl@x.test', 'phone' => null, 'type' => 'customer', 'status' => 'active', 'meta' => null, 'email_verified_at' => $now, 'created_at' => '2026-11-05 10:00:00', 'updated_at' => $now],
    ]);
    $db->table('company_users')->insert([
        ['uuid' => 'cu-1', 'company_uuid' => 'company-acme', 'user_uuid' => 'admin-1', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
        ['uuid' => 'cu-2', 'company_uuid' => 'company-acme', 'user_uuid' => 'owner-1', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
        ['uuid' => 'cu-3', 'company_uuid' => 'company-acme', 'user_uuid' => 'member-1', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
        ['uuid' => 'cu-4', 'company_uuid' => 'company-beta', 'user_uuid' => 'owner-2', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
        ['uuid' => 'cu-5', 'company_uuid' => 'company-acme', 'user_uuid' => 'customer-1', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
        ['uuid' => 'cu-6', 'company_uuid' => 'company-beta', 'user_uuid' => 'member-1', 'status' => 'active', 'created_at' => $now, 'updated_at' => $now],
    ]);
    $db->table('personal_access_tokens')->insert([
        ['id' => 1, 'tokenable_type' => User::class, 'tokenable_id' => 'owner-1', 'name' => 'owner-1', 'token' => hash('sha256', 'owner-console'), 'created_at' => $now, 'updated_at' => $now],
        ['id' => 2, 'tokenable_type' => User::class, 'tokenable_id' => 'member-1', 'name' => 'member-1', 'token' => hash('sha256', 'member-console'), 'created_at' => $now, 'updated_at' => $now],
        ['id' => 3, 'tokenable_type' => User::class, 'tokenable_id' => 'admin-1', 'name' => 'admin-1', 'token' => hash('sha256', 'admin-console'), 'created_at' => $now, 'updated_at' => $now],
        ['id' => 4, 'tokenable_type' => User::class, 'tokenable_id' => 'member-1', 'name' => 'Zapier', 'token' => hash('sha256', 'member-zapier'), 'created_at' => $now, 'updated_at' => $now],
    ]);
    $db->table('user_devices')->insert([
        ['uuid' => 'device-1', 'user_uuid' => 'member-1', 'name' => 'Mia phone', 'platform' => 'ios', 'status' => 'active', 'last_seen_at' => $now, 'created_at' => $now, 'updated_at' => $now],
    ]);
    $db->table('api_credentials')->insert([['uuid' => 'key-1', 'company_uuid' => 'company-acme', 'created_at' => $now, 'updated_at' => $now]]);
    $db->table('webhook_endpoints')->insert([
        ['uuid' => 'hook-1', 'company_uuid' => 'company-acme', 'status' => 'enabled', 'created_at' => $now, 'updated_at' => $now],
        ['uuid' => 'hook-2', 'company_uuid' => 'company-acme', 'status' => 'disabled', 'created_at' => $now, 'updated_at' => $now],
    ]);
    $db->table('files')->insert([['uuid' => 'file-1', 'company_uuid' => 'company-acme', 'file_size' => 3 * 1048576, 'created_at' => $now, 'updated_at' => $now]]);

    $validation = new ValidationFactory(new Translator(new ArrayLoader(), 'en'));
    Request::macro('validate', function (array $rules) use ($validation) {
        return $validation->make($this->all(), $rules)->validate();
    });

    AdminCapabilities::flush();
    AdminRetention::flush();

    return $capsule;
}

function moderation_user(string $uuid): User
{
    return User::where('uuid', $uuid)->firstOrFail();
}

function moderation_company(string $uuid): Company
{
    return Company::where('uuid', $uuid)->firstOrFail();
}

function moderation_request(string $method = 'GET', array $input = [], ?User $user = null, bool $confirmed = false, string $path = '/int/v1/admin'): Request
{
    $request = Request::create($path, $method, $input, [], [], ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'Pest']);
    $request->setUserResolver(fn () => $user);
    if ($confirmed) {
        $request->attributes->set(AdminAudit::CONFIRMED_ATTRIBUTE, true);
    }
    app()->instance('request', $request);

    return $request;
}

function moderation_admin_request(string $method = 'POST', array $input = []): Request
{
    return moderation_request($method, $input, moderation_user('admin-1'), true);
}

function moderation_notifier(): SystemAdminModerationNotifier
{
    return app(Illuminate\Contracts\Notifications\Dispatcher::class);
}

function moderation_tokens(string $userUuid): array
{
    return PersonalAccessToken::query()->where('tokenable_id', $userUuid)->orderBy('id')->pluck('name')->all();
}

afterEach(function () {
    Carbon::setTestNow();

    $macros = new ReflectionProperty(Request::class, 'macros');
    $macros->setValue(null, array_diff_key($macros->getValue(), ['validate' => true]));

    AdminCapabilities::flush();
    AdminRetention::flush();
    EloquentModel::unsetConnectionResolver();
    EloquentModel::clearBootedModels();
    Facade::clearResolvedInstances();
});

// ---------------------------------------------------------------------------------------------
// Migrations and capabilities
// ---------------------------------------------------------------------------------------------

test('moderation migrations add the company columns and the impersonations table, and roll back', function () {
    $capsule = moderation_fixture();
    $schema  = $capsule->getConnection('mysql')->getSchemaBuilder();

    expect($schema->hasColumns('companies', ['status_reason', 'suspended_at', 'archived_at', 'purge_at']))->toBeTrue()
        ->and($schema->hasTable('admin_impersonations'))->toBeTrue();

    // Running again is harmless.
    (require __DIR__ . '/../../../migrations/2026_12_17_100001_add_moderation_columns_to_companies_table.php')->up();
    (require __DIR__ . '/../../../migrations/2026_12_17_100002_create_admin_impersonations_table.php')->up();

    (require __DIR__ . '/../../../migrations/2026_12_17_100002_create_admin_impersonations_table.php')->down();
    (require __DIR__ . '/../../../migrations/2026_12_17_100001_add_moderation_columns_to_companies_table.php')->down();

    expect($schema->hasTable('admin_impersonations'))->toBeFalse()
        ->and($schema->hasColumn('companies', 'purge_at'))->toBeFalse()
        ->and($schema->hasColumn('companies', 'name'))->toBeTrue();
});

test('the provider registers the moderation capability keys', function () {
    moderation_fixture();
    $provider = new CoreServiceProvider(app());
    $provider->registerAdminModeration();

    $capabilities = AdminCapabilities::all();
    foreach (CoreServiceProvider::ADMIN_MODERATION_CAPABILITIES as $key) {
        expect($capabilities)->toHaveKey($key);
    }

    expect(CoreServiceProvider::ADMIN_MODERATION_CAPABILITIES)->toBe([
        'org_moderation', 'org_archive', 'org_limits', 'org_update',
        'user_directory', 'user_moderation', 'user_sessions', 'user_two_fa_reset', 'user_admin_grant',
        'user_password_reset', 'user_verify', 'user_activity', 'impersonation',
    ]);
});

test('destructive moderation routes need a 2FA re-confirm and current impersonation sits outside the admin guard', function () {
    $routes = file_get_contents(__DIR__ . '/../../../src/routes.php');

    foreach ([
        "organizations/{id}/suspend', 'AdminOrganizationController@suspend')->middleware('admin.confirmed')",
        "organizations/{id}/unsuspend', 'AdminOrganizationController@unsuspend')->middleware('admin.confirmed')",
        "organizations/{id}/archive', 'AdminOrganizationController@archive')->middleware('admin.confirmed')",
        "organizations/{id}/restore', 'AdminOrganizationController@restore')->middleware('admin.confirmed')",
        "organizations/{id}/limits', 'AdminOrganizationController@updateLimits')->middleware('admin.confirmed')",
        "users/{id}/sessions/revoke', 'AdminUserController@revokeSessions')->middleware('admin.confirmed')",
        "users/{id}/suspend', 'AdminUserController@suspend')->middleware('admin.confirmed')",
        "users/{id}/unsuspend', 'AdminUserController@unsuspend')->middleware('admin.confirmed')",
        "users/{id}/two-fa/reset', 'AdminUserController@resetTwoFa')->middleware('admin.confirmed')",
        "users/{id}/admin/grant', 'AdminUserController@grantAdmin')->middleware('admin.confirmed')",
        "users/{id}/admin/revoke', 'AdminUserController@revokeAdmin')->middleware('admin.confirmed')",
        "users/{id}/password/reset', 'AdminUserController@resetPassword')->middleware('admin.confirmed')",
        "impersonations', 'AdminImpersonationController@store')->middleware('admin.confirmed')",
    ] as $route) {
        expect($routes)->toContain($route);
    }

    $guardGroup = strpos($routes, "'prefix' => 'admin', 'middleware' => [Fleetbase\\Http\\Middleware\\AdminGuard::class");
    $current    = strpos($routes, "\$router->get('admin/impersonations/current'");
    $groupEnd   = strpos($routes, "\$router->post('impersonations'");

    expect($guardGroup)->toBeInt()->and($current)->toBeGreaterThan($groupEnd);
});

// ---------------------------------------------------------------------------------------------
// Organizations
// ---------------------------------------------------------------------------------------------

test('organizations list by view with counts, statuses, attention and search', function () {
    moderation_fixture();
    $controller = new AdminOrganizationController();

    $all = $controller->index(moderation_request('GET', [], moderation_user('admin-1')))->getData(true);

    expect($all['counts'])->toBe(['all' => 4, 'attention' => 2, 'onboarding' => 1, 'suspended' => 1, 'archived' => 1])
        ->and($all['meta'])->toMatchArray(['total' => 4, 'current_page' => 1, 'last_page' => 1, 'per_page' => 25])
        ->and(array_column($all['organizations'], 'uuid'))->toBe(['company-acme', 'company-new', 'company-beta', 'company-idle']);

    $byUuid = collect($all['organizations'])->keyBy('uuid');
    expect($byUuid['company-acme'])->toMatchArray(['id' => 'company_acme', 'status' => 'active', 'users_count' => 4, 'needs_attention' => false, 'attention' => []])
        ->and($byUuid['company-acme']['owner'])->toBe(['uuid' => 'owner-1', 'name' => 'Acme Owner', 'email' => 'owner@acme.test'])
        ->and($byUuid['company-beta']['status'])->toBe('suspended')
        ->and($byUuid['company-new']['status'])->toBe('onboarding')
        ->and(array_column($byUuid['company-new']['attention'], 'key'))->toBe(['no_owner', 'onboarding_stalled'])
        ->and($byUuid['company-idle']['status'])->toBe('deletion_due')
        ->and($byUuid['company-idle']['scheduled_deletion_at'])->toBe('2026-12-30T00:00:00+00:00')
        ->and($byUuid->has('company-old'))->toBeFalse();

    $archived  = $controller->index(moderation_request('GET', ['view' => 'archived'], moderation_user('admin-1')))->getData(true);
    $attention = $controller->index(moderation_request('GET', ['view' => 'attention'], moderation_user('admin-1')))->getData(true);
    $search    = $controller->index(moderation_request('GET', ['query' => 'boss@beta', 'sort' => 'name'], moderation_user('admin-1')))->getData(true);
    $paged     = $controller->index(moderation_request('GET', ['limit' => 1, 'page' => 2, 'sort' => 'name'], moderation_user('admin-1')))->getData(true);

    expect(array_column($archived['organizations'], 'status'))->toBe(['archived'])
        ->and(array_column($attention['organizations'], 'uuid'))->toEqualCanonicalizing(['company-new', 'company-idle'])
        ->and(array_column($search['organizations'], 'name'))->toBe(['Beta Haulage', 'Idle Ltd'])
        ->and(array_column($paged['organizations'], 'name'))->toBe(['Beta Haulage'])
        ->and($paged['meta']['last_page'])->toBe(4);
});

test('organization detail, impact and 404', function () {
    moderation_fixture();
    $controller = new AdminOrganizationController();
    Setting::configure('company.company-acme.2fa', ['enforced' => true]);

    $detail  = $controller->show(moderation_request(), 'company_acme')->getData(true)['organization'];
    $impact  = $controller->impact(moderation_request('GET', ['action' => 'archive']), 'company-acme')->getData(true)['impact'];
    $missing = $controller->show(moderation_request(), 'nope');

    expect($detail['counts'])->toMatchArray(['users' => 4, 'staff' => 3, 'webhooks' => 2, 'api_requests_30d' => null, 'orders' => null])
        ->and($detail['two_fa_enforced'])->toBeTrue()
        ->and($detail['onboarding_completed_at'])->toBe('2026-12-01T10:00:00+00:00')
        ->and($impact)->toBe([
            'action'          => 'archive',
            'members'         => 4,
            'sessions'        => 4,
            'drivers'         => null,
            'api_keys'        => 1,
            'webhooks'        => 1,
            'scheduled_tasks' => null,
            'owner_email'     => 'o***@acme.test',
        ])
        ->and($missing->getStatusCode())->toBe(404)
        ->and($missing->getData(true)['errors'])->toBe(['Organization not found.']);
});

test('suspending an organization records why, signs members out, emails the owner and restricts its keys', function () {
    moderation_fixture();
    $controller = new AdminOrganizationController();

    expect(fn () => $controller->suspend(moderation_admin_request('POST', []), 'company-acme'))->toThrow(ValidationException::class);

    $response = $controller->suspend(moderation_admin_request('POST', ['reason' => 'Chargebacks', 'note' => 'Ticket 42', 'sign_out_members' => true, 'email_owner' => true]), 'company-acme');
    $payload  = $response->getData(true);

    expect($response->getStatusCode())->toBe(200)
        ->and($payload['organization'])->toMatchArray(['status' => 'suspended', 'status_reason' => 'Chargebacks', 'suspended_at' => '2026-12-17T10:00:00+00:00'])
        ->and($payload['audit_log'])->toMatchArray(['action' => 'organization.suspended', 'group' => 'people', 'subject_type' => 'organization', 'subject_uuid' => 'company-acme', 'company_name' => 'Acme', 'reason' => 'Chargebacks', 'note' => 'Ticket 42'])
        ->and($payload['audit_log']['before']['status'])->toBe('active')
        ->and($payload['audit_log']['after']['status'])->toBe('suspended')
        ->and($payload['audit_log']['meta'])->toMatchArray(['confirmed' => true, 'sign_out_members' => true, 'sessions_ended' => 3, 'owner_emailed' => true])
        // members are signed out; the system admin who is a member is not
        ->and(moderation_tokens('owner-1'))->toBe([])
        ->and(moderation_tokens('member-1'))->toBe([])
        ->and(moderation_tokens('admin-1'))->toBe(['admin-1'])
        ->and(TokenRevocation::reasonForToken('member-console'))->toBe('organization_suspended')
        ->and(moderation_notifier()->to('owner-1')[0])->toBeInstanceOf(AdminActionNotice::class)
        ->and(moderation_notifier()->to('owner-1')[0]->kind)->toBe('organization_suspended')
        ->and(AdminOrganizations::isRestricted('company-acme'))->toBeTrue()
        ->and(AdminOrganizations::restrictedResponse(moderation_company('company-acme'))->getStatusCode())->toBe(403)
        ->and(AdminOrganizations::restrictedResponse(moderation_company('company-acme'))->getData(true)['code'])->toBe('organization_suspended');

    $again = $controller->suspend(moderation_admin_request('POST', ['reason' => 'Again']), 'company-acme');
    expect($again->getStatusCode())->toBe(422);

    $unsuspended = $controller->unsuspend(moderation_admin_request('POST', ['reason' => 'Paid up']), 'company-acme')->getData(true);
    expect($unsuspended['organization'])->toMatchArray(['status' => 'active', 'status_reason' => null, 'suspended_at' => null])
        ->and($unsuspended['audit_log']['action'])->toBe('organization.unsuspended')
        ->and(AdminOrganizations::isRestricted('company-acme'))->toBeFalse()
        ->and($controller->unsuspend(moderation_admin_request('POST', []), 'company-acme')->getStatusCode())->toBe(422);
});

test('archiving sets purge_at from the retention row; restore brings it back before the purge', function () {
    moderation_fixture();
    Setting::configureSystem('retention', ['archived_organizations_days' => 10]);
    $controller = new AdminOrganizationController();

    $archived = $controller->archive(moderation_admin_request('POST', ['reason' => 'Closed down', 'email_owner' => true]), 'company-acme')->getData(true);

    expect($archived['organization'])->toMatchArray(['status' => 'archived', 'archived_at' => '2026-12-17T10:00:00+00:00', 'purge_at' => '2026-12-27T10:00:00+00:00'])
        ->and($archived['audit_log']['action'])->toBe('organization.archived')
        ->and($archived['audit_log']['meta'])->toMatchArray(['retention_days' => 10, 'email_owner' => true, 'owner_emailed' => true])
        ->and(moderation_company('company-acme')->getOption(PurgeArchivedOrganizations::EMAIL_OWNER_OPTION))->toBeTrue()
        ->and(moderation_tokens('owner-1'))->toBe([])
        ->and(AdminOrganizations::isRestricted('company-acme'))->toBeTrue()
        ->and(AdminOrganizations::restrictedResponse(moderation_company('company-acme'))->getData(true)['code'])->toBe('organization_archived')
        ->and($controller->archive(moderation_admin_request('POST', ['reason' => 'x']), 'company-acme')->getStatusCode())->toBe(422);

    $restored = $controller->restore(moderation_admin_request('POST', ['reason' => 'Reopened']), 'company_acme')->getData(true);

    expect($restored['organization'])->toMatchArray(['status' => 'active', 'archived_at' => null, 'purge_at' => null])
        ->and($restored['audit_log']['action'])->toBe('organization.restored')
        ->and($restored['audit_log']['before']['status'])->toBe('archived')
        ->and($controller->restore(moderation_admin_request('POST', []), 'company-acme')->getStatusCode())->toBe(422);
});

test('cancel deletion clears the inactivity schedule', function () {
    moderation_fixture();
    $controller = new AdminOrganizationController();

    $payload = $controller->cancelDeletion(moderation_admin_request('POST', ['reason' => 'Customer is back']), 'company-idle')->getData(true);

    expect($payload['organization']['status'])->toBe('active')
        ->and($payload['organization']['scheduled_deletion_at'])->toBeNull()
        ->and($payload['audit_log']['action'])->toBe('organization.deletion_cancelled')
        ->and($payload['audit_log']['before'])->toBe(['scheduled_deletion_at' => '2026-12-30 00:00:00', 'warning_email_count' => 1])
        ->and($controller->cancelDeletion(moderation_admin_request('POST', ['reason' => 'x']), 'company-idle')->getStatusCode())->toBe(422);
});

test('patching an organization records only what changed', function () {
    moderation_fixture();
    $controller = new AdminOrganizationController();

    $payload = $controller->update(moderation_request('PATCH', ['name' => 'Acme Logistics', 'email' => 'ops@acme.test', 'country' => 'sg', 'currency' => 'sgd', 'timezone' => 'Asia/Singapore', 'two_fa_enforced' => true], moderation_user('admin-1')), 'company-acme')->getData(true);

    expect($payload['organization'])->toMatchArray(['name' => 'Acme Logistics', 'email' => 'ops@acme.test', 'country' => 'SG', 'currency' => 'SGD', 'timezone' => 'Asia/Singapore', 'two_fa_enforced' => true])
        ->and($payload['audit_log']['action'])->toBe('organization.updated')
        ->and($payload['audit_log']['before'])->toBe(['name' => 'Acme', 'email' => null, 'country' => null, 'currency' => null, 'timezone' => null, 'two_fa_enforced' => false])
        ->and($payload['audit_log']['after']['name'])->toBe('Acme Logistics')
        ->and(fn () => $controller->update(moderation_request('PATCH', ['timezone' => 'Mars/Base'], moderation_user('admin-1')), 'company-acme'))->toThrow(ValidationException::class);
});

test('limits read the defaults and overrides, and updating them writes the SMS guard and rate limit overrides', function () {
    moderation_fixture();
    $controller = new AdminOrganizationController();

    $limits = collect($controller->limits(moderation_request(), 'company-acme')->getData(true)['limits'])->keyBy('key');
    expect($limits->keys()->all())->toBe(['users', 'storage_mb', 'sms_per_day', 'api_requests_per_minute'])
        ->and($limits['users'])->toMatchArray(['usage' => 4, 'limit' => null, 'source' => 'default'])
        ->and($limits['storage_mb'])->toMatchArray(['usage' => 3, 'limit' => null])
        ->and($limits['sms_per_day'])->toMatchArray(['limit' => 200, 'default' => 200, 'source' => 'default'])
        ->and($limits['api_requests_per_minute'])->toMatchArray(['limit' => 120, 'default' => 120, 'source' => 'default']);

    $payload = $controller->updateLimits(moderation_admin_request('PUT', ['limits' => ['users' => 10, 'sms_per_day' => 50, 'api_requests_per_minute' => 600], 'reason' => 'Enterprise plan', 'email_owner' => true]), 'company-acme')->getData(true);
    $after   = collect($payload['limits'])->keyBy('key');

    expect($after['users'])->toMatchArray(['limit' => 10, 'source' => 'override'])
        ->and($after['sms_per_day'])->toMatchArray(['limit' => 50, 'source' => 'override'])
        ->and($after['api_requests_per_minute'])->toMatchArray(['limit' => 600, 'source' => 'override'])
        ->and(SmsPolicy::overrideFor('company-acme')['per_day'])->toBe(50)
        ->and($payload['audit_log']['action'])->toBe('organization.limits_updated')
        ->and($payload['audit_log']['before'])->toBe([
            'users'                   => ['limit' => null, 'source' => 'default'],
            'sms_per_day'             => ['limit' => 200, 'source' => 'default'],
            'api_requests_per_minute' => ['limit' => 120, 'source' => 'default'],
        ])
        ->and($payload['audit_log']['meta']['owner_emailed'])->toBeTrue();

    $cleared = collect($controller->updateLimits(moderation_admin_request('PUT', ['limits' => ['users' => null, 'sms_per_day' => null, 'api_requests_per_minute' => null], 'reason' => 'Back to default']), 'company-acme')->getData(true)['limits'])->keyBy('key');

    expect($cleared['users']['source'])->toBe('default')
        ->and($cleared['sms_per_day'])->toMatchArray(['limit' => 200, 'source' => 'default'])
        ->and($cleared['api_requests_per_minute'])->toMatchArray(['limit' => 120, 'source' => 'default'])
        ->and(SmsPolicy::overrideFor('company-acme'))->toBeNull()
        ->and($controller->updateLimits(moderation_admin_request('PUT', ['limits' => ['other' => 1], 'reason' => 'x']), 'company-acme')->getStatusCode())->toBe(422);
});

// ---------------------------------------------------------------------------------------------
// Users
// ---------------------------------------------------------------------------------------------

test('users list by view with counts and the U shape', function () {
    moderation_fixture();
    Setting::configure('user.owner-1.2fa', ['enabled' => true, 'method' => 'sms']);
    $controller = new AdminUserController();

    $all = $controller->index(moderation_request('GET', ['sort' => 'name'], moderation_user('admin-1')))->getData(true);

    expect($all['counts'])->toBe(['all' => 6, 'admins' => 2, 'unverified' => 1, 'not_activated' => 1, 'suspended' => 0, 'customers' => 1])
        ->and(array_column($all['users'], 'name'))->toBe(['Acme Owner', 'Beta Owner', 'Carl Customer', 'Mia Member', 'Olive Admin', 'Second Admin']);

    $owner = collect($all['users'])->firstWhere('uuid', 'owner-1');
    expect($owner)->toMatchArray([
        'id'                   => 'user_owner1',
        'status'               => 'active',
        'is_admin'             => false,
        'two_fa_enabled'       => true,
        'two_fa_method'        => 'sms',
        'organizations_count'  => 1,
        'primary_organization' => ['uuid' => 'company-acme', 'name' => 'Acme'],
    ]);

    $mia      = $controller->index(moderation_request('GET', ['view' => 'not_activated'], moderation_user('admin-1')))->getData(true);
    $byOrg    = $controller->index(moderation_request('GET', ['company' => 'company_beta'], moderation_user('admin-1')))->getData(true);
    $searched = $controller->index(moderation_request('GET', ['query' => 'carl@'], moderation_user('admin-1')))->getData(true);

    expect(array_column($mia['users'], 'uuid'))->toBe(['member-1'])
        ->and($mia['users'][0])->toMatchArray(['status' => 'not_activated', 'organizations_count' => 2])
        ->and(array_column($byOrg['users'], 'uuid'))->toEqualCanonicalizing(['owner-2', 'member-1'])
        ->and(array_column($searched['users'], 'uuid'))->toBe(['customer-1']);
});

test('users carry their role and filter by role and 2FA', function () {
    moderation_fixture();
    Setting::configure('user.owner-1.2fa', ['enabled' => true, 'method' => 'sms']);
    Setting::configure('user.member-1.2fa', ['enabled' => false]);
    User::where('uuid', 'customer-1')->update(['type' => 'driver']);
    $controller = new AdminUserController();
    $list       = fn (array $params) => $controller->index(moderation_request('GET', $params + ['sort' => 'name'], moderation_user('admin-1')))->getData(true);

    // owner-2 owns Beta, Oldco and Idle; owner-1 owns Acme; Mia owns nothing.
    expect(array_column($list([])['users'], 'role', 'uuid'))->toBe([
        'owner-1'    => 'owner',
        'owner-2'    => 'owner',
        'customer-1' => 'driver',
        'member-1'   => 'staff',
        'admin-1'    => 'admin',
        'admin-2'    => 'admin',
    ])
        ->and(array_column($list(['role' => 'owner'])['users'], 'uuid'))->toBe(['owner-1', 'owner-2'])
        ->and(array_column($list(['role' => 'staff'])['users'], 'uuid'))->toBe(['member-1'])
        ->and(array_column($list(['role' => 'admin'])['users'], 'uuid'))->toBe(['admin-1', 'admin-2'])
        ->and(array_column($list(['role' => 'driver'])['users'], 'uuid'))->toBe(['customer-1'])
        ->and(array_column($list(['role' => 'customer'])['users'], 'uuid'))->toBe([])
        ->and(array_column($list(['role' => 'nobody'])['users'], 'uuid'))->toHaveCount(6)
        ->and(array_column($list(['two_factor' => 'on'])['users'], 'uuid'))->toBe(['owner-1'])
        ->and(array_column($list(['two_factor' => 'off'])['users'], 'uuid'))->toBe(['owner-2', 'customer-1', 'member-1', 'admin-1', 'admin-2'])
        ->and(array_column($list(['two_factor' => 'on', 'role' => 'staff'])['users'], 'uuid'))->toBe([])
        ->and($list(['role' => 'owner'])['meta']['total'])->toBe(2);

    // An owner of a deleted organization only is staff.
    Company::where('uuid', 'company-acme')->delete();
    expect(array_column($list(['role' => 'owner'])['users'], 'uuid'))->toBe(['owner-2'])
        ->and(AdminUsers::roleOf(moderation_user('owner-1')))->toBe('staff')
        ->and(AdminUsers::roleOf(moderation_user('owner-2')))->toBe('owner');
});

test('user detail carries memberships, the admin block and session counts', function () {
    moderation_fixture();
    $controller = new AdminUserController();

    $member = $controller->show(moderation_request(), 'user_member1')->getData(true)['user'];
    $admin  = $controller->show(moderation_request(), 'admin-1')->getData(true)['user'];

    expect($member['memberships'])->toHaveCount(2)
        ->and($member['memberships'][0])->toMatchArray(['company_uuid' => 'company-acme', 'company_name' => 'Acme', 'status' => 'active', 'is_owner' => false])
        ->and($member['sessions_count'])->toBe(1)
        ->and($member['tokens_count'])->toBe(2)
        ->and($member['admin'])->toMatchArray(['is_admin' => false, 'granted_at' => null])
        ->and($admin['admin']['is_admin'])->toBeTrue()
        ->and($controller->show(moderation_request(), 'nobody')->getStatusCode())->toBe(404);
});

test('sessions list tokens and devices, and revoking ends the chosen ones or all', function () {
    moderation_fixture();
    $controller = new AdminUserController();

    $sessions = $controller->sessions(moderation_request(), 'member-1')->getData(true)['sessions'];
    expect(array_column($sessions, 'id'))->toBe(['token_4', 'token_2', 'device_device-1'])
        ->and(array_column($sessions, 'kind'))->toBe(['api_token', 'session', 'device'])
        ->and($sessions[1]['name'])->toBe('Console session');

    expect(fn () => $controller->revokeSessions(moderation_admin_request('POST', ['ids' => ['token_2']]), 'member-1'))->toThrow(ValidationException::class)
        ->and($controller->revokeSessions(moderation_admin_request('POST', ['reason' => 'x']), 'member-1')->getStatusCode())->toBe(422);

    $one = $controller->revokeSessions(moderation_admin_request('POST', ['ids' => ['token_2', 'token_3'], 'reason' => 'Lost laptop']), 'member-1')->getData(true);
    expect($one['revoked'])->toBe(['tokens' => 1, 'devices' => 0])
        ->and(moderation_tokens('member-1'))->toBe(['Zapier'])
        ->and(moderation_tokens('admin-1'))->toBe(['admin-1'])
        ->and($one['audit_log'])->toMatchArray(['action' => 'user.sessions_revoked', 'reason' => 'Lost laptop'])
        ->and($one['audit_log']['before'])->toBe(['sessions' => 3])
        ->and($one['audit_log']['after'])->toBe(['sessions' => 2]);

    $all = $controller->revokeSessions(moderation_admin_request('POST', ['all' => true, 'reason' => 'Compromised']), 'member-1')->getData(true);
    expect($all['revoked'])->toBe(['tokens' => 1, 'devices' => 1])
        ->and($all['sessions'])->toBe([])
        ->and(TokenRevocation::reasonForToken('member-zapier'))->toBe('signed_out_by_admin');
});

test('suspending an account blocks sign-in and console requests; a membership suspension only touches that organization', function () {
    moderation_fixture();
    $controller = new AdminUserController();

    expect($controller->suspend(moderation_admin_request('POST', ['scope' => 'account', 'reason' => 'x']), 'admin-1')->getStatusCode())->toBe(422)
        ->and($controller->suspend(moderation_admin_request('POST', ['scope' => 'account', 'reason' => 'x']), 'admin-2')->getStatusCode())->toBe(422)
        ->and(fn () => $controller->suspend(moderation_admin_request('POST', ['scope' => 'membership', 'reason' => 'x']), 'member-1'))->toThrow(ValidationException::class);

    $payload = $controller->suspend(moderation_admin_request('POST', ['scope' => 'account', 'reason' => 'Fraud', 'email_user' => true]), 'member-1')->getData(true);
    $member  = moderation_user('member-1');

    expect($payload['user']['status'])->toBe('suspended')
        ->and($payload['audit_log'])->toMatchArray(['action' => 'user.suspended', 'reason' => 'Fraud'])
        ->and($payload['audit_log']['meta'])->toMatchArray(['scope' => 'account', 'sign_out' => true, 'sessions_ended' => 2, 'user_emailed' => true])
        ->and(moderation_tokens('member-1'))->toBe([])
        ->and(Auth::denyConsoleLogin($member)->getStatusCode())->toBe(403)
        ->and(Auth::denyConsoleLogin($member)->getData(true)['code'])->toBe('account_suspended');

    $blocked = (new GuardImpersonation())->handle(moderation_request('GET', [], $member, false, '/int/v1/users/me'), fn () => response()->json(['ok' => true]));
    expect($blocked->getStatusCode())->toBe(403)
        ->and($blocked->getData(true)['code'])->toBe('account_suspended');

    $back = $controller->unsuspend(moderation_admin_request('POST', ['reason' => 'Cleared']), 'member-1')->getData(true);
    expect($back['user']['status'])->toBe('active')
        ->and($back['audit_log']['action'])->toBe('user.unsuspended');

    $membership = $controller->suspend(moderation_admin_request('POST', ['scope' => 'membership', 'company' => 'company_beta', 'reason' => 'Left Beta', 'sign_out' => false]), 'member-1')->getData(true);
    expect($membership['audit_log']['company_uuid'])->toBe('company-beta')
        ->and($membership['audit_log']['after'])->toBe(['membership_status' => 'inactive'])
        ->and($membership['user']['status'])->toBe('active')
        ->and(Fleetbase\Models\CompanyUser::where('uuid', 'cu-6')->value('status'))->toBe('inactive')
        ->and(Fleetbase\Models\CompanyUser::where('uuid', 'cu-3')->value('status'))->toBe('active')
        ->and($controller->unsuspend(moderation_admin_request('POST', ['scope' => 'membership', 'company' => 'company-beta']), 'member-1')->getData(true)['audit_log']['after'])->toBe(['membership_status' => 'active'])
        ->and($controller->suspend(moderation_admin_request('POST', ['scope' => 'membership', 'company' => 'company-new', 'reason' => 'x']), 'member-1')->getStatusCode())->toBe(422);
});

test('2FA reset forgets the authenticator, turns 2FA off and records the identity check', function () {
    moderation_fixture();
    Setting::configure('user.owner-1.2fa', ['enabled' => true, 'method' => 'authenticator_app']);
    Setting::configure('user.owner-1.2fa_authenticator', ['secret' => 'x', 'confirmed_at' => '2026-12-01T10:00:00Z', 'recovery_codes' => []]);
    $controller = new AdminUserController();

    expect(fn () => $controller->resetTwoFa(moderation_admin_request('POST', ['reason' => 'Lost phone']), 'owner-1'))->toThrow(ValidationException::class);

    $payload = $controller->resetTwoFa(moderation_admin_request('POST', ['reason' => 'Lost phone', 'identity_check' => 'Video call, ID shown', 'email_user' => true, 'end_sessions' => true]), 'owner-1')->getData(true);

    expect($payload['user'])->toMatchArray(['two_fa_enabled' => false, 'two_fa_method' => null])
        ->and($payload['audit_log']['action'])->toBe('user.two_fa_reset')
        ->and($payload['audit_log']['before'])->toBe(['enabled' => true, 'method' => 'authenticator_app', 'authenticator' => true])
        ->and($payload['audit_log']['meta'])->toMatchArray(['identity_check' => 'Video call, ID shown', 'sessions_ended' => 1, 'user_emailed' => true])
        ->and(Setting::where('key', 'user.owner-1.2fa_authenticator')->exists())->toBeFalse()
        ->and(moderation_tokens('owner-1'))->toBe([]);
});

test('granting admin sets admin_granted_at and remembers the old type; revoking restores it but never the last or own', function () {
    moderation_fixture();
    $controller = new AdminUserController();

    expect($controller->grantAdmin(moderation_admin_request('POST', ['reason' => 'x']), 'admin-2')->getStatusCode())->toBe(422)
        ->and($controller->grantAdmin(moderation_admin_request('POST', ['reason' => 'x']), 'customer-1')->getStatusCode())->toBe(422)
        ->and($controller->grantAdmin(moderation_admin_request('POST', ['reason' => 'x', 'expires_at' => '2026-01-01']), 'owner-1')->getStatusCode())->toBe(422);

    $granted = $controller->grantAdmin(moderation_admin_request('POST', ['reason' => 'On-call cover', 'expires_at' => '2027-01-17T10:00:00Z', 'notify_admins' => true]), 'owner-1')->getData(true);
    $owner   = moderation_user('owner-1');

    expect($owner->type)->toBe('admin')
        ->and($owner->getMeta(AdminSecurityPolicy::ADMIN_GRANTED_AT_META))->toBe('2026-12-17T10:00:00+00:00')
        ->and($owner->getMeta(AdminUsers::META_PREVIOUS_TYPE))->toBe('user')
        ->and($owner->getMeta(AdminUsers::META_GRANTED_BY))->toBe('admin-1')
        ->and($granted['user']['admin'])->toMatchArray(['is_admin' => true, 'granted_at' => '2026-12-17T10:00:00+00:00', 'expires_at' => '2027-01-17T10:00:00+00:00'])
        ->and($granted['user']['admin']['granted_by'])->toMatchArray(['uuid' => 'admin-1', 'name' => 'Olive Admin'])
        ->and($granted['audit_log'])->toMatchArray(['action' => 'user.admin_granted', 'group' => 'people', 'reason' => 'On-call cover'])
        ->and($granted['audit_log']['before'])->toMatchArray(['type' => 'user', 'is_admin' => false])
        ->and($granted['audit_log']['meta']['admins_notified'])->toBe(2)
        ->and(moderation_notifier()->to('admin-2')[0]->kind)->toBe('admin_granted');

    expect($controller->revokeAdmin(moderation_admin_request('POST', ['reason' => 'x']), 'admin-1')->getStatusCode())->toBe(422);

    $revoked = $controller->revokeAdmin(moderation_admin_request('POST', ['reason' => 'Cover over']), 'owner-1')->getData(true);
    $owner   = moderation_user('owner-1');

    expect($owner->type)->toBe('user')
        ->and($owner->getMeta(AdminSecurityPolicy::ADMIN_GRANTED_AT_META))->toBeNull()
        ->and($revoked['audit_log']['action'])->toBe('user.admin_revoked')
        ->and($revoked['user']['admin']['is_admin'])->toBeFalse();

    User::where('uuid', 'admin-2')->update(['type' => 'user']);
    $last = $controller->revokeAdmin(moderation_request('POST', ['reason' => 'x'], moderation_user('owner-1'), true), 'admin-1');
    expect($last->getStatusCode())->toBe(422)
        ->and($last->getData(true)['errors'])->toBe(['This is the last system admin.']);
});

test('password reset sends a link or sets a one-time password that must be changed at sign-in', function () {
    moderation_fixture();
    $controller = new AdminUserController();

    $link = $controller->resetPassword(moderation_admin_request('POST', ['mode' => 'link']), 'owner-1')->getData(true);
    expect($link['sent_to'])->toBe('o***@acme.test')
        ->and($link)->not->toHaveKey('one_time_password')
        ->and($link['audit_log']['after'])->toBe(['mode' => 'link', 'change_required_at_sign_in' => false])
        ->and(moderation_notifier()->to('owner-1')[0])->toBeInstanceOf(UserForgotPassword::class)
        ->and(moderation_tokens('owner-1'))->toBe(['owner-1']);

    $oneTime = $controller->resetPassword(moderation_admin_request('POST', ['mode' => 'one_time', 'sign_out' => true]), 'owner-1')->getData(true);
    $owner   = moderation_user('owner-1');

    expect($oneTime['one_time_password'])->toHaveLength(16)
        ->and($owner->checkPassword($oneTime['one_time_password']))->toBeTrue()
        ->and($owner->getMeta(AdminUsers::META_PASSWORD_CHANGE_REQUIRED))->toBeTrue()
        ->and(Auth::isPasswordSetupPending($owner))->toBeTrue()
        ->and(moderation_tokens('owner-1'))->toBe([])
        ->and(json_encode($oneTime['audit_log']))->not->toContain($oneTime['one_time_password'])
        ->and($controller->resetPassword(moderation_admin_request('POST', ['mode' => 'link']), 'admin-1')->getStatusCode())->toBe(422);

    // Setting their own password clears the flag.
    Auth::clearPasswordSetupPending($owner);
    expect(moderation_user('owner-1')->getMeta(AdminUsers::META_PASSWORD_CHANGE_REQUIRED))->toBeNull();
});

test('verify marks an email verified and activates, or sends a verification link', function () {
    moderation_fixture();
    $controller = new AdminUserController();

    $marked = $controller->verify(moderation_admin_request('POST', ['channel' => 'email', 'mode' => 'mark', 'evidence' => 'Replied from the address', 'activate' => true]), 'member-1')->getData(true);

    expect($marked['user'])->toMatchArray(['email_verified_at' => '2026-12-17T10:00:00+00:00', 'status' => 'active'])
        ->and($marked['audit_log'])->toMatchArray(['action' => 'user.verified', 'reason' => 'Replied from the address'])
        ->and($marked['audit_log']['before']['status'])->toBe('not_activated')
        ->and($controller->verify(moderation_admin_request('POST', ['channel' => 'email', 'mode' => 'mark']), 'member-1')->getStatusCode())->toBe(422)
        ->and($controller->verify(moderation_admin_request('POST', ['channel' => 'phone', 'mode' => 'mark']), 'admin-1')->getStatusCode())->toBe(422);

    User::where('uuid', 'owner-1')->update(['email_verified_at' => null]);
    $sent = $controller->verify(moderation_admin_request('POST', ['channel' => 'email', 'mode' => 'send']), 'owner-1')->getData(true);

    expect($sent['audit_log']['action'])->toBe('user.verification_sent')
        ->and(moderation_notifier()->to('owner-1')[0])->toBeInstanceOf(Fleetbase\Notifications\UserContactVerificationRequested::class)
        ->and(Fleetbase\Models\VerificationCode::where('subject_uuid', 'owner-1')->where('for', 'email_verification')->count())->toBe(1);
});

test('activity merges sign-ins, security events and admin actions, filtered by type', function () {
    $capsule = moderation_fixture();
    $db      = $capsule->getConnection('mysql');
    $db->table('activity_log')->insert([
        ['log_name' => 'auth', 'description' => 'Signed in', 'subject_type' => User::class, 'subject_id' => 'owner-1', 'causer_type' => User::class, 'causer_id' => 'owner-1', 'event' => 'signed_in', 'properties' => json_encode(['ip' => '198.51.100.4', 'method' => 'password']), 'created_at' => '2026-12-15 09:00:00', 'updated_at' => '2026-12-15 09:00:00'],
        ['log_name' => 'auth', 'description' => 'Password changed', 'subject_type' => User::class, 'subject_id' => 'owner-1', 'causer_type' => User::class, 'causer_id' => 'owner-1', 'event' => 'password_changed', 'properties' => '[]', 'created_at' => '2026-12-16 09:00:00', 'updated_at' => '2026-12-16 09:00:00'],
        ['log_name' => 'auth', 'description' => 'Signed in', 'subject_type' => User::class, 'subject_id' => 'member-1', 'causer_type' => User::class, 'causer_id' => 'member-1', 'event' => 'signed_in', 'properties' => '[]', 'created_at' => '2026-12-16 09:00:00', 'updated_at' => '2026-12-16 09:00:00'],
    ]);
    moderation_request('POST', [], moderation_user('admin-1'));
    AdminAudit::record('user.suspended', ['subject' => moderation_user('owner-1'), 'reason' => 'Fraud']);
    $controller = new AdminUserController();

    $all     = $controller->activity(moderation_request('GET', [], moderation_user('admin-1')), 'owner-1')->getData(true);
    $signIns = $controller->activity(moderation_request('GET', ['type' => 'sign_in'], moderation_user('admin-1')), 'owner-1')->getData(true);
    $admin   = $controller->activity(moderation_request('GET', ['type' => 'admin'], moderation_user('admin-1')), 'owner-1')->getData(true);
    $paged   = $controller->activity(moderation_request('GET', ['limit' => 1, 'page' => 2], moderation_user('admin-1')), 'owner-1')->getData(true);

    expect(array_column($all['events'], 'type'))->toBe(['admin', 'security', 'sign_in'])
        ->and($all['meta']['total'])->toBe(3)
        ->and($all['events'][0]['audit_log_id'])->toStartWith('audit_')
        ->and($all['events'][0]['title'])->toBe('User suspended')
        ->and($all['events'][2])->toMatchArray(['title' => 'Signed in', 'ip' => '198.51.100.4', 'detail' => 'password'])
        ->and(array_column($signIns['events'], 'type'))->toBe(['sign_in'])
        ->and(array_column($admin['events'], 'type'))->toBe(['admin'])
        ->and(array_column($paged['events'], 'type'))->toBe(['security'])
        ->and($paged['meta']['last_page'])->toBe(3);
});

test('adding a membership puts the user in the organization', function () {
    moderation_fixture();
    $controller = new AdminUserController();

    $payload = $controller->addOrganization(moderation_request('POST', ['company' => 'company_new'], moderation_user('admin-1')), 'owner-1')->getData(true);

    expect(array_column($payload['memberships'], 'company_uuid'))->toBe(['company-acme', 'company-new'])
        ->and($payload['audit_log'])->toMatchArray(['action' => 'membership.added', 'company_uuid' => 'company-new'])
        ->and($controller->addOrganization(moderation_request('POST', ['company' => 'company-new'], moderation_user('admin-1')), 'owner-1')->getStatusCode())->toBe(422)
        ->and($controller->addOrganization(moderation_request('POST', ['company' => 'nope'], moderation_user('admin-1')), 'owner-1')->getStatusCode())->toBe(404);
});

// ---------------------------------------------------------------------------------------------
// Impersonation
// ---------------------------------------------------------------------------------------------

function moderation_token_request(string $plain, string $method = 'GET', string $path = '/int/v1/admin/impersonations/current'): Request
{
    $token = PersonalAccessToken::findToken($plain);
    $user  = $token->tokenable;
    $user->withAccessToken($token);

    return moderation_request($method, [], $user, false, $path);
}

test('impersonation follows the security policy and refuses admins, self and suspended accounts', function () {
    moderation_fixture();
    $controller = new AdminImpersonationController();

    AdminSecurityPolicy::update(['impersonation' => ['enabled' => false]]);
    expect($controller->store(moderation_admin_request('POST', ['user' => 'owner-1', 'reason' => 'x']))->getStatusCode())->toBe(403);

    AdminSecurityPolicy::update(['impersonation' => ['enabled' => true, 'max_minutes' => 60]]);
    expect(fn () => $controller->store(moderation_admin_request('POST', ['user' => 'owner-1'])))->toThrow(ValidationException::class)
        ->and(fn () => $controller->store(moderation_admin_request('POST', ['user' => 'owner-1', 'reason' => 'x', 'minutes' => 90])))->toThrow(ValidationException::class)
        ->and($controller->store(moderation_admin_request('POST', ['user' => 'admin-1', 'reason' => 'x']))->getStatusCode())->toBe(422)
        ->and($controller->store(moderation_admin_request('POST', ['user' => 'admin-2', 'reason' => 'x']))->getStatusCode())->toBe(422)
        ->and($controller->store(moderation_admin_request('POST', ['user' => 'nobody', 'reason' => 'x']))->getStatusCode())->toBe(404)
        ->and($controller->store(moderation_admin_request('POST', ['user' => 'owner-1', 'reason' => 'x', 'company' => 'company-beta']))->getStatusCode())->toBe(422);

    User::where('uuid', 'owner-1')->update(['status' => 'suspended']);
    expect($controller->store(moderation_admin_request('POST', ['user' => 'owner-1', 'reason' => 'x']))->getStatusCode())->toBe(422);
});

test('an impersonation is logged, time-limited, read-only and ends with its token', function () {
    moderation_fixture();
    $controller = new AdminImpersonationController();

    $started = $controller->store(moderation_admin_request('POST', ['user' => 'user_owner1', 'reason' => 'Ticket 77', 'minutes' => 20]))->getData(true);
    $record  = AdminImpersonation::first();
    $token   = PersonalAccessToken::find($record->token_id);

    expect($started['impersonation'])->toMatchArray([
        'id'           => $record->public_id,
        'admin'        => ['uuid' => 'admin-1', 'name' => 'Olive Admin'],
        'user'         => ['uuid' => 'owner-1', 'name' => 'Acme Owner'],
        'company_name' => 'Acme',
        'reason'       => 'Ticket 77',
        'started_at'   => '2026-12-17T10:00:00+00:00',
        'expires_at'   => '2026-12-17T10:20:00+00:00',
    ])
        ->and($started['token'])->toBeString()
        ->and($token->name)->toBe('impersonation:' . $record->uuid)
        ->and($token->expires_at->toIso8601String())->toBe('2026-12-17T10:20:00+00:00')
        ->and($started['audit_log'])->toMatchArray(['action' => 'impersonation.started', 'subject_uuid' => 'owner-1', 'reason' => 'Ticket 77'])
        ->and($started['audit_log']['meta'])->toMatchArray(['impersonation_uuid' => $record->uuid, 'confirmed' => true, 'notify_user' => true])
        // the default policy notifies the user
        ->and(moderation_notifier()->to('owner-1')[0]->kind)->toBe('impersonation_started');

    // The banner: the impersonation token and the admin's own token both see it.
    $current = $controller->current(moderation_token_request($started['token']))->getData(true);
    $asAdmin = $controller->current(moderation_request('GET', [], moderation_user('admin-1')))->getData(true);
    expect($current['impersonation']['uuid'])->toBe($record->uuid)
        ->and($asAdmin['impersonation']['uuid'])->toBe($record->uuid)
        ->and($controller->current(moderation_request('GET', [], moderation_user('member-1')))->getData(true))->toBe(['impersonation' => null]);

    // Requests with the token are tagged and cannot change the account.
    $tagged  = moderation_token_request($started['token'], 'GET', '/int/v1/users/me');
    $through = (new GuardImpersonation())->handle($tagged, fn ($request) => response()->json(['tag' => $request->attributes->get(AdminAudit::IMPERSONATION_ATTRIBUTE)]));
    $denied  = (new GuardImpersonation())->handle(moderation_token_request($started['token'], 'POST', '/int/v1/users/change-password'), fn () => response()->json(['ok' => true]));
    $allowed = (new GuardImpersonation())->handle(moderation_token_request($started['token'], 'POST', '/int/v1/orders'), fn () => response()->json(['ok' => true]));

    expect($through->getData(true))->toBe(['tag' => $record->uuid])
        ->and($denied->getStatusCode())->toBe(403)
        ->and($denied->getData(true)['code'])->toBe('impersonation_read_only')
        ->and($allowed->getData(true))->toBe(['ok' => true])
        ->and(AdminImpersonations::isAccountChange(Request::create('/int/v1/users/two-fa/authenticator/setup', 'POST')))->toBeTrue()
        ->and(AdminImpersonations::isAccountChange(Request::create('/int/v1/users/user_1', 'DELETE')))->toBeTrue()
        ->and(AdminImpersonations::isAccountChange(Request::create('/int/v1/users/change-password', 'GET')))->toBeFalse();

    // Ending it with its own token deletes the token and logs the end under the admin.
    $ended = $controller->destroy(moderation_token_request($started['token'], 'DELETE'))->getData(true);
    expect($ended['impersonation']['ended_at'])->toBe('2026-12-17T10:00:00+00:00')
        ->and($ended['audit_log'])->toMatchArray(['action' => 'impersonation.ended', 'admin_uuid' => 'admin-1', 'subject_uuid' => 'owner-1'])
        ->and($ended['audit_log']['meta']['impersonation_uuid'])->toBe($record->uuid)
        ->and(PersonalAccessToken::find($record->token_id))->toBeNull()
        ->and($controller->destroy(moderation_request('DELETE', [], moderation_user('admin-1')))->getStatusCode())->toBe(404);
});

test('an expired impersonation token answers 401 and is closed; the sweep closes the rest', function () {
    moderation_fixture();
    $controller = new AdminImpersonationController();
    AdminSecurityPolicy::update(['impersonation' => ['notify_user' => false, 'reason_required' => false]]);

    $first  = $controller->store(moderation_admin_request('POST', ['user' => 'owner-1']))->getData(true);
    $second = $controller->store(moderation_request('POST', ['user' => 'member-1', 'minutes' => 15], moderation_user('admin-2'), true))->getData(true);
    expect(moderation_notifier()->sent)->toBe([]);

    Carbon::setTestNow(Carbon::parse('2026-12-17 11:00:00', 'UTC'));
    $request  = moderation_token_request($first['token'], 'GET', '/int/v1/users/me');
    $response = (new GuardImpersonation())->handle($request, fn () => response()->json(['ok' => true]));

    expect($response->getStatusCode())->toBe(401)
        ->and($response->getData(true)['code'])->toBe('impersonation_ended')
        ->and(AdminImpersonation::where('uuid', $first['impersonation']['uuid'])->value('end_reason'))->toBe('expired')
        ->and($controller->current(moderation_request('GET', [], moderation_user('admin-1')))->getData(true))->toBe(['impersonation' => null]);

    $command = new ExpireAdminAccess();
    $command->setLaravel(app());
    $command->run(new Symfony\Component\Console\Input\ArrayInput([]), new Symfony\Component\Console\Output\BufferedOutput());

    expect(AdminImpersonation::where('uuid', $second['impersonation']['uuid'])->value('end_reason'))->toBe('expired')
        ->and(AdminAuditLog::where('action', 'impersonation.expired')->count())->toBe(2);
});

test('a new impersonation by the same admin ends the last one', function () {
    moderation_fixture();
    $controller = new AdminImpersonationController();

    $first  = $controller->store(moderation_admin_request('POST', ['user' => 'owner-1', 'reason' => 'One']))->getData(true);
    $second = $controller->store(moderation_admin_request('POST', ['user' => 'member-1', 'reason' => 'Two']))->getData(true);

    expect(AdminImpersonation::where('uuid', $first['impersonation']['uuid'])->value('end_reason'))->toBe('replaced')
        ->and(PersonalAccessToken::findToken($first['token']))->toBeNull()
        ->and(AdminImpersonations::activeFor(moderation_user('admin-1'))->uuid)->toBe($second['impersonation']['uuid'])
        ->and($controller->store(moderation_token_request($second['token'], 'POST', '/int/v1/admin/impersonations'))->getStatusCode())->toBe(422);
});

// ---------------------------------------------------------------------------------------------
// Scheduled commands
// ---------------------------------------------------------------------------------------------

class SystemAdminModerationPurgeProbe extends PurgeArchivedOrganizations
{
    public array $backedUp = [];
    public array $purged   = [];

    protected function backupCompany(Company $company): ?string
    {
        $this->backedUp[] = $company->uuid;

        return 'local:backups/companies/' . $company->uuid . '/dump.sql';
    }

    protected function purgeCompany(Company $company): array
    {
        $this->purged[] = $company->uuid;
        Company::where('uuid', $company->uuid)->delete();

        return ['tables' => ['companies' => 1], 'total' => 1];
    }
}

function moderation_run_command(Illuminate\Console\Command $command, array $input = []): string
{
    $command->setLaravel(app());
    $output = new Symfony\Component\Console\Output\BufferedOutput();
    $command->run(new Symfony\Component\Console\Input\ArrayInput($input), $output);

    return $output->fetch();
}

test('the archive purge warns owners 7 days before and backs up then deletes organizations past purge_at', function () {
    $capsule = moderation_fixture();
    $db      = $capsule->getConnection('mysql');
    $db->table('companies')->where('uuid', 'company-old')->update(['archived_at' => '2026-11-17 10:00:00', 'purge_at' => '2026-12-17 09:00:00']);
    $db->table('companies')->where('uuid', 'company-beta')->update(['status' => 'archived', 'archived_at' => '2026-11-25 10:00:00', 'purge_at' => '2026-12-21 10:00:00', 'options' => json_encode([PurgeArchivedOrganizations::EMAIL_OWNER_OPTION => true])]);

    $dry = new SystemAdminModerationPurgeProbe();
    expect(moderation_run_command($dry, ['--dry-run' => true]))->toContain('[DRY RUN] Would back up and delete Oldco')
        ->and($dry->purged)->toBe([]);

    $probe  = new SystemAdminModerationPurgeProbe();
    $output = moderation_run_command($probe, ['--force' => true]);

    expect($output)->toContain('Warned 1, deleted 1')
        ->and($probe->backedUp)->toBe(['company-old'])
        ->and($probe->purged)->toBe(['company-old'])
        ->and(moderation_notifier()->to('owner-2')[0]->kind)->toBe('organization_purge_warning')
        ->and(moderation_company('company-beta')->getOption(PurgeArchivedOrganizations::WARNED_OPTION))->toBe('2026-12-17T10:00:00+00:00');

    $log = AdminAuditLog::where('action', 'organization.purged')->first();
    expect($log->subject_uuid)->toBe('company-old')
        ->and($log->admin_uuid)->toBeNull()
        ->and($log->meta)->toMatchArray(['backup' => 'local:backups/companies/company-old/dump.sql', 'rows_deleted' => 1, 'scheduled' => true]);

    // Warned once only.
    moderation_run_command(new SystemAdminModerationPurgeProbe(), ['--force' => true]);
    expect(moderation_notifier()->to('owner-2'))->toHaveCount(1);
});

test('expired admin grants are revoked but the last admin is kept', function () {
    moderation_fixture();
    $owner = moderation_user('owner-1');
    AdminUsers::grantAdmin($owner, moderation_user('admin-1'), Carbon::parse('2026-12-17 09:00:00'));
    $admin2 = moderation_user('admin-2');
    $admin2->setMeta(AdminUsers::META_EXPIRES_AT, '2026-12-18T00:00:00Z')->save();

    $output = moderation_run_command(new ExpireAdminAccess());

    expect($output)->toContain('Revoked 1 expired admin grant(s)')
        ->and(moderation_user('owner-1')->type)->toBe('user')
        ->and(moderation_user('admin-2')->type)->toBe('admin')
        ->and(AdminAuditLog::where('action', 'user.admin_expired')->value('subject_uuid'))->toBe('owner-1');

    User::where('uuid', 'admin-2')->update(['type' => 'user']);
    $solo = moderation_user('admin-1');
    $solo->setMeta(AdminUsers::META_EXPIRES_AT, '2026-12-01T00:00:00Z')->save();

    expect(moderation_run_command(new ExpireAdminAccess()))->toContain('the only system admin')
        ->and(moderation_user('admin-1')->type)->toBe('admin');
});

// ---------------------------------------------------------------------------------------------
// Edge cases: unknown records, refusals and failures that never undo the admin's change
// ---------------------------------------------------------------------------------------------

class SystemAdminModerationFailingNotifier implements Illuminate\Contracts\Notifications\Dispatcher
{
    public function send($notifiables, $notification): void
    {
        throw new RuntimeException('Mail server down');
    }

    public function sendNow($notifiables, $notification, ?array $channels = null): void
    {
        $this->send($notifiables, $notification);
    }
}

class SystemAdminModerationSmsFake
{
    public array $sent = [];

    public function __construct(public mixed $result = ['success' => true])
    {
    }

    public function send(string $to, string $message, array $options = []): mixed
    {
        $this->sent[] = [$to, $message, $options];

        return $this->result;
    }
}

/**
 * A cache store that is down: every call throws.
 */
class SystemAdminModerationBrokenCache
{
    public function __call(string $method, array $arguments): mixed
    {
        throw new RuntimeException('Cache down');
    }
}

function moderation_fail_notifications(): void
{
    app()->instance(Illuminate\Contracts\Notifications\Dispatcher::class, new SystemAdminModerationFailingNotifier());
}

function moderation_break_cache(): void
{
    app()->instance('cache', new SystemAdminModerationBrokenCache());
    Facade::clearResolvedInstance('cache');
}

function moderation_drop(string $table): void
{
    app('db')->connection('mysql')->getSchemaBuilder()->drop($table);
}

test('every user action answers 404 for a user that does not exist', function () {
    moderation_fixture();
    $controller = new AdminUserController();
    $actions    = ['sessions', 'revokeSessions', 'suspend', 'unsuspend', 'resetTwoFa', 'grantAdmin', 'revokeAdmin', 'resetPassword', 'verify', 'activity', 'addOrganization'];

    foreach ($actions as $action) {
        $response = $controller->{$action}(moderation_admin_request('POST', ['reason' => 'x']), 'user_nobody');

        expect($response->getStatusCode())->toBe(404)
            ->and($response->getData(true)['errors'])->toBe(['User not found.']);
    }

    expect(AdminAuditLog::count())->toBe(0);
});

test('suspending and unsuspending refuse what is already done and organizations the user is not in', function () {
    moderation_fixture();
    $controller = new AdminUserController();
    $error      = fn ($response) => [$response->getStatusCode(), $response->getData(true)['errors'][0]];

    User::where('uuid', 'owner-1')->update(['status' => 'suspended']);
    expect($error($controller->suspend(moderation_admin_request('POST', ['scope' => 'account', 'reason' => 'x']), 'owner-1')))->toBe([422, 'This account is already suspended.'])
        ->and($error($controller->unsuspend(moderation_admin_request('POST', []), 'member-1')))->toBe([422, 'This account is not suspended.']);

    // Membership scope: an unknown organization, then twice the same change.
    expect($error($controller->suspend(moderation_admin_request('POST', ['scope' => 'membership', 'company' => 'company_nope', 'reason' => 'x']), 'member-1')))->toBe([404, 'Organization not found.'])
        ->and($error($controller->unsuspend(moderation_admin_request('POST', ['scope' => 'membership', 'company' => 'company_nope']), 'member-1')))->toBe([404, 'Organization not found.'])
        ->and($error($controller->unsuspend(moderation_admin_request('POST', ['scope' => 'membership', 'company' => 'company-beta']), 'member-1')))->toBe([422, 'This membership is not suspended.']);

    $controller->suspend(moderation_admin_request('POST', ['scope' => 'membership', 'company' => 'company-beta', 'reason' => 'Left', 'sign_out' => false]), 'member-1');
    expect($error($controller->suspend(moderation_admin_request('POST', ['scope' => 'membership', 'company' => 'company-beta', 'reason' => 'Again']), 'member-1')))->toBe([422, 'This membership is already suspended.'])
        ->and(AdminAuditLog::where('action', 'user.suspended')->count())->toBe(1);
});

test('admin grants refuse suspended accounts and revoking refuses users who are not admins', function () {
    moderation_fixture();
    $controller = new AdminUserController();

    User::where('uuid', 'owner-1')->update(['status' => 'suspended']);
    $grant  = $controller->grantAdmin(moderation_admin_request('POST', ['reason' => 'x']), 'owner-1');
    $revoke = $controller->revokeAdmin(moderation_admin_request('POST', ['reason' => 'x']), 'member-1');

    expect($grant->getStatusCode())->toBe(422)
        ->and($grant->getData(true)['errors'])->toBe(['Unsuspend this account first.'])
        ->and($revoke->getStatusCode())->toBe(422)
        ->and($revoke->getData(true)['errors'])->toBe(['This user is not a system admin.'])
        ->and(moderation_user('owner-1')->type)->toBe('user');
});

test('a reset link needs an email address and is withdrawn when it cannot be sent', function () {
    moderation_fixture();
    $controller = new AdminUserController();

    User::where('uuid', 'owner-2')->update(['email' => null]);
    $noEmail = $controller->resetPassword(moderation_admin_request('POST', ['mode' => 'link']), 'owner-2');

    moderation_fail_notifications();
    $failed = $controller->resetPassword(moderation_admin_request('POST', ['mode' => 'link']), 'owner-1');

    expect($noEmail->getStatusCode())->toBe(422)
        ->and($noEmail->getData(true)['errors'])->toBe(['This user has no email address to send a link to.'])
        ->and($failed->getStatusCode())->toBeGreaterThanOrEqual(400)
        ->and($failed->getData(true)['errors'])->toBe(['Unable to send the password reset link: Mail server down'])
        ->and(Fleetbase\Models\VerificationCode::where('subject_uuid', 'owner-1')->where('for', 'password_reset')->count())->toBe(0)
        ->and(AdminAuditLog::count())->toBe(0);
});

test('verifying a phone texts a link, and a refused or failed send leaves no code behind', function () {
    moderation_fixture();
    $controller = new AdminUserController();

    $sms = new SystemAdminModerationSmsFake(['success' => false, 'error' => 'Number is blocked']);
    app()->instance(Fleetbase\Services\SmsService::class, $sms);
    $refused = $controller->verify(moderation_admin_request('POST', ['channel' => 'phone', 'mode' => 'send']), 'member-1');

    expect($refused->getData(true)['errors'])->toBe(['Unable to send the verification request: Number is blocked'])
        ->and($sms->sent[0][0])->toBe('+6591230002')
        ->and($sms->sent[0][1])->toStartWith('Verify your Fleetbase phone number: ')
        ->and($sms->sent[0][2])->toBe(['purpose' => 'admin_user_verification'])
        ->and(Fleetbase\Models\VerificationCode::where('subject_uuid', 'member-1')->count())->toBe(0);

    $sms->result = ['success' => false];
    expect($controller->verify(moderation_admin_request('POST', ['channel' => 'phone', 'mode' => 'send']), 'member-1')->getData(true)['errors'])
        ->toBe(['Unable to send the verification request: The SMS provider refused the message.']);

    $sms->result = ['success' => true];
    $sent        = $controller->verify(moderation_admin_request('POST', ['channel' => 'phone', 'mode' => 'send']), 'member-1')->getData(true);

    expect($sent['audit_log'])->toMatchArray(['action' => 'user.verification_sent'])
        ->and($sent['audit_log']['meta'])->toMatchArray(['channel' => 'phone', 'mode' => 'send'])
        ->and(Fleetbase\Models\VerificationCode::where('subject_uuid', 'member-1')->where('for', 'phone_verification')->count())->toBe(1);

    // An email that cannot be sent is reported the same way.
    User::where('uuid', 'owner-1')->update(['email_verified_at' => null]);
    moderation_fail_notifications();
    expect($controller->verify(moderation_admin_request('POST', ['channel' => 'email', 'mode' => 'send']), 'owner-1')->getData(true)['errors'])
        ->toBe(['Unable to send the verification request: Mail server down']);
});

test('adding a membership gives a user without an organization that one, and a failed add leaves nothing', function () {
    moderation_fixture();
    $controller = new AdminUserController();

    User::where('uuid', 'owner-2')->update(['company_uuid' => null]);
    $added = $controller->addOrganization(moderation_request('POST', ['company' => 'company_new'], moderation_user('admin-1')), 'owner-2')->getData(true);

    expect($added['user']['company_uuid'] ?? moderation_user('owner-2')->company_uuid)->toBe('company-new')
        ->and(moderation_user('owner-2')->company_uuid)->toBe('company-new');

    // A role that cannot be assigned: the membership row the add created is removed again.
    $failed = $controller->addOrganization(moderation_request('POST', ['company' => 'company_new', 'role' => 'No Such Role'], moderation_user('admin-1')), 'owner-1');

    expect($failed->getStatusCode())->toBe(422)
        ->and($failed->getData(true)['errors'][0])->toStartWith('Could not add the membership: ')
        ->and(Fleetbase\Models\CompanyUser::where(['company_uuid' => 'company-new', 'user_uuid' => 'owner-1'])->exists())->toBeFalse()
        ->and(AdminAuditLog::where('action', 'membership.added')->count())->toBe(1);
});

test('a user reading their own sessions sees which one is current', function () {
    moderation_fixture();
    $controller = new AdminUserController();

    $own    = $controller->sessions(moderation_token_request('owner-console', 'GET', '/int/v1/admin/users/owner-1/sessions'), 'owner-1')->getData(true)['sessions'];
    $plain  = $controller->sessions(moderation_request('GET', [], moderation_user('owner-1')), 'owner-1')->getData(true)['sessions'];
    $sorted = fn ($sessions) => array_column($sessions, 'current', 'id');

    expect($sorted($own))->toBe(['token_1' => true])
        ->and($sorted($plain))->toBe(['token_1' => false]);
});

test('every organization action answers 404 for an organization that does not exist', function () {
    moderation_fixture();
    $controller = new AdminOrganizationController();
    $actions    = ['impact', 'suspend', 'unsuspend', 'archive', 'restore', 'cancelDeletion', 'update', 'limits', 'updateLimits'];

    foreach ($actions as $action) {
        $response = $controller->{$action}(moderation_admin_request('POST', ['reason' => 'x']), 'company_nope');

        expect($response->getStatusCode())->toBe(404)
            ->and($response->getData(true)['errors'])->toBe(['Organization not found.']);
    }
});

test('accounts that cannot hold a console session cannot be impersonated', function () {
    moderation_fixture();
    User::where('uuid', 'customer-1')->update(['type' => 'contact']);

    $response = (new AdminImpersonationController())->store(moderation_admin_request('POST', ['user' => 'customer-1', 'reason' => 'Ticket 9']));

    expect($response->getStatusCode())->toBe(403)
        ->and($response->getData(true)['code'])->toBe('console_access_not_allowed')
        ->and(AdminImpersonation::count())->toBe(0);
});

test('the impersonation guard passes ordinary requests straight through', function () {
    moderation_fixture();

    $response = (new GuardImpersonation())->handle(moderation_request('POST', [], moderation_user('owner-1'), false, '/int/v1/users/change-password'), fn ($request) => response()->json(['tag' => $request->attributes->get(AdminAudit::IMPERSONATION_ATTRIBUTE)]));

    expect($response->getData(true))->toBe(['tag' => null]);
});

test('ending an impersonation twice does nothing, and a lost token table does not stop the end', function () {
    moderation_fixture();
    $started = (new AdminImpersonationController())->store(moderation_admin_request('POST', ['user' => 'owner-1', 'reason' => 'Ticket 5']))->getData(true);
    $record  = AdminImpersonation::first();

    moderation_drop('personal_access_tokens');
    $log = AdminImpersonations::end($record, 'ended', moderation_user('admin-1'));

    expect($log->action)->toBe('impersonation.ended')
        ->and($log->subject_name)->toBe('Acme Owner')
        ->and(AdminImpersonation::first()->end_reason)->toBe('ended')
        ->and(AdminImpersonations::end($record->refresh()))->toBeNull()
        ->and(AdminAuditLog::where('action', 'like', 'impersonation.%')->count())->toBe(2)
        ->and($started['impersonation']['uuid'])->toBe($record->uuid);
});

test('impersonation lookups answer null when the impersonations table is missing', function () {
    moderation_fixture();
    $user = moderation_user('owner-1');
    $user->withAccessToken(new PersonalAccessToken(['name' => AdminImpersonation::TOKEN_PREFIX . 'imp-1']));
    $request = moderation_request('GET', [], $user);

    moderation_drop('admin_impersonations');

    expect(AdminImpersonations::forRequest($request))->toBeNull()
        ->and(AdminImpersonations::activeFor(moderation_user('admin-1')))->toBeNull();
});

test('the impersonation notice falls back to the product name when config cannot be read', function () {
    moderation_fixture();
    $appName = new ReflectionMethod(AdminImpersonations::class, 'appName');
    $config  = app('config');

    expect($appName->invoke(null))->toBe('Fleetbase');

    app()->instance('config', new class {
        public function get(...$arguments): mixed
        {
            throw new RuntimeException('Config is not loaded');
        }
    });

    try {
        expect($appName->invoke(null))->toBe('Fleetbase');
    } finally {
        app()->instance('config', $config);
    }
});

test('users narrow to contacts, find nothing for a blank id, and end only the devices named', function () {
    moderation_fixture();
    $contacts = fn () => AdminUsers::applyRole(User::query(), 'contact')->pluck('uuid')->all();

    expect($contacts())->toBe([]);
    User::where('uuid', 'customer-1')->update(['type' => 'contact']);

    $member  = moderation_user('member-1');
    $revoked = AdminUsers::revokeSessions($member, [42, 'device_device-1', 'other_1']);

    expect($contacts())->toBe(['customer-1'])
        ->and(AdminUsers::find(null))->toBeNull()
        ->and(AdminUsers::find(''))->toBeNull()
        ->and($revoked)->toBe(['tokens' => 0, 'devices' => 1])
        ->and(app('db')->table('user_devices')->where('uuid', 'device-1')->value('status'))->toBe('signed_out')
        ->and(moderation_tokens('member-1'))->toBe(['member-1', 'Zapier']);
});

test('activity reads security events, and only admin actions when the activity table is missing', function () {
    $capsule = moderation_fixture();
    $capsule->getConnection('mysql')->table('activity_log')->insert([
        ['log_name' => 'auth', 'description' => 'Signed in', 'subject_type' => User::class, 'subject_id' => 'owner-1', 'causer_type' => null, 'causer_id' => null, 'event' => 'signed_in', 'properties' => '[]', 'created_at' => '2026-12-15 09:00:00', 'updated_at' => '2026-12-15 09:00:00'],
        ['log_name' => 'auth', 'description' => '2FA turned on', 'subject_type' => User::class, 'subject_id' => 'owner-1', 'causer_type' => null, 'causer_id' => null, 'event' => null, 'properties' => '[]', 'created_at' => '2026-12-16 09:00:00', 'updated_at' => '2026-12-16 09:00:00'],
    ]);
    moderation_request('POST', [], moderation_user('admin-1'));
    AdminAudit::record('user.suspended', ['subject' => moderation_user('owner-1'), 'reason' => 'Fraud']);
    $owner = moderation_user('owner-1');

    $security = AdminUsers::activity($owner, 'security', 1, 25);
    expect(array_column($security['events'], 'title'))->toBe(['2FA turned on']);

    moderation_drop('activity_log');
    $all = AdminUsers::activity($owner, 'all', 1, 25);

    expect(array_column($all['events'], 'type'))->toBe(['admin'])
        ->and($all['meta']['total'])->toBe(1);
});

test('an organization is restricted by its own status or a uuid lookup, and a down cache falls back to the database', function () {
    moderation_fixture();

    expect(AdminOrganizations::isRestricted(moderation_company('company-beta')))->toBeTrue()
        ->and(AdminOrganizations::isRestricted(moderation_company('company-acme')))->toBeFalse()
        ->and(AdminOrganizations::isRestricted(null))->toBeFalse()
        ->and(AdminOrganizations::isRestricted(''))->toBeFalse()
        ->and(AdminOrganizations::isRestricted('company-old'))->toBeTrue();

    moderation_break_cache();
    AdminOrganizations::forgetRestricted('company-beta');

    expect(AdminOrganizations::isRestricted('company-beta'))->toBeTrue()
        ->and(AdminOrganizations::isRestricted('company-acme'))->toBeFalse();

    // Neither the cache nor the database answers: the organization is not restricted.
    config(['fleetbase.connection.db' => 'nowhere']);
    expect(AdminOrganizations::isRestricted('company-beta'))->toBeFalse();
});

test('an archived organization near its purge date needs a look', function () {
    moderation_fixture();
    Company::where('uuid', 'company-old')->update(['purge_at' => '2026-12-20 10:00:00']);
    $soon = AdminOrganizations::attention(moderation_company('company-old'));

    Company::where('uuid', 'company-old')->update(['purge_at' => '2027-02-20 10:00:00']);

    expect($soon)->toBe([['key' => 'purge_soon', 'title' => 'Data is deleted within 7 days']])
        ->and(AdminOrganizations::attention(moderation_company('company-old')))->toBe([]);
});

test('an SMS limit keeps the overrides of other organizations, and a down cache does not stop an API limit', function () {
    moderation_fixture();
    $stored              = SmsPolicy::stored();
    $stored['overrides'] = [['company_uuid' => 'company-beta', 'unlimited' => false, 'per_minute' => null, 'per_hour' => null, 'per_day' => 5, 'allowed_countries' => [], 'note' => 'Trial']];
    SmsPolicy::store($stored);

    AdminOrganizations::updateLimits(moderation_company('company-acme'), ['sms_per_day' => 50]);

    expect(SmsPolicy::overrideFor('company-beta')['per_day'])->toBe(5)
        ->and(SmsPolicy::overrideFor('company-acme')['per_day'])->toBe(50);

    moderation_break_cache();
    AdminOrganizations::updateLimits(moderation_company('company-acme'), ['api_requests_per_minute' => 300]);

    $overrides = Setting::where('key', 'system.' . Fleetbase\Support\ApiRateLimits::SETTING_KEY)->value('value')['overrides'];
    expect($overrides)->toBe([['company_uuid' => 'company-acme', 'unlimited' => false, 'max_attempts' => 300, 'note' => AdminOrganizations::OVERRIDE_NOTE]]);
});

test('organization reads answer empty values when their tables are missing', function () {
    moderation_fixture();
    $acme = moderation_company('company-acme');

    expect(AdminOrganizations::sessionCount([]))->toBe(0)
        ->and(AdminOrganizations::countWhere('files', 'company-acme', fn ($query) => $query->where('files.no_such_column', 1)))->toBeNull()
        ->and((new ReflectionMethod(AdminOrganizations::class, 'sumWhere'))->invoke(null, 'files', 'files.no_such_column', 'company-acme'))->toBeNull()
        ->and((new ReflectionMethod(AdminOrganizations::class, 'staffCount'))->invoke(null, moderation_company('company-new')))->toBe(0)
        ->and(AdminOrganizations::date('not a date at all'))->toBeNull()
        ->and(AdminOrganizations::find(null))->toBeNull();

    moderation_drop('personal_access_tokens');
    moderation_drop('company_users');
    moderation_drop('settings');

    expect(AdminOrganizations::sessionCount(['owner-1']))->toBe(0)
        ->and(AdminOrganizations::memberUuids($acme))->toBe([])
        ->and(AdminOrganizations::storedLimits($acme))->toBe([])
        ->and(AdminOrganizations::twoFaEnforced($acme))->toBeFalse();

    // Without a connection at all, an optional table reads as not installed.
    EloquentModel::unsetConnectionResolver();
    expect(AdminOrganizations::countWhere('files', 'company-acme'))->toBeNull();
});

test('admin notices go only to users with an email, and a failed send is logged, not thrown', function () {
    moderation_fixture();
    $owner = moderation_user('owner-1');

    expect(Fleetbase\Support\AdminNotices::send(null, 'x', 'Subject'))->toBeFalse()
        ->and(Fleetbase\Support\AdminNotices::send(new User(['email' => '']), 'x', 'Subject'))->toBeFalse()
        ->and(Fleetbase\Support\AdminNotices::send($owner, 'org_suspended', 'Suspended', ['Line']))->toBeTrue()
        ->and(moderation_notifier()->to('owner-1')[0])->toBeInstanceOf(AdminActionNotice::class);

    moderation_fail_notifications();

    expect(Fleetbase\Support\AdminNotices::send($owner, 'org_suspended', 'Suspended'))->toBeFalse()
        ->and(collect(app('log')->entries)->last())->toBe(['warning', 'Admin notice could not be sent.', ['kind' => 'org_suspended', 'user' => 'owner-1', 'error' => 'Mail server down']]);
});

test('a failed admin notice is reported even when the log cannot be written', function () {
    moderation_fixture();
    moderation_fail_notifications();
    app()->instance('log', new class {
        public function warning(string $message, array $context = []): void
        {
            throw new RuntimeException('Log disk full');
        }
    });
    Facade::clearResolvedInstance('log');

    expect(Fleetbase\Support\AdminNotices::send(moderation_user('owner-1'), 'org_suspended', 'Suspended'))->toBeFalse();
});

test('admin notices build a console URL, or none when the console host cannot be read', function () {
    moderation_fixture();

    expect(Fleetbase\Support\AdminNotices::consoleUrl('admin/organizations'))->toContain('console.fleetbase.test/admin/organizations');

    config(['fleetbase.console.host' => ['not', 'a', 'host']]);
    expect(Fleetbase\Support\AdminNotices::consoleUrl('admin'))->toBeNull();
});

test('the admin action notice is a mail with a greeting, its lines and an optional button', function () {
    $owner  = new User(['name' => 'Acme Owner']);
    $notice = new AdminActionNotice('org_suspended', 'Acme is suspended', ['Reason: chargebacks', 'Contact support.'], 'Open console', 'https://console.fleetbase.test');
    $mail   = $notice->toMail($owner);
    $plain  = (new AdminActionNotice('admin_granted', 'You are an admin', ['Welcome.'], 'Open console'))->toMail(new User());

    expect($notice->via($owner))->toBe(['mail'])
        ->and($mail->subject)->toBe('Acme is suspended')
        ->and($mail->greeting)->toBe('Hello, Acme Owner,')
        ->and($mail->introLines)->toBe(['Reason: chargebacks', 'Contact support.'])
        ->and($mail->actionText)->toBe('Open console')
        ->and($mail->actionUrl)->toBe('https://console.fleetbase.test')
        ->and($plain->greeting)->toBe('Hello,')
        ->and($plain->actionText)->toBeNull()
        ->and($notice->toArray($owner))->toBe(['kind' => 'org_suspended', 'subject' => 'Acme is suspended', 'lines' => ['Reason: chargebacks', 'Contact support.']]);
});
