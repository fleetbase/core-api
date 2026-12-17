<?php

namespace Fleetbase\Services\DatabaseBackup;

use Fleetbase\Jobs\RunDatabaseRestore;
use Fleetbase\Models\AdminAuditLog;
use Fleetbase\Models\DatabaseBackup;
use Fleetbase\Models\DatabaseRestore;
use Fleetbase\Models\User;
use Fleetbase\Support\AdminAudit;
use Fleetbase\Support\AdminQueues;
use Fleetbase\Support\MaintenanceMode;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

/**
 * Restores a backup run into its database (target "this") or into a new database on the same
 * server (target "new"), with every safeguard the admin console promises:
 *
 *  1. verify          the file is downloaded and checked (DatabaseBackupVerifier); a bad file stops here
 *  2. safety_backup   the database about to be overwritten is backed up first; if that fails, stop
 *  3. maintenance_on  the app answers 503 (except the restore's own endpoints)
 *  4. pause_jobs      every known queue is paused, on top of workers idling in maintenance mode
 *  5. restore         the dump is streamed into the `mysql` client
 *  6. migrate         the schema is brought up to the running version (target "this" only)
 *  7. resume_jobs     queues resume
 *  8. maintenance_off the app answers again
 *
 * When a step from 3 on fails, maintenance mode stays on and jobs stay paused; the error
 * names the safety backup to restore, and POST restores/{id}/maintenance-off ends it.
 *
 * The admin audit log, backup runs and restores written since the restored backup are kept
 * across a restore of the live database: they are read before the import and written back after.
 */
class DatabaseRestoreService
{
    public const LOCK_KEY = 'database-restores:run';

    /**
     * Tables whose newer rows survive a restore of the live database, with the column that
     * dates a row and whether a row restored from the dump is overwritten (upsert) or kept.
     */
    public const PRESERVED_TABLES = [
        'admin_audit_logs'  => ['column' => 'created_at', 'upsert' => false],
        'database_backups'  => ['column' => 'started_at', 'upsert' => true],
        'database_restores' => ['column' => 'created_at', 'upsert' => true],
    ];

    public const PRESERVED_ROW_LIMIT = 50000;

    public function __construct(
        protected DatabaseBackupService $backups,
        protected DatabaseBackupVerifier $verifier,
        protected MaintenanceMode $maintenance,
    ) {
    }

    /**
     * What the admin types to confirm a restore.
     */
    public static function phrase(string $database): string
    {
        return 'RESTORE ' . $database;
    }

    /**
     * The database a restore writes into.
     */
    public function targetDatabase(DatabaseBackup $run, string $target, ?string $database = null): string
    {
        if ($target === DatabaseRestore::TARGET_NEW) {
            return (string) $database;
        }

        return (string) config("database.connections.{$run->connection_name}.database", $run->database);
    }

    /**
     * The run to restore: its record, or (after a restore rewound the backups table) the copy
     * a restore kept of it as its run or safety backup, written back so it can be restored.
     */
    public function resolveRun(string $id): ?DatabaseBackup
    {
        $run = DatabaseBackup::where('uuid', $id)->first();
        if ($run) {
            return $run;
        }

        $restore = DatabaseRestore::where('safety_run_uuid', $id)->orWhere('run_uuid', $id)->orderByDesc('created_at')->first();
        $copy    = $restore ? ($restore->safety_run_uuid === $id ? $restore->safetyRun() : $restore->run()) : null;
        if (!$copy) {
            return null;
        }

        $copy->exists = false;
        $copy->save();

        return $copy->fresh();
    }

    /**
     * A restore that has not finished, if any. One queued or running for more than a day is
     * treated as abandoned (its worker died).
     */
    public function activeRestore(): ?DatabaseRestore
    {
        return DatabaseRestore::whereIn('status', [DatabaseRestore::STATUS_QUEUED, DatabaseRestore::STATUS_RUNNING])
            ->where('created_at', '>', Carbon::now()->subDay())
            ->orderByDesc('created_at')
            ->first();
    }

    /**
     * Whether a database by this name exists on the run's server.
     */
    public function databaseExists(string $connection, string $database): bool
    {
        return DB::connection($connection)
            ->table('information_schema.SCHEMATA')
            ->where('SCHEMA_NAME', $database)
            ->exists();
    }

