<?php

namespace Fleetbase\Support;

use Fleetbase\Models\Company;
use Fleetbase\Models\Setting;
use Fleetbase\Models\User;
use Fleetbase\Support\Sms\SmsPolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Organizations as the system admin console reads and moderates them (Admin → Organizations).
 *
 * Statuses: `companies.status` holds `suspended` or `archived` (null/`active` is active; the
 * legacy `inactive` reads as suspended). `onboarding` and `deletion_due` are derived: onboarding
 * not completed, or an inactivity deletion scheduled in `options.scheduled_deletion_at`.
 * A suspended or archived organization's API keys answer 403 and its webhooks are not sent
 * ({@see isRestricted()}).
 */
class AdminOrganizations
{
    public const VIEWS = ['all', 'attention', 'onboarding', 'suspended', 'archived'];

    /** Stored statuses that stop an organization's API keys and webhooks. */
    public const RESTRICTED_STATUSES = ['suspended', 'inactive', 'archived'];

    /** Days without finishing onboarding before an organization needs attention. */
    public const ONBOARDING_STALLED_DAYS = 7;

    /** Days before the purge the owner gets the second email. */
    public const PURGE_WARNING_DAYS = 7;

    /** Note on the SMS guard and rate limit overrides an organization's limits create. */
    public const OVERRIDE_NOTE = 'Set from Admin → Organizations → Limits';

    protected const RESTRICTED_CACHE_PREFIX = 'admin-org-status:';

    public const LIMIT_KEYS = ['users', 'storage_mb', 'sms_per_day', 'api_requests_per_minute'];

    /** Company setting (`company.<uuid>.admin_limits`) holding the limits core stores itself (users, storage_mb). */
    public const LIMITS_SETTING = 'admin_limits';

    /**
     * Whether a stored company status stops API keys and webhooks.
     */
    public static function isRestrictedStatus(?string $status): bool
    {
        return in_array($status, static::RESTRICTED_STATUSES, true);
    }

    /**
     * Whether the organization's API keys answer 403 and its webhooks pause. Reads the status
     * on the main connection, so a sandbox credential follows its live organization.
     */
    public static function isRestricted(Company|string|null $company): bool
    {
        if ($company instanceof Company) {
            return static::isRestrictedStatus($company->status);
        }

        if (blank($company)) {
            return false;
        }

        $lookup = fn () => (string) Company::on(config('fleetbase.connection.db', 'mysql'))->where('uuid', $company)->value('status');

        try {
            try {
                $status = Cache::remember(static::RESTRICTED_CACHE_PREFIX . $company, 60, $lookup);
            } catch (\Throwable $e) {
                $status = $lookup();
            }
        } catch (\Throwable $e) {
            return false;
        }

        return static::isRestrictedStatus($status);
    }

    /**
     * Drop the cached status read by isRestricted(), after a status change.
     */
    public static function forgetRestricted(string $companyUuid): void
    {
        try {
            Cache::forget(static::RESTRICTED_CACHE_PREFIX . $companyUuid);
        } catch (\Throwable $e) {
            // it expires within a minute
        }
    }

    /**
     * The 403 an API key of a suspended or archived organization gets.
     */
    public static function restrictedResponse(Company|string|null $company = null): \Illuminate\Http\JsonResponse
    {
        $archived = $company instanceof Company && $company->status === 'archived';

        return response()->error(
            $archived ? 'This organization has been archived.' : 'This organization is suspended.',
            403,
            ['code' => $archived ? 'organization_archived' : 'organization_suspended']
        );
    }

    /**
     * The console status of an organization.
     */
    public static function statusOf(Company $company): string
    {
        $status = $company->status;

        if ($status === 'archived') {
            return 'archived';
        }

        if (in_array($status, ['suspended', 'inactive'], true)) {
            return 'suspended';
        }

        if (filled($company->getOption('scheduled_deletion_at'))) {
            return 'deletion_due';
        }

        if ($company->onboarding_completed_at === null) {
            return 'onboarding';
        }

        return 'active';
    }

