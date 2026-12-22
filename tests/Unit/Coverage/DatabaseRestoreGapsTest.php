<?php

namespace Illuminate\Foundation\Bus {
    if (!trait_exists(Dispatchable::class)) {
        trait Dispatchable
        {
        }
    }
}

namespace {
    use Fleetbase\Http\Controllers\Internal\v1\DatabaseBackupController;
    use Fleetbase\Http\Controllers\Internal\v1\DatabaseRestoreController;
    use Fleetbase\Http\Requests\AdminRequest;
    use Fleetbase\Models\AdminAuditLog;
    use Fleetbase\Models\DatabaseBackup;
    use Fleetbase\Models\DatabaseRestore;
    use Fleetbase\Services\DatabaseBackup\DatabaseBackupException;
    use Fleetbase\Services\DatabaseBackup\DatabaseBackupService;
    use Fleetbase\Services\DatabaseBackup\DatabaseBackupVerifier;
    use Fleetbase\Services\DatabaseBackup\DatabaseRestoreService;
    use Fleetbase\Support\AdminCapabilities;
    use Fleetbase\Support\AdminQueues;
    use Fleetbase\Support\DatabaseBackupSettings;
    use Fleetbase\Support\MaintenanceMode;
    use Illuminate\Cache\ArrayStore;
    use Illuminate\Cache\Repository as CacheRepository;
    use Illuminate\Container\Container;
    use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
    use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
    use Illuminate\Contracts\Filesystem\Filesystem;
    use Illuminate\Database\Capsule\Manager as Capsule;
    use Illuminate\Database\Eloquent\Model as EloquentModel;
    use Illuminate\Database\SQLiteConnection;
    use Illuminate\Events\Dispatcher;
    use Illuminate\Filesystem\FilesystemAdapter;
    use Illuminate\Filesystem\FilesystemManager;
    use Illuminate\Http\Request;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Facades\Cache;
    use Illuminate\Support\Facades\Facade;
    use Illuminate\Translation\ArrayLoader;
    use Illuminate\Translation\Translator;
    use Illuminate\Validation\Factory as ValidationFactory;
    use League\Flysystem\Filesystem as Flysystem;
    use League\Flysystem\Local\LocalFilesystemAdapter;
    use Symfony\Component\Process\Process;

    /** The app, with Laravel's maintenance mode replaced by the test's. */
    class RestoreGapContainer extends FleetbaseTestContainer
    {
        public ?object $maintenance = null;

        public function maintenanceMode(): object
        {
            return $this->maintenance;
        }
    }

    class RestoreGapMaintenance
    {
        public bool $on       = false;
        public bool $unusable = false;
        public int $offs      = 0;

        public function active(): bool
        {
            if ($this->unusable) {
                throw new RuntimeException('The maintenance file cannot be read.');
            }

            return $this->on;
        }

        public function activate(array $payload): void
        {
            $this->on = true;
        }

        public function deactivate(): void
        {
            $this->on = false;
            $this->offs++;
        }
    }

    /** A queue manager that can pause and resume (Laravel 11+). */
    class RestoreGapQueue
    {
        public array $paused  = [];
        public array $resumed = [];

        public function pause($connection, $queue): void
        {
            $this->paused[] = $connection . ':' . $queue;
        }

        public function resume($connection, $queue): void
        {
            $this->resumed[] = $connection . ':' . $queue;
        }
    }

    class RestoreGapBus implements BusDispatcher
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

    /** `php artisan` as the restore's migrate step calls it. */
    class RestoreGapArtisan
    {
        public array $calls = [];

        public function __construct(public int $code = 0, public string $output = '')
        {
        }

        public function call($command, array $parameters = [], $outputBuffer = null): int
        {
            $this->calls[] = [$command, $parameters];

            return $this->code;
        }

        public function output(): string
        {
            return $this->output;
        }
    }

    /** A cache store without locks: the restore runs unlocked rather than not at all. */
    class RestoreGapLocklessCache extends CacheRepository
    {
        public function lock(...$arguments)
        {
            throw new BadMethodCallException('This cache store does not support locks.');
        }
    }

    /** A cache that is down. */
    class RestoreGapBrokenCache
    {
        public function __call($method, $arguments)
        {
            throw new RuntimeException('Cache connection refused');
        }
    }

    /** The SQLite stand-in for the MySQL server: CREATE DATABASE is recorded, not run. */
    class RestoreGapConnection extends SQLiteConnection
    {
        public array $created = [];

        /** Tables whose reads fail, as a locked or corrupt table's do. */
        public array $unreadable = [];

        public function select($query, $bindings = [], $useReadPdo = true)
        {
            foreach ($this->unreadable as $table) {
                if (str_contains($query, 'from "' . $table . '"')) {
                    throw new RuntimeException("Table '{$table}' is marked as crashed and should be repaired");
                }
            }

            return parent::select($query, $bindings, $useReadPdo);
        }

        public function statement($query, $bindings = [])
        {
            if (str_starts_with($query, 'CREATE DATABASE')) {
                $this->created[] = $query;

                return true;
            }

            return parent::statement($query, $bindings);
        }
    }

    /** The backup service with mysqldump replaced by a fixed dump, and the disk a run reads from chosen by the test. */
    class RestoreGapBackups extends DatabaseBackupService
    {
        public ?Closure $diskForRun = null;