    /**
     * Record the restore and queue it.
     */
    public function start(DatabaseBackup $run, string $target, string $database, ?User $admin): DatabaseRestore
    {
        $restore = new DatabaseRestore([
            'run_uuid'           => $run->uuid,
            'target'             => $target,
            'connection_name'    => $run->connection_name,
            'database'           => $database,
            'status'             => DatabaseRestore::STATUS_QUEUED,
            'steps'              => DatabaseRestore::initialSteps(),
            'run_snapshot'       => DatabaseRestore::snapshot($run),
            'paused_queues'      => [],
            'maintenance_active' => false,
            'admin_uuid'         => $admin?->uuid,
        ]);
        $restore->uuid = (string) Str::uuid();
        $restore->persist();

        app(Dispatcher::class)->dispatch(new RunDatabaseRestore($restore->uuid));

        return $restore;
    }

    /**
     * Run a queued restore, step by step.
     */
    public function execute(DatabaseRestore $restore): DatabaseRestore
    {
        $lock = $this->acquireLock();
        if ($lock === false) {
            $restore->forceFill(['status' => DatabaseRestore::STATUS_FAILED, 'error' => 'Another restore is already running.', 'completed_at' => Carbon::now()]);
            $this->skipPending($restore);

            return $restore->persist();
        }

        $file      = null;
        $preserved = null;

        try {
            $restore->forceFill(['status' => DatabaseRestore::STATUS_RUNNING, 'started_at' => Carbon::now(), 'error' => null])->persist();

            $run = $restore->run();

            $this->step($restore, 'verify', function () use ($run, &$file) {
                if (!$run) {
                    throw new DatabaseBackupException('The backup run no longer exists.');
                }

                $result       = $this->verifier->verify($run, true);
                $verification = $result['verification'];
                if (!$verification['ok']) {
                    throw new DatabaseBackupException('The backup did not pass verification: ' . implode(' ', $verification['issues']));
                }
                $file = $result['file'];

                return sprintf('%d tables, %s, SHA-256 %s.', $verification['tables'], static::bytes((int) $verification['size']), substr((string) $verification['checksum'], 0, 12));
            });

            $this->step($restore, 'safety_backup', function () use ($restore) {
                $safety = $this->backups->safetyBackup($restore->connection_name);
                $restore->forceFill(['safety_run_uuid' => $safety->uuid, 'safety_run_snapshot' => DatabaseRestore::snapshot($safety)]);

                if ($safety->status !== DatabaseBackup::STATUS_COMPLETED) {
                    throw new DatabaseBackupException('The safety backup failed, so nothing was restored: ' . ($safety->error ?: 'no error recorded'));
                }

                return 'Saved as ' . $safety->path . ' (' . static::bytes((int) $safety->size_bytes) . ').';
            });

            $this->step($restore, 'maintenance_on', function () use ($restore) {
                $already = $this->maintenance->active();
                if (!$already) {
                    $this->maintenance->activate($restore->uuid);
                }
                $restore->maintenance_active = true;
                $this->takeOverMaintenance($restore);

                return $already ? 'Maintenance mode was already on.' : 'The app answers 503 until the restore ends.';
            });

            $this->step($restore, 'pause_jobs', function () use ($restore) {
                $paused                 = $this->pauseQueues();
                $restore->paused_queues = array_values(array_unique(array_merge($restore->paused_queues ?: [], $paused)));

                return $paused
                    ? 'Paused ' . implode(', ', $paused) . '. Workers also stop taking jobs in maintenance mode.'
                    : 'Workers stop taking jobs in maintenance mode.';
            });

            if ($restore->target === DatabaseRestore::TARGET_THIS) {
                $preserved = $this->preserveRows($restore, $run);
            }

            $this->step($restore, 'restore', function () use ($restore, $file) {
                $config = config("database.connections.{$restore->connection_name}");
                if (!is_array($config) || !in_array($config['driver'] ?? null, ['mysql', 'mariadb'], true)) {
                    throw new DatabaseBackupException("Connection [{$restore->connection_name}] is not a MySQL connection.");
                }

                if ($restore->target === DatabaseRestore::TARGET_NEW) {
                    $this->createDatabase($restore->connection_name, $restore->database);
                }

                $this->importDump($config, $restore->database, (string) $file);

                return 'Imported into ' . $restore->database . '.';
            });

            if ($preserved !== null) {
                $this->reinstateRows($preserved);
                $preserved = null;
            }

            if ($restore->target === DatabaseRestore::TARGET_THIS) {
                $this->step($restore, 'migrate', fn () => $this->runMigrations($restore->connection_name) ?: 'The schema is up to date.');
            } else {
                $restore->setStep('migrate', DatabaseRestore::STEP_SKIPPED, 'A new database is not used by the app, so it is left at the backup\'s version.');
                $restore->persist();
            }

            $this->step($restore, 'resume_jobs', function () use ($restore) {
                $this->resumeQueues($restore->paused_queues ?: []);
                $restore->paused_queues = [];

                return 'Jobs run again.';
            });

            $this->step($restore, 'maintenance_off', function () use ($restore) {
                $this->maintenance->deactivate();
                $restore->maintenance_active = false;

                return 'The app answers again.';
            });

            $restore->forceFill(['status' => DatabaseRestore::STATUS_COMPLETED, 'completed_at' => Carbon::now()])->persist();
            $this->audit($restore, 'backup.restore_completed');
        } catch (\Throwable $e) {
            if ($preserved !== null) {
                $this->reinstateRows($preserved);
            }

            $this->fail($restore, $e->getMessage());
        } finally {
            if ($file && is_file($file)) {
                @unlink($file);
            }
            if (is_object($lock)) {
                $lock->release();
            }
        }

        return $restore;
    }