    /**
     * What needs a look, as `[ {key, title} ]`.
     */
    public static function attention(Company $company): array
    {
        $items = [];

        if ($company->status === 'archived') {
            $purgeAt = static::date($company->purge_at);
            if ($purgeAt && $purgeAt->lessThanOrEqualTo(Carbon::now()->addDays(static::PURGE_WARNING_DAYS))) {
                $items[] = ['key' => 'purge_soon', 'title' => 'Data is deleted within ' . static::PURGE_WARNING_DAYS . ' days'];
            }

            return $items;
        }

        if (blank($company->owner_uuid)) {
            $items[] = ['key' => 'no_owner', 'title' => 'No owner'];
        }

        if (filled($company->getOption('scheduled_deletion_at'))) {
            $items[] = ['key' => 'deletion_scheduled', 'title' => 'Deletion scheduled for inactivity'];
        }

        $created = static::date($company->created_at);
        if ($company->onboarding_completed_at === null && $created && $created->lessThan(Carbon::now()->subDays(static::ONBOARDING_STALLED_DAYS))) {
            $items[] = ['key' => 'onboarding_stalled', 'title' => 'Onboarding not finished after ' . static::ONBOARDING_STALLED_DAYS . ' days'];
        }

        return $items;
    }

    /**
     * Organizations in a view, filtered by a search.
     */
    public static function query(string $view = 'all', ?string $search = null): Builder
    {
        $query = Company::query();
        static::applyView($query, in_array($view, static::VIEWS, true) ? $view : 'all');

        if (filled($search)) {
            $like = '%' . str_replace(['%', '_'], ['\%', '\_'], trim($search)) . '%';
            $query->where(function ($query) use ($like, $search) {
                $query->where('companies.name', 'like', $like)
                    ->orWhere('companies.public_id', trim($search))
                    ->orWhere('companies.uuid', trim($search))
                    ->orWhereIn('companies.owner_uuid', User::query()->select('uuid')->where('email', 'like', $like));
            });
        }

        return $query;
    }

    public static function applyView(Builder $query, string $view): Builder
    {
        $now = Carbon::now();

        return match ($view) {
            'archived'   => $query->where('companies.status', 'archived'),
            'suspended'  => $query->whereIn('companies.status', ['suspended', 'inactive']),
            'onboarding' => static::whereNotModerated($query)->whereNull('companies.onboarding_completed_at'),
            'attention'  => static::whereNotModerated($query)->where(function ($query) use ($now) {
                $query->whereNull('companies.owner_uuid')
                    ->orWhereNotNull('companies.options->scheduled_deletion_at')
                    ->orWhere(function ($query) use ($now) {
                        $query->whereNull('companies.onboarding_completed_at')
                            ->where('companies.created_at', '<', $now->copy()->subDays(static::ONBOARDING_STALLED_DAYS));
                    });
            }),
            default => $query->where(function ($query) {
                $query->whereNull('companies.status')->orWhere('companies.status', '!=', 'archived');
            }),
        };
    }

    /**
     * Neither suspended nor archived.
     */
    protected static function whereNotModerated(Builder $query): Builder
    {
        return $query->where(function ($query) {
            $query->whereNull('companies.status')->orWhereNotIn('companies.status', static::RESTRICTED_STATUSES);
        });
    }

    /**
     * How many organizations each view holds.
     *
     * @return array{all: int, attention: int, onboarding: int, suspended: int, archived: int}
     */
    public static function counts(): array
    {
        $counts = [];
        foreach (static::VIEWS as $view) {
            $counts[$view] = static::applyView(Company::query(), $view)->count();
        }

        return $counts;
    }

    /**
     * Shape `O`.
     */
    public static function present(Company $company): array
    {
        $owner     = $company->relationLoaded('owner') ? $company->owner : $company->owner()->first();
        $attention = static::attention($company);

        return [
            'id'                    => $company->public_id,
            'uuid'                  => $company->uuid,
            'public_id'             => $company->public_id,
            'name'                  => $company->name,
            'status'                => static::statusOf($company),
            'status_reason'         => $company->status_reason,
            'owner'                 => $owner ? ['uuid' => $owner->uuid, 'name' => $owner->name, 'email' => $owner->email] : null,
            'users_count'           => (int) ($company->users_count ?? $company->users()->count()),
            'country'               => $company->country,
            'currency'              => $company->currency,
            'timezone'              => $company->timezone,
            'created_at'            => static::iso($company->created_at),
            'suspended_at'          => static::iso($company->suspended_at),
            'archived_at'           => static::iso($company->archived_at),
            'purge_at'              => static::iso($company->purge_at),
            'scheduled_deletion_at' => static::iso($company->getOption('scheduled_deletion_at')),
            'inactivity_warned_at'  => static::iso($company->getOption('inactivity_warned_at') ?? $company->getOption('last_warning_sent_at')),
            'needs_attention'       => !empty($attention),
            'attention'             => $attention,
        ];
    }

