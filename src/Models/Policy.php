<?php

namespace Fleetbase\Models;

use Fleetbase\Contracts\Policy as PolicyContract;
use Fleetbase\Support\PermissionIndex;
use Fleetbase\Traits\Filterable;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasUuid;
use Fleetbase\Traits\Searchable;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Permission\Traits\HasPermissions;

class Policy extends Model implements PolicyContract
{
    use HasUuid;
    use HasApiModelBehavior;
    use HasPermissions;
    use SoftDeletes;
    use Searchable;
    use Filterable;

    /** @__construct */
    public function __construct(array $attributes = [])
    {
        $attributes['guard_name'] = $attributes['guard_name'] ?? config('auth.defaults.guard', 'sanctum');

        parent::__construct($attributes);
    }

    /**
     * The database connection to use.
     *
     * @var string
     */
    protected $connection = 'mysql';

    /**
     * Writes retire the worker copies PermissionIndex answers authorization checks from.
     */
    protected static function booted(): void
    {
        foreach (['saved', 'deleted', 'restored'] as $event) {
            if (method_exists(static::class, $event)) {
                static::$event(fn ($model) => PermissionIndex::bumpVersion($model->getConnectionName()));
            }
        }
    }

    /**
     * The primary key for the model.
     *
     * @var string
     */
    protected $primaryKey = 'id';

    /**
     * The default guard for this model.
     *
     * @var string
     */
    public $guard_name = 'sanctum';

    /**
     * The column to use for generating uuid.
     *
     * @var string
     */
    public $uuidColumn = 'id';

    /**
     * The database table used by the model.
     *
     * @var string
     */
    protected $table = 'policies';

    /**
     * The attributes that can be queried.
     *
     * @var array
     */
    protected $searchableColumns = ['name'];

    /**
     * The attributes that are mass assignable.
     *
     * @var array
     */
    protected $fillable = ['company_uuid', 'name', 'guard_name', 'service', 'description'];

    /**
     * The guarded attributes.
     *
     * @var array
     */
    protected $guarded = ['id'];

    /**
     * The relationships that will always be appended.
     *
     * @var array
     */
    protected $with = ['permissions'];

    /**
     * Dynamic attributes that are appended to object.
     *
     * @var array
     */
    protected $appends = ['type', 'is_mutable', 'is_deletable'];

    /**
     * Cannot set permissions to Role model directly.
     *
     * @return void
     */
    public function setPermissionsAttribute()
    {
        unset($this->attributes['permissions']);
    }

    /**
     * Check if the company_uuid attribute is set.
     *
     * @return bool
     */
    public function getIsMutableAttribute()
    {
        return isset($this->company_uuid);
    }

    /**
     * Check if the company_uuid attribute is set.
     *
     * @return bool
     */
    public function getIsDeletableAttribute()
    {
        return isset($this->company_uuid);
    }

    /**
     * Get the type of attribute based on the company_uuid.
     *
     * @return string
     */
    public function getTypeAttribute()
    {
        return empty($this->company_uuid) ? 'FLB Managed' : 'Organization Managed';
    }

    /**
     * Default guard should be `sanctum`.
     *
     * @return void
     */
    public function setGuardNameAttribute($value = null)
    {
        $this->attributes['guard_name'] = 'sanctum';
    }

    /**
     * Find a policy by its name and guard name.
     *
     * @param string|null $guardName
     *
     * @return \Fleebase\Models\Policy|null
     */
    public static function findByName(string $name, $guardName): ?self
    {
        $guardName = static::getNormalizedGuardName($guardName);

        return static::where(['name' => $name, 'guard_name' => $guardName])->first();
    }

    /**
     * Find a policy by its id and guard name.
     *
     * @param string|null $guardName
     *
     * @return \Fleebase\Models\Policy|null
     */
    public static function findByIdentifier(string $id, $guardName): ?self
    {
        $guardName = static::getNormalizedGuardName($guardName);

        return static::where(['id' => $id, 'guard_name' => $guardName])->first();
    }

    /**
     * Find or create a policy by its name and guard name.
     *
     * @param string|null $guardName
     *
     * @return \Fleebase\Policy
     */
    public static function findOrCreate(string $name, $guardName): self
    {
        $guardName = static::getNormalizedGuardName($guardName);
        $policy    = static::findByName($name, $guardName);
        if (!$policy) {
            $policy = static::create(['name' => $name, 'guard_name' => $guardName]);
        }

        return $policy;
    }

    /**
     * Policy records are stored under the API guard enforced by the mutator.
     */
    protected static function getNormalizedGuardName($guardName): string
    {
        return 'sanctum';
    }
}
