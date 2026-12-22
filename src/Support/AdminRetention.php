<?php

namespace Fleetbase\Support;

use Fleetbase\Models\Setting;

/**
 * How long logs and other records are kept (Admin → Data retention).
 *
 * Each row is a key with a default and bounds; an admin's choice is stored in the
 * `system.retention` setting as `<key>_days` (so `system.retention.audit_log_days`). Purges
 * read {@see days()}. Extensions add rows from a service provider:
 *
 *     AdminRetention::register('fleetops_tracking', [
 *         'title'       => 'Driver location history',
 *         'description' => 'Positions recorded while drivers are online.',
 *         'default'     => 90,
 *         'min'         => 7,
 *         'max'         => 3650,
 *         'source'      => 'fleetops',
 *     ]);
 *
 *     $days = AdminRetention::days('fleetops_tracking');
 */
class AdminRetention
{
    public const SETTING_KEY = 'system.retention';

    public const MAX_DAYS = 3650;

    /**
     * @var array<string, array{title: string, description: string, default: int, min: int, max: int, source: string}>
     */
    protected static array $registered = [];

    /**
     * The rows core ships. Defaults are what the purges used before the rows existed.
     *
     * @return array<string, array{title: string, description: string, default: int, min: int, max: int, source: string}>
     */
    public static function coreRows(): array
    {
        return [
            'audit_log' => [
                'title'       => 'Admin audit log',
                'description' => 'Changes made by system admins. Purged daily.',
                'default'     => 365,
                'min'         => 30,
                'max'         => static::MAX_DAYS,
                'source'      => 'core',
            ],
            'activity' => [
                'title'       => 'Activity log',
                'description' => 'Sign-ins, security events and changes recorded for organizations and users. Purged twice a day.',
                'default'     => 2,
                'min'         => 1,
                'max'         => static::MAX_DAYS,
                'source'      => 'core',
            ],
            'api_request_logs' => [
                'title'       => 'API request logs',
                'description' => 'Requests made with API keys (Developers → Logs). Purged twice a day.',
                'default'     => 2,
                'min'         => 1,
                'max'         => static::MAX_DAYS,
                'source'      => 'core',
            ],
            'api_events' => [
                'title'       => 'API events',
                'description' => 'Events raised for webhooks (Developers → Events). Purged twice a day.',
                'default'     => 2,
                'min'         => 1,
                'max'         => static::MAX_DAYS,
                'source'      => 'core',
            ],
            'webhook_request_logs' => [
                'title'       => 'Webhook delivery logs',
                'description' => 'Deliveries to webhook endpoints and their responses. Purged twice a day.',
                'default'     => 2,
                'min'         => 1,
                'max'         => static::MAX_DAYS,
                'source'      => 'core',
            ],
            'schedule_monitor_logs' => [
                'title'       => 'Scheduled task logs',
                'description' => 'Each run of a scheduled task. Purged twice a day.',
                'default'     => 1,
                'min'         => 1,
                'max'         => static::MAX_DAYS,
                'source'      => 'core',
            ],
            'archived_organizations' => [
                'title'       => 'Archived organizations',
                'description' => 'Days between archiving an organization and deleting its data.',
                'default'     => 30,
                'min'         => 7,
                'max'         => 365,
                'source'      => 'core',
            ],
        ];
    }

    /**
     * Add or replace a row. `title` and `default` are required; `min` defaults to 1, `max` to
     * 3650 and `source` to 'extension'.
     */
    public static function register(string $key, array $row): void
    {
        $min = max(1, (int) ($row['min'] ?? 1));
        $max = max($min, (int) ($row['max'] ?? static::MAX_DAYS));

        static::$registered[$key] = [
            'title'       => (string) ($row['title'] ?? $key),
            'description' => (string) ($row['description'] ?? ''),
            'default'     => min($max, max($min, (int) ($row['default'] ?? $min))),
            'min'         => $min,
            'max'         => $max,
            'source'      => (string) ($row['source'] ?? 'extension'),
        ];
    }

