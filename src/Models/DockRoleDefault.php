<?php

namespace Fleetbase\Models;

use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Support\Str;

/**
 * The console dock's defaults for one role in one organization (canvas shell, decision 8):
 * the item order an admin set, and the items locked in their slot.
 *
 * @property string                          $uuid
 * @property string                          $company_uuid
 * @property string                          $role_uuid
 * @property array|null                      $order
 * @property array|null                      $locked
 * @property string|null                     $updated_by_uuid
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class DockRoleDefault extends EloquentModel
{
    protected $table = 'dock_role_defaults';

    protected $fillable = ['company_uuid', 'role_uuid', 'order', 'locked', 'updated_by_uuid'];

    protected $casts = [
        'order'  => 'array',
        'locked' => 'array',
    ];

    /**
     * A uuid of its own unless one was given (HasUuid needs soft deletes, which this table has none of).
     */
    protected static function booted(): void
    {
        static::creating(fn (self $model) => $model->uuid ??= (string) Str::uuid());
    }

    public function getConnectionName()
    {
        return $this->connection ?: config('fleetbase.connection.db', 'mysql');
    }

    /**
     * The shape the console's dock service reads.
     *
     * @return array{order: array<int, string>, locked: array<int, string>, updated_at: \Illuminate\Support\Carbon|null}
     */
    public function toDockArray(): array
    {
        return [
            'order'      => array_values($this->order ?? []),
            'locked'     => array_values($this->locked ?? []),
            'updated_at' => $this->updated_at,
        ];
    }
}
