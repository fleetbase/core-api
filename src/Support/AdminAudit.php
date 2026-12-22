<?php

namespace Fleetbase\Support;

use Fleetbase\Models\AdminAuditLog;
use Fleetbase\Models\Company;
use Fleetbase\Models\Setting;
use Fleetbase\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * The system admin audit log (Admin → Audit log).
 *
 * Core and extensions record every change a system admin makes with {@see record()}:
 *
 *     AdminAudit::record('organization.suspended', [
 *         'subject' => $company,            // or subject_type / subject_uuid / subject_name
 *         'reason'  => $request->input('reason'),
 *         'before'  => ['status' => 'active'],
 *         'after'   => ['status' => 'suspended'],
 *     ]);
 *
 * Secrets in `before`/`after` are masked before anything is stored ({@see mask()}). Recording
 * never throws: a failure to write the entry is logged and the admin's change goes ahead.
 */
class AdminAudit
{
    public const GROUPS = ['people', 'security', 'platform', 'extensions', 'billing', 'maintenance'];

    public const MASK = '[masked]';

    public const MASK_CHANGED = '[masked:changed]';

    /** Request attribute set by the `admin.confirmed` middleware once a re-confirm token is accepted. */
    public const CONFIRMED_ATTRIBUTE = 'admin_confirmed';

    /** Request attribute an impersonation session sets so entries can be tagged with it. */
    public const IMPERSONATION_ATTRIBUTE = 'impersonation_uuid';

    /**
     * Which group an action belongs to, by the first segment of its key.
     *
     * @var array<string, string>
     */
    protected static array $groupPrefixes = [
        'organization'   => 'people',
        'user'           => 'people',
        'membership'     => 'people',
        'impersonation'  => 'people',
        'security'       => 'security',
        'two_fa'         => 'security',
        'platform_token' => 'security',
        'oauth_app'      => 'security',
        'oauth_grant'    => 'security',
        'settings'       => 'platform',
        'rate_limits'    => 'platform',
        'sms_guard'      => 'platform',
        'extension'      => 'extensions',
        'billing'        => 'billing',
        'subscription'   => 'billing',
        'backup'         => 'maintenance',
        'restore'        => 'maintenance',
        'job'            => 'maintenance',
        'jobs'           => 'maintenance',
        'schedule'       => 'maintenance',
        'retention'      => 'maintenance',
        'maintenance'    => 'maintenance',
    ];

    /**
     * Short subject types for models whose class name is not what the console calls them.
     *
     * @var array<class-string, string>
     */
    protected static array $subjectTypes = [
        Company::class                       => 'organization',
        \Fleetbase\Models\OAuthClient::class => 'oauth_app',
        \Fleetbase\Models\OAuthGrant::class  => 'oauth_grant',
    ];

    /**
     * Key names whose values are never stored.
     */
    public const SECRET_KEY_PATTERN = '/(secret|password|passwd|passphrase|token|api_?key|access_?key|private_?key|auth_?key|key_?file|credential|dsn|signing|hash|encrypted|certificate|^key$|[_\-.]key$)/i';

