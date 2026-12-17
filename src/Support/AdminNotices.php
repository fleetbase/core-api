<?php

namespace Fleetbase\Support;

use Fleetbase\Models\User;
use Fleetbase\Notifications\AdminActionNotice;
use Illuminate\Support\Facades\Log;

/**
 * Emails a system admin's moderation actions send (the owner of a suspended organization,
 * a user whose 2FA was reset, the other admins when one is granted, ...).
 *
 * A failure to send is logged and reported as `false`; it never undoes the action.
 */
class AdminNotices
{
    /**
     * @param array<int, string> $lines
     */
    public static function send(?User $to, string $kind, string $subject, array $lines = [], ?string $actionText = null, ?string $actionUrl = null): bool
    {
        if (!$to instanceof User || blank($to->email)) {
            return false;
        }

        try {
            $to->notify(new AdminActionNotice($kind, $subject, $lines, $actionText, $actionUrl));

            return true;
        } catch (\Throwable $e) {
            try {
                Log::warning('Admin notice could not be sent.', ['kind' => $kind, 'user' => $to->uuid, 'error' => $e->getMessage()]);
            } catch (\Throwable $ignored) {
            }

            return false;
        }
    }

    /**
     * The console URL, or null when it cannot be built (no app config).
     */
    public static function consoleUrl(string $path = ''): ?string
    {
        try {
            return Utils::consoleUrl($path);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
