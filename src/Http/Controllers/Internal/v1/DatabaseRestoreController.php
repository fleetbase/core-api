<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Http\Requests\AdminRequest;
use Fleetbase\Models\DatabaseRestore;
use Fleetbase\Services\DatabaseBackup\DatabaseRestoreService;
use Fleetbase\Support\AdminAudit;
use Fleetbase\Support\AdminCapabilities;
use Fleetbase\Support\DatabaseBackupSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\Rule;

/**
 * Restoring a database backup.
 *
 * GET  int/v1/database-backups/restores
 * POST int/v1/database-backups/restores                     [admin.confirmed]
 * GET  int/v1/database-backups/restores/{id}
 * POST int/v1/database-backups/restores/{id}/maintenance-off [admin.confirmed]
 *
 * The restore itself runs on a queue worker (DatabaseRestoreService); these endpoints start
 * it, report its progress and end the maintenance mode a failed restore leaves on. The
 * progress endpoints answer during maintenance mode (MaintenanceMode::reachablePaths()).
 */
class DatabaseRestoreController extends Controller
{
    public function index(AdminRequest $request): JsonResponse
    {
        $restores = DatabaseRestore::orderByDesc('created_at')->limit(20)->get()
            ->map(fn (DatabaseRestore $restore) => (DatabaseRestore::findForAdmin($restore->uuid) ?? $restore)->toAdminArray())
            ->values();

        return response()->json(['restores' => $restores]);
    }

    public function store(AdminRequest $request, DatabaseRestoreService $service): JsonResponse
    {
        if (!AdminCapabilities::has('backup_restore')) {
            return response()->error('Restoring backups is turned off on this server.', 403);
        }

        $request->validate([
            'run'              => ['required', 'string', 'max:64'],
            'target'           => ['required', Rule::in([DatabaseRestore::TARGET_THIS, DatabaseRestore::TARGET_NEW])],
            'database'         => ['nullable', 'required_if:target,new', 'string', 'regex:/^[A-Za-z0-9_]{1,64}$/'],
            'safety_backup'    => ['required', 'accepted'],
            'maintenance_mode' => ['required', 'accepted'],
            'pause_jobs'       => ['required', 'accepted'],
            'phrase'           => ['required', 'string', 'max:200'],
        ], [
            'safety_backup.accepted'    => 'A restore always takes a backup of the current database first.',
            'maintenance_mode.accepted' => 'A restore always runs in maintenance mode.',
            'pause_jobs.accepted'       => 'A restore always pauses background jobs.',
        ]);

        $run = $service->resolveRun((string) $request->input('run'));
        if (!$run) {
            return response()->error('Backup run not found.', 404);
        }

        if (!$run->isRestorable()) {
            return response()->error($run->pruned_at ? 'Retention has removed this backup\'s file.' : 'Only a completed backup can be restored.', 422);
        }

        if (!in_array($run->connection_name, DatabaseBackupSettings::connections(), true)) {
            return response()->error("The backup's connection [{$run->connection_name}] is not a MySQL connection on this server.", 422);
        }

        $target   = (string) $request->input('target');
        $database = $service->targetDatabase($run, $target, $request->input('database'));

        if ($target === DatabaseRestore::TARGET_NEW) {
            if ($database === $service->targetDatabase($run, DatabaseRestore::TARGET_THIS)) {
                return response()->error('A new database needs a name other than the live one.', 422);
            }

            try {
                if ($service->databaseExists($run->connection_name, $database)) {
                    return response()->error("A database named {$database} already exists.", 422);
                }
            } catch (\Throwable $e) {
                return response()->error('The database server could not be asked whether that database exists: ' . $e->getMessage(), 422);
            }
        }

        $expected = DatabaseRestoreService::phrase($database);
        if (trim((string) $request->input('phrase')) !== $expected) {
            return response()->error("Type \"{$expected}\" to confirm the restore.", 422, ['expected_phrase' => $expected]);
        }

        if ($active = $service->activeRestore()) {
            return response()->error('Another restore is already in progress.', 409, ['restore' => $active->toAdminArray()]);
        }

        $restore = $service->start($run, $target, $database, $request->user());

        $log = AdminAudit::record('backup.restore_started', [
            'subject_type' => 'backup',
            'subject_uuid' => $run->uuid,
            'subject_name' => DatabaseRestoreService::runName($run),
            'after'        => [
                'restore'  => $restore->uuid,
                'target'   => $target,
                'database' => $database,
            ],
        ]);

        $fresh = DatabaseRestore::findForAdmin($restore->uuid) ?? $restore;

        return response()->json([
            'restore'   => $fresh->toAdminArray(),
            'audit_log' => DatabaseRestoreService::auditPayload($log),
        ], 202);
    }

    public function show(AdminRequest $request, string $id): JsonResponse
    {
        $restore = DatabaseRestore::findForAdmin($id);
        if (!$restore) {
            return response()->error('Restore not found.', 404);
        }

        return response()->json(['restore' => $restore->toAdminArray()]);
    }

    public function maintenanceOff(AdminRequest $request, string $id, DatabaseRestoreService $service): JsonResponse
    {
        $restore = DatabaseRestore::findForAdmin($id);
        if (!$restore) {
            return response()->error('Restore not found.', 404);
        }

        if ($restore->status !== DatabaseRestore::STATUS_FAILED) {
            return response()->error('Only a failed restore leaves maintenance mode on.', 409, ['restore' => $restore->toAdminArray()]);
        }

        $before  = ['maintenance_active' => (bool) $restore->maintenance_active, 'paused_queues' => $restore->paused_queues ?: []];
        $restore = $service->endMaintenance($restore);

        $log = AdminAudit::record('backup.maintenance_off', [
            'subject_type' => 'backup',
            'subject_uuid' => $restore->run_uuid,
            'subject_name' => DatabaseRestoreService::runName($restore->run()),
            'before'       => $before,
            'after'        => ['maintenance_active' => false, 'paused_queues' => [], 'restore' => $restore->uuid],
        ]);

        return response()->json([
            'restore'   => $restore->toAdminArray(),
            'audit_log' => DatabaseRestoreService::auditPayload($log),
        ]);
    }
}
