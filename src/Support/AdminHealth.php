<?php

namespace Fleetbase\Support;

use Fleetbase\Models\DatabaseBackup;
use Fleetbase\Support\SocketCluster\SocketClusterService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The checks behind Admin → Health (GET int/v1/admin/health).
 *
 * Each check returns `{ key, title, status: ok|warning|critical|unknown, summary, detail?,
 * metric?, action? }` and never throws: a check that fails to run is `unknown` (or `critical`
 * when failing to run is the problem, as for the database). The overall status is the worst
 * of the checks, `unknown` aside.
 *
 * Extensions add checks from a service provider:
 *
 *     AdminHealth::register('fleetops_tracking', fn () => [
 *         'title' => 'Driver tracking', 'status' => 'ok', 'summary' => 'Positions are arriving.',
 *     ]);
 */
class AdminHealth
{
    public const OK       = 'ok';
    public const WARNING  = 'warning';
    public const CRITICAL = 'critical';
    public const UNKNOWN  = 'unknown';

    /**
     * Minutes after which the scheduler's newest run is a warning, then critical.
     */
    public const SCHEDULER_STALE_MINUTES    = 10;
    public const SCHEDULER_CRITICAL_MINUTES = 60;

    protected const RANK = [self::UNKNOWN => 0, self::OK => 1, self::WARNING => 2, self::CRITICAL => 3];

    /**
     * @var array<string, callable>
     */
    protected static array $registered = [];

    /**
     * The extension each registered check belongs to (its package name), by key.
     *
     * @var array<string, string>
     */
    protected static array $extensions = [];

    /**
     * Add a check to the report. An extension names itself (`@fleetbase/fleetops-engine`) so System admin's
     * Extensions hub can show the extension's health from its own checks.
     */
    public static function register(string $key, callable $check, ?string $extension = null): void
    {
        static::$registered[$key] = $check;
        if ($extension) {
            static::$extensions[$key] = $extension;
        } else {
            unset(static::$extensions[$key]);
        }
    }

    public static function forget(string $key): void
    {
        unset(static::$registered[$key], static::$extensions[$key]);
    }

    /**
     * Drop every registration (tests).
     */
    public static function flush(): void
    {
        static::$registered = [];
        static::$extensions = [];
    }

    /**
     * The core checks in display order, as key => method.
     *
     * @return array<string, callable>
     */
    public static function checks(): array
    {
        return array_merge([
            'database'    => [static::class, 'database'],
            'cache'       => [static::class, 'cache'],
            'queue'       => [static::class, 'queue'],
            'failed_jobs' => [static::class, 'failedJobs'],
            'scheduler'   => [static::class, 'scheduler'],
            'backups'     => [static::class, 'backups'],
            'storage'     => [static::class, 'storage'],
            'mail'        => [static::class, 'mail'],
            'realtime'    => [static::class, 'realtime'],
            'updates'     => [static::class, 'updates'],
        ], static::$registered);
    }

    /**
     * Run every check.
     *
     * @return array{status: string, checked_at: string, checks: array<int, array>}
     */
    public static function report(): array
    {
        $checks = [];
        foreach (static::checks() as $key => $check) {
            $checks[] = static::run((string) $key, $check, static::$extensions[$key] ?? null);
        }

        return [
            'status'     => static::overall($checks),
            'checked_at' => Carbon::now()->toIso8601String(),
            'checks'     => $checks,
        ];
    }

