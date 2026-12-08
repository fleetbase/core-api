<?php

namespace Fleetbase\Console\Commands;

use Fleetbase\Support\UpdateChecker;
use Illuminate\Console\Command;

class CheckForUpdates extends Command
{
    protected $signature   = 'updates:check';
    protected $description = 'Check whether a newer Fleetbase release is available';

    public function handle()
    {
        $status = UpdateChecker::status(true);

        if (!$status['enabled']) {
            $this->info('Update checks are disabled (UPDATE_CHECK_ENABLED=false).');

            return;
        }

        if (!$status['checked']) {
            $this->error('The release manifest could not be read, check logs for details...');

            return;
        }

        if ($status['current'] === null) {
            $this->info("The latest Fleetbase release is {$status['latest']}. The running version is unknown; set FLEETBASE_VERSION to compare.");

            return;
        }

        if ($status['level'] === 'none') {
            $this->info("Fleetbase {$status['current']} is up to date.");

            return;
        }

        $this->info("Fleetbase {$status['latest']} is available (running {$status['current']}).");

        if ($status['unsupported']) {
            $this->error("Fleetbase {$status['current']} is no longer supported; {$status['minimum_supported']} is the oldest supported release.");
        }

        foreach ($status['security_advisories'] as $advisory) {
            $this->error(trim("Security fix in {$advisory['fixed_in']}: {$advisory['summary']}"));
        }
    }
}