    /**
     * Shape `O` with the detail view's extra fields.
     */
    public static function presentDetail(Company $company): array
    {
        $usage = OrganizationAdminSummary::usage($company);

        return array_merge(static::present($company), [
            'counts' => [
                'users'            => $usage['users_count'],
                'staff'            => static::staffCount($company),
                'customers'        => $usage['customers_count'],
                'drivers'          => $usage['drivers_count'],
                'orders'           => $usage['orders_count'],
                'api_requests_30d' => static::countWhere('api_request_logs', $company->uuid, fn ($query) => $query->where('created_at', '>=', Carbon::now()->subDays(30))),
                'webhooks'         => static::countWhere('webhook_endpoints', $company->uuid),
            ],
            'phone'                   => $company->phone,
            'email'                   => $company->getMeta('email'),
            'onboarding_completed_at' => static::iso($company->onboarding_completed_at),
            'two_fa_enforced'         => static::twoFaEnforced($company),
        ]);
    }

    /**
     * What suspending or archiving would touch.
     */
    public static function impact(Company $company, string $action = 'suspend'): array
    {
        $memberUuids = static::memberUuids($company);
        $owner       = $company->owner()->first();

        return [
            'action'          => $action,
            'members'         => count($memberUuids),
            'sessions'        => static::sessionCount($memberUuids),
            'drivers'         => static::countWhere('drivers', $company->uuid),
            'api_keys'        => static::countWhere('api_credentials', $company->uuid),
            'webhooks'        => static::countWhere('webhook_endpoints', $company->uuid, fn ($query) => $query->where('status', 'enabled')),
            'scheduled_tasks' => static::countWhere('scheduled_tasks', $company->uuid),
            'owner_email'     => $owner && filled($owner->email) ? AdminConfirmation::maskEmail($owner->email) : null,
        ];
    }

    /**
     * Sign out every member except system admins: their personal access tokens are deleted.
     *
     * @return int the number of tokens deleted
     */
    public static function signOutMembers(Company $company): int
    {
        $users = User::query()->whereIn('uuid', static::memberUuids($company))
            ->where(function ($query) {
                $query->whereNull('type')->orWhere('type', '!=', 'admin');
            })
            ->get();

        $deleted = 0;
        foreach ($users as $user) {
            $deleted += TokenRevocation::revokeAll($user, TokenRevocation::ORGANIZATION_SUSPENDED);
        }

        return $deleted;
    }

    /**
     * The organization's limits: `[ {key, title, unit, usage, limit, default, source} ]`.
     */
    public static function limits(Company $company): array
    {
        $stored = static::storedLimits($company);

        $sms        = SmsPolicy::settings();
        $smsDefault = $sms['limits']['company']['per_day'] ?? null;
        $smsRow     = SmsPolicy::overrideFor($company->uuid, $sms);
        $smsLimit   = $smsDefault;
        $smsSource  = 'default';
        if ($smsRow && ($smsRow['unlimited'] || $smsRow['per_day'] !== null)) {
            $smsLimit  = $smsRow['unlimited'] ? null : $smsRow['per_day'];
            $smsSource = 'override';
        }

        $api        = ApiRateLimits::settings();
        $apiDefault = $api['max_attempts'];
        $apiRow     = collect($api['overrides'])->firstWhere('company_uuid', $company->uuid);
        $apiLimit   = $apiDefault;
        $apiSource  = 'default';
        if ($apiRow) {
            $apiLimit  = $apiRow['unlimited'] ? null : ($apiRow['max_attempts'] ?? $apiDefault);
            $apiSource = 'override';
        }

        $storageBytes = static::sumWhere('files', 'file_size', $company->uuid);

        return [
            [
                'key'     => 'users',
                'title'   => 'Users',
                'unit'    => 'users',
                'usage'   => $company->users()->count(),
                'limit'   => isset($stored['users']) ? (int) $stored['users'] : null,
                'default' => null,
                'source'  => isset($stored['users']) ? 'override' : 'default',
            ],
            [
                'key'     => 'storage_mb',
                'title'   => 'File storage',
                'unit'    => 'MB',
                'usage'   => $storageBytes === null ? null : round($storageBytes / 1048576, 1),
                'limit'   => isset($stored['storage_mb']) ? (int) $stored['storage_mb'] : null,
                'default' => null,
                'source'  => isset($stored['storage_mb']) ? 'override' : 'default',
            ],
            [
                'key'     => 'sms_per_day',
                'title'   => 'Text messages per day',
                'unit'    => 'messages/day',
                'usage'   => static::countWhere('sms_sends', $company->uuid, fn ($query) => $query->where('status', 'sent')->where('created_at', '>=', Carbon::now()->startOfDay())),
                'limit'   => $smsLimit,
                'default' => $smsDefault,
                'source'  => $smsSource,
            ],
            [
                'key'     => 'api_requests_per_minute',
                'title'   => 'API requests per minute',
                'unit'    => 'requests/min',
                'usage'   => static::countWhere('api_request_logs', $company->uuid, fn ($query) => $query->where('created_at', '>=', Carbon::now()->subMinute())),
                'limit'   => $apiLimit,
                'default' => $apiDefault,
                'source'  => $apiSource,
            ],
        ];
    }

