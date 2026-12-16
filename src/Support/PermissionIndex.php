<?php

namespace Fleetbase\Support;

use Fleetbase\Models\Directive;
use Fleetbase\Models\Permission;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The permissions table, held in worker memory for the request authorization checks.
 *
 * Every guarded request asks whether its resource is guarded at all (a
 * `name LIKE '% resource'` scan) and which permissions it requires (a lookup
 * by name), audit B-2. Permissions change only when they are created or
 * removed (`fleetbase:create-permissions`, IAM), so the rows are read once per
 * worker and answered from memory. Each request checks a version kept in the
 * cache (one round trip), which every write to the table advances, so a worker
 * never answers from rows older than the last write; the memory copy is also
 * dropped after MAX_AGE seconds, which bounds staleness if the cache is down.
 *
 * Name matching follows MySQL: case-insensitive, and the guarded check keeps
 * the LIKE semantics of the query it replaces.
 */
class PermissionIndex
{
    public const VERSION_KEY = 'fleetbase:permissions_version';

    /**
     * Seconds a worker keeps the rows without seeing a version change.
     */
    public const MAX_AGE = 600;

    /**
     * @var array<string, array[]>|null raw rows grouped by lowercased name
     */
    protected static ?array $rows = null;

    /**
     * @var array<string, bool> guarded answers by resource
     */
    protected static array $guarded = [];

    /**
     * @var array<string, Directive[]>|null directives with their subjects, by permission id
     */
    protected static ?array $directives = null;

    protected static ?int $version = null;

    protected static int $loadedAt = 0;

    /**
     * Whether any permission name ends with " {resource}", as `name LIKE '% {resource}'` matched.
     */
    public static function isResourceGuarded(string $resource): bool
    {
        $rows = static::rows();
        if (array_key_exists($resource, static::$guarded)) {
            return static::$guarded[$resource];
        }

        $pattern = static::likePattern('% ' . $resource);
        $guarded = false;
        foreach ($rows as $group) {
            if (preg_match($pattern, (string) $group[0]['name'])) {
                $guarded = true;
                break;
            }
        }

        if (count(static::$guarded) >= 1000) {
            static::$guarded = [];
        }

        return static::$guarded[$resource] = $guarded;
    }

    /**
     * The permissions with exactly these names (case-insensitive, as MySQL compares them).
     *
     * @param string[] $names
     */
    public static function findByNames(array $names): Collection
    {
        $rows  = static::rows();
        $found = [];
        foreach ($names as $name) {
            foreach ($rows[mb_strtolower((string) $name)] ?? [] as $row) {
                $found[$row['id']] = $row;
            }
        }

        return Permission::hydrate(array_values($found));
    }

    /**
     * The directives attached to these permissions, with their subject (role or policy) loaded.
     *
     * The directives table is small and changes with IAM edits only; Directive,
     * Role and Policy writes advance the same version as permission writes.
     * Callers only read the models (rules, subject id).
     *
     * @param array<int, string> $permissionIds
     */
    public static function directivesFor(array $permissionIds): Collection
    {
        static::rows();
        if (static::$directives === null) {
            $directives = [];
            foreach (Directive::with(['subject'])->get() as $directive) {
                $directives[$directive->permission_uuid][] = $directive;
            }
            static::$directives = $directives;
        }

        $found = [];
        foreach (array_unique($permissionIds) as $permissionId) {
            array_push($found, ...(static::$directives[$permissionId] ?? []));
        }

        return new Collection($found);
    }

    /**
     * Retire every worker's copy once the current write commits.
     */
    public static function bumpVersion(?string $connection = null): void
    {
        $bump = function () {
            static::$rows       = null;
            static::$directives = null;

            try {
                if (Cache::increment(static::VERSION_KEY) === false) {
                    Cache::add(static::VERSION_KEY, 1) || Cache::increment(static::VERSION_KEY);
                }
            } catch (\Throwable $e) {
                Log::warning('Failed to advance the permissions version', ['error' => $e->getMessage()]);
            }
        };

        try {
            // Runs at once outside a transaction
            DB::connection($connection)->afterCommit($bump);
        } catch (\Throwable $e) {
            $bump();
        }
    }

    /**
     * Forget the worker's copy (tests).
     */
    public static function flush(): void
    {
        static::$rows       = null;
        static::$directives = null;
        static::$guarded    = [];
        static::$version    = null;
    }

    /**
     * @return array<string, array>
     */
    protected static function rows(): array
    {
        try {
            $version = (int) Cache::get(static::VERSION_KEY, 0);
        } catch (\Throwable $e) {
            $version = null;
        }

        // Without the cache (version null) the copy is kept for MAX_AGE alone
        $fresh = static::$rows !== null
            && $version === static::$version
            && (time() - static::$loadedAt) < static::MAX_AGE;

        if (!$fresh) {
            $rows = [];
            foreach ((new Permission())->newQuery()->toBase()->get() as $row) {
                $row = (array) $row;

                $rows[mb_strtolower((string) $row['name'])][] = $row;
            }

            static::$rows       = $rows;
            static::$directives = null;
            static::$guarded    = [];
            static::$version    = $version;
            static::$loadedAt   = time();
        }

        return static::$rows;
    }

    /**
     * Turn a SQL LIKE pattern into an equivalent case-insensitive regex.
     */
    protected static function likePattern(string $like): string
    {
        $regex  = '';
        $length = strlen($like);
        for ($i = 0; $i < $length; $i++) {
            $char = $like[$i];
            if ($char === '\\' && $i + 1 < $length) {
                $regex .= preg_quote($like[++$i], '/');
            } elseif ($char === '%') {
                $regex .= '.*';
            } elseif ($char === '_') {
                $regex .= '.';
            } else {
                $regex .= preg_quote($char, '/');
            }
        }

        return '/^' . $regex . '$/isu';
    }
}
