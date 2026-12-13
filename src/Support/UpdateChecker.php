<?php

namespace Fleetbase\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Tells an administrator when this install is behind the latest Fleetbase release.
 *
 * The check reads the public release manifest (a plain GET, nothing about the install
 * is sent) and compares it with the running version. It only ever informs: nothing
 * here blocks a request, and a manifest that cannot be reached or parsed leaves the
 * install exactly as it was. UPDATE_CHECK_ENABLED=false turns it off entirely.
 *
 * Manifest shape:
 *
 *     {
 *       "version": "0.9.4",
 *       "released_at": "2026-12-01T10:00:00Z",
 *       "release_notes_url": "https://github.com/fleetbase/fleetbase/releases/tag/v0.9.4",
 *       "upgrade_guide_url": "https://docs.fleetbase.io/...",
 *       "minimum_supported": "0.8.0",
 *       "security": [{ "fixed_in": "0.9.2", "summary": "...", "url": "https://github.com/..." }]
 *     }
 */
class UpdateChecker
{
    /**
     * Where the last evaluated status is kept.
     */
    public const CACHE_KEY = 'fleetbase:update-status';

    /**
     * The manifest Fleetbase serves, built from the public GitHub releases and
     * security advisories of fleetbase/fleetbase.
     */
    public const DEFAULT_MANIFEST_URL = 'https://api.fleetbase.io/__/releases/manifest';

    /**
     * Links from the manifest are shown to administrators, so only these hosts
     * (and their subdomains) are passed through. Anything else is dropped.
     */
    protected const TRUSTED_LINK_HOSTS = ['github.com', 'fleetbase.io'];