    /**
     * Change limits. A null value removes the organization's override, so the default applies.
     *
     * @param array<string, int|null> $changes by LIMIT_KEYS
     *
     * @return array{before: array, after: array} the changed limits, by key
     */
    public static function updateLimits(Company $company, array $changes): array
    {
        $before = static::limitValues($company);

        $stored = static::storedLimits($company);
        foreach (['users', 'storage_mb'] as $key) {
            if (array_key_exists($key, $changes)) {
                if ($changes[$key] === null) {
                    unset($stored[$key]);
                } else {
                    $stored[$key] = (int) $changes[$key];
                }
            }
        }
        if (array_key_exists('users', $changes) || array_key_exists('storage_mb', $changes)) {
            Setting::configure('company.' . $company->uuid . '.' . static::LIMITS_SETTING, $stored);
        }

        if (array_key_exists('sms_per_day', $changes)) {
            static::setSmsPerDay($company->uuid, $changes['sms_per_day']);
        }

        if (array_key_exists('api_requests_per_minute', $changes)) {
            static::setApiPerMinute($company->uuid, $changes['api_requests_per_minute']);
        }

        return AdminAudit::changes($before, static::limitValues($company));
    }

    /**
     * The limits stored for the organization by an admin (users, storage_mb).
     *
     * @return array<string, int>
     */
    public static function storedLimits(Company $company): array
    {
        try {
            $value = Setting::lookupForCompany($company->uuid, static::LIMITS_SETTING, []);
        } catch (\Throwable $e) {
            $value = [];
        }

        return is_array($value) ? $value : [];
    }

    /**
     * Each limit's value and where it comes from, for the audit log.
     *
     * @return array<string, array{limit: int|null, source: string}>
     */
    protected static function limitValues(Company $company): array
    {
        $values = [];
        foreach (static::limits($company) as $row) {
            $values[$row['key']] = ['limit' => $row['limit'], 'source' => $row['source']];
        }

        return $values;
    }

    protected static function setSmsPerDay(string $companyUuid, ?int $perDay): void
    {
        $stored    = SmsPolicy::stored();
        $overrides = [];
        $found     = false;

        foreach ((array) ($stored['overrides'] ?? []) as $override) {
            if (data_get($override, 'company_uuid') === $companyUuid) {
                $found               = true;
                $override['per_day'] = $perDay;
                $note                = data_get($override, 'note');
                $isEmpty             = !data_get($override, 'unlimited') && data_get($override, 'per_minute') === null && data_get($override, 'per_hour') === null
                    && $perDay === null && empty(data_get($override, 'allowed_countries')) && (blank($note) || $note === static::OVERRIDE_NOTE);
                if ($isEmpty) {
                    continue;
                }
            }
            $overrides[] = $override;
        }

        if (!$found && $perDay !== null) {
            $overrides[] = ['company_uuid' => $companyUuid, 'unlimited' => false, 'per_minute' => null, 'per_hour' => null, 'per_day' => $perDay, 'allowed_countries' => [], 'note' => static::OVERRIDE_NOTE];
        }

        $stored['overrides'] = $overrides;
        SmsPolicy::store($stored);
    }

