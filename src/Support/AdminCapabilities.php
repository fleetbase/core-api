<?php

namespace Fleetbase\Support;

/**
 * What the system admin console can do on this install (GET int/v1/admin/capabilities).
 *
 * The console disables an action whose key is missing. Core registers the keys of the
 * features it ships; extensions and later core features add theirs from a service provider:
 *
 *     AdminCapabilities::register('org_moderation');
 *     AdminCapabilities::register(['health', 'jobs']);
 *     AdminCapabilities::register('backup_restore', fn () => config('database-backups.restore_enabled'));
 *
 * A capability is either `true` or a callable resolved on each request (a falsy result leaves
 * the key out).
 */
class AdminCapabilities
{
    /**
     * Keys this package ships (PR A: foundation).
     */
    public const CORE = ['audit_log', 'confirm', 'security_policy', 'retention'];

    /**
     * @var array<string, bool|callable>
     */
    protected static array $registered = [];

    /**
     * @param string|array<int, string> $keys
     */
    public static function register(string|array $keys, bool|callable $enabled = true): void
    {
        foreach ((array) $keys as $key) {
            static::$registered[$key] = $enabled;
        }
    }

    public static function forget(string $key): void
    {
        unset(static::$registered[$key]);
    }

    /**
     * Drop every registration (tests).
     */
    public static function flush(): void
    {
        static::$registered = [];
    }

    /**
     * The enabled capabilities, `{ "<key>": true }`.
     *
     * @return array<string, bool>
     */
    public static function all(): array
    {
        $capabilities = array_fill_keys(static::CORE, true);

        foreach (static::$registered as $key => $enabled) {
            if (is_callable($enabled)) {
                try {
                    $enabled = (bool) $enabled();
                } catch (\Throwable $e) {
                    $enabled = false;
                }
            }

            if ($enabled) {
                $capabilities[$key] = true;
            } else {
                unset($capabilities[$key]);
            }
        }

        ksort($capabilities);

        return $capabilities;
    }

    public static function has(string $key): bool
    {
        return isset(static::all()[$key]);
    }
}
