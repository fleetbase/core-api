<?php

namespace Fleetbase\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A system admin signed in as another user (POST int/v1/admin/impersonations). Written by
 * Fleetbase\Support\AdminImpersonations; the personal access token it issued is named
 * `impersonation:<uuid>` and is deleted when the impersonation ends or expires.
 *
 * @property string      $uuid
 * @property string      $public_id
 * @property string      $admin_uuid
 * @property string      $user_uuid
 * @property string|null $company_uuid
 * @property string|null $reason
 * @property int         $minutes
 * @property bool        $notify_user
 * @property bool        $read_only
 * @property int|null    $token_id
 * @property Carbon|null $started_at
 * @property Carbon|null $expires_at
 * @property Carbon|null $ended_at
 * @property string|null $end_reason
 */
class AdminImpersonation extends EloquentModel
{
    public const PUBLIC_ID_PREFIX = 'imp';

    /** Name prefix of the personal access tokens an impersonation issues. */
    public const TOKEN_PREFIX = 'impersonation:';

    protected $table = 'admin_impersonations';

    protected $primaryKey = 'uuid';

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'uuid',
        'public_id',
        'admin_uuid',
        'user_uuid',
        'company_uuid',
        'reason',
        'minutes',
        'notify_user',
        'read_only',
        'token_id',
        'ip_address',
        'user_agent',
        'started_at',
        'expires_at',
        'ended_at',
        'end_reason',
    ];

    protected $casts = [
        'minutes'     => 'integer',
        'notify_user' => 'boolean',
        'read_only'   => 'boolean',
        'token_id'    => 'integer',
        'started_at'  => 'datetime',
        'expires_at'  => 'datetime',
        'ended_at'    => 'datetime',
    ];

    public function getConnectionName()
    {
        return $this->connection ?: config('fleetbase.connection.db', 'mysql');
    }

    protected static function boot()
    {
        parent::boot();

        static::creating(function (AdminImpersonation $impersonation) {
            if (blank($impersonation->uuid)) {
                $impersonation->uuid = (string) Str::uuid();
            }

            if (blank($impersonation->public_id)) {
                $impersonation->public_id = static::PUBLIC_ID_PREFIX . '_' . Str::lower(Str::random(10));
            }
        });
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_uuid', 'uuid')->withTrashed();
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_uuid', 'uuid')->withTrashed();
    }

    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class, 'company_uuid', 'uuid');
    }

    /**
     * Not ended and not past its expiry.
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('ended_at')->where('expires_at', '>', Carbon::now());
    }

    public function isActive(): bool
    {
        return $this->ended_at === null && $this->expires_at !== null && $this->expires_at->isFuture();
    }

    /**
     * The token name for this impersonation.
     */
    public function tokenName(): string
    {
        return static::TOKEN_PREFIX . $this->uuid;
    }

    /**
     * The impersonation uuid a token name carries, or null for any other token.
     */
    public static function uuidFromTokenName(?string $name): ?string
    {
        if (!is_string($name) || !str_starts_with($name, static::TOKEN_PREFIX)) {
            return null;
        }

        $uuid = substr($name, strlen(static::TOKEN_PREFIX));

        return $uuid !== '' ? $uuid : null;
    }

    /**
     * Shape `I` for the console.
     */
    public function toImpersonationArray(): array
    {
        $admin   = $this->relationLoaded('admin') ? $this->admin : $this->admin()->first();
        $user    = $this->relationLoaded('user') ? $this->user : $this->user()->first();
        $company = $this->company_uuid ? ($this->relationLoaded('company') ? $this->company : $this->company()->first()) : null;

        return [
            'id'           => $this->public_id,
            'uuid'         => $this->uuid,
            'admin'        => ['uuid' => $this->admin_uuid, 'name' => $admin?->name],
            'user'         => ['uuid' => $this->user_uuid, 'name' => $user?->name],
            'company_uuid' => $this->company_uuid,
            'company_name' => $company?->name,
            'reason'       => $this->reason,
            'read_only'    => (bool) $this->read_only,
            'started_at'   => $this->started_at?->toIso8601String(),
            'expires_at'   => $this->expires_at?->toIso8601String(),
            'ended_at'     => $this->ended_at?->toIso8601String(),
        ];
    }
}