    protected static function setApiPerMinute(string $companyUuid, ?int $perMinute): void
    {
        $key    = 'system.' . ApiRateLimits::SETTING_KEY;
        $stored = Setting::where('key', $key)->value('value');
        $stored = is_array($stored) ? $stored : [];

        $overrides = array_values(array_filter((array) ($stored['overrides'] ?? []), fn ($override) => data_get($override, 'company_uuid') !== $companyUuid));
        if ($perMinute !== null) {
            $overrides[] = ['company_uuid' => $companyUuid, 'unlimited' => false, 'max_attempts' => max(1, $perMinute), 'note' => static::OVERRIDE_NOTE];
        }
        $stored['overrides'] = $overrides;

        Setting::configureSystem(ApiRateLimits::SETTING_KEY, $stored);

        try {
            Cache::forget(ApiRateLimits::SETTINGS_CACHE_KEY);
        } catch (\Throwable $e) {
            // the cached settings expire within a minute
        }
    }

    /**
     * Whether the organization requires 2FA of its members. Reads without creating the setting.
     */
    public static function twoFaEnforced(Company $company): bool
    {
        try {
            $setting = Setting::getByKey('company.' . $company->uuid . '.2fa');
        } catch (\Throwable $e) {
            return false;
        }

        return $setting instanceof Setting && $setting->getBoolean('enforced');
    }

    /**
     * The uuids of the organization's members.
     *
     * @return array<int, string>
     */
    public static function memberUuids(Company $company): array
    {
        try {
            return $company->getConnection()->table('company_users')
                ->where('company_uuid', $company->uuid)
                ->whereNull('deleted_at')
                ->pluck('user_uuid')
                ->filter()
                ->unique()
                ->values()
                ->all();
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * Console sessions (personal access tokens) the users hold.
     *
     * @param array<int, string> $userUuids
     */
    public static function sessionCount(array $userUuids): int
    {
        if (empty($userUuids)) {
            return 0;
        }

        try {
            return PersonalAccessToken::query()->where('tokenable_type', User::class)->whereIn('tokenable_id', $userUuids)
                ->where(function ($query) {
                    $query->whereNull('expires_at')->orWhere('expires_at', '>', Carbon::now());
                })
                ->count();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    protected static function staffCount(Company $company): int
    {
        $uuids = static::memberUuids($company);
        if (empty($uuids)) {
            return 0;
        }

        return User::whereNotManagedType(User::query()->whereIn('uuid', $uuids), 'users.type')->count();
    }

    /**
     * Rows of an optional table for the organization (null when the table is not installed).
     */
    public static function countWhere(string $table, string $companyUuid, ?\Closure $scope = null): ?int
    {
        $query = static::tableQuery($table, $companyUuid);
        if (!$query) {
            return null;
        }

        if ($scope) {
            $scope($query);
        }

        try {
            return $query->count();
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected static function sumWhere(string $table, string $column, string $companyUuid): ?int
    {
        $query = static::tableQuery($table, $companyUuid);

        try {
            return $query ? (int) $query->sum($column) : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected static function tableQuery(string $table, string $companyUuid): ?\Illuminate\Database\Query\Builder
    {
        try {
            $connection = (new Company())->getConnection();
            $schema     = $connection->getSchemaBuilder();
            if (!$schema->hasTable($table) || !$schema->hasColumn($table, 'company_uuid')) {
                return null;
            }

            $query = $connection->table($table)->where('company_uuid', $companyUuid);
            if ($schema->hasColumn($table, 'deleted_at')) {
                $query->whereNull('deleted_at');
            }

            return $query;
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function date(mixed $value): ?Carbon
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        if (blank($value) || !is_string($value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public static function iso(mixed $value): ?string
    {
        return static::date($value)?->toIso8601String();
    }

    /**
     * Find an organization by uuid or public id, archived ones included.
     */
    public static function find(?string $id): ?Company
    {
        if (blank($id)) {
            return null;
        }

        return Company::query()->where(function ($query) use ($id) {
            $query->where('uuid', $id)->orWhere('public_id', $id);
        })->first();
    }

    /**
     * Organizations with their counts and owners loaded, for a page.
     */
    public static function page(Builder $query, int $page, int $limit, string $sort = '-created_at'): Collection
    {
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $column    = ltrim($sort, '-');
        $column    = in_array($column, ['name', 'created_at', 'users_count', 'archived_at', 'purge_at'], true) ? $column : 'created_at';

        return $query->withCount('users')
            ->with('owner')
            ->orderBy($column === 'users_count' ? 'users_count' : 'companies.' . $column, $direction)
            ->forPage($page, $limit)
            ->get();
    }
}
