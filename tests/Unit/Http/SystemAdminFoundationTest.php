<?php

use Fleetbase\Http\Controllers\Internal\v1\AdminAuditLogController;
use Fleetbase\Http\Controllers\Internal\v1\AdminCapabilityController;
use Fleetbase\Http\Controllers\Internal\v1\AdminConfirmController;
use Fleetbase\Http\Controllers\Internal\v1\AdminRetentionController;
use Fleetbase\Http\Controllers\Internal\v1\AdminSecurityPolicyController;
use Fleetbase\Http\Middleware\AdminGuard;
use Fleetbase\Http\Middleware\EnforceAdminTwoFa;
use Fleetbase\Http\Middleware\RequireAdminConfirmation;
use Fleetbase\Models\AdminAuditLog;
use Fleetbase\Models\Setting;
use Fleetbase\Models\User;
use Fleetbase\Support\AdminAudit;
use Fleetbase\Support\AdminCapabilities;
use Fleetbase\Support\AdminConfirmation;
use Fleetbase\Support\AdminRetention;
use Fleetbase\Support\AdminSecurityPolicy;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as ValidationFactory;
use PragmaRX\Google2FA\Google2FA;

class SystemAdminMailerFake
{
    public array $sent = [];

    public function to(mixed $recipient): self
    {
        return $this;
    }

    public function send(mixed $mail): void
    {
        $this->sent[] = $mail;
    }
}

