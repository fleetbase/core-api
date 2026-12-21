<?php

namespace Fleetbase\Support;

use Fleetbase\Models\AdminAuditLog;
use Fleetbase\Models\Company;
use Fleetbase\Models\CompanyUser;
use Fleetbase\Models\Setting;
use Fleetbase\Models\User;
use Fleetbase\Models\UserDevice;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Users as the system admin console reads and moderates them (Admin → Users).
 *
 * Statuses: `users.status` `suspended` (an admin suspended the account: it cannot sign in and
 * its tokens answer 403), `inactive`/`pending` (never activated) or active. Admin grants are
 * kept in the user's meta: `admin_granted_at` ({@see AdminSecurityPolicy::ADMIN_GRANTED_AT_META}),
 * `admin_granted_by`, `admin_expires_at` and `admin_previous_type` (restored on revoke).
 */
class AdminUsers
{
    public const VIEWS = ['all', 'admins', 'unverified', 'not_activated', 'suspended', 'customers'];

    /**
     * A user's role across the instance: a system admin, an organization's owner, its staff, a driver or a customer
     * (a contact has its own). Organizations' own roles are per organization, so they are not filtered on here.
     */
    public const ROLES = ['admin', 'owner', 'staff', 'driver', 'customer', 'contact'];

    public const TWO_FACTOR = ['on', 'off'];

    public const SUSPENDED = 'suspended';

    /** Activity log events (log `auth`) that are sign-ins. */
    public const SIGN_IN_EVENTS = ['signed_in', 'two_factor_verified'];

    public const META_GRANTED_BY = 'admin_granted_by';

    public const META_EXPIRES_AT = 'admin_expires_at';

    public const META_PREVIOUS_TYPE = 'admin_previous_type';

    /** Set by a one-time password reset: the console asks for a new password at sign-in. */
    public const META_PASSWORD_CHANGE_REQUIRED = 'password_change_required';

    public static function query(string $view = 'all', ?string $search = null, ?string $company = null, ?string $role = null, ?string $twoFactor = null): Builder
    {
        $query = User::query();
        static::applyView($query, in_array($view, static::VIEWS, true) ? $view : 'all');

        if (filled($search)) {
            $term = trim($search);
            $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $term) . '%';
            $query->where(function ($query) use ($like, $term) {
                $query->where('users.name', 'like', $like)
                    ->orWhere('users.email', 'like', $like)
                    ->orWhere('users.phone', 'like', $like)
                    ->orWhere('users.public_id', $term)
                    ->orWhere('users.uuid', $term);
            });
        }

        if (filled($company)) {
            $companyModel = AdminOrganizations::find($company);
            $companyUuid  = $companyModel?->uuid ?? $company;
            $query->whereIn('users.uuid', function ($query) use ($companyUuid) {
                $query->select('user_uuid')->from('company_users')->where('company_uuid', $companyUuid)->whereNull('deleted_at');
            });
        }

        if (in_array($role, static::ROLES, true)) {
            static::applyRole($query, $role);
        }

        if (in_array($twoFactor, static::TWO_FACTOR, true)) {
            $enabled = static::twoFaEnabledUuids();
            $twoFactor === 'on' ? $query->whereIn('users.uuid', $enabled) : $query->whereNotIn('users.uuid', $enabled);
        }