    /**
     * Record an entry. Returns null when it could not be written.
     *
     * Data keys (all optional):
     * - `group`: one of GROUPS; inferred from the action's first segment otherwise
     * - `subject`: a model; or `subject_type`, `subject_uuid`, `subject_name`
     * - `company`: a Company or uuid for the organization the change is about (a Company subject sets it)
     * - `reason`, `note`
     * - `before`, `after`: arrays, masked before storage
     * - `meta`: merged over ip, user_agent, confirmed and impersonation_uuid
     * - `admin`: the acting User; the request's user otherwise
     * - `confirmed`: whether a 2FA re-confirm was used; read from the request otherwise
     * - `request`: the request to read ip/user agent/confirmation from; the current one otherwise
     */
    public static function record(string $action, array $data = []): ?AdminAuditLog
    {
        // An install that has not run the migration yet records nothing (and says nothing).
        if (!static::tableExists()) {
            return null;
        }

        try {
            $request = $data['request'] ?? static::currentRequest();
            $admin   = static::resolveAdmin($data['admin'] ?? null, $request);
            $subject = $data['subject'] ?? null;

            $subjectType = $data['subject_type'] ?? ($subject instanceof Model ? static::subjectType($subject) : null);
            $subjectUuid = $data['subject_uuid'] ?? ($subject instanceof Model ? (string) ($subject->getAttribute('uuid') ?? $subject->getKey()) : null);
            $subjectName = $data['subject_name'] ?? ($subject instanceof Model ? static::subjectName($subject) : null);

            $company     = $data['company'] ?? ($subject instanceof Company ? $subject : null);
            $companyUuid = $company instanceof Company ? $company->uuid : (is_string($company) ? $company : null);

            [$before, $after] = static::maskPair($data['before'] ?? null, $data['after'] ?? null);

            $meta = array_merge([
                'ip'                 => $request?->ip(),
                'user_agent'         => $request ? Str::limit((string) $request->userAgent(), 500, '') : null,
                'confirmed'          => (bool) ($data['confirmed'] ?? ($request?->attributes->get(static::CONFIRMED_ATTRIBUTE) ?? false)),
                'impersonation_uuid' => $request?->attributes->get(static::IMPERSONATION_ATTRIBUTE),
            ], (array) ($data['meta'] ?? []));

            // Identifiers are set here rather than left to the model's creating hook, so an
            // entry is written even where model events are switched off.
            return AdminAuditLog::create([
                'uuid'         => (string) Str::uuid(),
                'public_id'    => AdminAuditLog::newPublicId(),
                'admin_uuid'   => $admin['uuid'],
                'admin_name'   => $admin['name'],
                'action'       => $action,
                'group'        => static::normalizeGroup($data['group'] ?? null, $action),
                'subject_type' => $subjectType,
                'subject_uuid' => $subjectUuid,
                'subject_name' => $subjectName !== null ? Str::limit((string) $subjectName, 250, '') : null,
                'company_uuid' => $companyUuid,
                'reason'       => $data['reason'] ?? null,
                'note'         => $data['note'] ?? null,
                'before'       => $before,
                'after'        => $after,
                'meta'         => static::mask($meta),
                'created_at'   => Carbon::now(),
            ]);
        } catch (\Throwable $e) {
            try {
                Log::warning('Admin audit entry could not be written.', ['action' => $action, 'error' => $e->getMessage()]);
            } catch (\Throwable $ignored) {
            }

            return null;
        }
    }

    /**
     * Run a settings write and record it with the changed settings before and after.
     *
     *     return AdminAudit::settings('mail', ['system.mail.mailer', 'system.mail.from'], function () { ... });
     *
     * Records `settings.<section>.updated` (unless `action` is given in $data). Only the keys
     * whose value changed are kept in before/after. Returns what the callback returns.
     *
     * @param array<int, string> $keys full setting keys (e.g. `system.mail.mailer`)
     */
    public static function settings(string $section, array $keys, callable $write, array $data = []): mixed
    {
        $before = static::snapshotSettings($keys);
        $result = $write();
        $after  = static::snapshotSettings($keys);

        [$changedBefore, $changedAfter] = static::changes($before, $after);

        static::record($data['action'] ?? ('settings.' . $section . '.updated'), array_merge([
            'subject_type' => 'setting',
            'subject_uuid' => $section,
            'subject_name' => Str::headline($section) . ' settings',
            'before'       => $changedBefore,
            'after'        => $changedAfter,
        ], $data));

        return $result;
    }

    /**
     * The stored values of setting rows, by key (missing rows are null).
     *
     * @param array<int, string> $keys
     *
     * @return array<string, mixed>
     */
    public static function snapshotSettings(array $keys): array
    {
        $snapshot = array_fill_keys($keys, null);

        try {
            Setting::query()->whereIn('key', $keys)->get(['key', 'value'])->each(function ($setting) use (&$snapshot) {
                $snapshot[$setting->key] = $setting->value;
            });
        } catch (\Throwable $e) {
            // no settings table: an empty snapshot
        }

        return $snapshot;
    }

    /**
     * Keep only the top-level keys whose values differ.
     *
     * @return array{0: array, 1: array}
     */
    public static function changes(array $before, array $after): array
    {
        $changedBefore = [];
        $changedAfter  = [];

        foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $key) {
            $old = $before[$key] ?? null;
            $new = $after[$key] ?? null;

            if (json_encode($old) !== json_encode($new)) {
                $changedBefore[$key] = $old;
                $changedAfter[$key]  = $new;
            }
        }

