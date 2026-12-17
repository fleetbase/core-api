<?php

namespace Fleetbase\Console\Commands;

use Fleetbase\Models\Company;
use Fleetbase\Support\AdminAudit;
use Fleetbase\Support\AdminNotices;
use Fleetbase\Support\AdminOrganizations;
use Fleetbase\Support\DataPurger;
use Fleetbase\Support\SqlDumper;
use Fleetbase\Traits\ForcesCommands;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes the data of organizations a system admin archived, once their `purge_at` has passed
 * (archived_at + the `archived_organizations` retention, Admin → Data retention).
 *
 * Each due organization is backed up first (a SQL dump on the backups disk, under
 * backups/companies/<uuid>/, as the internals `company:backup` command does) and then purged with
 * the same DataPurger `company:delete` uses. The owner is emailed 7 days before the purge when
 * the admin asked for owner emails on archive. Restored organizations are never touched: they
 * are no longer `archived`.
 */
class PurgeArchivedOrganizations extends Command
{
    use ForcesCommands;

    /** Company option set once the purge warning was sent. */
    public const WARNED_OPTION = 'archive_purge_warned_at';

    /** Company option set on archive when the owner is to be emailed. */
    public const EMAIL_OWNER_OPTION = 'archive_email_owner';

    protected $signature = 'purge:archived-organizations
                            {--disk= : Filesystem disk for backups; defaults to config(filesystems.default)}
                            {--skip-backup : Delete without a SQL dump first}
                            {--dry-run : List what would be warned and purged; change nothing}
                            {--force : Do not ask for interactive confirmation}';

    protected $description = 'Warn owners of archived organizations 7 days before, then back up and delete organizations whose purge date has passed.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $now    = Carbon::now();

        $warned = 0;
        foreach ($this->dueForWarning($now) as $company) {
            if ($dryRun) {
                $this->line("[DRY RUN] Would warn the owner of {$company->name} ({$company->uuid}), purge on {$company->purge_at}.");
                continue;
            }

            $this->warnOwner($company);
            $warned++;
        }

        $purged = 0;
        $due    = $this->dueForPurge($now);
        foreach ($due as $company) {
            $label = "{$company->name} ({$company->uuid})";

            if ($dryRun) {
                $this->line("[DRY RUN] Would back up and delete {$label}.");
                continue;
            }

            if (!$this->confirmOrForce("Permanently delete the archived organization {$label}?")) {
                $this->warn("Skipped {$label}.");
                continue;
            }

            try {
                $backup = $this->option('skip-backup') ? null : $this->backupCompany($company);
                $result = $this->purgeCompany($company);

                AdminAudit::record('organization.purged', [
                    'subject_type' => 'organization',
                    'subject_uuid' => $company->uuid,
                    'subject_name' => $company->name,
                    'company'      => $company->uuid,
                    'reason'       => 'Archived organization reached its purge date.',
                    'before'       => ['status' => 'archived', 'archived_at' => AdminOrganizations::iso($company->archived_at), 'purge_at' => AdminOrganizations::iso($company->purge_at)],
                    'after'        => ['status' => 'purged'],
                    'meta'         => ['backup' => $backup, 'rows_deleted' => $result['total'] ?? null, 'scheduled' => true],
                ]);

                $this->info("Deleted {$label}" . ($backup ? " (backup: {$backup})." : '.'));
                $purged++;
            } catch (\Throwable $e) {
                Log::error('[PurgeArchivedOrganizations] Failed', ['company' => $company->uuid, 'error' => $e->getMessage()]);
                $this->error("Could not delete {$label}: {$e->getMessage()}");
            }
        }

        $this->info("Warned {$warned}, deleted {$purged} archived organization(s).");

        return Command::SUCCESS;
    }

    /**
     * Archived organizations whose purge is within the warning window and not yet warned.
     */
    protected function dueForWarning(Carbon $now)
    {
        return Company::query()
            ->where('status', 'archived')
            ->whereNotNull('purge_at')
            ->where('purge_at', '>', $now)
            ->where('purge_at', '<=', $now->copy()->addDays(AdminOrganizations::PURGE_WARNING_DAYS))
            ->get()
            ->filter(fn (Company $company) => blank($company->getOption(static::WARNED_OPTION)) && $company->getOption(static::EMAIL_OWNER_OPTION) === true);
    }

    protected function dueForPurge(Carbon $now)
    {
        return Company::query()
            ->where('status', 'archived')
            ->whereNotNull('purge_at')
            ->where('purge_at', '<=', $now)
            ->get();
    }

    protected function warnOwner(Company $company): void
    {
        $owner = $company->owner()->first();

        AdminNotices::send(
            $owner,
            'organization_purge_warning',
            'Your organization ' . $company->name . ' will be deleted in ' . AdminOrganizations::PURGE_WARNING_DAYS . ' days',
            [
                'Your organization ' . $company->name . ' was archived on ' . AdminOrganizations::date($company->archived_at)?->toFormattedDateString() . '.',
                'Its data will be permanently deleted on ' . AdminOrganizations::date($company->purge_at)?->toFormattedDateString() . '.',
                'Contact the platform administrator before then if it should be restored.',
            ]
        );

        $company->updateOption(static::WARNED_OPTION, Carbon::now()->toIso8601String());
    }

    /**
     * A SQL dump of the organization on the backups disk. Returns where it was stored.
     */
    protected function backupCompany(Company $company): ?string
    {
        $disk      = (string) ($this->option('disk') ?: config('filesystems.default'));
        $localPath = SqlDumper::createCompanyDump($company);
        $remote    = 'backups/companies/' . $company->uuid . '/' . basename($localPath);

        Storage::disk($disk)->put($remote, file_get_contents($localPath));
        @unlink($localPath);

        return $disk . ':' . $remote;
    }

    /**
     * @return array{tables: array<string, int>, total: int}
     */
    protected function purgeCompany(Company $company): array
    {
        return (new DataPurger())->purgeCompany($company->uuid, deleteCompanyRow: true);
    }
}