        return $query;
    }

    /**
     * Narrow to one role, as `roleOf` names it: admin wins, then the user's type, then owning an organization.
     */
    public static function applyRole(Builder $query, string $role): Builder
    {
        $owners = fn ($query) => $query->select('owner_uuid')->from('companies')->whereNotNull('owner_uuid')->whereNull('deleted_at');

        return match ($role) {
            'admin'    => $query->where('users.type', 'admin'),
            'driver'   => $query->where('users.type', 'driver'),
            'customer' => $query->where('users.type', 'customer'),
            'contact'  => $query->where('users.type', 'contact'),
            'owner'    => $query->where(fn ($query) => $query->whereNull('users.type')->orWhere('users.type', 'user'))->whereIn('users.uuid', $owners),
            default    => $query->where(fn ($query) => $query->whereNull('users.type')->orWhere('users.type', 'user'))->whereNotIn('users.uuid', $owners),
        };
    }

    /**
     * `admin`, `driver`, `customer` or `contact` by type; otherwise `owner` for someone who owns an organization, else `staff`.
     *
     * @param array<string, bool>|null $owners preloaded owner uuids (as keys)
     */
    public static function roleOf(User $user, ?array $owners = null): string
    {
        if ($user->isAdmin()) {
            return 'admin';
        }
        if (in_array($user->type, ['driver', 'customer', 'contact'], true)) {
            return $user->type;
        }
        $owners ??= static::ownerUuids([$user->uuid]);

        return isset($owners[$user->uuid]) ? 'owner' : 'staff';
    }

    public static function applyView(Builder $query, string $view): Builder
    {
        return match ($view) {
            'admins'        => $query->where('users.type', 'admin'),
            'unverified'    => $query->whereNull('users.email_verified_at')->whereNull('users.phone_verified_at'),
            'not_activated' => $query->whereIn('users.status', ['inactive', 'pending']),
            'suspended'     => $query->where('users.status', static::SUSPENDED),
            'customers'     => $query->where('users.type', 'customer'),
            default         => $query,
        };
    }

    /**
     * @return array{all: int, admins: int, unverified: int, not_activated: int, suspended: int, customers: int}
     */
    public static function counts(): array
    {
        $counts = [];
        foreach (static::VIEWS as $view) {
            $counts[$view] = static::applyView(User::query(), $view)->count();
        }

        return $counts;
    }

    public static function statusOf(User $user): string
    {
        $status = $user->getAttributes()['status'] ?? null;

        if ($status === static::SUSPENDED) {
            return 'suspended';
        }

        if (in_array($status, ['inactive', 'pending'], true)) {
            return 'not_activated';
        }

        return 'active';
    }

    public static function isSuspended(?User $user): bool
    {
        return $user instanceof User && ($user->getAttributes()['status'] ?? null) === static::SUSPENDED;
    }

    /**
     * Shape `U` for a page of users, loading what it needs in a few queries.
     *
     * @return array<int, array>
     */
    public static function presentMany(Collection $users): array
    {
        if ($users->isEmpty()) {
            return [];
        }

        $uuids    = $users->pluck('uuid')->all();
        $twoFa    = static::twoFaSettings($uuids);
        $orgCount = static::organizationCounts($uuids);
        $owners   = static::ownerUuids($uuids);

        return $users->map(fn (User $user) => static::present($user, $twoFa, $orgCount, $owners))->values()->all();
    }

    /**
     * Shape `U`.
     *
     * @param array<string, array>|null $twoFa    preloaded `user.<uuid>.2fa` values by uuid
     * @param array<string, int>|null   $orgCount preloaded membership counts by uuid
     */
    public static function present(User $user, ?array $twoFa = null, ?array $orgCount = null, ?array $owners = null): array
    {
        $twoFa ??= static::twoFaSettings([$user->uuid]);
        $orgCount ??= static::organizationCounts([$user->uuid]);

        $settings = $twoFa[$user->uuid] ?? [];
        $enabled  = filter_var($settings['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $company  = $user->relationLoaded('company') ? $user->company : static::safe(fn () => $user->company()->first());

        return [
            'id'                   => $user->public_id,
            'uuid'                 => $user->uuid,
            'public_id'            => $user->public_id,
            'name'                 => $user->name,
            'email'                => $user->email,
            'phone'                => $user->phone,
            'avatar_url'           => static::safe(fn () => $user->avatar_url),
            'type'                 => $user->type,
            'status'               => static::statusOf($user),
            'is_admin'             => $user->isAdmin(),
            'role'                 => static::roleOf($user, $owners),
            'email_verified_at'    => AdminOrganizations::iso($user->email_verified_at),
            'phone_verified_at'    => AdminOrganizations::iso($user->phone_verified_at),
            'two_fa_enabled'       => $enabled,
            'two_fa_method'        => $enabled ? ($settings['method'] ?? 'email') : null,
            'last_login'           => AdminOrganizations::iso($user->last_login),
            'organizations_count'  => (int) ($orgCount[$user->uuid] ?? 0),
            'primary_organization' => $company ? ['uuid' => $company->uuid, 'name' => $company->name] : null,
            'created_at'           => AdminOrganizations::iso($user->created_at),
        ];
    }

    /**
     * Shape `U` with the detail view's extra fields.
     */
    public static function presentDetail(User $user): array
    {
        $sessions = static::sessions($user);

        return array_merge(static::present($user), [
            'memberships'    => static::memberships($user),
            'admin'          => static::adminBlock($user),
            'sessions_count' => count(array_filter($sessions, fn ($session) => $session['kind'] === 'session')),
            'tokens_count'   => count(array_filter($sessions, fn ($session) => $session['kind'] !== 'device')),
            'timezone'       => $user->timezone,
            'country'        => $user->country,
        ]);
    }

    /**
     * `{ is_admin, granted_at, granted_by, expires_at, two_fa_grace_ends_at }`.
     */
    public static function adminBlock(User $user): array
    {
        $grantedBy = $user->getMeta(static::META_GRANTED_BY);
        $granter   = is_string($grantedBy) ? static::safe(fn () => User::withTrashed()->where('uuid', $grantedBy)->first(['uuid', 'name', 'email'])) : null;

        return [
            'is_admin'             => $user->isAdmin(),
            'granted_at'           => $user->isAdmin() ? AdminOrganizations::iso($user->getMeta(AdminSecurityPolicy::ADMIN_GRANTED_AT_META)) : null,
            'granted_by'           => $user->isAdmin() && $grantedBy ? ['uuid' => $grantedBy, 'name' => $granter?->name, 'email' => $granter?->email] : null,
            'expires_at'           => $user->isAdmin() ? AdminOrganizations::iso($user->getMeta(static::META_EXPIRES_AT)) : null,
            'two_fa_grace_ends_at' => static::safe(fn () => AdminSecurityPolicy::twoFaStatus($user)['grace_ends_at'] ?? null),
        ];
    }

    /**
     * `[ {company_uuid, company_name, role, status, is_owner, joined_at} ]`.
     */
    public static function memberships(User $user): array
    {
        $rows = static::safe(fn () => $user->getConnection()->table('company_users')
            ->leftJoin('companies', 'companies.uuid', '=', 'company_users.company_uuid')
            ->where('company_users.user_uuid', $user->uuid)
            ->whereNull('company_users.deleted_at')
            ->orderBy('company_users.created_at')
            ->get(['company_users.uuid as company_user_uuid', 'company_users.company_uuid', 'company_users.status', 'company_users.created_at', 'companies.name as company_name', 'companies.owner_uuid'])) ?? collect();

        return $rows->map(function ($row) use ($user) {
            return [
                'company_uuid' => $row->company_uuid,
                'company_name' => $row->company_name,
                'role'         => static::safe(fn () => CompanyUser::where('uuid', $row->company_user_uuid)->first()?->roles()->value('name')),
                'status'       => $row->status ?: 'active',
                'is_owner'     => $row->owner_uuid === $user->uuid,
                'joined_at'    => AdminOrganizations::iso($row->created_at),
            ];
        })->values()->all();
    }

    /**
     * `[ {id, kind: session|api_token|device, name, ip, user_agent, last_used_at, created_at, current} ]`.
     * A console sign-in is a personal access token named after the user; impersonation tokens
     * are sessions too.
     */
    public static function sessions(User $user, ?int $currentTokenId = null): array
    {
        $sessions = [];

        $tokens = static::safe(fn () => PersonalAccessToken::query()
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $user->uuid)
            ->where(function ($query) {
                $query->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now());
            })
            ->orderByDesc('id')
            ->get()) ?? collect();

        foreach ($tokens as $token) {
            $isSession     = $token->name === $user->uuid;
            $impersonation = \Fleetbase\Models\AdminImpersonation::uuidFromTokenName($token->name);
            $sessions[]    = [
                'id'           => 'token_' . $token->id,
                'kind'         => ($isSession || $impersonation) ? 'session' : 'api_token',
                'name'         => $impersonation ? 'Impersonation by a system admin' : ($isSession ? 'Console session' : (string) $token->name),
                'ip'           => null,
                'user_agent'   => null,
                'last_used_at' => AdminOrganizations::iso($token->last_used_at),
                'created_at'   => AdminOrganizations::iso($token->created_at),
                'current'      => $currentTokenId !== null && (int) $token->id === $currentTokenId,
            ];
        }

        $devices = static::safe(fn () => UserDevice::query()
            ->where('user_uuid', $user->uuid)
            ->where(function ($query) {
                $query->whereNull('status')->orWhereNotIn('status', ['signed_out', 'invalid']);
            })
            ->orderByDesc('created_at')
            ->get()) ?? collect();

        foreach ($devices as $device) {
            $sessions[] = [
                'id'           => 'device_' . $device->uuid,
                'kind'         => 'device',
                'name'         => trim(implode(' ', array_filter([$device->name, $device->model, $device->platform]))) ?: 'Device',
                'ip'           => null,
                'user_agent'   => trim(implode(' ', array_filter([$device->platform, $device->os_version, $device->app_version]))) ?: null,
                'last_used_at' => AdminOrganizations::iso($device->last_seen_at),
                'created_at'   => AdminOrganizations::iso($device->created_at),
                'current'      => false,
            ];
        }

        return $sessions;
    }

    /**
     * End sessions: the given ids (`token_<id>`, `device_<uuid>`), or all of them.
     *
     * @return array{tokens: int, devices: int}
     */
    public static function revokeSessions(User $user, array $ids = [], bool $all = false, string $reason = TokenRevocation::SIGNED_OUT_BY_ADMIN): array
    {
        if ($all) {
            $tokens  = TokenRevocation::revokeAll($user, $reason);
            $devices = static::signOutDevices($user);

            return ['tokens' => $tokens, 'devices' => $devices];
        }

        $tokenIds    = [];
        $deviceUuids = [];
        foreach ($ids as $id) {
            if (!is_string($id)) {
                continue;
            }
            if (str_starts_with($id, 'token_')) {
                $tokenIds[] = (int) substr($id, 6);
            } elseif (str_starts_with($id, 'device_')) {
                $deviceUuids[] = substr($id, 7);
            }
        }

        $tokens = 0;
        if ($tokenIds) {
            $rows = PersonalAccessToken::query()->where('tokenable_type', User::class)->where('tokenable_id', $user->uuid)->whereIn('id', $tokenIds)->get(['id', 'token']);
            TokenRevocation::remember($rows, $reason);
            $tokens = $rows->isEmpty() ? 0 : PersonalAccessToken::whereIn('id', $rows->pluck('id')->all())->delete();
        }

        $devices = $deviceUuids ? static::signOutDevices($user, $deviceUuids) : 0;

        return ['tokens' => $tokens, 'devices' => $devices];
    }

    protected static function signOutDevices(User $user, ?array $uuids = null): int
    {
        return (int) static::safe(function () use ($user, $uuids) {
            $query = UserDevice::query()->where('user_uuid', $user->uuid)->where(function ($query) {
                $query->whereNull('status')->orWhereNotIn('status', ['signed_out', 'invalid']);
            });
            if ($uuids !== null) {
                $query->whereIn('uuid', $uuids);
            }

            return $query->update(['status' => 'signed_out', 'signed_out_at' => Carbon::now()]);
        });
    }

    /**
     * Make the user a system admin. Sets `admin_granted_at` (the admin 2FA grace starts from it),
     * who granted it, an optional expiry, and remembers the user's type for a later revoke.
     *
     * @return array{0: array, 1: array} before and after
     */
    public static function grantAdmin(User $user, ?User $by = null, ?Carbon $expiresAt = null): array
    {
        $before = static::adminState($user);

        if (!$user->isAdmin()) {
            $user->setMeta(static::META_PREVIOUS_TYPE, $user->type);
        }
        $user->setMeta(AdminSecurityPolicy::ADMIN_GRANTED_AT_META, now()->toIso8601String());
        $user->setMeta(static::META_GRANTED_BY, $by?->uuid);
        $user->setMeta(static::META_EXPIRES_AT, $expiresAt?->toIso8601String());
        $user->forceFill(['type' => 'admin'])->save();

        return [$before, static::adminState($user)];
    }

    /**
     * Take system admin away: the user gets back the type they had before the grant (`user` when
     * unknown) and the grant's meta is cleared.
     *
     * @return array{0: array, 1: array} before and after
     */
    public static function revokeAdmin(User $user): array
    {
        $before   = static::adminState($user);
        $previous = $user->getMeta(static::META_PREVIOUS_TYPE);
        $type     = is_string($previous) && $previous !== '' && $previous !== 'admin' ? $previous : 'user';

        $meta = $user->getAllMeta();
        foreach ([AdminSecurityPolicy::ADMIN_GRANTED_AT_META, static::META_GRANTED_BY, static::META_EXPIRES_AT, static::META_PREVIOUS_TYPE] as $key) {
            unset($meta[$key]);
        }
        $user->forceFill(['type' => $type, 'meta' => $meta])->save();

        return [$before, static::adminState($user)];
    }

    /**
     * @return array{type: ?string, is_admin: bool, expires_at: ?string}
     */
    public static function adminState(User $user): array
    {
        return [
            'type'       => $user->type,
            'is_admin'   => $user->isAdmin(),
            'expires_at' => $user->isAdmin() ? AdminOrganizations::iso($user->getMeta(static::META_EXPIRES_AT)) : null,
        ];
    }

    /**
     * How many system admins there are.
     */
    public static function adminCount(): int
    {
        return User::query()->where('type', 'admin')->count();
    }

    /**
     * A page of the user's activity: sign-ins and security events from the activity log, and
     * what admins did to the user from the admin audit log.
     *
     * @return array{events: array, meta: array}
     */
    public static function activity(User $user, string $type = 'all', int $page = 1, int $limit = 25): array
    {
        $type   = in_array($type, ['all', 'sign_in', 'security', 'admin'], true) ? $type : 'all';
        $window = $page * $limit;

        $events = [];
        $total  = 0;

        if ($type !== 'admin') {
            $query = static::activityQuery($user, $type);
            if ($query) {
                $total += (int) static::safe(fn () => (clone $query)->count());
                foreach (static::safe(fn () => $query->orderByDesc('created_at')->limit($window)->get()) ?? [] as $row) {
                    $events[] = static::activityEvent($row);
                }
            }
        }

        if ($type === 'all' || $type === 'admin') {
            $query = static::safe(fn () => AdminAuditLog::query()->where('subject_type', 'user')->where('subject_uuid', $user->uuid));
            if ($query) {
                $total += (int) static::safe(fn () => (clone $query)->count());
                foreach (static::safe(fn () => $query->latestFirst()->limit($window)->get()) ?? [] as $log) {
                    $events[] = [
                        'id'           => $log->public_id,
                        'type'         => 'admin',
                        'title'        => static::auditTitle($log->action),
                        'detail'       => $log->reason,
                        'ip'           => $log->meta['ip'] ?? null,
                        'created_at'   => $log->created_at?->toIso8601String(),
                        'audit_log_id' => $log->public_id,
                    ];
                }
            }
        }

        usort($events, fn ($a, $b) => strcmp((string) $b['created_at'], (string) $a['created_at']));

        return [
            'events' => array_values(array_slice($events, ($page - 1) * $limit, $limit)),
            'meta'   => [
                'total'        => $total,
                'current_page' => $page,
                'last_page'    => max(1, (int) ceil($total / max(1, $limit))),
                'per_page'     => $limit,
            ],
        ];
    }

    protected static function activityQuery(User $user, string $type): ?\Illuminate\Database\Query\Builder
    {
        return static::safe(function () use ($user, $type) {
            $connection = $user->getConnection();
            $table      = config('activitylog.table_name', 'activity_log');
            if (!$connection->getSchemaBuilder()->hasTable($table)) {
                return null;
            }

            $query = $connection->table($table)->where(function ($query) use ($user) {
                $query->where(fn ($query) => $query->where('subject_type', User::class)->where('subject_id', $user->uuid))
                    ->orWhere(fn ($query) => $query->where('causer_type', User::class)->where('causer_id', $user->uuid));
            });

            if ($type === 'sign_in') {
                $query->where('log_name', 'auth')->whereIn('event', static::SIGN_IN_EVENTS);
            } elseif ($type === 'security') {
                $query->where('log_name', 'auth')->where(fn ($query) => $query->whereNull('event')->orWhereNotIn('event', static::SIGN_IN_EVENTS));
            }

            return $query;
        });
    }

    protected static function activityEvent(object $row): array
    {
        $properties = is_string($row->properties ?? null) ? (json_decode($row->properties, true) ?: []) : (array) ($row->properties ?? []);
        $isSignIn   = ($row->log_name ?? null) === 'auth' && in_array($row->event ?? null, static::SIGN_IN_EVENTS, true);
        $isSecurity = ($row->log_name ?? null) === 'auth' && !$isSignIn;

        return [
            'id'           => (string) ($row->uuid ?? $row->id),
            'type'         => $isSignIn ? 'sign_in' : ($isSecurity ? 'security' : 'activity'),
            'title'        => (string) ($row->description ?? ''),
            'detail'       => $properties['method'] ?? ($properties['user_agent'] ?? null),
            'ip'           => $properties['ip'] ?? null,
            'created_at'   => AdminOrganizations::iso($row->created_at ?? null),
            'audit_log_id' => null,
        ];
    }

    protected static function auditTitle(string $action): string
    {
        return ucfirst(str_replace(['.', '_'], ' ', $action));
    }

    /**
     * The users who have 2FA turned on (`user.<uuid>.2fa` with `enabled`).
     *
     * @return array<int, string>
     */
    protected static function twoFaEnabledUuids(): array
    {
        $rows = static::safe(fn () => Setting::where('key', 'like', 'user.%.2fa')->get(['key', 'value'])) ?? collect();

        return $rows->filter(fn ($row) => is_array($row->value) && filter_var($row->value['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN))
            ->map(fn ($row) => substr($row->key, 5, -4))
            ->values()
            ->all();
    }

    /**
     * Which of these users own an organization that is not deleted, as uuid => true.
     *
     * @param array<int, string> $uuids
     *
     * @return array<string, bool>
     */
    protected static function ownerUuids(array $uuids): array
    {
        $owners = static::safe(fn () => Company::whereIn('owner_uuid', $uuids)->distinct()->pluck('owner_uuid')->all()) ?? [];

        return array_fill_keys($owners, true);
    }

    /**
     * Each user's 2FA setting value, by uuid, without creating any.
     *
     * @param array<int, string> $uuids
     *
     * @return array<string, array>
     */
    protected static function twoFaSettings(array $uuids): array
    {
        $rows = static::safe(fn () => Setting::whereIn('key', array_map(fn ($uuid) => 'user.' . $uuid . '.2fa', $uuids))->get(['key', 'value'])) ?? collect();

        $settings = [];
        foreach ($rows as $row) {
            $uuid            = substr($row->key, 5, -4);
            $settings[$uuid] = is_array($row->value) ? $row->value : [];
        }

        return $settings;
    }

    /**
     * @param array<int, string> $uuids
     *
     * @return array<string, int>
     */
    protected static function organizationCounts(array $uuids): array
    {
        return static::safe(fn () => (new User())->getConnection()->table('company_users')
            ->whereIn('user_uuid', $uuids)
            ->whereNull('deleted_at')
            ->selectRaw('user_uuid, count(*) as aggregate')
            ->groupBy('user_uuid')
            ->pluck('aggregate', 'user_uuid')
            ->map(fn ($count) => (int) $count)
            ->all()) ?? [];
    }

    /**
     * Find a user by uuid or public id.
     */
    public static function find(?string $id): ?User
    {
        if (blank($id)) {
            return null;
        }

        return User::query()->where(function ($query) use ($id) {
            $query->where('uuid', $id)->orWhere('public_id', $id);
        })->first();
    }

    /**
     * Run a lookup that may touch an optional table; null when it fails.
     */
    protected static function safe(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (\Throwable $e) {
            return null;
        }
    }
}