    /**
     * End the maintenance mode a failed restore left on, and resume its paused queues.
     */
    public function endMaintenance(DatabaseRestore $restore): DatabaseRestore
    {
        $this->resumeQueues($restore->paused_queues ?: []);
        $this->maintenance->deactivate();

        $restore->forceFill(['paused_queues' => [], 'maintenance_active' => false]);
        if ($restore->stepStatus('resume_jobs') !== DatabaseRestore::STEP_DONE) {
            $restore->setStep('resume_jobs', DatabaseRestore::STEP_DONE, 'Resumed by an administrator after the restore failed.');
        }
        $restore->setStep('maintenance_off', DatabaseRestore::STEP_DONE, 'Turned off by an administrator after the restore failed.');

        return $restore->persist();
    }

    /**
     * Run one step, recording its progress; any exception fails the step and the restore.
     */
    protected function step(DatabaseRestore $restore, string $key, callable $callback): void
    {
        $restore->setStep($key, DatabaseRestore::STEP_RUNNING);
        $restore->persist();

        try {
            $message = $callback();
        } catch (\Throwable $e) {
            $message = $e instanceof DatabaseBackupException ? $e->getMessage() : Str::limit($e->getMessage(), 1000);
            $restore->setStep($key, DatabaseRestore::STEP_FAILED, $message);
            $restore->persist();

            Log::error('Database restore step failed', ['restore' => $restore->uuid, 'step' => $key, 'error' => $e->getMessage()]);

            throw new RestoreStepFailed($message, 0, $e);
        }

        $restore->setStep($key, DatabaseRestore::STEP_DONE, is_string($message) ? $message : null);
        $restore->persist();
    }

    protected function fail(DatabaseRestore $restore, string $error): void
    {
        if ($restore->maintenance_active) {
            $error .= ' Maintenance mode is still on and jobs are paused.';
            $error .= $restore->safety_run_uuid
                ? " The backup taken just before the restore is {$restore->safety_run_uuid}: restore it, or turn maintenance mode off."
                : ' Turn maintenance mode off when the database is usable.';
        }

        $restore->forceFill(['status' => DatabaseRestore::STATUS_FAILED, 'error' => $error, 'completed_at' => Carbon::now()]);
        $this->skipPending($restore);
        $restore->persist();

        $this->audit($restore, 'backup.restore_failed');
    }

    /**
     * Mark the steps that will not run as skipped. While maintenance mode is on, resuming
     * jobs and ending maintenance stay pending: maintenance-off does them.
     */
    protected function skipPending(DatabaseRestore $restore): void
    {
        foreach ($restore->steps ?: DatabaseRestore::initialSteps() as $step) {
            if ($step['status'] !== DatabaseRestore::STEP_PENDING) {
                continue;
            }
            if ($restore->maintenance_active && in_array($step['key'], ['resume_jobs', 'maintenance_off'], true)) {
                continue;
            }

            $restore->setStep($step['key'], DatabaseRestore::STEP_SKIPPED);
        }
    }