        public function dump(string $connection, string $fileName): string
        {
            $file = rtrim((string) config('database-backups.tmp_dir'), '/') . '/' . $fileName;
            file_put_contents($file, gzencode(restore_gap_sql()));

            return $file;
        }

        public function diskForRun(DatabaseBackup $run, ?array $settings = null): Filesystem
        {
            return $this->diskForRun ? ($this->diskForRun)($run) : parent::diskForRun($run, $settings);
        }
    }

    /** The real restore with only the mysql client import recorded instead of run. */
    class RestoreGapRestores extends DatabaseRestoreService
    {
        public array $imports = [];

        protected function importDump(array $config, string $database, string $file): void
        {
            $this->imports[] = ['database' => $database, 'sql' => gzdecode((string) file_get_contents($file))];
        }
    }

    /** The real restore, its server-side parts callable one at a time. */
    class RestoreGapProbe extends DatabaseRestoreService
    {
        public ?string $cwd = null;

        public function preserve(DatabaseRestore $restore, ?DatabaseBackup $run): ?array
        {
            return $this->preserveRows($restore, $run);
        }

        public function reinstate(array $rows): void
        {
            $this->reinstateRows($rows);
        }

        public function create(string $connection, string $database): void
        {
            $this->createDatabase($connection, $database);
        }

        public function import(array $config, string $database, string $file): void
        {
            $this->importDump($config, $database, $file);
        }

        public function migrate(string $connection): ?string
        {
            return $this->runMigrations($connection);
        }

        public function pause(): array
        {
            return $this->pauseQueues();
        }

        public function resume(array $queues): void
        {
            $this->resumeQueues($queues);
        }

        protected function makeProcess(array $command, array $env): Process
        {
            $process = parent::makeProcess($command, $env);
            if ($this->cwd) {
                $process->setWorkingDirectory($this->cwd);
            }

            return $process;
        }
    }

    /** A local disk whose reads, and whether it hands out temporary URLs, the test decides. */
    class RestoreGapDisk extends FilesystemAdapter
    {
        public mixed $stream     = false;
        public bool $temporary   = false;
        public array $urlOptions = [];

        public static function make(string $root): static
        {
            $adapter = new LocalFilesystemAdapter($root);

            return new static(new Flysystem($adapter), $adapter, ['root' => $root]);
        }

        public function readStream($path)
        {
            return $this->stream === false ? parent::readStream($path) : $this->stream;
        }

        public function providesTemporaryUrls()
        {
            return $this->temporary;
        }

        public function temporaryUrl($path, $expiration, array $options = [])
        {
            $this->urlOptions = $options;

            return 'https://bucket.example.test/' . $path . '?expires=' . $expiration->getTimestamp();
        }
    }

    /** A stream that yields nothing, then part of the file, then fails, as a dropped network read does. */
    class RestoreGapFailingStream
    {
        public static int $reads = 0;

        public $context;

        public function stream_open($path, $mode, $options, &$opened): bool
        {
            static::$reads = 0;

            return true;
        }

        public function stream_read($count): string|false
        {
            static::$reads++;

            return match (static::$reads) {
                1       => '',
                2       => 'partial',
                default => false,
            };
        }

        public function stream_eof(): bool
        {
            return false;
        }

        public function stream_close(): void
        {
        }

        public function stream_stat(): array
        {
            return [];
        }
    }

    function restore_gap_root(): string
    {
        return sys_get_temp_dir() . '/fleetbase-restore-gaps-test';
    }

    function restore_gap_rmdir(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }

