<?php

namespace Fleetbase\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Queue workers report that they are alive, so Admin → Health and Admin → Jobs can tell a
 * stopped worker from an idle one.
 *
 * Every worker fires `Illuminate\Queue\Events\Looping` before it asks for its next job, idle
 * or not, and `JobProcessed` after each job. Both call beat(), which writes one cache entry at
 * most every THROTTLE_SECONDS per process. A worker paused for maintenance mode does not
 * loop, so its heartbeat goes stale then too.
 */
class QueueHeartbeat
{
    public const CACHE_KEY = 'fleetbase:queue:worker-heartbeat';

    public const THROTTLE_SECONDS = 30;

    /**
     * A worker older than this is reported as not running.
     */
    public const ALIVE_SECONDS = 120;

    protected static ?int $lastBeat = null;

    /**
     * Record that a worker on this connection and queue is running.
     */
    public static function beat(?string $connection = null, ?string $queue = null): void
    {
        $now = Carbon::now()->getTimestamp();
        if (static::$lastBeat !== null && $now - static::$lastBeat < static::THROTTLE_SECONDS) {
            return;
        }

        static::$lastBeat = $now;

        try {
            Cache::put(static::CACHE_KEY, [
                'at'         => Carbon::now()->toIso8601String(),
                'connection' => $connection,
                'queue'      => $queue,
                'host'       => gethostname() ?: null,
                'pid'        => getmypid() ?: null,
            ], Carbon::now()->addDays(7));
        } catch (\Throwable $e) {
            // The cache being down is reported by the cache health check, not by every worker loop.
        }
    }

    /**
     * The newest heartbeat, or null when no worker has reported.
     *
     * @return array{at: string, connection: ?string, queue: ?string, host: ?string, pid: ?int}|null
     */
    public static function last(): ?array
    {
        try {
            $beat = Cache::get(static::CACHE_KEY);
        } catch (\Throwable $e) {
            return null;
        }

        return is_array($beat) && isset($beat['at']) ? $beat : null;
    }

    /**
     * Seconds since the newest heartbeat, or null when there is none.
     */
    public static function age(): ?int
    {
        $beat = static::last();
        if (!$beat) {
            return null;
        }

        try {
            return max(0, (int) Carbon::parse($beat['at'])->diffInSeconds(Carbon::now(), true));
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * `{ alive, last_heartbeat_at }` for the console.
     */
    public static function status(): array
    {
        $beat = static::last();
        $age  = static::age();

        return [
            'alive'             => $age !== null && $age <= static::ALIVE_SECONDS,
            'last_heartbeat_at' => $beat['at'] ?? null,
            'connection'        => $beat['connection'] ?? null,
            'queue'             => $beat['queue'] ?? null,
            'host'              => $beat['host'] ?? null,
        ];
    }

    /**
     * Forget the per-process throttle (tests).
     */
    public static function reset(): void
    {
        static::$lastBeat = null;
    }
}
