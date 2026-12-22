<?php

namespace Fleetbase\Listeners;

use Laravel\Sanctum\Events\TokenAuthenticated;

/**
 * Records when a personal access token was last used, at most once per interval.
 *
 * Sanctum's own write (`sanctum.last_used_at`) updates the token row on every
 * request it authenticates: one UPDATE and commit per API call, and row lock
 * contention on a token many requests share (audit B-8). Fleetbase turns that
 * off in its sanctum config and keeps `last_used_at` here instead, accurate to
 * `sanctum.last_used_at_interval` seconds. When Sanctum's write is on, this
 * stands aside so the row is not written twice.
 */
class RecordTokenLastUsed
{
    public function handle(TokenAuthenticated $event): void
    {
        $interval = (int) config('sanctum.last_used_at_interval', 300);
        if (config('sanctum.last_used_at', true) || $interval <= 0) {
            return;
        }

        $token    = $event->token;
        $lastUsed = $token->last_used_at;
        if ($lastUsed && $lastUsed->gt(now()->subSeconds($interval))) {
            return;
        }

        // As Sanctum does: the write must not mark the connection as modified, which
        // would pin later reads of this request to the write connection
        $connection         = $token->getConnection();
        $hasModifiedRecords = $connection->hasModifiedRecords();

        $token->forceFill(['last_used_at' => now()])->save();

        $connection->setRecordModificationState($hasModifiedRecords);
    }
}
