<?php

namespace Fleetbase\Support;

use Illuminate\Support\Facades\Schema;

/**
 * Table column lists, remembered per process.
 *
 * `Schema::hasColumn()` asks information_schema on every call, and the API
 * model pipeline asks it on every list, show, update and delete (tenant scope,
 * public id, sort keywords): audit B-9. A table's columns change only with a
 * migration, which a deploy follows with a worker reload, so the list is read
 * once per connection and table and kept for TTL seconds (a bound for a
 * migration run against live workers). Matching is case-insensitive, as
 * hasColumn() matches.
 */
class SchemaColumns
{
    /**
     * Seconds a column list is kept.
     */
    public const TTL = 600;

    /**
     * @var array<string, array{columns: array<string, true>, at: int}>
     */
    protected static array $tables = [];

    /**
     * Whether the table has the column, on the given connection (default connection when null).
     */
    public static function has(?string $connection, string $table, string $column): bool
    {
        $connection = $connection ?? config('database.default');
        $key        = $connection . '|' . $table;
        $entry      = static::$tables[$key] ?? null;

        if ($entry === null || (time() - $entry['at']) >= static::TTL) {
            $columns = array_map('strtolower', Schema::connection($connection)->getColumnListing($table));

            // An empty list is a missing table (or no connection yet): ask again next time
            if ($columns === []) {
                return false;
            }

            $entry = static::$tables[$key] = ['columns' => array_fill_keys($columns, true), 'at' => time()];
        }

        return isset($entry['columns'][strtolower($column)]);
    }

    /**
     * Forget every remembered list (tests, or after running migrations in process).
     */
    public static function flush(): void
    {
        static::$tables = [];
    }
}
