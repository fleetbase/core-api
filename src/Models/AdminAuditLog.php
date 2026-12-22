<?php

namespace Fleetbase\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * One change a system admin made. Written through Fleetbase\Support\AdminAudit::record and
 * never updated afterwards.
 *
 * @property string                          $uuid
 * @property string                          $public_id
 * @property string|null                     $admin_uuid
 * @property string|null                     $admin_name
 * @property string                          $action
 * @property string                          $group
 * @property string|null                     $subject_type
 * @property string|null                     $subject_uuid
 * @property string|null                     $subject_name
 * @property string|null                     $company_uuid
 * @property string|null                     $reason
 * @property string|null                     $note
 * @property array|null                      $before
 * @property array|null                      $after
 * @property array|null                      $meta
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class AdminAuditLog extends EloquentModel
{
    public const UPDATED_AT = null;

    public const PUBLIC_ID_PREFIX = 'audit';

    protected $table = 'admin_audit_logs';

    protected $primaryKey = 'uuid';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'uuid',
        'public_id',
        'admin_uuid',
        'admin_name',
        'action',
        'group',
        'subject_type',
        'subject_uuid',
        'subject_name',
        'company_uuid',
        'reason',
        'note',
        'before',
        'after',
        'meta',
        'created_at',
    ];

    protected $casts = [
        'before'     => 'array',
        'after'      => 'array',
        'meta'       => 'array',
        'created_at' => 'datetime',
    ];

    public function getConnectionName()
    {
        return $this->connection ?: config('fleetbase.connection.db', 'mysql');
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function (AdminAuditLog $log) {
            if (blank($log->uuid)) {
                $log->uuid = (string) Str::uuid();
            }

            if (blank($log->public_id)) {
                $log->public_id = static::newPublicId();
            }
        });

        // Append-only: an entry cannot be changed once written.
        static::updating(fn () => false);
    }

    /**
     * A new public id, `audit_` and ten random characters.
     */
    public static function newPublicId(): string
    {
        return static::PUBLIC_ID_PREFIX . '_' . Str::lower(Str::random(10));
    }

    /**
     * Find an entry by its uuid or public id.
     */
    public static function findByIdentifier(?string $id): ?static
    {
        if (blank($id)) {
            return null;
        }

        return static::query()->where('uuid', $id)->orWhere('public_id', $id)->first();
    }

    /**
     * Newest first.
     */
    public function scopeLatestFirst(Builder $query): Builder
    {
        return $query->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * The entry as the console reads it (contract shape `A`).
     *
     * @param array<string, array{uuid: string, name: ?string, email: ?string}> $admins    preloaded admins by uuid
     * @param array<string, string|null>                                        $companies preloaded company names by uuid
     */
    public function toAuditArray(array $admins = [], array $companies = []): array
    {
        $admin = null;
        if ($this->admin_uuid) {
            $admin = $admins[$this->admin_uuid] ?? ['uuid' => $this->admin_uuid, 'name' => $this->admin_name, 'email' => null];
        }

        return [
            'id'           => $this->public_id,
            'uuid'         => $this->uuid,
            'public_id'    => $this->public_id,
            'admin_uuid'   => $this->admin_uuid,
            'admin_name'   => $this->admin_name,
            'admin'        => $admin,
            'action'       => $this->action,
            'group'        => $this->group,
            'subject_type' => $this->subject_type,
            'subject_uuid' => $this->subject_uuid,
            'subject_name' => $this->subject_name,
            'company_uuid' => $this->company_uuid,
            'company_name' => $this->company_uuid ? ($companies[$this->company_uuid] ?? null) : null,
            'reason'       => $this->reason,
            'note'         => $this->note,
            'before'       => $this->before,
            'after'        => $this->after,
            'meta'         => $this->meta ?? (object) [],
            'created_at'   => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * Serialize a set of entries, loading their admins and organizations in two queries.
     *
     * @param iterable<AdminAuditLog> $logs
     *
     * @return array<int, array>
     */
    public static function toAuditArrays(iterable $logs): array
    {
        $logs = $logs instanceof Collection ? $logs : collect($logs);
        if ($logs->isEmpty()) {
            return [];
        }

        $connection = (new static())->getConnection();

        $adminUuids = $logs->pluck('admin_uuid')->filter()->unique()->values()->all();
        $admins     = [];
        if ($adminUuids) {
            try {
                $admins = $connection->table('users')->whereIn('uuid', $adminUuids)->get(['uuid', 'name', 'email'])
                    ->mapWithKeys(fn ($row) => [$row->uuid => ['uuid' => $row->uuid, 'name' => $row->name, 'email' => $row->email]])
                    ->all();
            } catch (\Throwable $e) {
                $admins = [];
            }
        }

        $companyUuids = $logs->pluck('company_uuid')->filter()->unique()->values()->all();
        $companies    = [];
        if ($companyUuids) {
            try {
                $companies = $connection->table('companies')->whereIn('uuid', $companyUuids)->pluck('name', 'uuid')->all();
            } catch (\Throwable $e) {
                $companies = [];
            }
        }

        return $logs->map(fn (AdminAuditLog $log) => $log->toAuditArray($admins, $companies))->values()->all();
    }
}