    /**
     * Run one check, normalizing its result and turning an exception into `unknown`.
     */
    public static function run(string $key, callable $check, ?string $extension = null): array
    {
        try {
            $result = $check();
        } catch (\Throwable $e) {
            $result = ['status' => static::UNKNOWN, 'summary' => 'This check could not run.', 'detail' => Str::limit($e->getMessage(), 300)];
        }

        $result = is_array($result) ? $result : [];
        $status = in_array($result['status'] ?? null, array_keys(static::RANK), true) ? $result['status'] : static::UNKNOWN;

        return array_filter([
            'key'       => $key,
            'title'     => (string) ($result['title'] ?? Str::headline($key)),
            'status'    => $status,
            'summary'   => (string) ($result['summary'] ?? ''),
            'detail'    => $result['detail'] ?? null,
            'metric'    => $result['metric'] ?? null,
            'action'    => $result['action'] ?? null,
            'extension' => $extension,
        ], fn ($value, $field) => $value !== null || in_array($field, ['key', 'title', 'status', 'summary'], true), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * The worst status of the checks; `ok` when every check is `ok` or `unknown`.
     */
    public static function overall(array $checks): string
    {
        $worst = static::OK;
        foreach ($checks as $check) {
            if ((static::RANK[$check['status']] ?? 0) > static::RANK[$worst]) {
                $worst = $check['status'];
            }
        }

        return $worst;
    }

    // -----------------------------------------------------------------------------------
    // Core checks
    // -----------------------------------------------------------------------------------

    public static function database(): array
    {
        $connection = (string) config('fleetbase.connection.db', config('database.default'));
        $started    = hrtime(true);

        try {
            DB::connection($connection)->select('select 1');
        } catch (\Throwable $e) {
            return [
                'title'   => 'Database',
                'status'  => static::CRITICAL,
                'summary' => 'The database cannot be reached.',
                'detail'  => Str::limit($e->getMessage(), 300),
                'action'  => ['label' => 'Database backups', 'route' => 'console.admin.database-backups'],
            ];
        }

        $ms = round((hrtime(true) - $started) / 1_000_000, 1);

        return [
            'title'   => 'Database',
            'status'  => $ms > 1000 ? static::WARNING : static::OK,
            'summary' => $ms > 1000 ? 'The database answers slowly.' : 'The database answers.',
            'detail'  => sprintf('Connection "%s" (%s) answered in %s ms.', $connection, (string) config("database.connections.{$connection}.driver", 'unknown'), $ms),
            'metric'  => ['label' => 'Latency', 'value' => $ms, 'unit' => 'ms'],
        ];
    }

    public static function cache(): array
    {
        $store = (string) config('cache.default', 'unknown');
        $key   = 'fleetbase:health:' . Str::random(12);

        try {
            Cache::put($key, 'ok', 60);
            $read = Cache::get($key);
            Cache::forget($key);
        } catch (\Throwable $e) {
            return ['title' => 'Cache', 'status' => static::CRITICAL, 'summary' => 'The cache cannot be written.', 'detail' => Str::limit($e->getMessage(), 300)];
        }

        if ($read !== 'ok') {
            return ['title' => 'Cache', 'status' => static::CRITICAL, 'summary' => 'The cache does not keep what is written to it.', 'detail' => "Store \"{$store}\" returned nothing for a value written a moment before."];
        }

        if (in_array($store, ['array', 'null'], true)) {
            return ['title' => 'Cache', 'status' => static::WARNING, 'summary' => 'The cache only lasts for one request.', 'detail' => "Store \"{$store}\" keeps nothing between requests, so locks, throttles and heartbeats do not work across processes."];
        }

        return ['title' => 'Cache', 'status' => static::OK, 'summary' => 'The cache reads and writes.', 'detail' => "Store \"{$store}\"."];
    }

    public static function queue(): array
    {
        $driver = (string) config('queue.connections.' . AdminQueues::defaultConnection() . '.driver', AdminQueues::defaultConnection());
        $action = ['label' => 'Jobs', 'route' => 'console.admin.jobs'];

        if ($driver === 'sync') {
            return ['title' => 'Queue', 'status' => static::WARNING, 'summary' => 'Jobs run inside web requests.', 'detail' => 'The queue connection is "sync", so there is no worker and slow jobs hold up the request that started them.', 'action' => $action];
        }

        $depth  = 0;
        $errors = [];
        foreach (AdminQueues::sizes() as $queue) {
            $depth += (int) ($queue['size'] ?? 0);
            if (isset($queue['error'])) {
                $errors[] = $queue['name'] . ': ' . $queue['error'];
            }
        }

        $worker = QueueHeartbeat::status();
        $age    = QueueHeartbeat::age();
        $metric = ['label' => 'Waiting', 'value' => $depth, 'unit' => 'jobs'];

        if ($errors) {
            return ['title' => 'Queue', 'status' => static::CRITICAL, 'summary' => 'The queue cannot be read.', 'detail' => implode(' ', $errors), 'metric' => $metric, 'action' => $action];
        }

        if ($age === null) {
            return [
                'title'   => 'Queue',
                'status'  => $depth > 0 ? static::CRITICAL : static::WARNING,
                'summary' => 'No queue worker has reported in.',
                'detail'  => $depth > 0 ? "{$depth} jobs are waiting and no worker has ever reported. Start one with `php artisan queue:work`." : 'Workers report every 30 seconds once they run this version. Start one with `php artisan queue:work`.',
                'metric'  => $metric,
                'action'  => $action,
            ];
        }

        if (!$worker['alive']) {
            return [
                'title'   => 'Queue',
                'status'  => $age > 600 ? static::CRITICAL : static::WARNING,
                'summary' => 'The queue worker has stopped reporting.',
                'detail'  => sprintf('The last heartbeat was %s ago%s.', static::duration($age), $worker['host'] ? ' from ' . $worker['host'] : ''),
                'metric'  => $metric,
                'action'  => $action,
            ];
        }

        $backlog = (int) config('fleetbase.health.queue_backlog_warning', 1000);

        return [
            'title'   => 'Queue',
            'status'  => $depth > $backlog ? static::WARNING : static::OK,
            'summary' => $depth > $backlog ? 'Jobs are piling up.' : 'A worker is running.',
            'detail'  => sprintf('%d jobs waiting. Last heartbeat %s ago.', $depth, static::duration($age)),
            'metric'  => $metric,
            'action'  => $action,
        ];
    }

    public static function failedJobs(): array
    {
        $count  = AdminQueues::failedCount();
        $action = ['label' => 'Failed jobs', 'route' => 'console.admin.jobs'];

        return [
            'title'   => 'Failed jobs',
            'status'  => $count > 0 ? static::WARNING : static::OK,
            'summary' => $count > 0 ? $count . ' ' . Str::plural('job', $count) . ' failed and wait for a retry or a delete.' : 'No failed jobs.',
            'metric'  => ['label' => 'Failed', 'value' => $count, 'unit' => 'jobs'],
            'action'  => $count > 0 ? $action : null,
        ];
    }

    public static function scheduler(): array
    {
        $action = ['label' => 'Scheduled tasks', 'route' => 'console.admin.schedule-monitor'];
        $model  = config('schedule-monitor.models.monitored_scheduled_task', \Spatie\ScheduleMonitor\Models\MonitoredScheduledTask::class);
        $task   = new $model();

        if (!$task->getConnection()->getSchemaBuilder()->hasTable($task->getTable())) {
            return ['title' => 'Scheduler', 'status' => static::UNKNOWN, 'summary' => 'The schedule monitor is not installed.', 'action' => $action];
        }

        $newest = $model::query()->max('last_started_at');
        if (!$newest) {
            return [
                'title'   => 'Scheduler',
                'status'  => static::CRITICAL,
                'summary' => 'The scheduler has never run.',
                'detail'  => 'Run `php artisan schedule:run` every minute from cron, or `php artisan schedule:work`, then `php artisan schedule-monitor:sync`.',
                'action'  => $action,
            ];
        }

        $minutes = (int) Carbon::parse($newest)->diffInMinutes(Carbon::now(), true);
        $status  = $minutes > static::SCHEDULER_CRITICAL_MINUTES ? static::CRITICAL : ($minutes > static::SCHEDULER_STALE_MINUTES ? static::WARNING : static::OK);

        return [
            'title'   => 'Scheduler',
            'status'  => $status,
            'summary' => $status === static::OK ? 'The scheduler is running.' : 'The scheduler has not started a task recently.',
            'detail'  => 'The newest task started ' . static::duration($minutes * 60) . ' ago.',
            'metric'  => ['label' => 'Last run', 'value' => $minutes, 'unit' => 'minutes ago'],
            'action'  => $action,
        ];
    }

    public static function backups(): array
    {
        $action   = ['label' => 'Database backups', 'route' => 'console.admin.database-backups'];
        $settings = DatabaseBackupSettings::settings();

        if (!$settings['enabled']) {
            return ['title' => 'Backups', 'status' => static::WARNING, 'summary' => 'Scheduled backups are off.', 'detail' => 'Turn them on under Database backups so there is a recent copy to restore.', 'action' => $action];
        }

        $model = new DatabaseBackup();
        if (!$model->getConnection()->getSchemaBuilder()->hasTable($model->getTable())) {
            return ['title' => 'Backups', 'status' => static::UNKNOWN, 'summary' => 'Backup runs are not recorded yet.', 'action' => $action];
        }

        $interval    = static::backupIntervalMinutes($settings['frequency']);
        $lastSuccess = DatabaseBackup::where('status', DatabaseBackup::STATUS_COMPLETED)->orderByDesc('started_at')->first();
        $lastRun     = DatabaseBackup::orderByDesc('started_at')->first();

        if (!$lastSuccess) {
            return ['title' => 'Backups', 'status' => static::CRITICAL, 'summary' => 'No backup has succeeded yet.', 'detail' => $lastRun?->error ? 'The last run failed: ' . Str::limit($lastRun->error, 200) : null, 'action' => $action];
        }

        $age    = (int) $lastSuccess->started_at->diffInMinutes(Carbon::now(), true);
        $status = $age > $interval * 2 + 60 ? static::CRITICAL : ($age > $interval + 60 ? static::WARNING : static::OK);
        if ($status === static::OK && $lastRun && $lastRun->status === DatabaseBackup::STATUS_FAILED) {
            $status = static::WARNING;
        }

        return [
            'title'   => 'Backups',
            'status'  => $status,
            'summary' => match (true) {
                $status === static::OK                                            => 'Backups are up to date.',
                $lastRun && $lastRun->status === DatabaseBackup::STATUS_FAILED    => 'The latest backup failed.',
                default                                                           => 'The last good backup is older than the schedule allows.',
            },
            'detail'  => 'The last good backup started ' . static::duration($age * 60) . ' ago (' . str_replace('_', ' ', $settings['frequency']) . ' schedule).',
            'metric'  => ['label' => 'Last good backup', 'value' => $age, 'unit' => 'minutes ago'],
            'action'  => $action,
        ];
    }

    public static function storage(): array
    {
        $disk   = (string) config('filesystems.default', 'local');
        $path   = '.fleetbase-health/' . Str::uuid() . '.txt';
        $action = ['label' => 'Filesystem', 'route' => 'console.admin.config.filesystem'];

        try {
            $storage = Storage::disk($disk);
            $storage->put($path, 'ok');
            $read = $storage->get($path);
            $storage->delete($path);
        } catch (\Throwable $e) {
            return ['title' => 'Storage', 'status' => static::CRITICAL, 'summary' => 'Files cannot be written to the default disk.', 'detail' => "Disk \"{$disk}\": " . Str::limit($e->getMessage(), 300), 'action' => $action];
        }

        if ($read !== 'ok') {
            return ['title' => 'Storage', 'status' => static::CRITICAL, 'summary' => 'Files written to the default disk cannot be read back.', 'detail' => "Disk \"{$disk}\".", 'action' => $action];
        }

        return ['title' => 'Storage', 'status' => static::OK, 'summary' => 'Files can be written, read and deleted.', 'detail' => "Disk \"{$disk}\" (" . (string) config("filesystems.disks.{$disk}.driver", 'unknown') . ').'];
    }

    public static function mail(): array
    {
        $mailer = (string) config('mail.default', '');
        $driver = (string) config("mail.mailers.{$mailer}.transport", $mailer);
        $action = ['label' => 'Mail', 'route' => 'console.admin.config.mail'];

        if ($mailer === '') {
            return ['title' => 'Mail', 'status' => static::CRITICAL, 'summary' => 'No mailer is configured.', 'action' => $action];
        }

        if (in_array($driver, ['log', 'array'], true)) {
            return ['title' => 'Mail', 'status' => static::WARNING, 'summary' => 'Mail is written to the log, not sent.', 'detail' => "Mailer \"{$mailer}\" uses the \"{$driver}\" transport, so invitations, resets and alerts never arrive.", 'action' => $action];
        }

        if ($driver === 'smtp' && !config("mail.mailers.{$mailer}.host")) {
            return ['title' => 'Mail', 'status' => static::CRITICAL, 'summary' => 'SMTP has no host.', 'detail' => "Mailer \"{$mailer}\" has no SMTP host set.", 'action' => $action];
        }

        $from = config('mail.from.address');

        return [
            'title'   => 'Mail',
            'status'  => $from ? static::OK : static::WARNING,
            'summary' => $from ? 'Mail is configured.' : 'Mail has no sender address.',
            'detail'  => "Mailer \"{$mailer}\" ({$driver})" . ($from ? ", from {$from}." : '.'),
            'action'  => $from ? null : $action,
        ];
    }

    public static function realtime(): array
    {
        $action = ['label' => 'Socket', 'route' => 'console.admin.config.socket'];
        $stats  = SocketClusterService::stats();

        if ($stats['status'] === null) {
            $notConfigured = str_contains((string) $stats['error'], 'not configured');

            return [
                'title'   => 'Realtime',
                'status'  => $notConfigured ? static::UNKNOWN : static::CRITICAL,
                'summary' => $notConfigured ? 'The socket server status cannot be read.' : 'The socket server does not answer.',
                'detail'  => $stats['error'],
                'action'  => $action,
            ];
        }

        $clients = data_get($stats['status'], 'clients', data_get($stats['status'], 'clientCount'));

        return [
            'title'   => 'Realtime',
            'status'  => static::OK,
            'summary' => 'The socket server is running.',
            'metric'  => is_numeric($clients) ? ['label' => 'Connected', 'value' => (int) $clients, 'unit' => 'clients'] : null,
        ];
    }

    /**
     * From the last update check only: the health page never calls out to the release manifest.
     */
    public static function updates(): array
    {
        $action  = ['label' => 'Updates', 'route' => 'console.admin.updates'];
        $status  = Cache::get(UpdateChecker::CACHE_KEY);
        $current = UpdateChecker::currentVersion();

        if (!UpdateChecker::isEnabled()) {
            return ['title' => 'Updates', 'status' => static::UNKNOWN, 'summary' => 'Update checks are turned off.', 'detail' => $current ? "Running {$current}." : null];
        }

        if (!is_array($status) || empty($status['checked'])) {
            return ['title' => 'Updates', 'status' => static::UNKNOWN, 'summary' => 'Updates have not been checked yet.', 'detail' => $current ? "Running {$current}." : null, 'action' => $action];
        }

        $state = match (true) {
            !empty($status['security'])         => static::CRITICAL,
            !empty($status['unsupported'])      => static::WARNING,
            default                             => static::OK,
        };

        return [
            'title'   => 'Updates',
            'status'  => $state,
            'summary' => match (true) {
                !empty($status['security'])         => 'This version has a security advisory.',
                !empty($status['unsupported'])      => 'This version is no longer supported.',
                !empty($status['update_available']) => 'An update is available.',
                default                             => 'Fleetbase is up to date.',
            },
            'detail'  => sprintf('Running %s, latest %s.', $status['current'] ?? 'an unknown version', $status['latest'] ?? 'unknown'),
            'action'  => !empty($status['update_available']) ? $action : null,
        ];
    }

    protected static function backupIntervalMinutes(string $frequency): int
    {
        return match ($frequency) {
            'hourly'             => 60,
            'every_six_hours'    => 360,
            'every_twelve_hours' => 720,
            'weekly'             => 10080,
            default              => 1440,
        };
    }

    protected static function duration(int $seconds): string
    {
        return match (true) {
            $seconds < 90     => $seconds . ' seconds',
            $seconds < 5400   => round($seconds / 60) . ' minutes',
            $seconds < 172800 => round($seconds / 3600) . ' hours',
            default           => round($seconds / 86400) . ' days',
        };
    }
}
