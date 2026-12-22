<?php

namespace Fleetbase\Models;

use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * One tab in a console workspace: where it points (URL, route, models, query), how it looks
 * in the taskbar (title, module, colour, pinned) and what it was showing (the parked panel
 * stack and scroll positions). The client replaces a workspace's tabs as a whole list, so
 * tabs have no soft deletes.
 *
 * @property string                          $uuid
 * @property string                          $workspace_uuid
 * @property string                          $client_id      the id the console gave the tab, kept as sent
 * @property string                          $url
 * @property string|null                     $route
 * @property array|null                      $models
 * @property array|null                      $query
 * @property string|null                     $title
 * @property string|null                     $module
 * @property string|null                     $color
 * @property mixed                           $badge
 * @property array|null                      $status
 * @property bool                            $pinned
 * @property array|null                      $parked
 * @property array|null                      $scroll
 * @property int                             $sort
 * @property \Illuminate\Support\Carbon|null $last_active_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 */
class UserWorkspaceTab extends EloquentModel
{
    protected $table = 'user_workspace_tabs';

    protected $fillable = ['uuid', 'workspace_uuid', 'client_id', 'url', 'route', 'models', 'query', 'title', 'module', 'color', 'badge', 'status', 'pinned', 'parked', 'scroll', 'split', 'window', 'sort', 'last_active_at'];

    protected $casts = [
        'models'         => 'array',
        'query'          => 'array',
        'badge'          => 'json',
        'status'         => 'array',
        'pinned'         => 'boolean',
        'parked'         => 'array',
        'scroll'         => 'array',
        'split'          => 'array',
        'window'         => 'array',
        'sort'           => 'integer',
        'last_active_at' => 'datetime',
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

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(UserWorkspace::class, 'workspace_uuid', 'uuid');
    }

    /**
     * The shape the console's workspace service reads.
     *
     * @return array<string, mixed>
     */
    public function toClientArray(): array
    {
        return [
            'id'             => $this->client_id,
            'uuid'           => $this->uuid,
            'workspace_id'   => $this->workspace_uuid,
            'url'            => $this->url,
            'route'          => $this->route,
            'models'         => $this->models ?? [],
            'query'          => $this->query ?? (object) [],
            'title'          => $this->title,
            'module'         => $this->module,
            'color'          => $this->color,
            'badge'          => $this->badge,
            'status'         => $this->status,
            'pinned'         => (bool) $this->pinned,
            'parked'         => $this->parked ?? [],
            'scroll'         => $this->scroll ?? (object) [],
            'split'          => $this->split,
            'window'         => $this->window,
            'sort'           => (int) $this->sort,
            'last_active_at' => $this->last_active_at,
            'created_at'     => $this->created_at,
            'updated_at'     => $this->updated_at,
        ];
    }
}