        return [$changedBefore, $changedAfter];
    }

    /**
     * Replace the values of secret fields (at any depth) with MASK. Empty values stay as they
     * are, so the log still shows whether a secret was set.
     */
    public static function mask(mixed $value, ?string $key = null): mixed
    {
        if ($key !== null && static::isSecretKey($key)) {
            return static::isEmptyValue($value) ? $value : static::MASK;
        }

        if (is_array($value)) {
            $masked = [];
            foreach ($value as $childKey => $child) {
                $masked[$childKey] = static::mask($child, is_string($childKey) ? $childKey : null);
            }

            return $masked;
        }

        if (is_string($value) && str_starts_with(ltrim($value), '-----BEGIN')) {
            return static::MASK;
        }

        return $value;
    }

    /**
     * Mask a before/after pair. A secret that changed reads MASK_CHANGED in `after`, so the log
     * shows that it changed without showing either value.
     *
     * @return array{0: mixed, 1: mixed}
     */
    public static function maskPair(mixed $before, mixed $after, ?string $key = null): array
    {
        if ($key !== null && static::isSecretKey($key)) {
            $maskedBefore = static::isEmptyValue($before) ? $before : static::MASK;
            $maskedAfter  = static::isEmptyValue($after) ? $after : static::MASK;
            if ($maskedAfter === static::MASK && json_encode($before) !== json_encode($after)) {
                $maskedAfter = static::MASK_CHANGED;
            }

            return [$maskedBefore, $maskedAfter];
        }

        if (is_array($before) && is_array($after)) {
            $maskedBefore = [];
            $maskedAfter  = [];
            foreach (array_unique(array_merge(array_keys($before), array_keys($after))) as $childKey) {
                $inBefore = array_key_exists($childKey, $before);
                $inAfter  = array_key_exists($childKey, $after);
                [$b, $a]  = static::maskPair($before[$childKey] ?? null, $after[$childKey] ?? null, is_string($childKey) ? $childKey : null);
                if ($inBefore) {
                    $maskedBefore[$childKey] = $b;
                }
                if ($inAfter) {
                    $maskedAfter[$childKey] = $a;
                }
            }

            return [$maskedBefore, $maskedAfter];
        }

        return [static::mask($before, $key), static::mask($after, $key)];
    }

    public static function isSecretKey(string $key): bool
    {
        return (bool) preg_match(static::SECRET_KEY_PATTERN, $key);
    }

    /**
     * The group for an action: the given one when valid, otherwise by the action's first segment.
     */
    public static function groupFor(string $action, string $default = 'platform'): string
    {
        $prefix = Str::before($action, '.');

        return static::$groupPrefixes[$prefix] ?? $default;
    }

    /**
     * Let an extension file its actions under a group, e.g. registerGroupPrefix('fleet-ops', 'extensions').
     */
    public static function registerGroupPrefix(string $prefix, string $group): void
    {
        static::$groupPrefixes[$prefix] = in_array($group, static::GROUPS, true) ? $group : 'extensions';
    }

    /**
     * Name a model class's subject type, e.g. registerSubjectType(Vehicle::class, 'vehicle').
     */
    public static function registerSubjectType(string $class, string $type): void
    {
        static::$subjectTypes[$class] = $type;
    }

    public static function subjectType(Model $model): string
    {
        foreach (static::$subjectTypes as $class => $type) {
            if ($model instanceof $class) {
                return $type;
            }
        }

        return Str::snake(class_basename($model));
    }

    public static function subjectName(Model $model): ?string
    {
        foreach (['name', 'title', 'email', 'public_id'] as $attribute) {
            $value = $model->getAttribute($attribute);
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }

        return null;
    }

    protected static function normalizeGroup(?string $group, string $action): string
    {
        if ($group !== null && in_array($group, static::GROUPS, true)) {
            return $group;
        }

        return static::groupFor($action);
    }

    /**
     * @return array{uuid: ?string, name: ?string}
     */
    protected static function resolveAdmin(mixed $admin, ?Request $request): array
    {
        if (!$admin instanceof User) {
            $admin = $request?->user();
        }

        if (!$admin instanceof User) {
            try {
                $admin = auth()->user();
                // @codeCoverageIgnoreStart
                // auth() throws only without an auth binding (a console worker); the test harness
                // defines auth() as a session read that cannot throw.
            } catch (\Throwable $e) {
                $admin = null;
            }
            // @codeCoverageIgnoreEnd
        }

        if ($admin instanceof User) {
            return ['uuid' => $admin->uuid, 'name' => $admin->name ?? $admin->email];
        }

        if (is_array($admin)) {
            return ['uuid' => $admin['uuid'] ?? null, 'name' => $admin['name'] ?? null];
        }

        return ['uuid' => null, 'name' => null];
    }

    /**
     * Whether the audit table exists. Checked on each write: admin writes are rare, and a
     * remembered answer would outlive a migration in a long-running worker.
     */
    public static function tableExists(): bool
    {
        try {
            $model = new AdminAuditLog();

            return $model->getConnection()->getSchemaBuilder()->hasTable($model->getTable());
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected static function currentRequest(): ?Request
    {
        try {
            $request = app('request');

            return $request instanceof Request ? $request : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    protected static function isEmptyValue(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
    }
}
