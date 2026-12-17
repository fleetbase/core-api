<?php

namespace Fleetbase\Jobs;

use Fleetbase\Models\DatabaseRestore;
use Fleetbase\Services\DatabaseBackup\DatabaseRestoreService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * A database restore an administrator started (POST int/v1/database-backups/restores).
 *
 * Runs once and is never retried: a half-finished restore is reported, with maintenance mode
 * left on, rather than started again over a database in an unknown state.
 */
class RunDatabaseRestore implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public ?int $timeout = null;

    public function __construct(public string $restoreUuid)
    {
        // The safety backup and the import each get their own configured time.
        $this->timeout = (int) config('database-backups.timeout', 7200) + (int) config('database-backups.restore_timeout', 7200) + 1800;
    }

    public function handle(DatabaseRestoreService $service): void
    {
        $restore = DatabaseRestore::findForAdmin($this->restoreUuid);
        if (!$restore) {
            Log::warning('Database restore to run was not found', ['restore' => $this->restoreUuid]);

            return;
        }

        if ($restore->status !== DatabaseRestore::STATUS_QUEUED) {
            return;
        }

        $service->execute($restore);
    }
}
