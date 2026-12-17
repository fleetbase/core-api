<?php

namespace Fleetbase\Support;

use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The queues and failed jobs behind Admin → Jobs (GET int/v1/admin/jobs/*).
 *
 * Failed jobs are read through Laravel's failed job provider (`queue.failer`), so retry,
 * delete and flush behave as `queue:retry`, `queue:forget` and `queue:flush` do. With a
 * database provider the list is paged and filtered in SQL; with any other it is paged in memory.
 *
 * Extensions name the queues they dispatch to, so their depth is shown:
 *
 *     AdminQueues::register(['tracking', 'notifications']);
 *     AdminQueues::register('imports', 'redis');
 */
class AdminQueues
{
    /**
     * @var array<string, array<int, string>> connection => queue names (null connection = the default)
     */
    protected static array $registered = [];

    /**
     * @param string|array<int, string> $queues
     */
    public static function register(string|array $queues, ?string $connection = null): void
    {
        $key = $connection ?? '';
        foreach ((array) $queues as $queue) {
            if (is_string($queue) && $queue !== '') {
                static::$registered[$key][] = $queue;
            }
        }
    }

    /**
     * Drop every registration (tests).
     */
    public static function flush(): void
    {
        static::$registered = [];
    }

    public static function defaultConnection(): string
    {
        return (string) config('queue.default', 'sync');
    }

    /**
     * Every queue this install is known to use: the default connection's queue, the webhook
     * queue, registered queues, and any queue with pending or failed jobs on record.
     *
     * @return array<int, array{name: string, connection: string}>
     */
    public static function queues(): array
    {
        $default = static::defaultConnection();
        $queues  = [];
        $add     = function (?string $connection, $name) use (&$queues, $default) {
            if (!is_string($name) || trim($name) === '') {
                return;
            }

            $connection = $connection ?: $default;
            foreach (explode(',', $name) as $queue) {
                $queue = trim($queue);
                if ($queue !== '') {
                    $queues[$connection . ':' . $queue] = ['name' => $queue, 'connection' => $connection];
                }
            }
        };

        $add($default, config("queue.connections.{$default}.queue", 'default') ?: 'default');
        $add($default, config('webhook-server.queue'));

        foreach (static::$registered as $connection => $names) {
            foreach ($names as $name) {
                $add($connection ?: null, $name);
            }
        }

        if ($table = static::failedTable()) {
            try {
                foreach ($table->select(['connection', 'queue'])->distinct()->limit(200)->get() as $row) {
                    $add($row->connection, $row->queue);
                }
            } catch (\Throwable $e) {
                // An unreadable failed jobs table is reported by the jobs endpoints themselves.
            }
        }

        if (config("queue.connections.{$default}.driver") === 'database') {
            try {
                $jobs = DB::connection(config("queue.connections.{$default}.connection"))->table(config("queue.connections.{$default}.table", 'jobs'));
                foreach ($jobs->select('queue')->distinct()->limit(200)->pluck('queue') as $queue) {
                    $add($default, $queue);
                }
            } catch (\Throwable $e) {
                // No jobs table yet.
            }
        }

        ksort($queues);

        return array_values($queues);
    }

    /**
     * Each known queue with the number of jobs waiting on it (null when it cannot be read).
     *
     * @return array<int, array{name: string, connection: string, size: ?int, error?: string}>
     */
    public static function sizes(): array
    {
        $rows = [];
        foreach (static::queues() as $queue) {
            $row = $queue + ['size' => null];

            try {
                $row['size'] = (int) app('queue')->connection($queue['connection'])->size($queue['name']);
            } catch (\Throwable $e) {
                $row['error'] = Str::limit($e->getMessage(), 200);
            }

            $rows[] = $row;
        }

        return $rows;
    }

    // -----------------------------------------------------------------------------------
    // Failed jobs
    // -----------------------------------------------------------------------------------

    public static function failer(): object
    {
        return app('queue.failer');
    }

    public static function failedDriver(): string
    {
        return (string) config('queue.failed.driver', 'database-uuids');
    }

    /**
     * The failed jobs table when the provider keeps them in the database, else null.
     */
    public static function failedTable(): ?Builder
    {
        if (!in_array(static::failedDriver(), ['database', 'database-uuids'], true)) {
            return null;
        }

        try {
            return DB::connection(config('queue.failed.database'))->table(config('queue.failed.table', 'failed_jobs'));
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function failedCount(): int
    {
        if ($table = static::failedTable()) {
            return (int) $table->count();
        }

        $failer = static::failer();

        return method_exists($failer, 'count') ? (int) $failer->count() : count($failer->all());
    }

    /**
     * One page of failed jobs, newest first.
     *
     * @return array{0: array<int, object>, 1: int} the rows and the total
     */
    public static function listFailed(?string $queue, ?string $query, int $page, int $limit): array
    {
        if ($table = static::failedTable()) {
            if ($queue) {
                $table->where('queue', $queue);
            }
            if ($query) {
                $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $query) . '%';
                $table->where(function ($where) use ($like) {
                    $where->where('payload', 'like', $like)->orWhere('exception', 'like', $like);
                });
            }

            $total = (int) (clone $table)->count();
            $rows  = $table->orderByDesc('failed_at')->orderByDesc('id')->forPage($page, $limit)->get()->all();

            return [$rows, $total];
        }

        $rows = collect(static::failer()->all())
            ->filter(fn ($row) => !$queue || $row->queue === $queue)
            ->filter(fn ($row) => !$query || Str::contains((string) $row->payload . ' ' . (string) $row->exception, $query, true))
            ->sortByDesc(fn ($row) => (string) $row->failed_at)
            ->values();

        return [$rows->forPage($page, $limit)->values()->all(), $rows->count()];
    }

    /**
     * A failed job by the id the console shows (its uuid, or the numeric id on providers without one).
     */
    public static function findFailed(string $id): ?object
    {
        $failerId = static::failerId($id);
        if ($failerId === null) {
            return null;
        }

        $job = static::failer()->find($failerId);

        return $job ? (object) $job : null;
    }

    /**
     * Delete one failed job. False when there is none by that id.
     */
    public static function forget(string $id): bool
    {
        $failerId = static::failerId($id);

        return $failerId !== null && (bool) static::failer()->forget($failerId);
    }

    /**
     * Delete every failed job; returns how many there were.
     */
    public static function flushFailed(): int
    {
        $count = static::failedCount();
        static::failer()->flush();

        return $count;
    }

    /**
     * Ids of failed jobs, newest first, for "retry all".
     *
     * @return array<int, string>
     */
    public static function failedIds(?string $queue = null, int $limit = 1000): array
    {
        if ($table = static::failedTable()) {
            if ($queue) {
                $table->where('queue', $queue);
            }

            return $table->orderByDesc('failed_at')->orderByDesc('id')->limit($limit)->get()
                ->map(fn ($row) => (string) static::publicId($row))
                ->all();
        }

        return collect(static::failer()->all())
            ->filter(fn ($row) => !$queue || $row->queue === $queue)
            ->sortByDesc(fn ($row) => (string) $row->failed_at)
            ->take($limit)
            ->map(fn ($row) => (string) static::publicId($row))
            ->values()
            ->all();
    }

    /**
     * Push failed jobs back onto their queues with their attempts reset, as `queue:retry` does,
     * and remove them from the failed list.
     *
     * @param array<int, string> $ids
     *
     * @return array{retried: array<int, array{id: string, name: string, queue: ?string}>, missing: array<int, string>, errors: array<int, array{id: string, error: string}>}
     */
    public static function retry(array $ids): array
    {
        $result = ['retried' => [], 'missing' => [], 'errors' => []];

        foreach (array_values(array_unique(array_map('strval', $ids))) as $id) {
            $job = static::findFailed($id);
            if (!$job) {
                $result['missing'][] = $id;
                continue;
            }

            try {
                app('queue')->connection($job->connection)->pushRaw(
                    static::refreshRetryUntil(static::resetAttempts((string) $job->payload)),
                    $job->queue
                );
                static::failer()->forget(static::failerId($id));
                $result['retried'][] = ['id' => $id, 'name' => static::jobName($job), 'queue' => $job->queue];
            } catch (\Throwable $e) {
                $result['errors'][] = ['id' => $id, 'error' => Str::limit($e->getMessage(), 300)];
            }
        }

        return $result;
    }

    /**
     * A failed job as the console lists it, or with its full exception and payload.
     */
    public static function present(object $job, bool $full = false): array
    {
        $failedAt = $job->failed_at ?? null;
        try {
            $failedAt = $failedAt ? Carbon::parse($failedAt)->toIso8601String() : null;
        } catch (\Throwable $e) {
            $failedAt = (string) $failedAt;
        }

        $row = [
            'id'                => (string) static::publicId($job),
            'uuid'              => isset($job->uuid) ? (string) $job->uuid : null,
            'connection'        => $job->connection ?? null,
            'queue'             => $job->queue ?? null,
            'name'              => static::jobName($job),
            'exception_summary' => static::exceptionSummary((string) ($job->exception ?? '')),
            'failed_at'         => $failedAt,
        ];

        if ($full) {
            $payload = json_decode((string) ($job->payload ?? ''), true);

            $row['exception'] = (string) ($job->exception ?? '');
            $row['payload']   = is_array($payload) ? $payload : (string) ($job->payload ?? '');
        }

        return $row;
    }

    public static function jobName(object $job): string
    {
        $payload = json_decode((string) ($job->payload ?? ''), true);

        return (string) (data_get($payload, 'displayName') ?: data_get($payload, 'job') ?: 'Unknown job');
    }

    /**
     * The exception's first line without the file and line it was thrown at.
     */
    public static function exceptionSummary(string $exception): string
    {
        $line = trim(strtok($exception, "\n") ?: '');
        $line = preg_replace('/ in \/\S+:\d+$/', '', $line) ?? $line;

        return Str::limit($line, 300);
    }

    protected static function publicId(object $job): string|int
    {
        return isset($job->uuid) && $job->uuid ? $job->uuid : $job->id;
    }

    /**
     * The id the provider looks jobs up by: the uuid on `database-uuids` (and the file and
     * DynamoDB providers), the numeric id on `database`, where a uuid is translated.
     */
    protected static function failerId(string $id): string|int|null
    {
        if (static::failedDriver() !== 'database') {
            return $id;
        }

        if (ctype_digit($id)) {
            return (int) $id;
        }

        $table = static::failedTable();

        return $table?->where('uuid', $id)->value('id');
    }

    protected static function resetAttempts(string $payload): string
    {
        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            return $payload;
        }

        if (isset($decoded['attempts'])) {
            $decoded['attempts'] = 0;
        }

        return json_encode($decoded);
    }

    /**
     * Move the job's "retry until" forward from now, as `queue:retry` does, so a job with a
     * time limit is not discarded at once. A command that cannot be read is pushed unchanged.
     */
    protected static function refreshRetryUntil(string $payload): string
    {
        $decoded = json_decode($payload, true);
        $command = data_get($decoded, 'data.command');
        if (!is_array($decoded) || !is_string($command)) {
            return $payload;
        }

        set_error_handler(fn () => true);
        try {
            if (str_starts_with($command, 'O:')) {
                $instance = unserialize($command);
            } elseif (app()->bound(Encrypter::class)) {
                $instance = unserialize(app(Encrypter::class)->decrypt($command));
            }
        } catch (\Throwable $e) {
            return $payload;
        } finally {
            restore_error_handler();
        }

        if (isset($instance) && is_object($instance) && !$instance instanceof \__PHP_Incomplete_Class && method_exists($instance, 'retryUntil')) {
            $retryUntil            = $instance->retryUntil();
            $decoded['retryUntil'] = $retryUntil instanceof \DateTimeInterface ? $retryUntil->getTimestamp() : $retryUntil;

            return json_encode($decoded);
        }

        return $payload;
    }
}