function system_admin_fixture(): Capsule
{
    EloquentModel::clearBootedModels();
    Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'UTC'));

    $connection = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];

    $container = bind_test_container([
        'app.name'                   => 'Fleetbase',
        'app.key'                    => 'test-app-key',
        'database.default'           => 'mysql',
        'database.connections.mysql' => $connection,
        'fleetbase.connection.db'    => 'mysql',
    ]);
    $container->instance('cache', new CacheRepository(new ArrayStore()));
    $container->instance('mail.manager', new SystemAdminMailerFake());
    $container->instance('responsecache', new class {
        public function clear(): void
        {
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
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable();
        $table->string('name')->nullable();
        $table->text('options')->nullable();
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
        $table->text('meta')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    $schema->create('verification_codes', function ($table) {
        $table->string('uuid')->primary();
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

    // The package migration itself.
    (require __DIR__ . '/../../../migrations/2026_12_17_000001_create_admin_audit_logs_table.php')->up();

    $now = '2026-12-01 10:00:00';
    $capsule->getConnection('mysql')->table('companies')->insert([
        ['uuid' => 'company-acme', 'public_id' => 'company_acme', 'name' => 'Acme', 'created_at' => $now, 'updated_at' => $now],
    ]);
    $capsule->getConnection('mysql')->table('users')->insert([
        ['uuid' => 'admin-1', 'public_id' => 'user_admin1', 'company_uuid' => 'company-acme', 'name' => 'Olive Admin', 'email' => 'olive@x.test', 'phone' => '+6591234567', 'type' => 'admin', 'meta' => null, 'created_at' => $now, 'updated_at' => $now],
        ['uuid' => 'admin-2', 'public_id' => 'user_admin2', 'company_uuid' => 'company-acme', 'name' => 'Second Admin', 'email' => 'second@x.test', 'phone' => null, 'type' => 'admin', 'meta' => null, 'created_at' => $now, 'updated_at' => $now],
        ['uuid' => 'user-1', 'public_id' => 'user_user1', 'company_uuid' => 'company-acme', 'name' => 'Regular User', 'email' => 'user@x.test', 'phone' => null, 'type' => 'user', 'meta' => null, 'created_at' => $now, 'updated_at' => $now],
    ]);

    $validation = new ValidationFactory(new Translator(new ArrayLoader(), 'en'));
    Request::macro('validate', function (array $rules) use ($validation) {
        return $validation->make($this->all(), $rules)->validate();
    });

    AdminCapabilities::flush();
    AdminRetention::flush();

    return $capsule;
}

function system_admin_user(string $uuid): User
{
    return User::where('uuid', $uuid)->firstOrFail();
}

function system_admin_request(string $method = 'GET', array $input = [], ?User $user = null, array $headers = []): Request
{
    $request = Request::create('/int/v1/admin', $method, $input, [], [], ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'Pest']);
    foreach ($headers as $name => $value) {
        $request->headers->set($name, $value);
    }
    $request->setUserResolver(fn () => $user);
    app()->instance('request', $request);

    return $request;
}

function system_admin_enable_authenticator(User $user): string
{
    $secret = (new Google2FA())->generateSecretKey();
    Setting::configure('user.' . $user->uuid . '.2fa', ['enabled' => true, 'method' => 'authenticator_app']);
    Setting::configure('user.' . $user->uuid . '.2fa_authenticator', ['secret' => Crypt::encryptString($secret), 'confirmed_at' => '2026-12-01T10:00:00Z', 'recovery_codes' => []]);

    return $secret;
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

test('capabilities lists the foundation keys and what later code registers', function () {
    system_admin_fixture();
    AdminCapabilities::register(['org_moderation', 'health']);
    AdminCapabilities::register('backup_restore', fn () => false);
    AdminCapabilities::register('jobs', fn () => throw new RuntimeException('down'));

    $payload = (new AdminCapabilityController())->index(system_admin_request())->getData(true);

    expect($payload['capabilities'])->toBe([
        'audit_log'       => true,
        'confirm'         => true,
        'health'          => true,
        'org_moderation'  => true,
        'retention'       => true,
        'security_policy' => true,
    ])->and(AdminCapabilities::has('backup_restore'))->toBeFalse();
});

test('admin guard answers 403 to anyone who is not a system admin', function () {
    system_admin_fixture();
    $next = fn () => response()->json(['ok' => true]);

    $denied  = (new AdminGuard())->handle(system_admin_request('GET', [], system_admin_user('user-1')), $next);
    $nobody  = (new AdminGuard())->handle(system_admin_request(), $next);
    $allowed = (new AdminGuard())->handle(system_admin_request('GET', [], system_admin_user('admin-1')), $next);

    expect($denied->getStatusCode())->toBe(403)
        ->and($denied->getData(true)['errors'])->toBe(['User is not authorized to access this resource.'])
        ->and($nobody->getStatusCode())->toBe(403)
        ->and($allowed->getData(true))->toBe(['ok' => true]);
});

test('audit record snapshots the admin, infers the group, masks secrets and reads the confirmation', function () {
    system_admin_fixture();
    $admin   = system_admin_user('admin-1');
    $request = system_admin_request('POST', [], $admin);
    $request->attributes->set(AdminAudit::CONFIRMED_ATTRIBUTE, true);

    $log = AdminAudit::record('organization.suspended', [
        'subject' => Fleetbase\Models\Company::where('uuid', 'company-acme')->first(),
        'reason'  => 'Chargebacks',
        'before'  => ['status' => 'active', 'smtp' => ['host' => 'mail.x.test', 'password' => 'old-pass']],
        'after'   => ['status' => 'suspended', 'smtp' => ['host' => 'mail.x.test', 'password' => 'new-pass'], 'api_key' => ''],
    ]);

    expect($log)->toBeInstanceOf(AdminAuditLog::class)
        ->and($log->public_id)->toStartWith('audit_')
        ->and($log->admin_uuid)->toBe('admin-1')
        ->and($log->admin_name)->toBe('Olive Admin')
        ->and($log->group)->toBe('people')
        ->and($log->subject_type)->toBe('organization')
        ->and($log->subject_uuid)->toBe('company-acme')
        ->and($log->subject_name)->toBe('Acme')
        ->and($log->company_uuid)->toBe('company-acme')
        ->and($log->before['smtp']['password'])->toBe(AdminAudit::MASK)
        ->and($log->after['smtp']['password'])->toBe(AdminAudit::MASK_CHANGED)
        ->and($log->after['api_key'])->toBe('')
        ->and($log->meta)->toMatchArray(['ip' => '203.0.113.9', 'user_agent' => 'Pest', 'confirmed' => true, 'impersonation_uuid' => null]);

    $stored = app('db')->table('admin_audit_logs')->first();
    expect($stored->before)->not->toContain('old-pass')
        ->and($stored->after)->not->toContain('new-pass');

    expect(AdminAudit::record('extension.installed', ['group' => 'nonsense'])->group)->toBe('extensions')
        ->and(AdminAudit::record('something.else')->group)->toBe('platform');
});

test('audit record never breaks the admin change when the table is missing', function () {
    system_admin_fixture();
    app('db')->connection('mysql')->getSchemaBuilder()->drop('admin_audit_logs');

    expect(AdminAudit::record('settings.mail.updated'))->toBeNull();
});

test('audit settings keeps only the settings that changed, with secrets masked', function () {
    system_admin_fixture();
    system_admin_request('POST', [], system_admin_user('admin-1'));
    Setting::configureSystem('mail.mailer', 'smtp');
    Setting::configureSystem('mail.mailers.smtp', ['host' => 'a.x.test', 'password' => 'secret-1']);

    $result = AdminAudit::settings('mail', ['system.mail.mailer', 'system.mail.mailers.smtp'], function () {
        Setting::configureSystem('mail.mailers.smtp', ['host' => 'b.x.test', 'password' => 'secret-2']);

        return 'saved';
    });

    $log = AdminAuditLog::first();
    expect($result)->toBe('saved')
        ->and($log->action)->toBe('settings.mail.updated')
        ->and($log->group)->toBe('platform')
        ->and($log->subject_type)->toBe('setting')
        ->and($log->before)->toBe(['system.mail.mailers.smtp' => ['host' => 'a.x.test', 'password' => AdminAudit::MASK]])
        ->and($log->after)->toBe(['system.mail.mailers.smtp' => ['host' => 'b.x.test', 'password' => AdminAudit::MASK_CHANGED]]);
});

test('audit logs list filters, paginates and returns the contract shape', function () {
    system_admin_fixture();
    $admin  = system_admin_user('admin-1');
    $second = system_admin_user('admin-2');
    system_admin_request('POST', [], $admin);

    Carbon::setTestNow('2026-12-10 09:00:00');
    AdminAudit::record('settings.mail.updated', ['reason' => 'new relay']);
    Carbon::setTestNow('2026-12-12 09:00:00');
    AdminAudit::record('organization.suspended', ['company' => 'company-acme', 'subject_type' => 'organization', 'subject_uuid' => 'company-acme', 'subject_name' => 'Acme']);
    Carbon::setTestNow('2026-12-14 09:00:00');
    AdminAudit::record('organization.restored', ['admin' => $second, 'company' => 'company-acme']);
    Carbon::setTestNow('2026-12-17 10:00:00');

    $controller = new AdminAuditLogController();
    $all        = $controller->index(system_admin_request('GET', ['limit' => 2], $admin))->getData(true);
    $people     = $controller->index(system_admin_request('GET', ['group' => 'people', 'action' => 'organization.*', 'company' => 'company_acme'], $admin))->getData(true);
    $byAdmin    = $controller->index(system_admin_request('GET', ['admin' => 'user_admin2'], $admin))->getData(true);
    $searched   = $controller->index(system_admin_request('GET', ['query' => 'relay'], $admin))->getData(true);
    $dated      = $controller->index(system_admin_request('GET', ['from' => '2026-12-11', 'to' => '2026-12-12'], $admin))->getData(true);
    $subject    = $controller->index(system_admin_request('GET', ['subject' => 'company-acme'], $admin))->getData(true);

    expect($all['meta'])->toBe(['total' => 3, 'current_page' => 1, 'last_page' => 2, 'per_page' => 2])
        ->and(array_column($all['audit_logs'], 'action'))->toBe(['organization.restored', 'organization.suspended'])
        ->and($all['audit_logs'][0])->toHaveKeys(['id', 'uuid', 'public_id', 'admin_uuid', 'admin_name', 'admin', 'action', 'group', 'subject_type', 'subject_uuid', 'subject_name', 'company_uuid', 'company_name', 'reason', 'note', 'before', 'after', 'meta', 'created_at'])
        ->and($all['audit_logs'][0]['admin'])->toBe(['uuid' => 'admin-2', 'name' => 'Second Admin', 'email' => 'second@x.test'])
        ->and($all['audit_logs'][0]['company_name'])->toBe('Acme')
        ->and($all['audit_logs'][0]['id'])->toBe($all['audit_logs'][0]['public_id'])
        ->and($people['meta']['total'])->toBe(2)
        ->and(array_column($byAdmin['audit_logs'], 'action'))->toBe(['organization.restored'])
        ->and(array_column($searched['audit_logs'], 'action'))->toBe(['settings.mail.updated'])
        ->and(array_column($dated['audit_logs'], 'action'))->toBe(['organization.suspended'])
        ->and(array_column($subject['audit_logs'], 'action'))->toBe(['organization.suspended']);

    $id   = $all['audit_logs'][1]['id'];
    $show = $controller->show(system_admin_request('GET', [], $admin), $id)->getData(true);
    $uuid = $controller->show(system_admin_request('GET', [], $admin), $all['audit_logs'][1]['uuid'])->getData(true);
    $miss = $controller->show(system_admin_request('GET', [], $admin), 'audit_nope');

    expect($show['audit_log']['action'])->toBe('organization.suspended')
        ->and($uuid['audit_log']['id'])->toBe($id)
        ->and($miss->getStatusCode())->toBe(404);
});

test('audit logs export streams the filtered entries as CSV', function () {
    system_admin_fixture();
    $admin = system_admin_user('admin-1');
    system_admin_request('POST', [], $admin);
    AdminAudit::record('settings.mail.updated', ['reason' => 'relay, "quoted"', 'after' => ['system.mail.mailer' => 'smtp']]);
    AdminAudit::record('organization.suspended');

    $response = (new AdminAuditLogController())->export(system_admin_request('GET', ['group' => 'platform'], $admin));
    ob_start();
    $response->sendContent();
    $csv = ob_get_clean();

    $rows = array_map(fn ($line) => str_getcsv($line, ',', '"', '\\'), array_filter(explode("\n", trim($csv))));
    expect($response->headers->get('Content-Type'))->toContain('text/csv')
        ->and($response->headers->get('Content-Disposition'))->toContain('attachment; filename="admin-audit-log-')
        ->and($rows)->toHaveCount(2)
        ->and($rows[0][0])->toBe('id')
        ->and($rows[1][4])->toBe('settings.mail.updated')
        ->and($rows[1][10])->toBe('relay, "quoted"')
        ->and($rows[1][15])->toBe('{"system.mail.mailer":"smtp"}');
});

test('confirm challenge answers 409 for an admin without two-factor', function () {
    system_admin_fixture();

    $response = (new AdminConfirmController())->challenge(system_admin_request('POST', [], system_admin_user('admin-2')));

    expect($response->getStatusCode())->toBe(409)
        ->and($response->getData(true)['errors'][0])->toStartWith('Set up two-factor')
        ->and($response->getData(true)['code'])->toBe('two_fa_not_set_up');
});

test('confirm with an authenticator app issues a token bound to the admin for 10 minutes', function () {
    system_admin_fixture();
    $admin  = system_admin_user('admin-1');
    $secret = system_admin_enable_authenticator($admin);

    $challenge = (new AdminConfirmController())->challenge(system_admin_request('POST', [], $admin))->getData(true);
    $wrong     = (new AdminConfirmController())->confirm(system_admin_request('POST', ['code' => '000000'], $admin));
    $confirmed = (new AdminConfirmController())->confirm(system_admin_request('POST', ['code' => (new Google2FA())->getCurrentOtp($secret)], $admin))->getData(true);

    expect($challenge)->toBe(['method' => 'authenticator', 'destination' => null])
        ->and($wrong->getStatusCode())->toBe(422)
        ->and($wrong->getData(true)['code'])->toBe('code_invalid')
        ->and($confirmed['confirm_token'])->toBeString()->toHaveLength(64)
        ->and($confirmed['expires_at'])->toBe(Carbon::now()->addMinutes(10)->toIso8601String())
        ->and(AdminConfirmation::isValid($confirmed['confirm_token'], $admin))->toBeTrue()
        ->and(AdminConfirmation::isValid($confirmed['confirm_token'], system_admin_user('admin-2')))->toBeFalse();

    Carbon::setTestNow(Carbon::now()->addMinutes(11));
    expect(AdminConfirmation::isValid($confirmed['confirm_token'], $admin))->toBeFalse();
});

test('confirm by email sends a code to the admin and accepts it once', function () {
    system_admin_fixture();
    $admin = system_admin_user('admin-2');
    Setting::configure('user.admin-2.2fa', ['enabled' => true, 'method' => 'email']);

    $challenge = (new AdminConfirmController())->challenge(system_admin_request('POST', [], $admin))->getData(true);
    $code      = app('db')->table('verification_codes')->where('for', AdminConfirmation::VERIFICATION_PURPOSE)->value('code');

    $missing = (new AdminConfirmController())->confirm(system_admin_request('POST', [], $admin));
    $wrong   = (new AdminConfirmController())->confirm(system_admin_request('POST', ['code' => '111111' === $code ? '222222' : '111111'], $admin));
    $right   = (new AdminConfirmController())->confirm(system_admin_request('POST', ['code' => $code], $admin));
    $again   = (new AdminConfirmController())->confirm(system_admin_request('POST', ['code' => $code], $admin));

    expect($challenge)->toBe(['method' => 'email', 'destination' => 's***@x.test'])
        ->and(app('mail.manager')->sent)->toHaveCount(1)
        ->and($missing->getStatusCode())->toBe(422)
        ->and($wrong->getStatusCode())->toBe(422)
        ->and($right->getStatusCode())->toBe(200)
        ->and($right->getData(true))->toHaveKeys(['confirm_token', 'expires_at'])
        ->and($again->getStatusCode())->toBe(422);
});

test('confirm masks an SMS destination', function () {
    expect(AdminConfirmation::maskPhone('+65 9123 4567'))->toBe('+******4567')
        ->and(AdminConfirmation::maskEmail('olive@x.test'))->toBe('o***@x.test');
});

test('admin.confirmed answers 428 without a live token and marks confirmed requests', function () {
    system_admin_fixture();
    $admin = system_admin_user('admin-1');
    $token = AdminConfirmation::issue($admin)['confirm_token'];
    $next  = function (Request $request) {
        AdminAudit::record('organization.suspended');

        return response()->json(['ok' => true]);
    };

    $missing = (new RequireAdminConfirmation())->handle(system_admin_request('POST', [], $admin), $next);
    $foreign = (new RequireAdminConfirmation())->handle(system_admin_request('POST', [], system_admin_user('admin-2'), [AdminConfirmation::HEADER => $token]), $next);
    $passed  = (new RequireAdminConfirmation())->handle(system_admin_request('POST', [], $admin, [AdminConfirmation::HEADER => $token]), $next);

    expect($missing->getStatusCode())->toBe(428)
        ->and($missing->getData(true)['confirmation_required'])->toBeTrue()
        ->and($missing->getData(true)['errors'])->toHaveCount(1)
        ->and($foreign->getStatusCode())->toBe(428)
        ->and($passed->getData(true))->toBe(['ok' => true])
        ->and(AdminAuditLog::first()->meta['confirmed'])->toBeTrue();
});

test('security policy reads defaults and saves a partial update with an audit entry', function () {
    system_admin_fixture();
    $admin      = system_admin_user('admin-1');
    $controller = new AdminSecurityPolicyController();

    $initial = $controller->show(system_admin_request('GET', [], $admin))->getData(true);
    $saved   = $controller->update(system_admin_request('PUT', [
        'admin_two_fa_required'   => true,
        'admin_two_fa_grace_days' => 3,
        'impersonation'           => ['max_minutes' => 20],
    ], $admin))->getData(true);

    expect($initial['policy'])->toBe(AdminSecurityPolicy::defaults())
        ->and($saved['policy']['admin_two_fa_required'])->toBeTrue()
        ->and($saved['policy']['admin_two_fa_grace_days'])->toBe(3)
        ->and($saved['policy']['impersonation'])->toMatchArray(['enabled' => true, 'max_minutes' => 20, 'default_minutes' => 20])
        ->and($saved['policy'])->not->toHaveKey(AdminSecurityPolicy::REQUIRED_SINCE)
        ->and(AdminSecurityPolicy::stored()[AdminSecurityPolicy::REQUIRED_SINCE])->toBe(Carbon::now()->toIso8601String())
        ->and($saved['audit_log']['action'])->toBe('security.policy_updated')
        ->and($saved['audit_log']['group'])->toBe('security')
        ->and($saved['audit_log']['before'])->toMatchArray(['admin_two_fa_required' => false, 'admin_two_fa_grace_days' => 7])
        ->and($saved['audit_log']['after'])->toMatchArray(['admin_two_fa_required' => true, 'admin_two_fa_grace_days' => 3]);

    expect(fn () => $controller->update(system_admin_request('PUT', ['admin_two_fa_grace_days' => 500], $admin)))
        ->toThrow(Illuminate\Validation\ValidationException::class);
});

test('admin two-factor grace starts with the policy or the grant and then blocks the admin routes', function () {
    system_admin_fixture();
    $admin = system_admin_user('admin-1');
    $next  = fn () => response()->json(['ok' => true]);

    expect(AdminSecurityPolicy::twoFaStatus($admin))->toBe(['required' => false, 'enabled' => false, 'grace_ends_at' => null, 'blocked' => false])
        ->and(AdminSecurityPolicy::twoFaStatus(system_admin_user('user-1')))->toBeNull();

    AdminSecurityPolicy::update(['admin_two_fa_required' => true, 'admin_two_fa_grace_days' => 7]);
    $inGrace = AdminSecurityPolicy::twoFaStatus($admin);

    // An admin granted later gets their own grace period.
    $admin->setMeta(AdminSecurityPolicy::ADMIN_GRANTED_AT_META, '2026-12-20T10:00:00+00:00');

    expect($inGrace)->toBe(['required' => true, 'enabled' => false, 'grace_ends_at' => '2026-12-24T10:00:00+00:00', 'blocked' => false])
        ->and(AdminSecurityPolicy::twoFaStatus($admin)['grace_ends_at'])->toBe('2026-12-27T10:00:00+00:00');

    $admin->setMeta(AdminSecurityPolicy::ADMIN_GRANTED_AT_META, null);
    Carbon::setTestNow('2026-12-25 10:00:00');
    $blocked = (new EnforceAdminTwoFa())->handle(system_admin_request('GET', [], $admin), $next);

    expect($blocked->getStatusCode())->toBe(403)
        ->and($blocked->getData(true)['code'])->toBe('admin_two_fa_required')
        ->and($blocked->getData(true)['admin_two_fa_required'])->toBeTrue();

    Setting::configure('user.admin-1.2fa', ['enabled' => true, 'method' => 'email']);
    $setUp = (new EnforceAdminTwoFa())->handle(system_admin_request('GET', [], $admin), $next);

    expect($setUp->getData(true))->toBe(['ok' => true])
        ->and(AdminSecurityPolicy::twoFaStatus($admin))->toBe(['required' => true, 'enabled' => true, 'grace_ends_at' => null, 'blocked' => false]);
});

test('retention lists the core rows and extension rows with the days in force', function () {
    system_admin_fixture();
    AdminRetention::register('fleetops_tracking', ['title' => 'Driver location history', 'default' => 90, 'min' => 7, 'source' => 'fleetops']);

    $rows = collect((new AdminRetentionController())->index(system_admin_request())->getData(true)['rows'])->keyBy('key');

    expect($rows->keys()->all())->toBe(['audit_log', 'activity', 'api_request_logs', 'api_events', 'webhook_request_logs', 'schedule_monitor_logs', 'archived_organizations', 'fleetops_tracking'])
        ->and($rows['audit_log'])->toMatchArray(['title' => 'Admin audit log', 'days' => 365, 'default' => 365, 'min' => 30, 'max' => 3650, 'source' => 'core'])
        ->and($rows['activity']['days'])->toBe(2)
        ->and($rows['schedule_monitor_logs']['days'])->toBe(1)
        ->and($rows['archived_organizations']['days'])->toBe(30)
        ->and($rows['fleetops_tracking'])->toMatchArray(['days' => 90, 'min' => 7, 'max' => 3650, 'source' => 'fleetops'])
        ->and(AdminRetention::days('unknown', 12))->toBe(12);
});

test('retention saves valid days, refuses invalid ones and records the change', function () {
    system_admin_fixture();
    $admin      = system_admin_user('admin-1');
    $controller = new AdminRetentionController();

    $saved   = $controller->update(system_admin_request('PUT', ['days' => ['audit_log' => 400, 'api_events' => 14]], $admin))->getData(true);
    $tooLow  = $controller->update(system_admin_request('PUT', ['days' => ['audit_log' => 5]], $admin));
    $unknown = $controller->update(system_admin_request('PUT', ['days' => ['nope' => 5]], $admin));
    $empty   = $controller->update(system_admin_request('PUT', [], $admin));

    expect(collect($saved['rows'])->keyBy('key')['audit_log']['days'])->toBe(400)
        ->and(AdminRetention::days('api_events'))->toBe(14)
        ->and(Setting::system('system.retention.audit_log_days'))->toBe(400)
        ->and($saved['audit_log'])->toMatchArray(['action' => 'retention.updated', 'group' => 'maintenance', 'before' => ['audit_log' => 365, 'api_events' => 2], 'after' => ['audit_log' => 400, 'api_events' => 14]])
        ->and($tooLow->getStatusCode())->toBe(422)
        ->and($tooLow->getData(true)['errors'])->toBe(['Admin audit log must be between 30 and 3650 days.'])
        ->and($unknown->getStatusCode())->toBe(422)
        ->and($empty->getStatusCode())->toBe(422)
        ->and(AdminRetention::days('audit_log'))->toBe(400);
});
