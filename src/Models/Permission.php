<?php

namespace Fleetbase\Models;

use Fleetbase\Support\PermissionIndex;
use Fleetbase\Traits\Filterable;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasApiModelCache;
use Fleetbase\Traits\HasUuid;
use Fleetbase\Traits\Searchable;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Permission as BasePermission;

class Permission extends BasePermission
{
    use HasUuid;
    use HasApiModelBehavior;
    use HasApiModelCache;
    use Searchable;
    use Filterable;

    /**
     * The database connection to use.
     *
     * @var string
     */
    protected $connection = 'mysql';

    /**
     * The primary key for the model.
     *
     * @var string
     */
    protected $primaryKey = 'id';

    /**
     * The primary key type.
     *
     * @var string
     */
    public $keyType = 'string';

    /**
     * The column to use for generating uuid.
     *
     * @var string
     */
    public $uuidColumn = 'id';

    /**
     * Indicates if the IDs are auto-incrementing.
     *
     * @var bool
     */
    public $incrementing = false;

    /**
     * The attributes that can be queried.
     *
     * @var array
     */
    protected $searchableColumns = ['name'];

    /** @method withTrashed ghost scope for non soft deletes */
    /**
     * Writes retire the worker copies PermissionIndex answers authorization checks from.
     */
    protected static function booted(): void
    {
        static::saved(fn ($permission) => PermissionIndex::bumpVersion($permission->getConnectionName()));
        static::deleted(fn ($permission) => PermissionIndex::bumpVersion($permission->getConnectionName()));
    }

    public function scopeWithTrashed($query)
    {
        return $query;
    }

    /**
     * Finds permissions by their names.
     *
     * This method takes an array of permission names and returns a collection of
     * permission models that match any of the given names.
     *
     * @param array $names The permission names to search for
     *
     * @return Collection A collection of permission models
     */
    public static function findByNames(array $names = []): Collection
    {
        // Answered from the worker's copy of the table (exact names, as `name = ?` matched)
        return PermissionIndex::findByNames($names);
    }
}
