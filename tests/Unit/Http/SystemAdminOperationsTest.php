<?php

namespace Illuminate\Foundation\Bus {
    if (!trait_exists(Dispatchable::class)) {
        trait Dispatchable
        {
        }
    }
}

namespace {
    use Fleetbase\Http\Controllers\Internal\v1\AdminHealthController;
    use Fleetbase\Http\Controllers\Internal\v1\AdminJobController;
    use Fleetbase\Http\Controllers\Internal\v1\DatabaseBackupController;
    use Fleetbase\Http\Controllers\Internal\v1\DatabaseRestoreController;
    use Fleetbase\Http\Controllers\Internal\v1\ScheduleMonitorController;
    use Fleetbase\Http\Requests\AdminRequest;
    use Fleetbase\Jobs\RunDatabaseRestore;
    use Fleetbase\Jobs\RunScheduledTask;
    use Fleetbase\Models\AdminAuditLog;
    use Fleetbase\Models\DatabaseBackup;
    use Fleetbase\Models\DatabaseRestore;
    use Fleetbase\Models\User;
    use Fleetbase\Providers\CoreServiceProvider;
    use Fleetbase\Services\DatabaseBackup\DatabaseBackupService;
    use Fleetbase\Services\DatabaseBackup\DatabaseBackupVerifier;
    use Fleetbase\Services\DatabaseBackup\DatabaseRestoreService;
    use Fleetbase\Support\AdminCapabilities;
    use Fleetbase\Support\AdminHealth;
    use Fleetbase\Support\AdminQueues;
    use Fleetbase\Support\DatabaseBackupSettings;
    use Fleetbase\Support\MaintenanceMode;
    use Fleetbase\Support\QueueHeartbeat;
    use Illuminate\Cache\ArrayStore;
    use Illuminate\Cache\Repository as CacheRepository;
    use Illuminate\Console\Events\ScheduledTaskFinished;
    use Illuminate\Console\Events\ScheduledTaskStarting;
    use Illuminate\Console\Scheduling\EventMutex;
    use Illuminate\Console\Scheduling\Schedule;
    use Illuminate\Console\Scheduling\SchedulingMutex;
    use Illuminate\Container\Container;
    use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
    use Illuminate\Database\Capsule\Manager as Capsule;
    use Illuminate\Database\Eloquent\Model as EloquentModel;
    use Illuminate\Events\Dispatcher;
    use Illuminate\Filesystem\FilesystemManager;
    use Illuminate\Http\Request;
    use Illuminate\Queue\Events\Looping;
    use Illuminate\Queue\Failed\DatabaseUuidFailedJobProvider;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\Facade;
    use Illuminate\Translation\ArrayLoader;
    use Illuminate\Translation\Translator;
    use Illuminate\Validation\Factory as ValidationFactory;
    use Illuminate\Validation\ValidationException;
    use Symfony\Component\Process\Process;

    class AdminOpsContainer extends FleetbaseTestContainer
    {
        public ?AdminOpsMaintenanceFake $maintenance = null;

        public function maintenanceMode(): AdminOpsMaintenanceFake
        {
            return $this->maintenance;
        }
    }

    class AdminOpsMaintenanceFake
    {
        public bool $on        = false;
        public array $payloads = [];
        public int $offs       = 0;

        public function active(): bool
        {
            return $this->on;
        }

        public function activate(array $payload): void
        {
            $this->on         = true;
            $this->payloads[] = $payload;
        }

        public function deactivate(): void
        {
            $this->on = false;
            $this->offs++;
        }
    }

    class AdminOpsQueueFake
    {
        public array $sizes   = [];
        public array $pushed  = [];
        public array $failing = [];

        public function connection($name = null): AdminOpsQueueConnectionFake
        {
            return new AdminOpsQueueConnectionFake($this, (string) $name);
        }
    }

    class AdminOpsQueueConnectionFake
    {
        public function __construct(public AdminOpsQueueFake $manager, public string $name)
        {
        }

        public function size($queue = null): int
        {
            if (in_array($queue, $this->manager->failing, true)) {
                throw new RuntimeException('Connection refused');
            }

            return $this->manager->sizes[$this->name . ':' . $queue] ?? 0;
        }

        public function pushRaw($payload, $queue = null, array $options = []): string
        {
            $this->manager->pushed[] = ['connection' => $this->name, 'queue' => $queue, 'payload' => json_decode($payload, true)];

            return 'pushed';
        }
    }

    class AdminOpsBusFake implements BusDispatcher
    {
        public array $dispatched = [];

        public function dispatch($command)
        {
            $this->dispatched[] = $command;
        }

        public function dispatchSync($command, $handler = null)
        {
            $this->dispatch($command);
        }

        public function dispatchNow($command, $handler = null)
        {
            $this->dispatch($command);
        }

        public function hasCommandHandler($command)
        {
            return false;
        }

        public function getCommandHandler($command)
        {
            return false;
        }

        public function pipeThrough(array $pipes)
        {
            return $this;
        }

        public function map(array $map)
        {
            return $this;
        }
    }

    /**
     * The real backup service with mysqldump swapped for a PHP one-liner.
     */
    class AdminOpsBackupServiceFake extends DatabaseBackupService
    {
        public string $script = ADMIN_OPS_DUMP;

        protected function makeProcess(array $command, array $env): Process
        {
            return parent::makeProcess([PHP_BINARY, '-r', $this->script], $env);
        }
    }

    /**
     * The real restore flow with the server-side parts (mysql client, migrations, queue pause,
     * CREATE DATABASE) recorded instead of run.
     */
    class AdminOpsRestoreServiceFake extends DatabaseRestoreService
    {
        public array $imports           = [];
        public ?Throwable $importError  = null;
        public ?Closure $onImport       = null;
        public array $migrations        = [];
        public ?Throwable $migrateError = null;
        public array $created           = [];
        public array $existing          = [];
        public array $queues            = ['redis:default', 'redis:webhooks'];
        public array $resumed           = [];

        protected function importDump(array $config, string $database, string $file): void
        {
            $this->imports[] = ['driver' => $config['driver'], 'database' => $database, 'sql' => gzdecode((string) file_get_contents($file))];

            if ($this->onImport) {
                ($this->onImport)();
            }

            if ($this->importError) {
                throw $this->importError;
            }
        }

        protected function runMigrations(string $connection): ?string
        {
            $this->migrations[] = $connection;

            if ($this->migrateError) {
                throw $this->migrateError;
            }

            return 'Nothing to migrate.';
        }

        protected function createDatabase(string $connection, string $database): void
        {
            $this->created[] = [$connection, $database];
        }

        public function databaseExists(string $connection, string $database): bool
        {
            return in_array($database, $this->existing, true);
        }

        protected function pauseQueues(): array
        {
            return $this->queues;
        }

        protected function resumeQueues(array $queues): void
        {
            $this->resumed[] = $queues;
        }
    }

    /**
     * The real import, with the mysql client swapped for PHP writing its stdin to a file.
     */
    class AdminOpsImportProbe extends DatabaseRestoreService
    {
        public array $commands = [];
        public array $envs     = [];
        public int $exitCode   = 0;

        public function import(array $config, string $database, string $file): void
        {
            $this->importDump($config, $database, $file);
        }

        protected function makeProcess(array $command, array $env): Process
        {
            $this->commands[] = $command;
            $this->envs[]     = $env;

            return new Process([PHP_BINARY, '-r', 'file_put_contents(getenv("ADMIN_OPS_OUT"), stream_get_contents(STDIN)); fwrite(STDERR, "ERROR 1049: Unknown database"); exit((int) getenv("ADMIN_OPS_CODE"));'], null, $env + [
                'ADMIN_OPS_OUT'  => admin_ops_root() . '/imported.sql',
                'ADMIN_OPS_CODE' => (string) $this->exitCode,
            ]);
        }
    }

    class AdminOpsEventMutex implements EventMutex
    {
        public function create($event)
        {
            return true;
        }

        public function exists($event)
        {
            return false;
        }

        public function forget($event)
        {
        }
    }

    class AdminOpsSchedulingMutex implements SchedulingMutex
    {
        public function create($event, DateTimeInterface $time)
        {
            return true;
        }

        public function exists($event, DateTimeInterface $time)
        {
            return false;
        }
    }

    const ADMIN_OPS_DUMP = 'echo "-- MySQL dump 10.19\n", "CREATE TABLE `users` (`id` int);\n", "CREATE TABLE `orders` (`id` int);\n", "INSERT INTO `users` VALUES (", bin2hex(random_bytes(4000)), ");\n", "-- Dump completed on 2026-12-17 10:00:00\n";';

    function admin_ops_root(): string
    {
        return sys_get_temp_dir() . '/fleetbase-admin-ops-test';
    }

    function admin_ops_rmdir(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($directory);
    }