        rmdir($directory);
    }

    function restore_gap_sql(): string
    {
        return "-- MySQL dump 10.19\nCREATE TABLE `users` (`id` int);\nCREATE TABLE `orders` (`id` int);\nINSERT INTO `users` VALUES (1);\n-- Dump completed on 2026-12-17 10:00:00\n";
    }

    function restore_gap_fixture(): array
    {
        EloquentModel::clearBootedModels();
        Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'UTC'));

        $maintenance            = new RestoreGapMaintenance();
        $instance               = new RestoreGapContainer();
        $instance->maintenance  = $maintenance;
        Container::setInstance($instance);

        $root = restore_gap_root();
        restore_gap_rmdir($root);
        mkdir($root . '/disk/nightly', 0777, true);
        mkdir($root . '/archive', 0777, true);
        mkdir($root . '/tmp', 0777, true);

        $sqlite    = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
        $container = bind_test_container([
            'app.env'                           => 'production',
            'app.key'                           => 'test-app-key',
            'app.url'                           => 'https://api.fleetbase.test',
            'app.timezone'                      => 'UTC',
            'database.default'                  => 'mysql',
            'database.connections.mysql'        => $sqlite,
            'fleetbase.connection.db'           => 'mysql',
            'fleetbase.connection.sandbox'      => 'sandbox',
            'fleetbase.updates.current_version' => '1.6.0',
            'queue.default'                     => 'redis',
            'queue.connections.redis'           => ['driver' => 'redis', 'queue' => 'default'],
            'queue.failed'                      => ['driver' => 'null'],
            'webhook-server.queue'              => 'webhooks',
            'filesystems.default'               => 'local',
            'filesystems.disks'                 => [
                'backups' => ['driver' => 'local', 'root' => $root . '/disk'],
                'archive' => ['driver' => 'local', 'root' => $root . '/archive'],
            ],
            'database-backups.enabled'         => true,
            'database-backups.disk'            => 'backups',
            'database-backups.path'            => 'nightly',
            'database-backups.connections'     => ['mysql'],
            'database-backups.retention_days'  => 30,
            'database-backups.min_size_bytes'  => 1,
            'database-backups.tmp_dir'         => $root . '/tmp',
            'database-backups.restore_enabled' => true,
        ]);

        $container->instance('cache', new CacheRepository(new ArrayStore()));
        $container->instance('filesystem', new FilesystemManager($container));
        $events = new Dispatcher($container);
        $container->instance('events', $events);
        $queue = new RestoreGapQueue();
        $container->instance('queue', $queue);
        $bus = new RestoreGapBus();
        $container->instance(BusDispatcher::class, $bus);
        $artisan = new RestoreGapArtisan(0, 'Nothing to migrate.');
        $container->instance(ConsoleKernel::class, $artisan);
        Facade::clearResolvedInstances();

        $capsule = new Capsule($container);
        $capsule->addConnection($sqlite, 'mysql');
        $capsule->getDatabaseManager()->extend('mysql', fn (array $config) => new RestoreGapConnection(new PDO('sqlite::memory:'), ':memory:', '', $config));
        $capsule->setEventDispatcher($events);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $capsule->getDatabaseManager()->setDefaultConnection('mysql');
        $container->instance('db', $capsule->getDatabaseManager());
        $container->instance('db.schema', $capsule->getConnection('mysql')->getSchemaBuilder());
        Facade::clearResolvedInstance('db');
        Facade::clearResolvedInstance('db.schema');

        // No users table: the audit falls back to no admin when it cannot be read.
        $schema = $capsule->getConnection('mysql')->getSchemaBuilder();
        $schema->create('settings', function ($table) {
            $table->increments('id');
            $table->string('key')->unique();
            $table->text('value')->nullable();
        });
        (require __DIR__ . '/../../../migrations/2026_12_17_000001_create_admin_audit_logs_table.php')->up();
        (require __DIR__ . '/../../../migrations/2026_10_06_000000_create_database_backups_table.php')->up();
        (require __DIR__ . '/../../../migrations/2026_12_17_000301_add_verification_to_database_backups_table.php')->up();
        (require __DIR__ . '/../../../migrations/2026_12_17_000302_create_database_restores_table.php')->up();

        // The open SQLite connection stays; from here on `mysql` reads as a MySQL connection.
        $container->make('config')->set('database.connections.mysql', ['driver' => 'mysql', 'host' => 'db.x.test', 'port' => 3306, 'username' => 'fleetbase', 'password' => 'db secret', 'database' => 'fleetbase']);

        $backups  = new RestoreGapBackups();
        $verifier = new DatabaseBackupVerifier($backups);
        $restores = new RestoreGapRestores($backups, $verifier, new MaintenanceMode());
        $probe    = new RestoreGapProbe($backups, $verifier, new MaintenanceMode());

        $validation = new ValidationFactory(new Translator(new ArrayLoader(), 'en'));
        Request::macro('validate', function (array $rules) use ($validation) {
            return $validation->make($this->all(), $rules)->validate();
        });

        AdminCapabilities::flush();
        AdminQueues::flush();

        return compact('container', 'capsule', 'queue', 'bus', 'artisan', 'maintenance', 'backups', 'verifier', 'restores', 'probe', 'root');
    }

    function restore_gap_db(): RestoreGapConnection
    {
        return app('db')->connection('mysql');
    }

    /** The server's list of databases, as information_schema shows it. */
    function restore_gap_schemata(array $databases): void
    {
        $db = restore_gap_db();
        $db->getPdo()->exec("ATTACH DATABASE ':memory:' AS information_schema");
        $db->getPdo()->exec('CREATE TABLE information_schema.SCHEMATA (SCHEMA_NAME TEXT)');
        foreach ($databases as $database) {
            $db->table('information_schema.SCHEMATA')->insert(['SCHEMA_NAME' => $database]);
        }
    }

    function restore_gap_run(array $fixture): DatabaseBackup
    {
        return $fixture['backups']->backupConnection('mysql', DatabaseBackup::TRIGGER_MANUAL, DatabaseBackupSettings::settings());
    }

    function restore_gap_stored(string $sql, array $attributes = []): DatabaseBackup
    {
        $path = 'nightly/' . ($attributes['file'] ?? 'stored.sql.gz');
        $data = $sql === '' ? '' : gzencode($sql);
        file_put_contents(restore_gap_root() . '/disk/' . $path, $data);
        unset($attributes['file']);

        return DatabaseBackup::create(array_merge([
            'connection_name' => 'mysql',
            'database'        => 'fleetbase',
            'status'          => DatabaseBackup::STATUS_COMPLETED,
            'trigger'         => DatabaseBackup::TRIGGER_MANUAL,
            'disk'            => 'backups',
            'path'            => $path,
            'size_bytes'      => strlen($data),
            'checksum'        => hash('sha256', $data),
            'started_at'      => Carbon::now(),
        ], $attributes));
    }

    function restore_gap_steps(DatabaseRestore $restore): array
    {
        return array_column($restore->steps, 'status', 'key');
    }

    function restore_gap_logged(string $level, string $message): ?array
    {
        foreach (app('log')->entries as [$entryLevel, $entryMessage, $context]) {
            if ($entryLevel === $level && $entryMessage === $message) {
                return $context;
            }
        }

        return null;
    }

    function restore_gap_request(string $method = 'GET', array $input = []): AdminRequest
    {
        $request = AdminRequest::create('/int/v1/admin', $method, $input);
        $request->attributes->set(Fleetbase\Support\AdminAudit::CONFIRMED_ATTRIBUTE, true);
        app()->instance('request', $request);

        return $request;
    }

    afterEach(function () {
        Carbon::setTestNow();

        $macros = new ReflectionProperty(Request::class, 'macros');
        $macros->setValue(null, array_diff_key($macros->getValue(), ['validate' => true]));

        if (in_array('restoregap', stream_get_wrappers(), true)) {
            stream_wrapper_unregister('restoregap');
        }

        AdminCapabilities::flush();
        AdminQueues::flush();
        restore_gap_rmdir(restore_gap_root());
        EloquentModel::unsetConnectionResolver();
        EloquentModel::clearBootedModels();
        Container::setInstance(new FleetbaseTestContainer());
        Facade::clearResolvedInstances();
    });

    // ---------------------------------------------------------------------------------------
    // The restore flow, with the server-side steps running for real
    // ---------------------------------------------------------------------------------------

    test('a restore pauses every known queue, migrates through artisan and resumes, even where the cache cannot lock', function () {
        $fixture = restore_gap_fixture();
        $fixture['container']->instance('cache', new RestoreGapLocklessCache(new ArrayStore()));
        Facade::clearResolvedInstance('cache');
        $fixture['artisan']->output = "Migrating: 2026_12_17_000302_create_database_restores_table\nMigrated.";

        $run     = restore_gap_run($fixture);
        $restore = $fixture['restores']->start($run, 'this', 'fleetbase', null);
        // The admin who asked: the users table cannot be read on this server, so the audit names no one.
        $restore->admin_uuid = 'admin-gone';
        $restore->persist();

        $done = $fixture['restores']->execute($restore);

        expect($done->status)->toBe('completed')
            ->and(array_unique(array_values(restore_gap_steps($done))))->toBe(['done'])
            ->and($fixture['queue']->paused)->toBe(['redis:default', 'redis:webhooks'])
            ->and($fixture['queue']->resumed)->toBe(['redis:default', 'redis:webhooks'])
            ->and($fixture['artisan']->calls)->toBe([['migrate', ['--force' => true]]])
            ->and(collect($done->steps)->firstWhere('key', 'migrate')['message'])->toBe("Migrating: 2026_12_17_000302_create_database_restores_table\nMigrated.")
            ->and(collect($done->steps)->firstWhere('key', 'pause_jobs')['message'])->toBe('Paused redis:default, redis:webhooks. Workers also stop taking jobs in maintenance mode.')
            ->and($fixture['restores']->imports[0]['sql'])->toBe(restore_gap_sql());

        $audit = AdminAuditLog::where('action', 'backup.restore_completed')->first();
        expect($audit->admin_uuid)->toBeNull()
            ->and($audit->subject_name)->toBe('fleetbase backup 2026-12-17 10:00');
    });

    test('a restore goes on when the maintenance mode an earlier restore left on cannot be handed over', function () {
        $fixture = restore_gap_fixture();
        $run     = restore_gap_run($fixture);

        $earlier       = new DatabaseRestore(['run_uuid' => $run->uuid, 'target' => 'this', 'connection_name' => 'mysql', 'database' => 'fleetbase', 'status' => 'failed', 'steps' => DatabaseRestore::initialSteps(), 'paused_queues' => ['redis:default'], 'maintenance_active' => true]);
        $earlier->uuid = 'restore-earlier';
        $earlier->persist();

        $restore = $fixture['restores']->start($run, 'this', 'fleetbase', null);
        DatabaseRestore::retrieved(function () {
            throw new RuntimeException('database_restores is locked');
        });

        $done = $fixture['restores']->execute($restore);
        app('events')->forget('eloquent.retrieved: ' . DatabaseRestore::class);

        expect($done->status)->toBe('completed')
            ->and(restore_gap_logged('warning', 'Could not hand an earlier restore\'s maintenance mode over'))->toMatchArray(['restore' => $restore->uuid, 'error' => 'database_restores is locked'])
            // The earlier restore keeps its maintenance mode: an administrator ends it.
            ->and(app('db')->connection('mysql')->table('database_restores')->where('uuid', 'restore-earlier')->value('maintenance_active'))->toBe(1);
    });

    test('a restore into a new database creates it on the server, and refuses a bad or taken name', function () {
        $fixture = restore_gap_fixture();
        restore_gap_schemata(['fleetbase', 'fleetbase_old']);
        $run     = restore_gap_run($fixture);
        $service = $fixture['restores'];

        $copy = $service->execute($service->start($run, 'new', 'fleetbase_copy', null));
        expect($copy->status)->toBe('completed')
            ->and(restore_gap_db()->created)->toBe(['CREATE DATABASE `fleetbase_copy` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'])
            ->and(restore_gap_steps($copy)['migrate'])->toBe('skipped')
            ->and($service->imports[0]['database'])->toBe('fleetbase_copy')
            ->and($fixture['artisan']->calls)->toBe([]);

        $taken = $service->execute($service->start($run, 'new', 'fleetbase_old', null));
        expect($taken->status)->toBe('failed')
            ->and($taken->error)->toStartWith('A database named fleetbase_old already exists. Maintenance mode is still on and jobs are paused. The backup taken just before the restore is ' . $taken->safety_run_uuid)
            ->and(restore_gap_steps($taken))->toMatchArray(['restore' => 'failed', 'migrate' => 'skipped', 'resume_jobs' => 'pending', 'maintenance_off' => 'pending']);

        $bad = $service->execute($service->start($run, 'new', 'bad-name', null));
        expect($bad->error)->toStartWith('The database name may only use letters, digits and underscores.')
            ->and(restore_gap_db()->created)->toHaveCount(1)
            ->and($service->imports)->toHaveCount(1);

        expect($service->databaseExists('mysql', 'fleetbase_old'))->toBeTrue()
            ->and($service->databaseExists('mysql', 'fleetbase_copy'))->toBeFalse();
    });

    test('a restore stops at the import when the connection is not MySQL', function () {
        $fixture = restore_gap_fixture();
        $run     = restore_gap_run($fixture);
        config(['database.connections.mysql.driver' => 'pgsql']);

        $restore = $fixture['restores']->execute($fixture['restores']->start($run, 'this', 'fleetbase', null));

        expect($restore->status)->toBe('failed')
            ->and(collect($restore->steps)->firstWhere('key', 'restore')['message'])->toBe('Connection [mysql] is not a MySQL connection.')
            ->and($fixture['restores']->imports)->toBe([]);
    });

    test('a restore whose run is gone fails at the check, and says how to end a maintenance mode it holds', function () {
        $fixture       = restore_gap_fixture();
        $restore       = new DatabaseRestore(['run_uuid' => 'run-gone', 'target' => 'this', 'connection_name' => 'mysql', 'database' => 'fleetbase', 'status' => 'queued', 'steps' => DatabaseRestore::initialSteps(), 'paused_queues' => ['redis:default'], 'maintenance_active' => true]);
        $restore->uuid = 'restore-orphan';
        $restore->persist();

        $failed = $fixture['restores']->execute($restore);

        expect($failed->status)->toBe('failed')
            ->and($failed->error)->toBe('The backup run no longer exists. Maintenance mode is still on and jobs are paused. Turn maintenance mode off when the database is usable.')
            ->and(restore_gap_steps($failed))->toMatchArray(['verify' => 'failed', 'safety_backup' => 'skipped', 'resume_jobs' => 'pending', 'maintenance_off' => 'pending'])
            ->and(DatabaseRestoreService::runName(null))->toBeNull()
            ->and(AdminAuditLog::where('action', 'backup.restore_failed')->value('subject_name'))->toBeNull();
    });

    // ---------------------------------------------------------------------------------------
    // The server-side parts, one at a time
    // ---------------------------------------------------------------------------------------

    test('rows written since the backup are kept only from tables that can be read, and written back where they fit', function () {
        $fixture = restore_gap_fixture();
        $probe   = $fixture['probe'];
        $db      = app('db')->connection('mysql');
        $schema  = $db->getSchemaBuilder();
        $run     = restore_gap_stored(restore_gap_sql(), ['started_at' => Carbon::parse('2026-12-17 09:00:00')]);

        $restore       = new DatabaseRestore(['run_uuid' => $run->uuid, 'target' => 'this', 'connection_name' => 'mysql', 'database' => 'fleetbase', 'status' => 'running']);
        $restore->uuid = 'restore-now';
        $restore->persist();

        // A restore of another connection does not touch this one's tables.
        $other = (new DatabaseRestore(['connection_name' => 'reports']));
        expect($probe->preserve($other, $run))->toBeNull()
            ->and($probe->preserve($restore, null))->toBeNull();

        // The audit table is missing and the backups table cannot be read: only restores are kept.
        $schema->drop('admin_audit_logs');
        restore_gap_db()->unreadable = ['database_backups'];

        $rows = $probe->preserve($restore, $run);
        expect(array_keys($rows))->toBe(['database_restores'])
            ->and($rows['database_restores'][0]['uuid'])->toBe('restore-now')
            ->and(restore_gap_logged('warning', 'Could not read rows to keep across a restore'))->toMatchArray(['table' => 'database_backups', 'error' => 'Table \'database_backups\' is marked as crashed and should be repaired']);

        restore_gap_db()->unreadable = [];
        $schema->drop('database_backups');
        $schema->create('database_backups', function ($table) {
            $table->string('uuid');
            $table->string('status')->nullable();
        });

        // After the import: the audit table is still gone, the backups table has no unique uuid
        // to upsert on, and the restores table takes its row back.
        $db->table('database_restores')->delete();
        $probe->reinstate([
            'admin_audit_logs'  => [['uuid' => 'log-1', 'action' => 'settings.mail.updated']],
            'database_backups'  => [['uuid' => 'run-1', 'status' => 'completed']],
            'database_restores' => $rows['database_restores'],
        ]);

        expect($db->table('database_restores')->value('uuid'))->toBe('restore-now')
            ->and($db->table('database_backups')->count())->toBe(0)
            ->and(restore_gap_logged('error', 'Could not write back rows kept across a restore'))->toMatchArray(['table' => 'database_backups']);
    });

    test('creating a new database checks its name and that it does not exist yet', function () {
        $fixture = restore_gap_fixture();
        $probe   = $fixture['probe'];

        // The server cannot be asked: information_schema is not readable.
        expect(fn () => $probe->databaseExists('mysql', 'fleetbase'))->toThrow(Illuminate\Database\QueryException::class);

        restore_gap_schemata(['fleetbase']);

        expect(fn () => $probe->create('mysql', 'drop table users'))->toThrow(DatabaseBackupException::class, 'The database name may only use letters, digits and underscores.')
            ->and(fn () => $probe->create('mysql', 'fleetbase'))->toThrow(DatabaseBackupException::class, 'A database named fleetbase already exists.')
            ->and(restore_gap_db()->created)->toBe([]);

        $probe->create('mysql', 'fleetbase_2026');
        expect(restore_gap_db()->created)->toBe(['CREATE DATABASE `fleetbase_2026` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci']);
    });

    test('the import refuses a file it cannot open and reports a client that cannot start', function () {
        $fixture = restore_gap_fixture();
        $probe   = $fixture['probe'];
        $config  = config('database.connections.mysql');
        $run     = restore_gap_stored(restore_gap_sql());
        $file    = restore_gap_root() . '/disk/' . $run->path;

        expect(fn () => $probe->import($config, 'fleetbase', restore_gap_root() . '/missing.sql.gz'))->toThrow(DatabaseBackupException::class, 'The downloaded backup could not be opened.');

        $probe->cwd = restore_gap_root() . '/no-such-directory';
        expect(fn () => $probe->import($config, 'fleetbase', $file))->toThrow(DatabaseBackupException::class, 'The import could not run: The provided cwd "' . restore_gap_root() . '/no-such-directory" does not exist.');
    });

    test('migrations run through artisan for the restored connection and fail the step on a non-zero exit', function () {
        $fixture = restore_gap_fixture();
        $probe   = $fixture['probe'];
        $artisan = $fixture['artisan'];

        $artisan->output = '';
        expect($probe->migrate('mysql'))->toBeNull()
            ->and($probe->migrate('sandbox'))->toBeNull()
            ->and($artisan->calls)->toBe([['migrate', ['--force' => true]], ['sandbox:migrate', ['--force' => true]]]);

        $artisan->code = 1;
        expect(fn () => $probe->migrate('mysql'))->toThrow(DatabaseBackupException::class, '`migrate` exited with code 1: no output');

        $artisan->output = 'SQLSTATE[42S01]: Base table or view already exists';
        expect(fn () => $probe->migrate('mysql'))->toThrow(DatabaseBackupException::class, '`migrate` exited with code 1: SQLSTATE[42S01]: Base table or view already exists');
    });

    test('queues are paused and resumed only where the queue manager can, and a bare name resumes on the default queue', function () {
        $fixture = restore_gap_fixture();
        $probe   = $fixture['probe'];

        $probe->resume(['redis:webhooks', 'sqs']);
        expect($fixture['queue']->resumed)->toBe(['redis:webhooks', 'sqs:default']);

        // Laravel 10 has no queue pause.
        app()->instance('queue', new stdClass());
        expect($probe->pause())->toBe([]);
        $probe->resume(['redis:default']);
        expect($fixture['queue']->resumed)->toBe(['redis:webhooks', 'sqs:default']);
    });

    // ---------------------------------------------------------------------------------------
    // The restore record while its table is being replaced
    // ---------------------------------------------------------------------------------------

    test('a restore record reads its runs from their copies, and its progress survives a missing table or cache', function () {
        restore_gap_fixture();
        $run           = restore_gap_stored(restore_gap_sql());
        $restore       = new DatabaseRestore(['run_uuid' => $run->uuid, 'target' => 'this', 'connection_name' => 'mysql', 'database' => 'fleetbase', 'status' => 'queued', 'steps' => DatabaseRestore::initialSteps(), 'run_snapshot' => DatabaseRestore::snapshot($run)]);
        $restore->uuid = 'restore-1';

        expect($restore->isActive())->toBeTrue()
            ->and($restore->stepStatus('verify'))->toBe('pending')
            ->and($restore->stepStatus('rewind'))->toBeNull();

        $schema = app('db')->connection('mysql')->getSchemaBuilder();
        $schema->drop('database_backups');
        $schema->drop('database_restores');

        // The backups table is gone mid-import: the run comes from the copy kept on the restore.
        expect($restore->run()->uuid)->toBe($run->uuid)
            ->and($restore->run()->exists)->toBeFalse();

        $restore->status = DatabaseRestore::STATUS_COMPLETED;
        $restore->persist();
        expect($restore->isActive())->toBeFalse()
            ->and(restore_gap_logged('warning', 'Database restore progress could not be saved to the database'))->toMatchArray(['restore' => 'restore-1'])
            ->and(DatabaseRestore::findForAdmin('restore-1')->status)->toBe('completed');

        // The cache is down too: progress cannot be cached, and there is nothing left to read.
        app()->instance('cache', new RestoreGapBrokenCache());
        Facade::clearResolvedInstance('cache');
        $restore->persist();

        expect(restore_gap_logged('warning', 'Database restore progress could not be cached'))->toMatchArray(['restore' => 'restore-1', 'error' => 'Cache connection refused'])
            ->and(DatabaseRestore::findForAdmin('restore-1'))->toBeNull();
    });

    test('a restore is read from its row when the cache is down', function () {
        restore_gap_fixture();
        $restore       = new DatabaseRestore(['run_uuid' => 'run-1', 'target' => 'this', 'connection_name' => 'mysql', 'database' => 'fleetbase', 'status' => 'running']);
        $restore->uuid = 'restore-2';
        $restore->persist();

        app()->instance('cache', new RestoreGapBrokenCache());
        Facade::clearResolvedInstance('cache');

        expect(DatabaseRestore::findForAdmin('restore-2')->status)->toBe('running');
    });

    // ---------------------------------------------------------------------------------------
    // Backups: the safety backup, the run's disk and the version
    // ---------------------------------------------------------------------------------------

    test('the safety backup waits for no one: it refuses while another backup runs', function () {
        $fixture = restore_gap_fixture();
        $lock    = Cache::lock(DatabaseBackupService::LOCK_KEY, 60);
        $lock->get();

        expect(fn () => $fixture['backups']->safetyBackup('mysql'))->toThrow(DatabaseBackupException::class, 'Another database backup is already running.')
            ->and(DatabaseBackup::count())->toBe(0);

        $lock->release();
        expect($fixture['backups']->safetyBackup('mysql')->trigger)->toBe(DatabaseBackup::TRIGGER_PRE_RESTORE);
    });

    test('a run is read from the disk it was written to, even after the configured disk changed', function () {
        $fixture = restore_gap_fixture();
        file_put_contents(restore_gap_root() . '/archive/old.sql.gz', 'archived');
        $run = DatabaseBackup::create(['connection_name' => 'mysql', 'database' => 'fleetbase', 'status' => 'completed', 'trigger' => 'manual', 'disk' => 'archive', 'path' => 'old.sql.gz', 'started_at' => Carbon::now()]);

        $disk = (new DatabaseBackupService())->diskForRun($run);

        expect($disk->get('old.sql.gz'))->toBe('archived')
            ->and($disk->exists('nightly'))->toBeFalse();
    });

    test('a version that cannot be read is left off the backup', function () {
        restore_gap_fixture();
        config(['fleetbase.updates.current_version' => null, 'fleetbase.updates.version_file' => null, 'fleetbase.version' => new stdClass()]);

        expect((new DatabaseBackupService())->appVersion())->toBeNull();
    });

    // ---------------------------------------------------------------------------------------
    // Verification: the less common ways a file fails
    // ---------------------------------------------------------------------------------------

    test('verify reports a file retention removed and a scratch directory it cannot create', function () {
        $fixture = restore_gap_fixture();
        $pruned  = restore_gap_stored(restore_gap_sql(), ['pruned_at' => Carbon::parse('2026-12-01 02:00:00')]);

        expect($fixture['verifier']->verify($pruned)['verification']['issues'])->toBe(['Retention removed this backup\'s file on 2026-12-01.']);

        file_put_contents(restore_gap_root() . '/blocker', 'not a directory');
        config(['database-backups.tmp_dir' => restore_gap_root() . '/blocker/tmp']);
        $run = restore_gap_stored(restore_gap_sql());

        expect($fixture['verifier']->verify($run)['verification']['issues'])->toBe(['Cannot create the backup directory ' . restore_gap_root() . '/blocker/tmp.']);
    });

    test('verify reports a file that cannot be opened or stops part way, and leaves no scratch file', function () {
        $fixture                        = restore_gap_fixture();
        $run                            = restore_gap_stored(restore_gap_sql());
        $disk                           = RestoreGapDisk::make(restore_gap_root() . '/disk');
        $fixture['backups']->diskForRun = fn () => $disk;

        $disk->stream = null;
        expect($fixture['verifier']->verify($run)['verification']['issues'])->toBe(['The file could not be opened for reading.']);

        array_map('unlink', glob(restore_gap_root() . '/tmp/*'));
        stream_wrapper_register('restoregap', RestoreGapFailingStream::class);
        $disk->stream = fopen('restoregap://backup', 'rb');
        $result       = $fixture['verifier']->verify($run, true);

        expect($result['verification']['issues'])->toBe(['Reading the file stopped part way.'])
            ->and($result['file'])->toBeNull()
            ->and(RestoreGapFailingStream::$reads)->toBe(3)
            ->and(glob(restore_gap_root() . '/tmp/*'))->toBe([]);
    });

    test('verify reads an empty file as a truncated archive with no dump in it', function () {
        $fixture = restore_gap_fixture();
        $run     = restore_gap_stored('', ['file' => 'empty.sql.gz']);

        $verification = $fixture['verifier']->verify($run)['verification'];

        expect($verification['ok'])->toBeFalse()
            ->and($verification['size'])->toBe(0)
            ->and($verification['issues'])->toBe([
                'The archive ends early, so the file is truncated.',
                'The file does not start like a MySQL dump.',
                'The dump contains no tables.',
                'The dump does not end with mysqldump\'s completion marker, so it is incomplete.',
            ]);
    });

    test('verify counts a table on the last line of a dump without a final newline', function () {
        $fixture = restore_gap_fixture();
        $run     = restore_gap_stored("-- MariaDB dump 10.19\n-- Dump completed on 2026-12-17 10:00:00\nCREATE TABLE `late` (`id` int);");

        $verification = $fixture['verifier']->verify($run)['verification'];

        expect($verification['ok'])->toBeTrue()
            ->and($verification['tables'])->toBe(1);
    });

    test('verify still answers when its result cannot be kept on the run', function () {
        $fixture = restore_gap_fixture();
        $run     = restore_gap_stored(restore_gap_sql());
        app('db')->connection('mysql')->getSchemaBuilder()->drop('database_backups');

        $verification = $fixture['verifier']->verify($run)['verification'];

        expect($verification['ok'])->toBeTrue()
            ->and($verification['tables'])->toBe(2)
            ->and(restore_gap_logged('warning', 'Could not record a database backup verification'))->toMatchArray(['run' => $run->uuid]);
    });

    // ---------------------------------------------------------------------------------------
    // The backup and restore endpoints
    // ---------------------------------------------------------------------------------------

    test('download hands out the disk\'s own temporary link where it has one, and reports a disk it cannot reach', function () {
        $fixture    = restore_gap_fixture();
        $run        = restore_gap_stored(restore_gap_sql());
        $disk       = RestoreGapDisk::make(restore_gap_root() . '/disk');
        $controller = new DatabaseBackupController();

        $disk->temporary                = true;
        $fixture['backups']->diskForRun = fn () => $disk;

        $payload = $controller->download(restore_gap_request(), $run->uuid, $fixture['backups'])->getData(true);
        expect($payload['url'])->toBe('https://bucket.example.test/nightly/stored.sql.gz?expires=' . Carbon::parse('2026-12-17 10:15:00')->getTimestamp())
            ->and($disk->urlOptions)->toBe(['ResponseContentDisposition' => 'attachment; filename="stored.sql.gz"']);

        $fixture['backups']->diskForRun = fn () => throw new DatabaseBackupException('Filesystem disk [s3] is not configured.');
        $failed                         = $controller->download(restore_gap_request(), $run->uuid, $fixture['backups']);

        expect($failed->getStatusCode())->toBe(422)
            ->and($failed->getData(true)['errors'])->toBe(['A download link could not be made: Filesystem disk [s3] is not configured.']);
    });

    test('a signed link stops working once retention removes the file', function () {
        $fixture = restore_gap_fixture();
        $run     = restore_gap_stored(restore_gap_sql());
        $expires = Carbon::now()->addMinutes(15)->getTimestamp();
        $query   = ['expires' => $expires, 'signature' => DatabaseBackupController::signature($run->uuid, $expires)];

        $run->forceFill(['pruned_at' => Carbon::now()])->save();
        $response = (new DatabaseBackupController())->file(Request::create('/file', 'GET', $query), $run->uuid, $fixture['backups']);

        expect($response->getStatusCode())->toBe(404)
            ->and($response->getData(true)['errors'])->toBe(['Backup file not found.']);
    });

    test('a restore is refused for a run from a connection this server does not have, or when the server cannot be asked', function () {
        $fixture = restore_gap_fixture();
        AdminCapabilities::register('backup_restore');
        $controller = new DatabaseRestoreController();
        $input      = fn (DatabaseBackup $run, array $override = []) => array_merge(['run' => $run->uuid, 'target' => 'this', 'safety_backup' => true, 'maintenance_mode' => true, 'pause_jobs' => true, 'phrase' => 'RESTORE fleetbase'], $override);
        $service    = new DatabaseRestoreService($fixture['backups'], $fixture['verifier'], new MaintenanceMode());

        $legacy   = restore_gap_stored(restore_gap_sql(), ['connection_name' => 'legacy']);
        $response = $controller->store(restore_gap_request('POST', $input($legacy)), $service);
        expect($response->getStatusCode())->toBe(422)
            ->and($response->getData(true)['errors'])->toBe(['The backup\'s connection [legacy] is not a MySQL connection on this server.']);

        // information_schema cannot be read, so whether the new database exists is unknown.
        $run      = restore_gap_stored(restore_gap_sql(), ['file' => 'live.sql.gz']);
        $response = $controller->store(restore_gap_request('POST', $input($run, ['target' => 'new', 'database' => 'fleetbase_copy', 'phrase' => 'RESTORE fleetbase_copy'])), $service);
        expect($response->getStatusCode())->toBe(422)
            ->and($response->getData(true)['errors'][0])->toStartWith('The database server could not be asked whether that database exists: ')
            ->and($fixture['bus']->dispatched)->toBe([])
            ->and(DatabaseRestore::count())->toBe(0);
    });

    test('maintenance cannot be ended for a restore that does not exist', function () {
        $fixture  = restore_gap_fixture();
        $response = (new DatabaseRestoreController())->maintenanceOff(restore_gap_request('POST'), 'nope', $fixture['restores']);

        expect($response->getStatusCode())->toBe(404)
            ->and($response->getData(true)['errors'])->toBe(['Restore not found.'])
            ->and($fixture['maintenance']->offs)->toBe(0);
    });

    test('maintenance mode reads as off when its state cannot be read', function () {
        $fixture = restore_gap_fixture();
        $mode    = new MaintenanceMode();

        $fixture['maintenance']->on = true;
        expect($mode->active())->toBeTrue();

        $fixture['maintenance']->unusable = true;
        expect($mode->available())->toBeTrue()
            ->and($mode->active())->toBeFalse();
    });
}
