<?php

namespace Fleetbase\Console\Commands;

use Fleetbase\Models\AdminAuditLog;
use Fleetbase\Support\AdminRetention;
use Fleetbase\Traits\PurgeCommand;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

class PurgeAdminAuditLogs extends Command
{
    use PurgeCommand;

    protected $signature = 'purge:admin-audit-logs
                            {--days= : Only purge entries older than this many days (the audit_log retention when unset)}
                            {--disk= : Filesystem disk for backups; defaults to app default}
                            {--force : Do not ask for interactive confirmation}
                            {--skip-backup : Skip creating a backup and delete immediately}
                            {--keep-backups= : Keep only the N most recent backups for this table; unset disables pruning}
                            {--retention : Keep what Admin → Data retention says (overrides --days)}';

    protected $description = 'Purge system admin audit log entries older than the audit log retention.';

    public function handle(): int
    {
        $model = new AdminAuditLog();
        if (!Schema::connection($model->getConnectionName())->hasTable($model->getTable())) {
            $this->info('No admin audit log table: nothing to purge.');

            return Command::SUCCESS;
        }

        $days = $this->option('retention') || !$this->option('days')
            ? AdminRetention::days('audit_log')
            : max(1, (int) $this->option('days'));

        $query = $model->newQuery()->where('created_at', '<', now()->subDays($days));

        $this->runPurge($query, $model, $this->option('disk'), 'backups/admin-audit-logs');

        return Command::SUCCESS;
    }
}
