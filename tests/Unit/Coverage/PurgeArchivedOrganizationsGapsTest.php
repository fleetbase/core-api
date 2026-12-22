<?php

use Fleetbase\Console\Commands\PurgeArchivedOrganizations;
use Fleetbase\Models\AdminAuditLog;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Facade;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;

function purge_gap_root(): string
{
    return sys_get_temp_dir() . '/fleetbase-purge-gaps-test';
}

function purge_gap_rmdir(string $directory): void
{
    if (!is_dir($directory)) {
        return;
    }

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }

    rmdir($directory);
}

/** The local dumps this file's organizations leave behind, in the shared test storage path. */
function purge_gap_local_dumps(): array
{
    return glob(storage_path('app/tmp/company_company-purge-gap-*')) ?: [];
}

function purge_gap_fixture(): Capsule
{
    EloquentModel::clearBootedModels();
    Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'UTC'));

    purge_gap_rmdir(purge_gap_root());
    mkdir(purge_gap_root() . '/backups', 0777, true);

    $connection = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
    $container  = bind_test_container([
        'app.key'                    => 'test-app-key',
        'database.default'           => 'mysql',
        'database.connections.mysql' => $connection,
        'fleetbase.connection.db'    => 'mysql',
        'filesystems.default'        => 'backups',
        'filesystems.disks'          => ['backups' => ['driver' => 'local', 'root' => purge_gap_root() . '/backups']],
    ]);
    $container->instance('cache', new CacheRepository(new ArrayStore()));
    $container->instance('filesystem', new FilesystemManager($container));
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
    $schema->create('companies', function ($table) {
        $table->increments('id');
        $table->string('uuid')->unique();
        $table->string('public_id')->nullable();
        $table->string('name')->nullable();
        $table->string('owner_uuid')->nullable();
        $table->string('status')->nullable();
        $table->text('options')->nullable();
        $table->timestamp('archived_at')->nullable();
        $table->timestamp('purge_at')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    $schema->create('orders', function ($table) {
        $table->string('uuid')->primary();
        $table->string('company_uuid');
        $table->string('status')->nullable();
    });
    (require __DIR__ . '/../../../migrations/2026_12_17_000001_create_admin_audit_logs_table.php')->up();

    $db = $capsule->getConnection('mysql');
    $db->table('companies')->insert([
        ['uuid' => 'company-purge-gap-old', 'name' => 'Oldco', 'status' => 'archived', 'archived_at' => '2026-11-17 10:00:00', 'purge_at' => '2026-12-17 09:00:00'],
        ['uuid' => 'company-purge-gap-live', 'name' => 'Liveco', 'status' => 'active', 'archived_at' => null, 'purge_at' => null],
    ]);
    $db->table('orders')->insert([
        ['uuid' => 'order-old-1', 'company_uuid' => 'company-purge-gap-old', 'status' => 'completed'],
        ['uuid' => 'order-old-2', 'company_uuid' => 'company-purge-gap-old', 'status' => 'canceled'],
        ['uuid' => 'order-live-1', 'company_uuid' => 'company-purge-gap-live', 'status' => 'created'],
    ]);

    return $capsule;
}

function purge_gap_run(array $input = [], bool $interactive = true): string
{
    $command = new PurgeArchivedOrganizations();
    $command->setLaravel(app());
    $arguments = new ArrayInput($input);
    $arguments->setInteractive($interactive);
    $output = new BufferedOutput();
    $command->run($arguments, $output);

    return $output->fetch();
}

afterEach(function () {
    array_map('unlink', purge_gap_local_dumps());
    purge_gap_rmdir(purge_gap_root());
    Carbon::setTestNow();
    EloquentModel::unsetConnectionResolver();
    EloquentModel::clearBootedModels();
    Facade::clearResolvedInstances();
});

test('an organization past its purge date is dumped to the backups disk, then its rows are deleted', function () {
    $capsule = purge_gap_fixture();
    $db      = $capsule->getConnection('mysql');

    $output = purge_gap_run(['--force' => true]);
    $remote = 'backups/companies/company-purge-gap-old/company_company-purge-gap-old_20261217_100000.sql';

    expect($output)->toContain("Deleted Oldco (company-purge-gap-old) (backup: backups:{$remote}).")
        ->and($output)->toContain('Warned 0, deleted 1 archived organization(s).')
        ->and(is_file(purge_gap_root() . '/backups/' . $remote))->toBeTrue()
        // The local dump is removed once it is on the disk.
        ->and(purge_gap_local_dumps())->toBe([]);

    $dump = file_get_contents(purge_gap_root() . '/backups/' . $remote);
    expect($dump)->toStartWith('-- Fleetbase SQL Dump for company company-purge-gap-old')
        ->and($dump)->toContain('order-old-1')
        ->and($dump)->toContain('order-old-2')
        ->and($dump)->not->toContain('order-live-1');

    expect($db->table('orders')->pluck('uuid')->all())->toBe(['order-live-1'])
        ->and($db->table('companies')->pluck('uuid')->all())->toBe(['company-purge-gap-live']);

    $log = AdminAuditLog::where('action', 'organization.purged')->first();
    expect($log->subject_uuid)->toBe('company-purge-gap-old')
        ->and($log->meta)->toMatchArray(['backup' => 'backups:' . $remote, 'rows_deleted' => 3, 'scheduled' => true]);
});

test('without --force an organization is only deleted once someone confirms', function () {
    $capsule = purge_gap_fixture();

    $output = purge_gap_run([], false);

    expect($output)->toContain('Skipped Oldco (company-purge-gap-old).')
        ->and($output)->toContain('Warned 0, deleted 0 archived organization(s).')
        ->and($capsule->getConnection('mysql')->table('orders')->count())->toBe(3)
        ->and(AdminAuditLog::count())->toBe(0);
});

test('an organization whose backup cannot be stored is kept, and the purge goes on', function () {
    $capsule = purge_gap_fixture();

    $output = purge_gap_run(['--force' => true, '--disk' => 'archive']);

    expect($output)->toContain('Could not delete Oldco (company-purge-gap-old): Disk [archive] does not have a configured driver.')
        ->and($output)->toContain('Warned 0, deleted 0 archived organization(s).')
        ->and($capsule->getConnection('mysql')->table('orders')->count())->toBe(3)
        ->and($capsule->getConnection('mysql')->table('companies')->count())->toBe(2)
        ->and(app('log')->entries)->toContain(['error', '[PurgeArchivedOrganizations] Failed', ['company' => 'company-purge-gap-old', 'error' => 'Disk [archive] does not have a configured driver.']])
        ->and(AdminAuditLog::count())->toBe(0);
});
