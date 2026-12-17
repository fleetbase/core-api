<?php

namespace Fleetbase\Models;

use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * One database restore started from Admin → Database Backups, with its step-by-step progress.
 *
 * A restore that targets the live database overwrites this very table part way through, so
 * every change is written to the cache as well as the database (persist()), and reads prefer
 * the cache (findForAdmin()). After the import the row is written back to the database.
 */
class DatabaseRestore extends EloquentModel
{
    public const STATUS_QUEUED    = 'queued';
    public const STATUS_RUNNING   = 'running';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_FAILED    = 'failed';

    public const STEP_PENDING = 'pending';
    public const STEP_RUNNING = 'running';
    public const STEP_DONE    = 'done';
    public const STEP_FAILED  = 'failed';
    public const STEP_SKIPPED = 'skipped';

    public const TARGET_THIS = 'this';
    public const TARGET_NEW  = 'new';

    /**
     * The steps, in the order they run.
     */
    public const STEPS = [
        'verify'          => 'Check the backup file',
        'safety_backup'   => 'Back up the current database',
        'maintenance_on'  => 'Turn on maintenance mode',
        'pause_jobs'      => 'Pause background jobs',
        'restore'         => 'Restore the backup',
        'migrate'         => 'Bring the database up to this version',
        'resume_jobs'     => 'Resume background jobs',
        'maintenance_off' => 'Turn off maintenance mode',
    ];

    public const CACHE_PREFIX = 'database-restores:';

    protected $table = 'database_restores';

    protected $primaryKey = 'uuid';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'uuid',
        'run_uuid',
        'safety_run_uuid',
        'target',
        'connection_name',
        'database',
        'status',
        'steps',
        'error',
        'run_snapshot',
        'safety_run_snapshot',
        'paused_queues',
        'maintenance_active',
        'admin_uuid',
        'started_at',
        'completed_at',
    ];

    protected $casts = [
        'steps'               => 'array',
        'run_snapshot'        => 'array',
        'safety_run_snapshot' => 'array',
        'paused_queues'       => 'array',
        'maintenance_active'  => 'boolean',
        'started_at'          => 'datetime',
        'completed_at'        => 'datetime',
    ];

    public function getConnectionName()
    {
        return $this->connection ?: config('fleetbase.connection.db', 'mysql');
    }

    protected static function booted(): void
    {
        static::creating(function (DatabaseRestore $restore) {
            $restore->uuid ??= (string) Str::uuid();
        });
    }

    /**
     * Every step pending.
     */
    public static function initialSteps(): array
    {
        $steps = [];
        foreach (static::STEPS as $key => $title) {
            $steps[] = ['key' => $key, 'title' => $title, 'status' => static::STEP_PENDING, 'started_at' => null, 'finished_at' => null, 'message' => null];
        }

        return $steps;
    }

    /**
     * Update one step.
     */
    public function setStep(string $key, string $status, ?string $message = null): void
    {
        $steps = $this->steps ?: static::initialSteps();
        $now   = Carbon::now()->toIso8601String();

        foreach ($steps as &$step) {
            if ($step['key'] !== $key) {
                continue;
            }

            $step['status'] = $status;
            if ($status === static::STEP_RUNNING) {
                $step['started_at'] = $now;
            } elseif (in_array($status, [static::STEP_DONE, static::STEP_FAILED, static::STEP_SKIPPED], true)) {
                $step['started_at'] ??= $status === static::STEP_SKIPPED ? null : $now;
                $step['finished_at'] = $now;
            }
            if ($message !== null) {
                $step['message'] = Str::limit($message, 1000);
            }
        }
        unset($step);

        $this->steps = $steps;
    }

    public function stepStatus(string $key): ?string
    {
        foreach ($this->steps ?: [] as $step) {
            if ($step['key'] === $key) {
                return $step['status'];
            }
        }

        return null;
    }

    public function isActive(): bool
    {
        return in_array($this->status, [static::STATUS_QUEUED, static::STATUS_RUNNING], true);
    }

    /**
     * A run's stored attributes, kept on the restore so the run can be shown (and restored,
     * see DatabaseRestoreService::resolveRun()) even when the restore has rewound its table.
     */
    public static function snapshot(DatabaseBackup $run): array
    {
        return $run->getAttributes();
    }

    /**
     * The run being restored: its record, or the copy kept when the restore started.
     */
    public function run(): ?DatabaseBackup
    {
        return static::backupFrom($this->run_uuid, $this->run_snapshot);
    }

    public function safetyRun(): ?DatabaseBackup
    {
        return static::backupFrom($this->safety_run_uuid, $this->safety_run_snapshot);
    }

    protected static function backupFrom(?string $uuid, ?array $snapshot): ?DatabaseBackup
    {
        if (!$uuid) {
            return null;
        }

        try {
            $run = DatabaseBackup::where('uuid', $uuid)->first();
        } catch (\Throwable $e) {
            $run = null;
        }

        if (!$run && $snapshot) {
            $run = (new DatabaseBackup())->setRawAttributes($snapshot);
        }

        return $run;
    }

    /**
     * Save to the database when it can be written (it may be mid-restore) and always to the cache.
     */
    public function persist(): static
    {
        try {
            $this->exists = static::query()->whereKey($this->uuid)->exists();
            $this->save();
        } catch (\Throwable $e) {
            Log::warning('Database restore progress could not be saved to the database', ['restore' => $this->uuid, 'error' => $e->getMessage()]);
        }

        try {
            Cache::put(static::CACHE_PREFIX . $this->uuid, $this->getAttributes(), Carbon::now()->addDays(30));
        } catch (\Throwable $e) {
            Log::warning('Database restore progress could not be cached', ['restore' => $this->uuid, 'error' => $e->getMessage()]);
        }

        return $this;
    }

    /**
     * A restore by id: the cached copy (always the newest) or the database row.
     */
    public static function findForAdmin(string $id): ?static
    {
        try {
            $cached = Cache::get(static::CACHE_PREFIX . $id);
        } catch (\Throwable $e) {
            $cached = null;
        }

        if (is_array($cached) && ($cached['uuid'] ?? null) === $id) {
            $restore = (new static())->setRawAttributes($cached, true);

            try {
                $restore->exists = static::query()->whereKey($id)->exists();
            } catch (\Throwable $e) {
                $restore->exists = false;
            }

            return $restore;
        }

        try {
            return static::query()->whereKey($id)->first();
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * The shape the admin console reads (R in the API contract).
     */
    public function toAdminArray(): array
    {
        $run    = $this->run();
        $safety = $this->safetyRun();

        return [
            'id'                 => $this->uuid,
            'status'             => $this->status,
            'target'             => $this->target,
            'connection'         => $this->connection_name,
            'database'           => $this->database,
            'run'                => $run?->toAdminArray(),
            'run_id'             => $this->run_uuid,
            'safety_run'         => $safety?->toAdminArray(),
            'safety_run_id'      => $this->safety_run_uuid,
            'steps'              => $this->steps ?: static::initialSteps(),
            'error'              => $this->error,
            'maintenance_active' => (bool) $this->maintenance_active,
            'admin_uuid'         => $this->admin_uuid,
            'created_at'         => $this->created_at?->toIso8601String(),
            'started_at'         => $this->started_at?->toIso8601String(),
            'completed_at'       => $this->completed_at?->toIso8601String(),
        ];
    }
}