    /**
     * An earlier failed restore's maintenance mode is this one's now.
     */
    protected function takeOverMaintenance(DatabaseRestore $restore): void
    {
        try {
            foreach (DatabaseRestore::where('uuid', '!=', $restore->uuid)->where('maintenance_active', true)->get() as $earlier) {
                $restore->paused_queues = array_values(array_unique(array_merge($restore->paused_queues ?: [], $earlier->paused_queues ?: [])));
                $earlier->forceFill(['maintenance_active' => false, 'paused_queues' => []]);
                $earlier->setStep('maintenance_off', DatabaseRestore::STEP_SKIPPED, 'Handed over to restore ' . $restore->uuid . '.');
                $earlier->setStep('resume_jobs', DatabaseRestore::STEP_SKIPPED, 'Handed over to restore ' . $restore->uuid . '.');
                $earlier->persist();
            }
        } catch (\Throwable $e) {
            Log::warning('Could not hand an earlier restore\'s maintenance mode over', ['restore' => $restore->uuid, 'error' => $e->getMessage()]);
        }
    }

    protected function audit(DatabaseRestore $restore, string $action): void
    {
        $admin = null;
        try {
            $admin = $restore->admin_uuid ? User::where('uuid', $restore->admin_uuid)->first() : null;
        } catch (\Throwable $e) {
            // The users table may be what failed to restore.
        }

        AdminAudit::record($action, [
            'admin'        => $admin,
            'confirmed'    => true,
            'subject_type' => 'backup',
            'subject_uuid' => $restore->run_uuid,
            'subject_name' => static::runName($restore->run()),
            'after'        => [
                'restore'            => $restore->uuid,
                'status'             => $restore->status,
                'target'             => $restore->target,
                'database'           => $restore->database,
                'safety_run'         => $restore->safety_run_uuid,
                'maintenance_active' => (bool) $restore->maintenance_active,
                'error'              => $restore->error,
            ],
        ]);
    }

    public static function runName(?DatabaseBackup $run): ?string
    {
        if (!$run) {
            return null;
        }

        return trim($run->database . ' backup ' . ($run->started_at?->format('Y-m-d H:i') ?? ''));
    }

    // -----------------------------------------------------------------------------------
    // The parts that touch the server, kept apart so tests can replace them.
    // -----------------------------------------------------------------------------------

    /**
     * Pause every known queue (Laravel 11+); returns `connection:queue` for each.
     *
     * @return array<int, string>
     */
    protected function pauseQueues(): array
    {
        $manager = app('queue');
        if (!method_exists($manager, 'pause')) {
            return [];
        }

        $paused = [];
        foreach (AdminQueues::queues() as $queue) {
            $manager->pause($queue['connection'], $queue['name']);
            $paused[] = $queue['connection'] . ':' . $queue['name'];
        }

        return $paused;
    }

    /**
     * @param array<int, string> $queues `connection:queue`
     */
    protected function resumeQueues(array $queues): void
    {
        $manager = app('queue');
        if (!method_exists($manager, 'resume')) {
            return;
        }

        foreach ($queues as $queue) {
            [$connection, $name] = array_pad(explode(':', $queue, 2), 2, 'default');
            $manager->resume($connection, $name);
        }
    }