    /**
     * Whether the update check runs at all.
     */
    public static function isEnabled(): bool
    {
        return filter_var(config('fleetbase.updates.enabled', true), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The manifest to read.
     */
    public static function manifestUrl(): string
    {
        $url = config('fleetbase.updates.manifest_url');

        return is_string($url) && $url !== '' ? $url : static::DEFAULT_MANIFEST_URL;
    }

    /**
     * The running Fleetbase version: the one stamped into the build, else the
     * console's package version on a source install. Null when neither is known,
     * in which case no notice is raised rather than a wrong one.
     */
    public static function currentVersion(): ?string
    {
        return static::normalizeVersion(config('fleetbase.updates.current_version')) ?? static::versionFromSource();
    }

    /**
     * The status for the administrator, from cache unless it is missing, stale,
     * taken for a different running version, or a refresh is asked for.
     */
    public static function status(bool $refresh = false): array
    {
        $current = static::currentVersion();

        if (!static::isEnabled()) {
            return array_merge(static::evaluate($current, null), ['enabled' => false]);
        }

        $cached = $refresh ? null : Cache::get(static::CACHE_KEY);
        if (is_array($cached) && ($cached['current'] ?? null) === $current) {
            return $cached;
        }

        $status               = static::evaluate($current, static::fetchManifest());
        $status['checked_at'] = Carbon::now()->toIso8601String();

        // A failed check is retried sooner than a good answer is refreshed.
        Cache::put(static::CACHE_KEY, $status, Carbon::now()->addHours($status['checked'] ? 12 : 1));

        return $status;
    }

    /**
     * Fetch the release manifest; null when it cannot be reached or is not JSON.
     */
    public static function fetchManifest(): ?array
    {
        try {
            $response = Http::timeout(5)->acceptJson()->get(static::manifestUrl());
            $manifest = $response->successful() ? $response->json() : null;

            if (is_array($manifest)) {
                return $manifest;
            }

            Log::warning('[UpdateChecker] Release manifest unavailable.', ['status' => $response->status()]);
        } catch (\Throwable $e) {
            Log::warning('[UpdateChecker] Release manifest lookup failed.', ['error' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * Compare a running version with a manifest.
     *
     * `level` is what the console acts on: `none`, `info` (a newer release
     * exists), `warning` (the running version is no longer supported) or
     * `critical` (a security fix is missing from the running version).
     */
    public static function evaluate(?string $current, ?array $manifest): array
    {
        $status = [
            'enabled'             => true,
            'checked'             => false,
            'checked_at'          => null,
            'current'             => $current,
            'latest'              => null,
            'released_at'         => null,
            'minimum_supported'   => null,
            'update_available'    => false,
            'unsupported'         => false,
            'security'            => false,
            'security_advisories' => [],
            'level'               => 'none',
            'release_notes_url'   => null,
            'upgrade_guide_url'   => null,
        ];

        $latest = static::normalizeVersion($manifest['version'] ?? null);
        if ($latest === null) {
            return $status;
        }

        $releasedAt = $manifest['released_at'] ?? null;

        $status['checked']           = true;
        $status['latest']            = $latest;
        $status['released_at']       = is_string($releasedAt) ? static::plainText($releasedAt, 40) : null;
        $status['minimum_supported'] = static::normalizeVersion($manifest['minimum_supported'] ?? null);
        $status['release_notes_url'] = static::trustedUrl($manifest['release_notes_url'] ?? null);
        $status['upgrade_guide_url'] = static::trustedUrl($manifest['upgrade_guide_url'] ?? null);

        if ($current === null) {
            return $status;
        }

        $status['update_available']    = version_compare($current, $latest, '<');
        $status['unsupported']         = $status['minimum_supported'] !== null && version_compare($current, $status['minimum_supported'], '<');
        $status['security_advisories'] = static::advisoriesFor($current, $manifest['security'] ?? []);
        $status['security']            = $status['security_advisories'] !== [];

        if ($status['security']) {
            $status['level'] = 'critical';
        } elseif ($status['unsupported']) {
            $status['level'] = 'warning';
        } elseif ($status['update_available']) {
            $status['level'] = 'info';
        }

        return $status;
    }

    /**
     * A bare version ("v0.9.4" becomes "0.9.4"); null for anything that is not one.
     */
    public static function normalizeVersion(mixed $version): ?string
    {
        if (!is_string($version)) {
            return null;
        }

        $version = ltrim(trim($version), 'vV');

        return preg_match('/^\d+\.\d+(\.\d+){0,2}(-[0-9A-Za-z.]+)?$/', $version) === 1 ? $version : null;
    }

    /**
     * The advisories fixed in a release newer than the running one.
     */
    protected static function advisoriesFor(string $current, mixed $advisories): array
    {
        $missing = [];

        foreach (is_array($advisories) ? $advisories : [] as $advisory) {
            $fixedIn = static::normalizeVersion(is_array($advisory) ? ($advisory['fixed_in'] ?? null) : null);
            if ($fixedIn === null || !version_compare($current, $fixedIn, '<')) {
                continue;
            }

            $summary   = $advisory['summary'] ?? null;
            $missing[] = [
                'fixed_in' => $fixedIn,
                'summary'  => is_string($summary) ? static::plainText($summary, 280) : null,
                'url'      => static::trustedUrl($advisory['url'] ?? null),
            ];
        }

        return $missing;
    }

    /**
     * An https link to a trusted host, or null.
     */
    protected static function trustedUrl(mixed $url): ?string
    {
        if (!is_string($url)) {
            return null;
        }

        $parts = parse_url($url);
        $host  = is_array($parts) ? strtolower($parts['host'] ?? '') : '';

        if ($host === '' || strtolower($parts['scheme'] ?? '') !== 'https') {
            return null;
        }

        foreach (static::TRUSTED_LINK_HOSTS as $trusted) {
            if ($host === $trusted || str_ends_with($host, '.' . $trusted)) {
                return $url;
            }
        }

        return null;
    }

    /**
     * Manifest text reduced to a short plain string.
     */
    protected static function plainText(string $text, int $limit): string
    {
        return mb_substr(trim(strip_tags($text)), 0, $limit);
    }

    /**
     * The version of a source install, read from the console's package file.
     */
    protected static function versionFromSource(): ?string
    {
        $file = config('fleetbase.updates.version_file');
        if (!is_string($file) || !is_file($file)) {
            return null;
        }

        $package = json_decode((string) file_get_contents($file), true);

        return static::normalizeVersion(is_array($package) ? ($package['version'] ?? null) : null);
    }
}
