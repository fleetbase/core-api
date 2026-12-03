<?php

namespace Fleetbase\Models;

use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A named set of console tabs (canvas shell, phase 4), such as "Morning dispatch". Each user
 * has their own workspaces in each organization they belong to; exactly one is the default
 * and one is active.
 *
 * @property string                                                          $uuid
 * @property string|null                                                     $public_id
 * @property string                                                          $company_uuid
 * @property string                                                          $user_uuid
 * @property string                                                          $name
 * @property bool                                                            $is_default
 * @property bool                                                            $is_active
 * @property string|null                                                     $active_tab_id
 * @property int                                                             $sort
 * @property array|null                                                      $meta
 * @property \Illuminate\Support\Carbon|null                                 $last_active_at
 * @property \Illuminate\Database\Eloquent\Collection<int, UserWorkspaceTab> $tabs
 * @property \Illuminate\Support\Carbon|null                                 $created_at
 * @property \Illuminate\Support\Carbon|null                                 $updated_at
 */
class UserWorkspace extends Model
{
    use HasUuid;
    use HasPublicId;

    protected $table = 'user_workspaces';

    protected $publicIdType = 'workspace';

    protected $fillable = ['company_uuid', 'user_uuid', 'name', 'is_default', 'is_active', 'active_tab_id', 'sort', 'meta', 'last_active_at'];

    protected $casts = [
        'is_default'     => 'boolean',
        'is_active'      => 'boolean',
        'sort'           => 'integer',
        'meta'           => 'array',
        'last_active_at' => 'datetime',
    ];

    /**
     * The workspace's tabs, in taskbar order.
     */
    public function tabs(): HasMany
    {
        return $this->hasMany(UserWorkspaceTab::class, 'workspace_uuid', 'uuid')->orderBy('sort')->orderBy('id');
    }

    /**
     * One user's workspaces in one organization.
     */
    public function scopeOwnedBy(Builder $query, string $userUuid, string $companyUuid): Builder
    {
        return $query->where('user_uuid', $userUuid)->where('company_uuid', $companyUuid);
    }

    /**
     * The order the workspace switcher shows them in.
     */
    public function scopeInSwitcherOrder(Builder $query): Builder
    {
        return $query->orderBy('sort')->orderBy('id');
    }

    /**
     * The shape the console's workspace service reads, tabs included.
     *
     * @return array<string, mixed>
     */
    public function toClientArray(): array
    {
        return [
            'id'             => $this->uuid,
            'uuid'           => $this->uuid,
            'public_id'      => $this->public_id,
            'name'           => $this->name,
            'is_default'     => (bool) $this->is_default,
            'is_active'      => (bool) $this->is_active,
            'active_tab_id'  => $this->active_tab_id,
            'sort'           => (int) $this->sort,
            'meta'           => $this->meta ?? (object) [],
            'last_active_at' => $this->last_active_at,
            'created_at'     => $this->created_at,
            'updated_at'     => $this->updated_at,
            'tabs'           => $this->tabs->map(fn (UserWorkspaceTab $tab) => $tab->toClientArray())->values()->all(),
        ];
    }
}