    /**
     * Create the database a "new" restore writes into. Refuses one that exists.
     */
    protected function createDatabase(string $connection, string $database): void
    {
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $database)) {
            throw new DatabaseBackupException('The database name may only use letters, digits and underscores.');
        }

        if ($this->databaseExists($connection, $database)) {
            throw new DatabaseBackupException("A database named {$database} already exists.");
        }

        DB::connection($connection)->statement("CREATE DATABASE `{$database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    }

    /**
     * Stream the gzip dump into the mysql client. The password travels in MYSQL_PWD.
     */
    protected function importDump(array $config, string $database, string $file): void
    {
        $input = @fopen('compress.zlib://' . $file, 'rb');
        if ($input === false) {
            throw new DatabaseBackupException('The downloaded backup could not be opened.');
        }

        $process = $this->makeProcess($this->importCommand($config, $database), ['MYSQL_PWD' => (string) ($config['password'] ?? '')]);
        $process->setInput($input);
        $process->setTimeout((int) config('database-backups.restore_timeout', 7200));

        try {
            $process->run();
        } catch (\Throwable $e) {
            throw new DatabaseBackupException('The import could not run: ' . $e->getMessage(), 0, $e);
        } finally {
            if (is_resource($input)) {
                fclose($input);
            }
        }

        if (!$process->isSuccessful()) {
            throw new DatabaseBackupException(sprintf('The import exited with code %d: %s', (int) $process->getExitCode(), Str::limit(trim($process->getErrorOutput()) ?: 'no error output', 1000)));
        }
    }

    /**
     * The mysql client's argument list.
     */
    public function importCommand(array $config, string $database): array
    {
        $command = [(string) config('database-backups.restore_binary', 'mysql')];

        if (!empty($config['unix_socket'])) {
            $command[] = '--socket=' . $config['unix_socket'];
        } else {
            $command[] = '--host=' . ($config['host'] ?? '127.0.0.1');
            $command[] = '--port=' . ($config['port'] ?? 3306);
        }

        $command[] = '--user=' . ($config['username'] ?? 'root');
        $command[] = '--default-character-set=utf8mb4';
        $command[] = $database;

        return $command;
    }

    /**
     * Run the migrations for the restored connection; returns a summary.
     */
    protected function runMigrations(string $connection): ?string
    {
        $sandbox = (string) config('fleetbase.connection.sandbox', 'sandbox');
        $command = $connection === $sandbox ? 'sandbox:migrate' : 'migrate';
        $code    = Artisan::call($command, ['--force' => true]);
        $output  = trim(Artisan::output());

        if ($code !== 0) {
            throw new DatabaseBackupException("`{$command}` exited with code {$code}: " . Str::limit($output ?: 'no output', 1000));
        }

        return $output !== '' ? Str::limit($output, 1000) : null;
    }

    /**
     * Rows of the preserved tables written since the backup was taken.
     *
     * @return array<string, array<int, array>>|null null when the restored connection does not hold them
     */
    protected function preserveRows(DatabaseRestore $restore, ?DatabaseBackup $run): ?array
    {
        if (!$run || $restore->connection_name !== $restore->getConnectionName()) {
            return null;
        }

        $connection = DB::connection($restore->getConnectionName());
        $since      = $run->started_at ?? Carbon::now();
        $rows       = [];

        foreach (static::PRESERVED_TABLES as $table => $options) {
            try {
                if (!$connection->getSchemaBuilder()->hasTable($table)) {
                    continue;
                }

                $rows[$table] = $connection->table($table)
                    ->where($options['column'], '>=', $since)
                    ->limit(static::PRESERVED_ROW_LIMIT)
                    ->get()
                    ->map(fn ($row) => (array) $row)
                    ->all();
            } catch (\Throwable $e) {
                Log::warning('Could not read rows to keep across a restore', ['table' => $table, 'error' => $e->getMessage()]);
            }
        }

        return $rows;
    }

    /**
     * Write preserved rows back after the import. Never throws.
     *
     * @param array<string, array<int, array>> $rows
     */
    protected function reinstateRows(array $rows): void
    {
        $connection = DB::connection((new DatabaseRestore())->getConnectionName());

        foreach ($rows as $table => $tableRows) {
            if (!$tableRows) {
                continue;
            }

            try {
                if (!$connection->getSchemaBuilder()->hasTable($table)) {
                    continue;
                }

                $columns = $connection->getSchemaBuilder()->getColumnListing($table);
                $key     = 'uuid';

                foreach (array_chunk($tableRows, 500) as $chunk) {
                    $chunk = array_map(fn (array $row) => array_intersect_key($row, array_flip($columns)), $chunk);
                    if (static::PRESERVED_TABLES[$table]['upsert']) {
                        $connection->table($table)->upsert($chunk, [$key], array_values(array_diff(array_keys($chunk[0]), [$key])));
                    } else {
                        $connection->table($table)->insertOrIgnore(array_map(fn (array $row) => array_diff_key($row, ['id' => true]), $chunk));
                    }
                }
            } catch (\Throwable $e) {
                Log::error('Could not write back rows kept across a restore', ['table' => $table, 'error' => $e->getMessage()]);
            }
        }
    }

    protected function makeProcess(array $command, array $env): Process
    {
        return new Process($command, null, $env);
    }

    /**
     * @return object|bool a lock to release, true when the cache cannot lock, or false when held elsewhere
     */
    protected function acquireLock()
    {
        try {
            $lock = Cache::lock(static::LOCK_KEY, 6 * 3600);
        } catch (\Throwable $e) {
            return true;
        }

        return $lock->get() ? $lock : false;
    }

    protected static function bytes(int $bytes): string
    {
        $units = ['bytes', 'KB', 'MB', 'GB', 'TB'];
        $power = $bytes > 0 ? min((int) floor(log($bytes, 1024)), count($units) - 1) : 0;

        return $power === 0 ? $bytes . ' bytes' : round($bytes / (1024 ** $power), 1) . ' ' . $units[$power];
    }

    /**
     * The audit entry recorded when the restore was requested, for the response.
     */
    public static function auditPayload(?AdminAuditLog $log): ?array
    {
        return $log ? AdminAuditLog::toAuditArrays([$log])[0] : null;
    }
}