    /**
     * Drop every extension registration (tests).
     */
    public static function flush(): void
    {
        static::$registered = [];
    }

    /**
     * Every row's definition, core rows first.
     *
     * @return array<string, array{title: string, description: string, default: int, min: int, max: int, source: string}>
     */
    public static function definitions(): array
    {
        return array_merge(static::coreRows(), static::$registered);
    }

    public static function has(string $key): bool
    {
        return array_key_exists($key, static::definitions());
    }

    /**
     * The rows as the console reads them, with the days in force.
     *
     * @return array<int, array{key: string, title: string, description: string, days: int, default: int, min: int, max: int, source: string}>
     */
    public static function rows(): array
    {
        $stored = static::stored();
        $rows   = [];

        foreach (static::definitions() as $key => $definition) {
            $rows[] = array_merge(['key' => $key], [
                'title'       => $definition['title'],
                'description' => $definition['description'],
                'days'        => static::resolveDays($definition, $stored[$key . '_days'] ?? null),
                'default'     => $definition['default'],
                'min'         => $definition['min'],
                'max'         => $definition['max'],
                'source'      => $definition['source'],
            ]);
        }

        return $rows;
    }

    /**
     * The days in force for a row; the row's default when unset or out of bounds. An unknown
     * key answers $fallback (or 30 without one).
     */
    public static function days(string $key, ?int $fallback = null): int
    {
        $definition = static::definitions()[$key] ?? null;
        if ($definition === null) {
            return $fallback ?? 30;
        }

        return static::resolveDays($definition, static::stored()[$key . '_days'] ?? null);
    }

    /**
     * What is wrong with a set of new days, as messages; empty when every key is a known row
     * and every value is a whole number within its bounds.
     *
     * @return array<int, string>
     */
    public static function validate(array $days): array
    {
        $definitions = static::definitions();
        $errors      = [];

        foreach ($days as $key => $value) {
            $definition = $definitions[$key] ?? null;
            if ($definition === null) {
                $errors[] = 'Unknown retention setting: ' . $key . '.';
                continue;
            }

            if (filter_var($value, FILTER_VALIDATE_INT) === false) {
                $errors[] = $definition['title'] . ' must be a whole number of days.';
                continue;
            }

            $value = (int) $value;
            if ($value < $definition['min'] || $value > $definition['max']) {
                $errors[] = sprintf('%s must be between %d and %d days.', $definition['title'], $definition['min'], $definition['max']);
            }
        }

        return $errors;
    }

    /**
     * Save new days for some rows, `['audit_log' => 400]`. Every key must be a known row and
     * every value within its bounds ({@see validate()}), or nothing is saved.
     *
     * @return array{before: array<string, int>, after: array<string, int>}
     *
     * @throws \InvalidArgumentException
     */
    public static function update(array $days): array
    {
        if ($errors = static::validate($days)) {
            throw new \InvalidArgumentException(implode(' ', $errors));
        }

        $definitions = static::definitions();
        $stored      = static::stored();
        $before      = [];
        $after       = [];
        foreach ($days as $key => $value) {
            $before[$key]           = static::resolveDays($definitions[$key], $stored[$key . '_days'] ?? null);
            $after[$key]            = (int) $value;
            $stored[$key . '_days'] = (int) $value;
        }

        Setting::configureSystem('retention', $stored);

        return ['before' => $before, 'after' => $after];
    }

    /**
     * The stored choices, `{ "<key>_days": n }`.
     *
     * @return array<string, mixed>
     */
    public static function stored(): array
    {
        try {
            $value = Setting::lookup(static::SETTING_KEY, []);
        } catch (\Throwable $e) {
            return [];
        }

        return is_array($value) ? $value : [];
    }

    protected static function resolveDays(array $definition, mixed $value): int
    {
        if ($value === null || filter_var($value, FILTER_VALIDATE_INT) === false) {
            return $definition['default'];
        }

        $value = (int) $value;

        return ($value < $definition['min'] || $value > $definition['max']) ? $definition['default'] : $value;
    }
}