    function admin_ops_fixture(array $config = []): array
    {
        EloquentModel::clearBootedModels();
        Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'UTC'));

        $maintenance              = new AdminOpsMaintenanceFake();
        $instance                 = new AdminOpsContainer();
        $instance->maintenance    = $maintenance;
        Container::setInstance($instance);

        $root = admin_ops_root();
        admin_ops_rmdir($root);
        mkdir($root . '/disk', 0777, true);
        mkdir($root . '/local', 0777, true);
        mkdir($root . '/tmp', 0777, true);

        $sqlite = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];

        $container = bind_test_container(array_merge([
            'app.name'                          => 'Fleetbase',
            'app.env'                           => 'production',
            'app.key'                           => 'test-app-key',
            'app.url'                           => 'https://api.fleetbase.test',
            'app.timezone'                      => 'UTC',
            'database.default'                  => 'mysql',
            'database.connections.mysql'        => $sqlite,
            'fleetbase.connection.db'           => 'mysql',
            'fleetbase.updates.current_version' => '1.6.0',
            'fleetbase.updates.enabled'         => true,
            'cache.default'                     => 'redis',
            'queue.default'                     => 'redis',
            'queue.connections.redis'           => ['driver' => 'redis', 'queue' => 'default'],
            'queue.failed'                      => ['driver' => 'database-uuids', 'database' => 'mysql', 'table' => 'failed_jobs'],
            'webhook-server.queue'              => 'webhooks',
            'filesystems.default'               => 'local',
            'filesystems.disks'                 => [
                'local'   => ['driver' => 'local', 'root' => $root . '/local'],
                'backups' => ['driver' => 'local', 'root' => $root . '/disk'],
            ],
            'mail.default'                      => 'smtp',
            'mail.mailers.smtp'                 => ['transport' => 'smtp', 'host' => 'smtp.x.test'],
            'mail.from.address'                 => 'ops@x.test',
            'schedule-monitor.models'           => [
                'monitored_scheduled_task'     => Spatie\ScheduleMonitor\Models\MonitoredScheduledTask::class,
                'monitored_scheduled_log_item' => Spatie\ScheduleMonitor\Models\MonitoredScheduledTaskLogItem::class,
            ],
            'database-backups.enabled'          => true,
            'database-backups.frequency'        => 'daily',
            'database-backups.time'             => '02:00',
            'database-backups.disk'             => 'backups',
            'database-backups.path'             => 'nightly',
            'database-backups.connections'      => ['mysql'],
            'database-backups.retention_days'   => 30,
            'database-backups.min_size_bytes'   => 1024,
            'database-backups.dump_binary'      => 'mysqldump',
            'database-backups.dump_args'        => [],
            'database-backups.timeout'          => 60,
            'database-backups.tmp_dir'          => $root . '/tmp',
            'database-backups.restore_enabled'  => true,
        ], $config));

        $container->instance('cache', new CacheRepository(new ArrayStore()));
        $container->instance('filesystem', new FilesystemManager($container));
        $events = new Dispatcher($container);
        $container->instance('events', $events);
        $queue = new AdminOpsQueueFake();
        $container->instance('queue', $queue);
        $bus = new AdminOpsBusFake();
        $container->instance(BusDispatcher::class, $bus);
        Facade::clearResolvedInstances();

        $capsule = new Capsule($container);
        $capsule->addConnection($sqlite, 'mysql');
        $capsule->setEventDispatcher($events);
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
            $table->timestamps();
            $table->softDeletes();
        });
        $schema->create('users', function ($table) {
            $table->string('uuid')->primary();
            $table->string('public_id')->nullable();
            $table->string('company_uuid')->nullable();
            $table->string('name')->nullable();
            $table->string('email')->nullable();
            $table->string('type')->nullable();
            $table->text('meta')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        $schema->create('failed_jobs', function ($table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->nullable();
        });
        $schema->create('monitored_scheduled_tasks', function ($table) {
            $table->bigIncrements('id');
            $table->string('name');
            $table->string('type')->nullable();
            $table->string('cron_expression');
            $table->string('timezone')->nullable();
            $table->string('ping_url')->nullable();
            $table->dateTime('last_started_at')->nullable();
            $table->dateTime('last_finished_at')->nullable();
            $table->dateTime('last_failed_at')->nullable();
            $table->dateTime('last_skipped_at')->nullable();
            $table->dateTime('registered_on_oh_dear_at')->nullable();
            $table->dateTime('last_pinged_at')->nullable();
            $table->integer('grace_time_in_minutes');
            $table->timestamps();
        });
        (require __DIR__ . '/../../../migrations/2026_12_17_000001_create_admin_audit_logs_table.php')->up();
        (require __DIR__ . '/../../../migrations/2026_10_06_000000_create_database_backups_table.php')->up();
        (require __DIR__ . '/../../../migrations/2026_12_17_000301_add_verification_to_database_backups_table.php')->up();
        (require __DIR__ . '/../../../migrations/2026_12_17_000302_create_database_restores_table.php')->up();

        $now = '2026-12-01 10:00:00';
        $capsule->getConnection('mysql')->table('users')->insert([
            ['uuid' => 'admin-1', 'public_id' => 'user_admin1', 'name' => 'Olive Admin', 'email' => 'olive@x.test', 'type' => 'admin', 'created_at' => $now, 'updated_at' => $now],
        ]);

        // The tables live in SQLite; the restore code needs `mysql` to look like a MySQL
        // connection. The SQLite connection is already open, so this changes only the config.
        $container->make('config')->set('database.connections.mysql', ['driver' => 'mysql', 'host' => 'db.x.test', 'port' => 3306, 'username' => 'fleetbase', 'password' => 'db secret', 'database' => 'fleetbase']);

        $failer = new DatabaseUuidFailedJobProvider($capsule->getDatabaseManager(), 'mysql', 'failed_jobs');
        $container->instance('queue.failer', $failer);

        $backups = new AdminOpsBackupServiceFake();
        $container->instance(DatabaseBackupService::class, $backups);
        $verifier = new DatabaseBackupVerifier($backups);
        $container->instance(DatabaseBackupVerifier::class, $verifier);
        $restores = new AdminOpsRestoreServiceFake($backups, $verifier, new MaintenanceMode());
        $container->instance(DatabaseRestoreService::class, $restores);

        $validation = new ValidationFactory(new Translator(new ArrayLoader(), 'en'));
        Request::macro('validate', function (array $rules) use ($validation) {
            return $validation->make($this->all(), $rules)->validate();
        });

        AdminCapabilities::flush();
        AdminHealth::flush();
        AdminQueues::flush();
        QueueHeartbeat::reset();

        return compact('container', 'capsule', 'queue', 'bus', 'maintenance', 'failer', 'backups', 'verifier', 'restores', 'root', 'events');
    }

    function admin_ops_admin(): User
    {
        return User::where('uuid', 'admin-1')->firstOrFail();
    }

    /**
     * @template T of Request
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    function admin_ops_request(string $method = 'GET', array $input = [], string $class = AdminRequest::class, bool $confirmed = false): Request
    {
        $request = $class::create('/int/v1/admin', $method, $input, [], [], ['REMOTE_ADDR' => '203.0.113.9', 'HTTP_USER_AGENT' => 'Pest']);
        $request->setUserResolver(fn () => admin_ops_admin());
        if ($confirmed) {
            $request->attributes->set(Fleetbase\Support\AdminAudit::CONFIRMED_ATTRIBUTE, true);
        }
        app()->instance('request', $request);

        return $request;
    }

    function admin_ops_failed_job(string $uuid, string $queue, string $name, string $exception, string $failedAt, array $payload = []): void
    {
        app('db')->connection('mysql')->table('failed_jobs')->insert([
            'uuid'       => $uuid,
            'connection' => 'redis',
            'queue'      => $queue,
            'payload'    => json_encode(array_merge(['uuid' => $uuid, 'displayName' => $name, 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'attempts' => 3, 'data' => ['commandName' => $name, 'command' => 'not-serialized']], $payload)),
            'exception'  => $exception,
            'failed_at'  => $failedAt,
        ]);
    }

    function admin_ops_run(array $fixture): DatabaseBackup
    {
        return $fixture['backups']->backupConnection('mysql', DatabaseBackup::TRIGGER_MANUAL, DatabaseBackupSettings::settings());
    }

    function admin_ops_audit(string $action): ?AdminAuditLog
    {
        return AdminAuditLog::where('action', $action)->orderByDesc('id')->first();
    }

    function admin_ops_steps(DatabaseRestore|array $restore): array
    {
        $steps = $restore instanceof DatabaseRestore ? $restore->steps : $restore['steps'];

        return array_column($steps, 'status', 'key');
    }

    function admin_ops_restore_input(DatabaseBackup $run, array $override = []): array
    {
        return array_merge([
            'run'              => $run->uuid,
            'target'           => 'this',
            'safety_backup'    => true,
            'maintenance_mode' => true,
            'pause_jobs'       => true,
            'phrase'           => 'RESTORE fleetbase',
        ], $override);
    }

    afterEach(function () {
        Carbon::setTestNow();

        $macros = new ReflectionProperty(Request::class, 'macros');
        $macros->setValue(null, array_diff_key($macros->getValue(), ['validate' => true]));

        AdminCapabilities::flush();
        AdminHealth::flush();
        AdminQueues::flush();
        QueueHeartbeat::reset();
        admin_ops_rmdir(admin_ops_root());
        EloquentModel::unsetConnectionResolver();
        EloquentModel::clearBootedModels();
        Container::setInstance(new FleetbaseTestContainer());
        Facade::clearResolvedInstances();
    });

    // ---------------------------------------------------------------------------------------
    // Capabilities and the worker heartbeat
    // ---------------------------------------------------------------------------------------

    test('the provider registers the operations capabilities and the worker heartbeat', function () {
        $fixture = admin_ops_fixture();

        (new CoreServiceProvider($fixture['container']))->registerAdminOperations();

        expect(AdminCapabilities::all())->toMatchArray([
            'health'          => true,
            'jobs'            => true,
            'schedule_run'    => true,
            'backup_download' => true,
            'backup_verify'   => true,
            'backup_restore'  => true,
            'mail_previews'   => true,
        ]);

        config(['database-backups.restore_enabled' => false]);
        expect(AdminCapabilities::has('backup_restore'))->toBeFalse();

        expect(QueueHeartbeat::last())->toBeNull();
        $fixture['events']->dispatch(new Looping('redis', 'default'));
        expect(QueueHeartbeat::last())->toMatchArray(['at' => '2026-12-17T10:00:00+00:00', 'connection' => 'redis', 'queue' => 'default'])
            ->and(QueueHeartbeat::status()['alive'])->toBeTrue();

        // Throttled: a second loop within 30 seconds writes nothing.
        Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:10', 'UTC'));
        $fixture['events']->dispatch(new Looping('redis', 'other'));
        expect(QueueHeartbeat::last()['queue'])->toBe('default');

        Carbon::setTestNow(Carbon::parse('2026-12-17 10:05:00', 'UTC'));
        expect(QueueHeartbeat::status())->toMatchArray(['alive' => false, 'last_heartbeat_at' => '2026-12-17T10:00:00+00:00'])
            ->and(QueueHeartbeat::age())->toBe(300);
    });

    test('restores are offered only where maintenance mode exists', function () {
        admin_ops_fixture();
        Container::setInstance(new FleetbaseTestContainer());
        bind_test_container();

        expect((new MaintenanceMode())->available())->toBeFalse()
            ->and((new MaintenanceMode())->active())->toBeFalse()
            ->and(fn () => (new MaintenanceMode())->activate('x'))->toThrow(Fleetbase\Services\DatabaseBackup\DatabaseBackupException::class)
            ->and(MaintenanceMode::reachablePaths())->toBe(['int/v1/database-backups/restores*']);
    });

    // ---------------------------------------------------------------------------------------
    // Health
    // ---------------------------------------------------------------------------------------

    test('health runs every check and reports the worst status', function () {
        $fixture = admin_ops_fixture();
        admin_ops_run($fixture);
        app('db')->connection('mysql')->table('monitored_scheduled_tasks')->insert([
            'name' => 'sandbox-sync', 'cron_expression' => '0 * * * *', 'grace_time_in_minutes' => 5, 'last_started_at' => '2026-12-17 09:58:00', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
        ]);
        QueueHeartbeat::beat('redis', 'default');
        Cache::put(Fleetbase\Support\UpdateChecker::CACHE_KEY, ['checked' => true, 'current' => '1.6.0', 'latest' => '1.6.0', 'update_available' => false, 'security' => false, 'unsupported' => false]);
        AdminHealth::register('fleetops_tracking', fn () => ['title' => 'Driver tracking', 'status' => 'ok', 'summary' => 'Positions are arriving.'], '@fleetbase/fleetops-engine');
        AdminHealth::register('broken', fn () => throw new RuntimeException('tracker down'));

        $payload = (new AdminHealthController())->index(admin_ops_request('GET', [], Request::class))->getData(true);
        $checks  = array_column($payload['checks'], null, 'key');

        expect($payload['checked_at'])->toBe('2026-12-17T10:00:00+00:00')
            ->and(array_keys($checks))->toBe(['database', 'cache', 'queue', 'failed_jobs', 'scheduler', 'backups', 'storage', 'mail', 'realtime', 'updates', 'fleetops_tracking', 'broken'])
            ->and(array_column($payload['checks'], 'status', 'key'))->toBe([
                'database'          => 'ok',
                'cache'             => 'ok',
                'queue'             => 'ok',
                'failed_jobs'       => 'ok',
                'scheduler'         => 'ok',
                'backups'           => 'ok',
                'storage'           => 'ok',
                'mail'              => 'ok',
                'realtime'          => 'unknown',
                'updates'           => 'ok',
                'fleetops_tracking' => 'ok',
                'broken'            => 'unknown',
            ])
            ->and($payload['status'])->toBe('ok')
            ->and($checks['database']['metric']['unit'])->toBe('ms')
            ->and($checks['broken']['detail'])->toBe('tracker down')
            ->and($checks['realtime']['detail'])->toContain('not configured')
            ->and($checks['fleetops_tracking']['title'])->toBe('Driver tracking')
            ->and($checks['fleetops_tracking']['extension'])->toBe('@fleetbase/fleetops-engine')
            ->and($checks['broken'])->not->toHaveKey('extension')
            ->and($checks['database'])->not->toHaveKey('extension');

        // Registering again without an extension forgets it; forget drops both.
        AdminHealth::register('fleetops_tracking', fn () => ['status' => 'ok']);
        expect(AdminHealth::report()['checks'][10])->not->toHaveKey('extension');
        AdminHealth::register('fleetops_tracking', fn () => ['status' => 'ok'], '@fleetbase/fleetops-engine');
        AdminHealth::forget('fleetops_tracking');
        AdminHealth::register('fleetops_tracking', fn () => ['status' => 'ok']);
        expect(array_column(AdminHealth::report()['checks'], null, 'key')['fleetops_tracking'])->not->toHaveKey('extension')
            ->and(glob(admin_ops_root() . '/local/.fleetbase-health/*'))->toBe([]);
    });

    test('health flags a stopped worker, failed jobs, a stale scheduler and old backups', function () {
        $fixture                 = admin_ops_fixture();
        $fixture['queue']->sizes = ['redis:default' => 12];
        admin_ops_failed_job('job-1', 'default', 'App\\Jobs\\SendInvoice', 'RuntimeException: boom', '2026-12-17 09:00:00');

        $report = fn () => array_column(AdminHealth::report()['checks'], null, 'key');

        $checks = $report();
        expect($checks['queue']['status'])->toBe('critical')
            ->and($checks['queue']['summary'])->toBe('No queue worker has reported in.')
            ->and($checks['queue']['metric']['value'])->toBe(12)
            ->and($checks['failed_jobs'])->toMatchArray(['status' => 'warning', 'summary' => '1 job failed and wait for a retry or a delete.'])
            ->and($checks['scheduler']['status'])->toBe('critical')
            ->and($checks['scheduler']['summary'])->toBe('The scheduler has never run.')
            ->and($checks['backups']['summary'])->toBe('No backup has succeeded yet.')
            ->and($checks['updates']['status'])->toBe('unknown')
            ->and(AdminHealth::report()['status'])->toBe('critical');

        QueueHeartbeat::beat('redis', 'default');
        app('db')->connection('mysql')->table('monitored_scheduled_tasks')->insert([
            'name' => 'sandbox-sync', 'cron_expression' => '0 * * * *', 'grace_time_in_minutes' => 5, 'last_started_at' => '2026-12-17 09:30:00', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
        ]);
        DatabaseBackup::create(['connection_name' => 'mysql', 'database' => 'fleetbase', 'status' => 'completed', 'trigger' => 'scheduled', 'disk' => 'backups', 'path' => 'a.sql.gz', 'started_at' => '2026-12-16 08:00:00']);

        $checks = $report();
        expect($checks['queue']['status'])->toBe('ok')
            ->and($checks['scheduler']['status'])->toBe('warning')
            ->and($checks['backups']['status'])->toBe('warning');

        Carbon::setTestNow(Carbon::parse('2026-12-17 10:06:00', 'UTC'));
        $checks = $report();
        expect($checks['queue'])->toMatchArray(['status' => 'warning', 'summary' => 'The queue worker has stopped reporting.'])
            ->and($checks['scheduler']['status'])->toBe('warning');

        Carbon::setTestNow(Carbon::parse('2026-12-18 12:00:00', 'UTC'));
        $checks = $report();
        expect($checks['queue']['status'])->toBe('critical')
            ->and($checks['scheduler']['status'])->toBe('critical')
            ->and($checks['backups']['status'])->toBe('critical');

        DatabaseBackupSettings::store(array_merge(DatabaseBackupSettings::settings(), ['enabled' => false]));
        expect($report()['backups'])->toMatchArray(['status' => 'warning', 'summary' => 'Scheduled backups are off.']);

        $fixture['queue']->failing = ['default'];
        expect($report()['queue'])->toMatchArray(['status' => 'critical', 'summary' => 'The queue cannot be read.']);
    });

    test('health reads mail, cache, queue and update settings', function () {
        admin_ops_fixture([
            'mail.default'      => 'log',
            'mail.mailers.log'  => ['transport' => 'log'],
            'cache.default'     => 'array',
            'queue.default'     => 'sync',
            'queue.connections' => ['sync' => ['driver' => 'sync']],
        ]);
        Cache::put(Fleetbase\Support\UpdateChecker::CACHE_KEY, ['checked' => true, 'current' => '1.6.0', 'latest' => '1.7.0', 'update_available' => true, 'security' => true, 'unsupported' => false]);

        $checks = array_column(AdminHealth::report()['checks'], null, 'key');

        expect($checks['mail'])->toMatchArray(['status' => 'warning', 'summary' => 'Mail is written to the log, not sent.'])
            ->and($checks['cache']['status'])->toBe('warning')
            ->and($checks['queue'])->toMatchArray(['status' => 'warning', 'summary' => 'Jobs run inside web requests.'])
            ->and($checks['updates'])->toMatchArray(['status' => 'critical', 'summary' => 'This version has a security advisory.', 'detail' => 'Running 1.6.0, latest 1.7.0.']);

        config(['mail.default' => 'smtp', 'mail.mailers.smtp' => ['transport' => 'smtp', 'host' => null], 'fleetbase.updates.enabled' => false]);
        $checks = array_column(AdminHealth::report()['checks'], null, 'key');
        expect($checks['mail'])->toMatchArray(['status' => 'critical', 'summary' => 'SMTP has no host.'])
            ->and($checks['updates'])->toMatchArray(['status' => 'unknown', 'summary' => 'Update checks are turned off.']);

        config(['filesystems.default' => 'missing']);
        expect(array_column(AdminHealth::report()['checks'], null, 'key')['storage']['status'])->toBe('critical');
    });

    test('health reports an unreachable database as critical', function () {
        admin_ops_fixture(['fleetbase.connection.db' => 'nowhere', 'database.connections.nowhere' => null]);

        $check = AdminHealth::database();

        expect($check['status'])->toBe('critical')
            ->and($check['summary'])->toBe('The database cannot be reached.');
    });

    // ---------------------------------------------------------------------------------------
    // Jobs
    // ---------------------------------------------------------------------------------------

    test('jobs queues lists every known queue with its depth and the worker heartbeat', function () {
        $fixture = admin_ops_fixture();
        AdminQueues::register('tracking');
        AdminQueues::register('imports', 'sqs');
        admin_ops_failed_job('job-1', 'reports', 'App\\Jobs\\BuildReport', 'RuntimeException: boom', '2026-12-17 09:00:00');
        $fixture['queue']->sizes   = ['redis:default' => 4, 'redis:webhooks' => 1];
        $fixture['queue']->failing = ['imports'];
        QueueHeartbeat::beat('redis', 'default');

        $payload = (new AdminJobController())->queues(admin_ops_request('GET', [], Request::class))->getData(true);

        expect($payload['queues'])->toBe([
            ['name' => 'default', 'connection' => 'redis', 'size' => 4],
            ['name' => 'reports', 'connection' => 'redis', 'size' => 0],
            ['name' => 'tracking', 'connection' => 'redis', 'size' => 0],
            ['name' => 'webhooks', 'connection' => 'redis', 'size' => 1],
            ['name' => 'imports', 'connection' => 'sqs', 'size' => null, 'error' => 'Connection refused'],
        ])->and($payload['worker'])->toMatchArray(['alive' => true, 'last_heartbeat_at' => '2026-12-17T10:00:00+00:00', 'queue' => 'default']);
    });

    test('failed jobs list filters, pages and shows one with its exception and payload', function () {
        admin_ops_fixture();
        admin_ops_failed_job('job-1', 'default', 'App\\Jobs\\SendInvoice', "RuntimeException: SMTP down in /var/www/app/Mail.php:42\nStack trace:\n#0 ...", '2026-12-17 08:00:00');
        admin_ops_failed_job('job-2', 'reports', 'App\\Jobs\\BuildReport', 'PDOException: gone away', '2026-12-17 09:00:00');
        admin_ops_failed_job('job-3', 'default', 'App\\Jobs\\SyncOrders', 'RuntimeException: timeout', '2026-12-17 09:30:00');

        $controller = new AdminJobController();
        $all        = $controller->failed(admin_ops_request('GET', ['limit' => 2], Request::class))->getData(true);

        expect(array_column($all['failed_jobs'], 'id'))->toBe(['job-3', 'job-2'])
            ->and($all['meta'])->toBe(['total' => 3, 'current_page' => 1, 'last_page' => 2, 'per_page' => 2])
            ->and($all['failed_jobs'][0])->toBe([
                'id'                => 'job-3',
                'uuid'              => 'job-3',
                'connection'        => 'redis',
                'queue'             => 'default',
                'name'              => 'App\\Jobs\\SyncOrders',
                'exception_summary' => 'RuntimeException: timeout',
                'failed_at'         => '2026-12-17T09:30:00+00:00',
            ]);

        $filtered = $controller->failed(admin_ops_request('GET', ['queue' => 'default', 'query' => 'SMTP'], Request::class))->getData(true);
        expect(array_column($filtered['failed_jobs'], 'id'))->toBe(['job-1'])
            ->and($filtered['failed_jobs'][0]['exception_summary'])->toBe('RuntimeException: SMTP down');

        $shown = $controller->show(admin_ops_request('GET', [], Request::class), 'job-1')->getData(true)['failed_job'];
        expect($shown['exception'])->toStartWith('RuntimeException: SMTP down in /var/www/app/Mail.php:42')
            ->and($shown['payload']['displayName'])->toBe('App\\Jobs\\SendInvoice');

        expect($controller->show(admin_ops_request('GET', [], Request::class), 'nope')->getStatusCode())->toBe(404);
    });

    test('failed jobs retry pushes them back with attempts reset and records it', function () {
        $fixture = admin_ops_fixture();
        admin_ops_failed_job('job-1', 'default', 'App\\Jobs\\SendInvoice', 'RuntimeException: boom', '2026-12-17 08:00:00');
        admin_ops_failed_job('job-2', 'reports', 'App\\Jobs\\BuildReport', 'RuntimeException: boom', '2026-12-17 09:00:00');

        $controller = new AdminJobController();
        $payload    = $controller->retry(admin_ops_request('POST', ['ids' => ['job-1', 'ghost']], Request::class))->getData(true);

        expect($payload['retried'])->toBe([['id' => 'job-1', 'name' => 'App\\Jobs\\SendInvoice', 'queue' => 'default']])
            ->and($payload['missing'])->toBe(['ghost'])
            ->and($payload['audit_log']['action'])->toBe('job.retried')
            ->and($payload['audit_log']['group'])->toBe('maintenance')
            ->and($payload['audit_log']['subject_uuid'])->toBe('job-1')
            ->and($fixture['queue']->pushed)->toHaveCount(1)
            ->and($fixture['queue']->pushed[0]['connection'])->toBe('redis')
            ->and($fixture['queue']->pushed[0]['queue'])->toBe('default')
            ->and($fixture['queue']->pushed[0]['payload']['attempts'])->toBe(0)
            ->and(AdminQueues::findFailed('job-1'))->toBeNull();

        $all = $controller->retry(admin_ops_request('POST', ['all' => true], Request::class))->getData(true);
        expect(array_column($all['retried'], 'id'))->toBe(['job-2'])
            ->and($all['remaining'])->toBe(0)
            ->and($all['audit_log']['after']['all'])->toBeTrue()
            ->and(AdminQueues::failedCount())->toBe(0);

        $none = $controller->retry(admin_ops_request('POST', ['all' => true], Request::class))->getData(true);
        expect($none['retried'])->toBe([])->and($none['audit_log'])->toBeNull();

        expect(fn () => $controller->retry(admin_ops_request('POST', [], Request::class)))->toThrow(ValidationException::class);
    });

    test('failed jobs delete one or flush all, each recorded', function () {
        admin_ops_fixture();
        admin_ops_failed_job('job-1', 'default', 'App\\Jobs\\SendInvoice', 'RuntimeException: boom', '2026-12-17 08:00:00');
        admin_ops_failed_job('job-2', 'default', 'App\\Jobs\\SendInvoice', 'RuntimeException: boom', '2026-12-17 08:00:00');
        admin_ops_failed_job('job-3', 'default', 'App\\Jobs\\SendInvoice', 'RuntimeException: boom', '2026-12-17 08:00:00');

        $controller = new AdminJobController();
        $deleted    = $controller->destroy(admin_ops_request('DELETE', [], Request::class), 'job-1')->getData(true);

        expect($deleted['deleted'])->toBeTrue()
            ->and($deleted['audit_log'])->toMatchArray(['action' => 'job.deleted', 'subject_type' => 'job', 'subject_uuid' => 'job-1', 'subject_name' => 'App\\Jobs\\SendInvoice'])
            ->and($deleted['audit_log']['before']['exception_summary'])->toBe('RuntimeException: boom')
            ->and($controller->destroy(admin_ops_request('DELETE', [], Request::class), 'job-1')->getStatusCode())->toBe(404);

        $flushed = $controller->flush(admin_ops_request('POST', [], Request::class, true))->getData(true);
        expect($flushed['deleted'])->toBe(2)
            ->and($flushed['audit_log'])->toMatchArray(['action' => 'job.flushed', 'before' => ['count' => 2], 'after' => ['count' => 0]])
            ->and($flushed['audit_log']['meta']['confirmed'])->toBeTrue()
            ->and(AdminQueues::failedCount())->toBe(0);
    });

    test('failed jobs work through providers that do not keep them in the database', function () {
        admin_ops_fixture(['queue.failed.driver' => 'file']);
        $failer = new class {
            public array $jobs = [];

            public function all()
            {
                return $this->jobs;
            }

            public function find($id)
            {
                foreach ($this->jobs as $job) {
                    if ($job->id === $id) {
                        return $job;
                    }
                }

                return null;
            }

            public function forget($id)
            {
                $before     = count($this->jobs);
                $this->jobs = array_values(array_filter($this->jobs, fn ($job) => $job->id !== $id));

                return count($this->jobs) < $before;
            }

            public function flush()
            {
                $this->jobs = [];
            }
        };
        $failer->jobs = [
            (object) ['id' => 'f-1', 'connection' => 'redis', 'queue' => 'default', 'payload' => '{"displayName":"A"}', 'exception' => 'E: one', 'failed_at' => '2026-12-17 08:00:00'],
            (object) ['id' => 'f-2', 'connection' => 'redis', 'queue' => 'mail', 'payload' => '{"displayName":"B"}', 'exception' => 'E: two', 'failed_at' => '2026-12-17 09:00:00'],
        ];
        app()->instance('queue.failer', $failer);

        [$rows, $total] = AdminQueues::listFailed('mail', null, 1, 10);
        expect($total)->toBe(1)
            ->and(AdminQueues::present($rows[0]))->toMatchArray(['id' => 'f-2', 'uuid' => null, 'name' => 'B'])
            ->and(AdminQueues::failedIds())->toBe(['f-2', 'f-1'])
            ->and(AdminQueues::failedCount())->toBe(2)
            ->and(AdminQueues::forget('f-1'))->toBeTrue()
            ->and(AdminQueues::flushFailed())->toBe(1);
    });

    // ---------------------------------------------------------------------------------------
    // Scheduled tasks
    // ---------------------------------------------------------------------------------------

    test('scheduled task rows carry the next run and whether the last due run was missed', function () {
        if (!class_exists(Cron\CronExpression::class)) {
            // dragonmantank/cron-expression comes with laravel/framework, not with this package's dev dependencies.
            $this->markTestSkipped('dragonmantank/cron-expression is not installed.');
        }

        admin_ops_fixture();
        $db = app('db')->connection('mysql');
        $db->table('monitored_scheduled_tasks')->insert([
            ['name' => 'on-time', 'cron_expression' => '0 * * * *', 'grace_time_in_minutes' => 5, 'last_started_at' => '2026-12-17 10:00:00', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
            ['name' => 'missed', 'cron_expression' => '30 9 * * *', 'grace_time_in_minutes' => 5, 'last_started_at' => '2026-12-16 09:30:00', 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
            ['name' => 'just-added', 'cron_expression' => '30 9 * * *', 'grace_time_in_minutes' => 5, 'last_started_at' => null, 'created_at' => '2026-12-17 09:50:00', 'updated_at' => '2026-12-17 09:50:00'],
            ['name' => 'bad-cron', 'cron_expression' => 'whenever', 'grace_time_in_minutes' => 5, 'last_started_at' => null, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00'],
        ]);

        $rows = collect((new ScheduleMonitorController())->tasks(admin_ops_request())->getData(true))->keyBy('name');

        expect($rows['on-time'])->toMatchArray(['is_stale' => false, 'next_run_at' => '2026-12-17T11:00:00+00:00'])
            ->and($rows['missed'])->toMatchArray(['is_stale' => true, 'next_run_at' => '2026-12-18T09:30:00+00:00'])
            ->and($rows['just-added']['is_stale'])->toBeFalse()
            ->and($rows['bad-cron'])->toMatchArray(['is_stale' => false, 'next_run_at' => null]);

        $one = (new ScheduleMonitorController())->findRecord(2, admin_ops_request())->getData(true);
        expect($one['is_stale'])->toBeTrue();
    });

    test('running a scheduled task now queues it and records it', function () {
        $fixture = admin_ops_fixture();
        app('db')->connection('mysql')->table('monitored_scheduled_tasks')->insert([
            'name' => 'sandbox-sync', 'cron_expression' => '0 * * * *', 'grace_time_in_minutes' => 5, 'created_at' => '2026-12-01 00:00:00', 'updated_at' => '2026-12-01 00:00:00',
        ]);

        $controller = new ScheduleMonitorController();
        $response   = $controller->run(1, admin_ops_request('POST'));

        expect($response->getStatusCode())->toBe(202)
            ->and($response->getData(true)['status'])->toBe('started')
            ->and($response->getData(true)['audit_log'])->toMatchArray(['action' => 'schedule.task_run', 'group' => 'maintenance', 'subject_type' => 'scheduled_task', 'subject_name' => 'sandbox-sync'])
            ->and($fixture['bus']->dispatched)->toHaveCount(1)
            ->and($fixture['bus']->dispatched[0])->toBeInstanceOf(RunScheduledTask::class)
            ->and($fixture['bus']->dispatched[0]->taskName)->toBe('sandbox-sync')
            ->and($controller->run(99, admin_ops_request('POST'))->getStatusCode())->toBe(404);
    });

    test('the scheduled task job runs the named event with the schedule monitor events', function () {
        $fixture = admin_ops_fixture();
        app()->instance(EventMutex::class, new AdminOpsEventMutex());
        app()->instance(SchedulingMutex::class, new AdminOpsSchedulingMutex());
        $schedule = new Schedule('UTC');
        app()->instance(Schedule::class, $schedule);

        $monitored = new Spatie\ScheduleMonitor\Support\ScheduledTasks\MonitoredScheduledTasks();
        app()->instance(Spatie\ScheduleMonitor\Support\ScheduledTasks\MonitoredScheduledTasks::class, $monitored);

        $ran   = 0;
        $event = $schedule->call(function () use (&$ran) {
            $ran++;
        });
        // What ->monitorName('ping-task') does once the schedule monitor's provider has booted.
        $monitored->setMonitorName($event, 'ping-task');

        $seen = [];
        $fixture['events']->listen(ScheduledTaskStarting::class, function () use (&$seen) {
            $seen[] = 'starting';
        });
        $fixture['events']->listen(ScheduledTaskFinished::class, function () use (&$seen) {
            $seen[] = 'finished';
        });

        (new RunScheduledTask('ping-task'))->handle();

        expect($ran)->toBe(1)
            ->and($seen)->toBe(['starting', 'finished'])
            ->and(RunScheduledTask::findEvent('nope'))->toBeNull()
            ->and(fn () => (new RunScheduledTask('nope'))->handle())->toThrow(RuntimeException::class, 'The scheduled task "nope" is not in this server\'s schedule.');
    });

    // ---------------------------------------------------------------------------------------
    // Backups: download and verify
    // ---------------------------------------------------------------------------------------

    test('a completed backup records its checksum and version', function () {
        $fixture = admin_ops_fixture();
        $run     = admin_ops_run($fixture);

        expect($run->status)->toBe('completed')
            ->and($run->checksum)->toBe(hash_file('sha256', admin_ops_root() . '/disk/' . $run->path))
            ->and($run->app_version)->toBe('1.6.0')
            ->and($run->isRestorable())->toBeTrue();
    });

    test('download gives a signed link that streams the file until it expires', function () {
        $fixture    = admin_ops_fixture();
        $run        = admin_ops_run($fixture);
        $controller = new DatabaseBackupController();

        $payload = $controller->download(admin_ops_request(), $run->uuid, $fixture['backups'])->getData(true);

        expect($payload['expires_at'])->toBe('2026-12-17T10:15:00+00:00')
            ->and($payload['url'])->toStartWith('https://api.fleetbase.test/int/v1/database-backups/runs/' . $run->uuid . '/file?expires=')
            ->and($payload['audit_log'])->toMatchArray(['action' => 'backup.downloaded', 'subject_type' => 'backup', 'subject_uuid' => $run->uuid, 'subject_name' => 'fleetbase backup 2026-12-17 10:00']);

        parse_str((string) parse_url($payload['url'], PHP_URL_QUERY), $query);
        $file = $controller->file(Request::create('/file', 'GET', $query), $run->uuid, $fixture['backups']);

        ob_start();
        $file->sendContent();
        $body = ob_get_clean();

        expect($file->getStatusCode())->toBe(200)
            ->and($file->headers->get('Content-Disposition'))->toContain(basename($run->path))
            ->and($body)->toBe(file_get_contents(admin_ops_root() . '/disk/' . $run->path));

        $tampered = $controller->file(Request::create('/file', 'GET', array_merge($query, ['signature' => str_repeat('0', 64)])), $run->uuid, $fixture['backups']);
        expect($tampered->getStatusCode())->toBe(403);

        Carbon::setTestNow(Carbon::parse('2026-12-17 10:16:00', 'UTC'));
        expect($controller->file(Request::create('/file', 'GET', $query), $run->uuid, $fixture['backups'])->getStatusCode())->toBe(403);
    });

    test('download refuses runs without a file', function () {
        $fixture    = admin_ops_fixture();
        $controller = new DatabaseBackupController();
        $failed     = DatabaseBackup::create(['connection_name' => 'mysql', 'database' => 'fleetbase', 'status' => 'failed', 'trigger' => 'manual', 'disk' => 'backups', 'started_at' => now()]);
        $pruned     = DatabaseBackup::create(['connection_name' => 'mysql', 'database' => 'fleetbase', 'status' => 'completed', 'trigger' => 'manual', 'disk' => 'backups', 'path' => 'old.sql.gz', 'started_at' => now(), 'pruned_at' => now()]);
        $missing    = DatabaseBackup::create(['connection_name' => 'mysql', 'database' => 'fleetbase', 'status' => 'completed', 'trigger' => 'manual', 'disk' => 'backups', 'path' => 'gone.sql.gz', 'started_at' => now()]);

        expect($controller->download(admin_ops_request(), 'nope', $fixture['backups'])->getStatusCode())->toBe(404)
            ->and($controller->download(admin_ops_request(), $failed->uuid, $fixture['backups'])->getStatusCode())->toBe(422)
            ->and($controller->download(admin_ops_request(), $pruned->uuid, $fixture['backups'])->getData(true)['errors'])->toBe(['Retention has removed this backup\'s file.'])
            ->and($controller->download(admin_ops_request(), $missing->uuid, $fixture['backups'])->getStatusCode())->toBe(404);
    });

    test('verify checks size, checksum, archive and dump and keeps the result', function () {
        $fixture = admin_ops_fixture();
        $run     = admin_ops_run($fixture);

        $payload = (new DatabaseBackupController())->verify(admin_ops_request('POST'), $run->uuid, $fixture['verifier'])->getData(true);

        expect($payload['verification'])->toMatchArray([
            'ok'          => true,
            'size'        => $run->size_bytes,
            'checksum'    => $run->checksum,
            'tables'      => 2,
            'created_at'  => '2026-12-17T10:00:00+00:00',
            'app_version' => '1.6.0',
            'issues'      => [],
        ])
            ->and($payload['run']['verified_ok'])->toBeTrue()
            ->and($payload['run']['verified_at'])->toBe('2026-12-17T10:00:00+00:00')
            ->and($payload['audit_log'])->toMatchArray(['action' => 'backup.verified', 'subject_uuid' => $run->uuid])
            ->and($payload['audit_log']['after']['ok'])->toBeTrue()
            ->and(glob(admin_ops_root() . '/tmp/*'))->toBe([]);

        expect((new DatabaseBackupController())->verify(admin_ops_request('POST'), 'nope', $fixture['verifier'])->getStatusCode())->toBe(404);
    });

    test('verify reports a changed, truncated, foreign or missing file', function () {
        $fixture = admin_ops_fixture();
        $disk    = admin_ops_root() . '/disk/';

        $changed = admin_ops_run($fixture);
        $content = gzdecode(file_get_contents($disk . $changed->path));
        file_put_contents($disk . $changed->path, gzencode(str_replace('orders', 'orderz', $content)));
        $changed->forceFill(['size_bytes' => filesize($disk . $changed->path)])->save();
        expect($fixture['verifier']->verify($changed)['verification']['issues'])->toBe(['The file\'s checksum does not match the one recorded when it was written, so it has changed since.']);

        $truncated = admin_ops_run($fixture);
        $bytes     = file_get_contents($disk . $truncated->path);
        file_put_contents($disk . $truncated->path, substr($bytes, 0, (int) (strlen($bytes) / 2)));
        $issues = $fixture['verifier']->verify($truncated)['verification']['issues'];
        expect($issues)->toContain('The archive ends early, so the file is truncated.')
            ->and($issues[0])->toStartWith('The stored file is');

        $fixture['backups']->script = 'echo "hello\n", bin2hex(random_bytes(4000)), "\n-- Dump completed\n";';
        $foreign                    = admin_ops_run($fixture);
        expect($fixture['verifier']->verify($foreign)['verification']['issues'])->toBe(['The file does not start like a MySQL dump.', 'The dump contains no tables.']);

        $garbage = admin_ops_run($fixture);
        file_put_contents($disk . $garbage->path, str_repeat('x', 2000));
        $garbage->forceFill(['size_bytes' => 2000, 'checksum' => null])->save();
        expect($fixture['verifier']->verify($garbage)['verification']['issues'])->toBe(['The file is not a readable gzip archive.']);

        $missing = admin_ops_run($fixture);
        unlink($disk . $missing->path);
        $result = $fixture['verifier']->verify($missing)['verification'];
        expect($result['ok'])->toBeFalse()
            ->and($result['issues'])->toBe(['The file is missing from the "backups" disk.'])
            ->and($missing->fresh()->verification['ok'])->toBeFalse();

        $failed = DatabaseBackup::create(['connection_name' => 'mysql', 'database' => 'fleetbase', 'status' => 'failed', 'trigger' => 'manual', 'disk' => 'backups', 'started_at' => now()]);
        expect($fixture['verifier']->verify($failed)['verification']['issues'])->toBe(['This run did not complete, so it has no file to restore.']);
    });

    // ---------------------------------------------------------------------------------------
    // Restores
    // ---------------------------------------------------------------------------------------

    test('a restore needs every safeguard, the typed phrase and a restorable run', function () {
        $fixture    = admin_ops_fixture();
        $run        = admin_ops_run($fixture);
        $controller = new DatabaseRestoreController();
        $store      = fn (array $input) => $controller->store(admin_ops_request('POST', $input, AdminRequest::class, true), $fixture['restores']);

        expect($store(admin_ops_restore_input($run))->getStatusCode())->toBe(403);

        (new CoreServiceProvider($fixture['container']))->registerAdminOperations();

        foreach (['safety_backup', 'maintenance_mode', 'pause_jobs'] as $safeguard) {
            expect(fn () => $store(admin_ops_restore_input($run, [$safeguard => false])))->toThrow(ValidationException::class);
        }
        expect(fn () => $store(admin_ops_restore_input($run, ['target' => 'new'])))->toThrow(ValidationException::class)
            ->and(fn () => $store(admin_ops_restore_input($run, ['target' => 'new', 'database' => 'bad-name'])))->toThrow(ValidationException::class);

        $wrong = $store(admin_ops_restore_input($run, ['phrase' => 'restore']));
        expect($wrong->getStatusCode())->toBe(422)
            ->and($wrong->getData(true))->toBe(['errors' => ['Type "RESTORE fleetbase" to confirm the restore.'], 'expected_phrase' => 'RESTORE fleetbase']);

        expect($store(admin_ops_restore_input($run, ['run' => 'nope']))->getStatusCode())->toBe(404);

        $pruned = DatabaseBackup::create(['connection_name' => 'mysql', 'database' => 'fleetbase', 'status' => 'completed', 'trigger' => 'manual', 'disk' => 'backups', 'path' => 'old.sql.gz', 'started_at' => now(), 'pruned_at' => now()]);
        expect($store(admin_ops_restore_input($pruned))->getStatusCode())->toBe(422);

        $fixture['restores']->existing = ['fleetbase_copy'];
        expect($store(admin_ops_restore_input($run, ['target' => 'new', 'database' => 'fleetbase', 'phrase' => 'RESTORE fleetbase']))->getData(true)['errors'])->toBe(['A new database needs a name other than the live one.'])
            ->and($store(admin_ops_restore_input($run, ['target' => 'new', 'database' => 'fleetbase_copy', 'phrase' => 'RESTORE fleetbase_copy']))->getData(true)['errors'])->toBe(['A database named fleetbase_copy already exists.']);

        expect($fixture['bus']->dispatched)->toBe([])
            ->and(DatabaseRestore::count())->toBe(0);
    });

    test('starting a restore records it, queues it and refuses a second one', function () {
        $fixture = admin_ops_fixture();
        (new CoreServiceProvider($fixture['container']))->registerAdminOperations();
        $run        = admin_ops_run($fixture);
        $controller = new DatabaseRestoreController();

        $response = $controller->store(admin_ops_request('POST', admin_ops_restore_input($run), AdminRequest::class, true), $fixture['restores']);
        $payload  = $response->getData(true);

        expect($response->getStatusCode())->toBe(202)
            ->and($payload['restore'])->toMatchArray([
                'status'             => 'queued',
                'target'             => 'this',
                'connection'         => 'mysql',
                'database'           => 'fleetbase',
                'run_id'             => $run->uuid,
                'safety_run'         => null,
                'safety_run_id'      => null,
                'error'              => null,
                'maintenance_active' => false,
                'admin_uuid'         => 'admin-1',
            ])
            ->and($payload['restore']['run']['id'])->toBe($run->uuid)
            ->and(array_column($payload['restore']['steps'], 'key'))->toBe(['verify', 'safety_backup', 'maintenance_on', 'pause_jobs', 'restore', 'migrate', 'resume_jobs', 'maintenance_off'])
            ->and(array_unique(array_column($payload['restore']['steps'], 'status')))->toBe(['pending'])
            ->and($payload['audit_log'])->toMatchArray(['action' => 'backup.restore_started', 'group' => 'maintenance', 'subject_type' => 'backup', 'subject_uuid' => $run->uuid])
            ->and($payload['audit_log']['meta']['confirmed'])->toBeTrue()
            ->and($payload['audit_log']['after'])->toBe(['restore' => $payload['restore']['id'], 'target' => 'this', 'database' => 'fleetbase'])
            ->and($fixture['bus']->dispatched)->toHaveCount(1)
            ->and($fixture['bus']->dispatched[0])->toBeInstanceOf(RunDatabaseRestore::class)
            ->and($fixture['bus']->dispatched[0]->restoreUuid)->toBe($payload['restore']['id']);

        $second = $controller->store(admin_ops_request('POST', admin_ops_restore_input($run), AdminRequest::class, true), $fixture['restores']);
        expect($second->getStatusCode())->toBe(409)
            ->and($second->getData(true)['restore']['id'])->toBe($payload['restore']['id']);

        $shown = $controller->show(admin_ops_request(), $payload['restore']['id'])->getData(true);
        expect($shown['restore']['status'])->toBe('queued')
            ->and($controller->show(admin_ops_request(), 'nope')->getStatusCode())->toBe(404)
            ->and(array_column($controller->index(admin_ops_request())->getData(true)['restores'], 'id'))->toBe([$payload['restore']['id']]);
    });

    test('a restore verifies, backs up, holds maintenance and paused jobs, imports, migrates and resumes', function () {
        $fixture  = admin_ops_fixture();
        $run      = admin_ops_run($fixture);
        $service  = $fixture['restores'];
        $restore  = $service->start($run, 'this', 'fleetbase', admin_ops_admin());
        $db       = app('db')->connection('mysql');
        $progress = [];

        // Written after the backup: the restore must not lose them.
        Carbon::setTestNow(Carbon::parse('2026-12-17 10:05:00', 'UTC'));
        Fleetbase\Support\AdminAudit::record('settings.mail.updated', ['admin' => admin_ops_admin()]);

        $service->onImport = function () use ($db, $restore, $fixture, &$progress) {
            $progress                       = DatabaseRestore::findForAdmin($restore->uuid)->toAdminArray();
            $progress['maintenance_on_now'] = $fixture['maintenance']->on;
            // What the dump does: tables go back to how they were when it was taken.
            $db->table('admin_audit_logs')->delete();
            $db->table('database_backups')->delete();
            $db->table('database_restores')->delete();
            $db->table('database_backups')->insert(['uuid' => $restore->run_uuid, 'connection_name' => 'mysql', 'database' => 'fleetbase', 'status' => 'running', 'trigger' => 'manual', 'disk' => 'backups', 'started_at' => '2026-12-17 10:00:00']);
        };

        (new RunDatabaseRestore($restore->uuid))->handle($service);

        $done = DatabaseRestore::findForAdmin($restore->uuid);

        expect($done->status)->toBe('completed')
            ->and(admin_ops_steps($done))->toBe([
                'verify'          => 'done',
                'safety_backup'   => 'done',
                'maintenance_on'  => 'done',
                'pause_jobs'      => 'done',
                'restore'         => 'done',
                'migrate'         => 'done',
                'resume_jobs'     => 'done',
                'maintenance_off' => 'done',
            ])
            ->and($done->safety_run_uuid)->not->toBeNull()
            ->and($done->safetyRun()->trigger)->toBe('pre_restore')
            ->and($done->maintenance_active)->toBeFalse()
            ->and($done->paused_queues)->toBe([])
            ->and($fixture['maintenance']->payloads[0][MaintenanceMode::PAYLOAD_KEY])->toBe($restore->uuid)
            ->and($fixture['maintenance']->on)->toBeFalse()
            ->and($service->imports[0]['database'])->toBe('fleetbase')
            ->and($service->imports[0]['sql'])->toStartWith('-- MySQL dump')
            ->and($service->migrations)->toBe(['mysql'])
            ->and($service->resumed)->toBe([['redis:default', 'redis:webhooks']]);

        // Progress was readable mid-restore, with maintenance on and jobs paused.
        expect($progress['status'])->toBe('running')
            ->and($progress['maintenance_on_now'])->toBeTrue()
            ->and($progress['maintenance_active'])->toBeTrue()
            ->and(admin_ops_steps($progress))->toMatchArray(['pause_jobs' => 'done', 'restore' => 'running', 'migrate' => 'pending']);

        // Rows written since the backup survived the import, and the run's own row is current.
        expect(AdminAuditLog::where('action', 'settings.mail.updated')->count())->toBe(1)
            ->and(DatabaseBackup::where('uuid', $run->uuid)->value('status'))->toBe('completed')
            ->and(DatabaseBackup::where('uuid', $done->safety_run_uuid)->exists())->toBeTrue()
            ->and(DatabaseRestore::query()->whereKey($restore->uuid)->value('status'))->toBe('completed')
            ->and(admin_ops_audit('backup.restore_completed'))->not->toBeNull()
            ->and(admin_ops_audit('backup.restore_completed')->admin_uuid)->toBe('admin-1')
            ->and(admin_ops_audit('backup.restore_completed')->meta['confirmed'])->toBeTrue()
            ->and(glob(admin_ops_root() . '/tmp/*'))->toBe([]);

        // The job only runs a queued restore.
        (new RunDatabaseRestore($restore->uuid))->handle($service);
        (new RunDatabaseRestore('nope'))->handle($service);
        expect($service->imports)->toHaveCount(1);
    });

    test('a restore that fails after maintenance starts stays in maintenance and names the safety backup', function () {
        $fixture              = admin_ops_fixture();
        $run                  = admin_ops_run($fixture);
        $service              = $fixture['restores'];
        $service->importError = new RuntimeException('ERROR 1064 at line 12');
        $restore              = $service->start($run, 'this', 'fleetbase', admin_ops_admin());

        $service->execute($restore);
        $failed = DatabaseRestore::findForAdmin($restore->uuid);

        expect($failed->status)->toBe('failed')
            ->and(admin_ops_steps($failed))->toBe([
                'verify'          => 'done',
                'safety_backup'   => 'done',
                'maintenance_on'  => 'done',
                'pause_jobs'      => 'done',
                'restore'         => 'failed',
                'migrate'         => 'skipped',
                'resume_jobs'     => 'pending',
                'maintenance_off' => 'pending',
            ])
            ->and($failed->error)->toBe('ERROR 1064 at line 12 Maintenance mode is still on and jobs are paused. The backup taken just before the restore is ' . $failed->safety_run_uuid . ': restore it, or turn maintenance mode off.')
            ->and($failed->maintenance_active)->toBeTrue()
            ->and($failed->paused_queues)->toBe(['redis:default', 'redis:webhooks'])
            ->and($fixture['maintenance']->on)->toBeTrue()
            ->and($service->migrations)->toBe([])
            ->and($service->resumed)->toBe([])
            ->and(admin_ops_audit('backup.restore_failed')->after['safety_run'])->toBe($failed->safety_run_uuid);

        $shown = (new DatabaseRestoreController())->show(admin_ops_request(), $restore->uuid)->getData(true)['restore'];
        expect($shown['safety_run']['id'])->toBe($failed->safety_run_uuid)
            ->and($shown['safety_run']['trigger'])->toBe('pre_restore');

        $off     = (new DatabaseRestoreController())->maintenanceOff(admin_ops_request('POST', [], AdminRequest::class, true), $restore->uuid, $service);
        $payload = $off->getData(true);

        expect($off->getStatusCode())->toBe(200)
            ->and($payload['restore']['maintenance_active'])->toBeFalse()
            ->and(admin_ops_steps($payload['restore']))->toMatchArray(['resume_jobs' => 'done', 'maintenance_off' => 'done'])
            ->and($fixture['maintenance']->on)->toBeFalse()
            ->and($service->resumed)->toBe([['redis:default', 'redis:webhooks']])
            ->and($payload['audit_log'])->toMatchArray(['action' => 'backup.maintenance_off', 'before' => ['maintenance_active' => true, 'paused_queues' => ['redis:default', 'redis:webhooks']]])
            ->and($payload['audit_log']['meta']['confirmed'])->toBeTrue();
    });

    test('a restore from the safety backup takes over the maintenance mode a failed one left on', function () {
        $fixture              = admin_ops_fixture();
        $run                  = admin_ops_run($fixture);
        $service              = $fixture['restores'];
        $service->importError = new RuntimeException('ERROR 2013: Lost connection');
        $first                = $service->execute($service->start($run, 'this', 'fleetbase', admin_ops_admin()));

        $service->importError = null;
        $safety               = $service->resolveRun($first->safety_run_uuid);
        $second               = $service->execute($service->start($safety, 'this', 'fleetbase', admin_ops_admin()));

        expect($second->status)->toBe('completed')
            ->and($second->steps[2]['message'])->toBe('Maintenance mode was already on.')
            ->and($fixture['maintenance']->payloads)->toHaveCount(1)
            ->and($fixture['maintenance']->on)->toBeFalse()
            ->and(DatabaseRestore::findForAdmin($first->uuid)->maintenance_active)->toBeFalse()
            ->and(admin_ops_steps(DatabaseRestore::findForAdmin($first->uuid)))->toMatchArray(['resume_jobs' => 'skipped', 'maintenance_off' => 'skipped']);

        expect((new DatabaseRestoreController())->maintenanceOff(admin_ops_request('POST', [], AdminRequest::class, true), $second->uuid, $service)->getStatusCode())->toBe(409);
    });

    test('a restore stops before maintenance when the file or the safety backup fails', function () {
        $fixture = admin_ops_fixture();
        $service = $fixture['restores'];

        $run = admin_ops_run($fixture);
        unlink(admin_ops_root() . '/disk/' . $run->path);
        $bad = $service->execute($service->start($run, 'this', 'fleetbase', admin_ops_admin()));

        expect($bad->status)->toBe('failed')
            ->and($bad->error)->toBe('The backup did not pass verification: The file is missing from the "backups" disk.')
            ->and(admin_ops_steps($bad))->toBe([
                'verify'          => 'failed',
                'safety_backup'   => 'skipped',
                'maintenance_on'  => 'skipped',
                'pause_jobs'      => 'skipped',
                'restore'         => 'skipped',
                'migrate'         => 'skipped',
                'resume_jobs'     => 'skipped',
                'maintenance_off' => 'skipped',
            ])
            ->and($bad->maintenance_active)->toBeFalse();

        $run                        = admin_ops_run($fixture);
        $fixture['backups']->script = 'fwrite(STDERR, "mysqldump: Got error: 1045: Access denied"); exit(2);';
        $noSafety                   = $service->execute($service->start($run, 'this', 'fleetbase', admin_ops_admin()));

        expect($noSafety->status)->toBe('failed')
            ->and($noSafety->error)->toStartWith('The safety backup failed, so nothing was restored: The dump exited with code 2')
            ->and($noSafety->safetyRun()->status)->toBe('failed')
            ->and(admin_ops_steps($noSafety))->toMatchArray(['verify' => 'done', 'safety_backup' => 'failed', 'maintenance_on' => 'skipped', 'maintenance_off' => 'skipped'])
            ->and($fixture['maintenance']->payloads)->toBe([])
            ->and($service->imports)->toBe([]);
    });

    test('a failed migration after the import leaves maintenance on', function () {
        $fixture               = admin_ops_fixture();
        $service               = $fixture['restores'];
        $service->migrateError = new RuntimeException('SQLSTATE[42S01]: Table already exists');

        $restore = $service->execute($service->start(admin_ops_run($fixture), 'this', 'fleetbase', admin_ops_admin()));

        expect($restore->status)->toBe('failed')
            ->and(admin_ops_steps($restore))->toMatchArray(['restore' => 'done', 'migrate' => 'failed', 'resume_jobs' => 'pending', 'maintenance_off' => 'pending'])
            ->and($fixture['maintenance']->on)->toBeTrue();
    });

    test('a restore into a new database creates it and leaves its schema alone', function () {
        $fixture = admin_ops_fixture();
        $service = $fixture['restores'];

        $restore = $service->execute($service->start(admin_ops_run($fixture), 'new', 'fleetbase_copy', admin_ops_admin()));

        expect($restore->status)->toBe('completed')
            ->and($service->created)->toBe([['mysql', 'fleetbase_copy']])
            ->and($service->imports[0]['database'])->toBe('fleetbase_copy')
            ->and($service->migrations)->toBe([])
            ->and(admin_ops_steps($restore)['migrate'])->toBe('skipped');
    });

    test('restore progress is read from the cache while the table is being replaced, and a lost run comes back from its copy', function () {
        $fixture = admin_ops_fixture();
        $run     = admin_ops_run($fixture);
        $service = $fixture['restores'];
        $restore = $service->start($run, 'this', 'fleetbase', admin_ops_admin());

        app('db')->connection('mysql')->table('database_restores')->delete();
        expect(DatabaseRestore::findForAdmin($restore->uuid)?->status)->toBe('queued');

        app('db')->connection('mysql')->getSchemaBuilder()->drop('database_restores');
        expect(DatabaseRestore::findForAdmin($restore->uuid)?->status)->toBe('queued');
        (require __DIR__ . '/../../../migrations/2026_12_17_000302_create_database_restores_table.php')->up();
        $restore->persist();

        app('db')->connection('mysql')->table('database_backups')->where('uuid', $run->uuid)->delete();
        $back = $service->resolveRun($run->uuid);
        expect($back)->not->toBeNull()
            ->and($back->checksum)->toBe($run->checksum)
            ->and(DatabaseBackup::where('uuid', $run->uuid)->exists())->toBeTrue()
            ->and($service->resolveRun('nope'))->toBeNull();
    });

    test('the import streams the decompressed dump into the mysql client with the password kept off the command line', function () {
        $fixture = admin_ops_fixture();
        $run     = admin_ops_run($fixture);
        $file    = admin_ops_root() . '/disk/' . $run->path;
        $probe   = new AdminOpsImportProbe($fixture['backups'], $fixture['verifier'], new MaintenanceMode());
        $config  = config('database.connections.mysql');

        $probe->import($config, 'fleetbase', $file);

        expect(file_get_contents(admin_ops_root() . '/imported.sql'))->toBe(gzdecode(file_get_contents($file)))
            ->and($probe->commands[0])->toBe(['mysql', '--host=db.x.test', '--port=3306', '--user=fleetbase', '--default-character-set=utf8mb4', 'fleetbase'])
            ->and(implode(' ', $probe->commands[0]))->not->toContain('db secret')
            ->and($probe->envs[0])->toBe(['MYSQL_PWD' => 'db secret'])
            ->and($probe->importCommand(['unix_socket' => '/run/mysqld.sock', 'username' => 'root'], 'x'))->toBe(['mysql', '--socket=/run/mysqld.sock', '--user=root', '--default-character-set=utf8mb4', 'x']);

        $probe->exitCode = 1;
        expect(fn () => $probe->import($config, 'fleetbase', $file))->toThrow(Fleetbase\Services\DatabaseBackup\DatabaseBackupException::class, 'The import exited with code 1: ERROR 1049: Unknown database');
    });

    test('only one restore runs at a time', function () {
        $fixture = admin_ops_fixture();
        $service = $fixture['restores'];
        $lock    = Cache::lock(DatabaseRestoreService::LOCK_KEY, 60);
        $lock->get();

        $restore = $service->execute($service->start(admin_ops_run($fixture), 'this', 'fleetbase', admin_ops_admin()));

        expect($restore->status)->toBe('failed')
            ->and($restore->error)->toBe('Another restore is already running.')
            ->and(array_unique(array_values(admin_ops_steps($restore))))->toBe(['skipped']);
    });
    // ---------------------------------------------------------------------------------------
    // Health: the less common outcomes of each check
    // ---------------------------------------------------------------------------------------

    test('health reports a cache that cannot be written or does not keep what is written', function () {
        admin_ops_fixture();

        app()->instance('cache', new class {
            public function put(...$arguments): void
            {
                throw new RuntimeException('Connection refused');
            }
        });
        Facade::clearResolvedInstance('cache');
        $down = AdminHealth::cache();

        app()->instance('cache', new class {
            public function put(...$arguments): void
            {
            }

            public function get(...$arguments): mixed
            {
                return null;
            }

            public function forget(...$arguments): void
            {
            }
        });
        Facade::clearResolvedInstance('cache');

        expect($down)->toMatchArray(['status' => 'critical', 'summary' => 'The cache cannot be written.', 'detail' => 'Connection refused'])
            ->and(AdminHealth::cache())->toMatchArray(['status' => 'critical', 'summary' => 'The cache does not keep what is written to it.', 'detail' => 'Store "redis" returned nothing for a value written a moment before.']);
    });

    test('health cannot judge the scheduler or backups before their tables exist', function () {
        admin_ops_fixture();
        $schema = app('db')->connection('mysql')->getSchemaBuilder();
        $schema->drop('monitored_scheduled_tasks');
        $schema->drop('database_restores');
        $schema->drop('database_backups');

        expect(AdminHealth::scheduler())->toMatchArray(['status' => 'unknown', 'summary' => 'The schedule monitor is not installed.'])
            ->and(AdminHealth::backups())->toMatchArray(['status' => 'unknown', 'summary' => 'Backup runs are not recorded yet.']);
    });

    test('health warns when the latest backup failed even though a recent one succeeded', function () {
        admin_ops_fixture();
        DatabaseBackup::create(['connection_name' => 'mysql', 'database' => 'fleetbase', 'status' => 'completed', 'trigger' => 'scheduled', 'disk' => 'backups', 'path' => 'a.sql.gz', 'started_at' => '2026-12-17 02:00:00']);
        DatabaseBackup::create(['connection_name' => 'mysql', 'database' => 'fleetbase', 'status' => 'failed', 'trigger' => 'manual', 'disk' => 'backups', 'path' => null, 'started_at' => '2026-12-17 09:00:00', 'error' => 'Disk full']);

        expect(AdminHealth::backups())->toMatchArray(['status' => 'warning', 'summary' => 'The latest backup failed.', 'detail' => 'The last good backup started 8 hours ago (daily schedule).']);
    });

    test('backup schedules are allowed their own interval before a backup counts as late', function () {
        $interval = new ReflectionMethod(AdminHealth::class, 'backupIntervalMinutes');

        expect(array_map(fn ($frequency) => $interval->invoke(null, $frequency), ['hourly', 'every_six_hours', 'every_twelve_hours', 'daily', 'weekly']))
            ->toBe([60, 360, 720, 1440, 10080]);
    });

    test('health reports a disk that does not give back what was written to it', function () {
        admin_ops_fixture();
        app()->instance('filesystem', new class {
            public function disk(?string $name = null): object
            {
                return new class {
                    public function put(string $path, string $contents): bool
                    {
                        return true;
                    }

                    public function get(string $path): ?string
                    {
                        return 'something else';
                    }

                    public function delete(string $path): bool
                    {
                        return true;
                    }
                };
            }
        });
        Facade::clearResolvedInstance('filesystem');

        expect(AdminHealth::storage())->toMatchArray(['status' => 'critical', 'summary' => 'Files written to the default disk cannot be read back.', 'detail' => 'Disk "local".']);
    });

    test('health reports a missing mailer as critical', function () {
        admin_ops_fixture(['mail.default' => '']);

        expect(AdminHealth::mail())->toMatchArray(['status' => 'critical', 'summary' => 'No mailer is configured.']);
    });

    test('health reads the connected clients from a running socket server', function () {
        admin_ops_fixture([
            'broadcasting.connections.socketcluster.auth_key'    => str_repeat('k', 48),
            'broadcasting.connections.socketcluster.publish_url' => 'http://socket.x.test:8001',
        ]);
        Illuminate\Support\Facades\Http::swap(new Illuminate\Http\Client\Factory());
        Illuminate\Support\Facades\Http::fake(['*' => Illuminate\Support\Facades\Http::sequence()->push(['clientCount' => 7], 200)->push(['uptime' => 30], 200)]);

        expect(AdminHealth::realtime())->toBe(['title' => 'Realtime', 'status' => 'ok', 'summary' => 'The socket server is running.', 'metric' => ['label' => 'Connected', 'value' => 7, 'unit' => 'clients']])
            ->and(AdminHealth::realtime()['metric'])->toBeNull();
    });
}
