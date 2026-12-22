<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Http\Requests\AdminRequest;
use Fleetbase\Jobs\RunDatabaseBackup;
use Fleetbase\Models\DatabaseBackup;
use Fleetbase\Services\DatabaseBackup\DatabaseBackupService;
use Fleetbase\Services\DatabaseBackup\DatabaseBackupVerifier;
use Fleetbase\Services\DatabaseBackup\DatabaseRestoreService;
use Fleetbase\Support\AdminAudit;
use Fleetbase\Support\DatabaseBackupSettings;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * System administration of database backups: their settings, an on-demand run and the
 * record of recent runs.
 */
class DatabaseBackupController extends Controller
{
    public function getSettings(AdminRequest $request): JsonResponse
    {
        return response()->json($this->settingsPayload(DatabaseBackupSettings::settings()));
    }

    /**
     * Save the administrator's settings; the scheduler picks them up from its next minute.
     */
    public function saveSettings(AdminRequest $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled'           => ['required', 'boolean'],
            'frequency'         => ['required', Rule::in(DatabaseBackupSettings::FREQUENCIES)],
            'time'              => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'day_of_week'       => ['sometimes', 'integer', 'min:0', 'max:6'],
            'disk'              => ['required', 'string', Rule::in(array_column(DatabaseBackupSettings::disks(), 'name'))],
            'bucket'            => ['nullable', 'string', 'max:255'],
            'path'              => ['nullable', 'string', 'max:255'],
            'connections'       => ['required', 'array', 'min:1'],
            'connections.*'     => ['string', Rule::in(DatabaseBackupSettings::connections())],
            'retention_days'    => ['nullable', 'integer', 'min:1', 'max:3650'],
            'retention_count'   => ['nullable', 'integer', 'min:1', 'max:10000'],
            'min_size_bytes'    => ['sometimes', 'integer', 'min:0'],
            'notify_on_failure' => ['sometimes', 'boolean'],
            'notify_emails'     => ['sometimes', 'array'],
            'notify_emails.*'   => ['email'],
        ]);

        $before   = DatabaseBackupSettings::settings();
        $settings = DatabaseBackupSettings::store($validated);
        $this->audit('backup.settings_updated', $before, $settings);

        return response()->json($this->settingsPayload($settings));
    }

    /**
     * Discard the administrator's settings and fall back to the environment.
     */
    public function resetSettings(AdminRequest $request): JsonResponse
    {
        $before   = DatabaseBackupSettings::settings();
        $settings = DatabaseBackupSettings::reset();
        $this->audit('backup.settings_reset', $before, $settings);

        return response()->json($this->settingsPayload($settings));
    }

    /**
     * Recent runs, newest first.
     */
    public function runs(AdminRequest $request): JsonResponse
    {
        $request->validate(['limit' => ['sometimes', 'integer', 'min:1', 'max:200']]);

        $runs = DatabaseBackup::orderByDesc('started_at')
            ->limit((int) $request->input('limit', 25))
            ->get()
            ->map(fn (DatabaseBackup $backup) => $backup->toAdminArray())
            ->values();

        return response()->json(['runs' => $runs]);
    }

    /**
     * Queue a backup of the configured databases now, whether or not scheduling is enabled.
     */
    public function run(AdminRequest $request): JsonResponse
    {
        app(Dispatcher::class)->dispatch(new RunDatabaseBackup(DatabaseBackup::TRIGGER_MANUAL));

        AdminAudit::record('backup.run_requested', [
            'subject_type' => 'backup',
            'subject_name' => 'Manual backup',
            'after'        => ['connections' => DatabaseBackupSettings::settings()['connections']],
        ]);

        return response()->json(['status' => 'queued'], 202);
    }

    /**
     * A short-lived link to download a run's file (GET database-backups/runs/{id}/download):
     * the disk's own temporary URL where it has one (S3), else a signed link to runs/{id}/file.
     */
    public function download(AdminRequest $request, string $id, DatabaseBackupService $backups): JsonResponse
    {
        $run = DatabaseBackup::where('uuid', $id)->first();
        if (!$run) {
            return response()->error('Backup run not found.', 404);
        }

        if (!$run->isRestorable()) {
            return response()->error($run->pruned_at ? 'Retention has removed this backup\'s file.' : 'This run has no file to download.', 422);
        }

        $expires = Carbon::now()->addMinutes(max(1, (int) config('database-backups.download_minutes', 15)));

        try {
            $disk = $backups->diskForRun($run);
            if (!$disk->exists($run->path)) {
                return response()->error("The file is missing from the \"{$run->disk}\" disk.", 404);
            }

            $url = method_exists($disk, 'providesTemporaryUrls') && $disk->providesTemporaryUrls()
                ? $disk->temporaryUrl($run->path, $expires, ['ResponseContentDisposition' => 'attachment; filename="' . basename($run->path) . '"'])
                : static::signedFileUrl($run, $expires);
        } catch (\Throwable $e) {
            return response()->error('A download link could not be made: ' . $e->getMessage(), 422);
        }

        $log = AdminAudit::record('backup.downloaded', [
            'subject_type' => 'backup',
            'subject_uuid' => $run->uuid,
            'subject_name' => DatabaseRestoreService::runName($run),
            'meta'         => ['path' => $run->path, 'disk' => $run->disk, 'expires_at' => $expires->toIso8601String()],
        ]);

        return response()->json([
            'url'        => $url,
            'expires_at' => $expires->toIso8601String(),
            'audit_log'  => DatabaseRestoreService::auditPayload($log),
        ]);
    }

    /**
     * Stream a run's file to whoever holds a link from download() that has not expired
     * (GET database-backups/runs/{id}/file?expires=&signature=). Not behind a session: the
     * signature is the authorization.
     */
    public function file(Request $request, string $id, DatabaseBackupService $backups): StreamedResponse|JsonResponse
    {
        $expires   = (int) $request->query('expires');
        $signature = (string) $request->query('signature');

        if ($expires < Carbon::now()->getTimestamp() || !hash_equals(static::signature($id, $expires), $signature)) {
            return response()->error('This download link is invalid or has expired.', 403);
        }

        $run = DatabaseBackup::where('uuid', $id)->first();
        if (!$run || !$run->isRestorable()) {
            return response()->error('Backup file not found.', 404);
        }

        $disk = $backups->diskForRun($run);
        $path = $run->path;

        return new StreamedResponse(function () use ($disk, $path) {
            $stream = $disk->readStream($path);
            if (is_resource($stream)) {
                fpassthru($stream);
                fclose($stream);
            }
        }, 200, [
            'Content-Type'        => 'application/gzip',
            'Content-Disposition' => HeaderUtils::makeDisposition(HeaderUtils::DISPOSITION_ATTACHMENT, basename($path), 'backup.sql.gz'),
            'Cache-Control'       => 'no-store',
        ]);
    }

    /**
     * Download and check a run's file without restoring it (POST database-backups/runs/{id}/verify).
     */
    public function verify(AdminRequest $request, string $id, DatabaseBackupVerifier $verifier): JsonResponse
    {
        $run = DatabaseBackup::where('uuid', $id)->first();
        if (!$run) {
            return response()->error('Backup run not found.', 404);
        }

        $verification = $verifier->verify($run)['verification'];

        $log = AdminAudit::record('backup.verified', [
            'subject_type' => 'backup',
            'subject_uuid' => $run->uuid,
            'subject_name' => DatabaseRestoreService::runName($run),
            'after'        => array_intersect_key($verification, array_flip(['ok', 'size', 'checksum', 'tables', 'issues'])),
        ]);

        return response()->json([
            'verification' => $verification,
            'run'          => $run->toAdminArray(),
            'audit_log'    => DatabaseRestoreService::auditPayload($log),
        ]);
    }

    /**
     * The signed link to a run's file, for disks without temporary URLs.
     */
    public static function signedFileUrl(DatabaseBackup $run, Carbon $expires): string
    {
        $prefix   = trim((string) config('fleetbase.api.routing.prefix', '/'), '/');
        $internal = trim((string) config('fleetbase.api.routing.internal_prefix', 'int'), '/');
        $path     = '/' . ltrim(($prefix !== '' ? $prefix . '/' : '') . $internal . '/v1/database-backups/runs/' . $run->uuid . '/file', '/');
        $query    = http_build_query(['expires' => $expires->getTimestamp(), 'signature' => static::signature($run->uuid, $expires->getTimestamp())]);

        try {
            $base = app('url')->to($path);
        } catch (\Throwable $e) {
            $base = rtrim((string) (config('app.url') ?: request()->getSchemeAndHttpHost()), '/') . $path;
        }

        return $base . '?' . $query;
    }

    public static function signature(string $uuid, int $expires): string
    {
        return hash_hmac('sha256', 'database-backup-file|' . $uuid . '|' . $expires, (string) config('app.key'));
    }

    protected function settingsPayload(array $settings): array
    {
        $lastRun     = DatabaseBackup::orderByDesc('started_at')->first();
        $lastSuccess = DatabaseBackup::where('status', DatabaseBackup::STATUS_COMPLETED)->orderByDesc('started_at')->first();

        return [
            'settings'     => $settings,
            'defaults'     => DatabaseBackupSettings::defaults(),
            'disks'        => DatabaseBackupSettings::disks(),
            'connections'  => DatabaseBackupSettings::connections(),
            'last_run'     => $lastRun?->toAdminArray(),
            'last_success' => $lastSuccess?->toAdminArray(),
        ];
    }

    /**
     * Record a change to the backup settings in the admin audit log.
     */
    protected function audit(string $action, array $before, array $after): void
    {
        [$before, $after] = AdminAudit::changes($before, $after);

        AdminAudit::record($action, [
            'subject_type' => 'setting',
            'subject_uuid' => 'database_backups',
            'subject_name' => 'Database backups',
            'before'       => $before,
            'after'        => $after,
        ]);
    }
}
