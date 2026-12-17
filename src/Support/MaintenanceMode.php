<?php

namespace Fleetbase\Support;

use Fleetbase\Services\DatabaseBackup\DatabaseBackupException;

/**
 * Laravel's maintenance mode, as a database restore uses it.
 *
 * activate() writes the same payload `php artisan down` does, through the application's
 * maintenance mode driver (file or cache), with the restore's id added. While it is on the
 * app answers 503, except for the paths in reachablePaths(): the restore's own progress and
 * maintenance-off endpoints, registered with PreventRequestsDuringMaintenance::except() by
 * CoreServiceProvider. Queue workers stop taking jobs while it is on (unless started with
 * `--force`). `php artisan up` turns it off by hand.
 */
class MaintenanceMode
{
    public const PAYLOAD_KEY = 'fleetbase_restore';

    public function available(): bool
    {
        return method_exists(app(), 'maintenanceMode');
    }

    public function active(): bool
    {
        if (!$this->available()) {
            return false;
        }

        try {
            return (bool) app()->maintenanceMode()->active();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * @throws DatabaseBackupException when this runtime has no maintenance mode
     */
    public function activate(?string $restoreUuid = null): void
    {
        if (!$this->available()) {
            throw new DatabaseBackupException('Maintenance mode is not available in this runtime.');
        }

        app()->maintenanceMode()->activate([
            'except'            => [],
            'redirect'          => null,
            'retry'             => 60,
            'refresh'           => null,
            'secret'            => null,
            'status'            => 503,
            'template'          => null,
            static::PAYLOAD_KEY => $restoreUuid,
        ]);
    }

    public function deactivate(): void
    {
        if ($this->available()) {
            app()->maintenanceMode()->deactivate();
        }
    }

    /**
     * Paths answered while maintenance mode is on, as request patterns.
     *
     * @return array<int, string>
     */
    public static function reachablePaths(): array
    {
        $prefix   = trim((string) config('fleetbase.api.routing.prefix', '/'), '/');
        $internal = trim((string) config('fleetbase.api.routing.internal_prefix', 'int'), '/');
        $base     = ltrim(($prefix !== '' ? $prefix . '/' : '') . $internal . '/v1', '/');

        return [$base . '/database-backups/restores*'];
    }
}
