<?php

namespace Fleetbase\Console\Commands;

use Fleetbase\Models\AdminImpersonation;
use Fleetbase\Models\User;
use Fleetbase\Support\AdminAudit;
use Fleetbase\Support\AdminImpersonations;
use Fleetbase\Support\AdminUsers;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Closes system admin access that has run out: admin grants past their `expires_at` are revoked
 * (the user gets back their previous type) and impersonations past their expiry are closed.
 * Each is written to the admin audit log.
 */
class ExpireAdminAccess extends Command
{
    protected $signature = 'admin:expire-access';

    protected $description = 'Revoke expired system admin grants and close expired impersonations.';

    public function handle(): int
    {
        $revoked = 0;
        $now     = Carbon::now();

        foreach (User::query()->where('type', 'admin')->get() as $user) {
            $expiresAt = $user->getMeta(AdminUsers::META_EXPIRES_AT);
            $expiresAt = $expiresAt ? \Fleetbase\Support\AdminOrganizations::date($expiresAt) : null;
            if (!$expiresAt || $expiresAt->isAfter($now)) {
                continue;
            }

            // Never leave the platform without an admin.
            if (AdminUsers::adminCount() <= 1) {
                $this->warn("Kept {$user->email}: the only system admin.");
                continue;
            }

            [$before, $after] = AdminUsers::revokeAdmin($user);
            AdminAudit::record('user.admin_expired', [
                'subject' => $user,
                'reason'  => 'The admin grant expired.',
                'before'  => $before,
                'after'   => $after,
            ]);
            $revoked++;
        }

        $closed = 0;
        $model  = new AdminImpersonation();
        if (Schema::connection($model->getConnectionName())->hasTable($model->getTable())) {
            $closed = AdminImpersonations::closeExpired();
        }

        $this->info("Revoked {$revoked} expired admin grant(s), closed {$closed} expired impersonation(s).");

        return Command::SUCCESS;
    }
}
