<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Support\FleetbaseBlog;
use Fleetbase\Support\Http;
use Fleetbase\Types\Country;
use Fleetbase\Types\Currency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class LookupController extends Controller
{
    /**
     * Query and search font awesome icons.
     *
     * @return \Illuminate\Http\Response
     */
    public function fontAwesomeIcons(Request $request)
    {
        $query  = $request->input('query');
        $id     = $request->input('id');
        $prefix = $request->input('prefix');
        $limit  = $request->input('limit');

        $content = $this->fetchFontAwesomeIconMetadata();
        $json    = json_decode($content);
        $icons   = [];

        $count = 0;

        if ($query) {
            $query = strtolower($query);
        }

        foreach ($json as $icon => $value) {
            $searchTerms = [...$value->search->terms, strtolower($value->label)];

            if (
                $query && collect($searchTerms)->every(
                    function ($term) use ($query) {
                        return !Str::contains($term, $query);
                    }
                )
            ) {
                continue;
            }

            if ($limit && $count >= $limit) {
                break;
            }

            if ($id && $id !== $icon) {
                continue;
            }

            foreach ($value->styles as $style) {
                $iconPrefix = 'fa' . substr($style, 0, 1);

                if ($prefix && $prefix !== $iconPrefix) {
                    continue;
                }

                $icons[] = [
                    'prefix' => $iconPrefix,
                    'label'  => $value->label,
                    'id'     => $icon,
                ];
            }

            $count++;
        }

        return $icons;
    }

    protected function fetchFontAwesomeIconMetadata(): string
    {
        // Network boundary; tests override this method and cover icon filtering.
        // @codeCoverageIgnoreStart
        return file_get_contents('https://raw.githubusercontent.com/FortAwesome/Font-Awesome/master/metadata/icons.json');
        // @codeCoverageIgnoreEnd
    }

    /**
     * Request IP lookup on user client.
     *
     * @return \Illuminate\Http\Response
     */
    public function whois(Request $request)
    {
        try {
            $info = Http::lookupIp($request);
        } catch (\Exception $e) {
            return response()->error($e->getMessage());
        }

        return response()->json($info);
    }

    /**
     * Get all countries with search enabled.
     *
     * @return \Illuminate\Http\Response
     */
    public function currencies(Request $request)
    {
        $query = strtolower($request->input('query'));

        $currencies = Currency::filter(
            function ($currency) use ($query) {
                if ($query) {
                    return Str::contains(strtolower($currency->getCode()), $query) || Str::contains(strtolower($currency->getTitle()), $query);
                }

                return true;
            }
        );

        return response()->json($currencies);
    }

    /**
     * Get all countries with search enabled.
     *
     * @return \Illuminate\Http\Response
     */
    public function countries(Request $request)
    {
        $query   = strtolower($request->input('query', null));
        $simple  = $request->boolean('simple');
        $columns = $request->inputArray('columns');
        $only    = array_map(fn ($s) => strtolower($s), $request->inputArray('only'));
        $except  = array_map(fn ($s) => strtolower($s), $request->inputArray('except'));

        // The list is static package data and the same for every caller: the answer for
        // each combination of options is built once and kept, and browsers may keep it too.
        $cacheKey = 'lookup:countries:' . md5(json_encode([$query, $simple, $columns, $only, $except]));
        $json     = Cache::remember($cacheKey, now()->addDay(), fn () => $this->buildCountries($query, $simple, $columns, $only, $except)->toJson());

        return JsonResponse::fromJsonString($json)->header('Cache-Control', 'public, max-age=86400');
    }

    /**
     * The countries matching the lookup options.
     */
    protected function buildCountries(string $query, bool $simple, array $columns, array $only, array $except): \Illuminate\Support\Collection
    {
        $countries = Country::search($query);

        if ($columns) {
            $countries = $countries->map(
                function ($country) use ($columns) {
                    return $country->only($columns);
                }
            );
        }

        if ($simple) {
            $countries = $countries->map(
                function ($country) {
                    return $country->simple();
                }
            );
        }

        if ($only) {
            $countries = $countries->filter(function ($country) use ($only) {
                return in_array(strtolower(data_get($country, 'cca2')), $only);
            });
        }

        if ($except) {
            $countries = $countries->filter(function ($country) use ($except) {
                return !in_array(strtolower(data_get($country, 'cca2')), $except);
            });
        }

        return $countries->values();
    }

    /**
     * Lookup a country by it's country or currency code.
     *
     * @param string $code
     *
     * @return \Illuminate\Http\Response
     */
    public function country($code, Request $request)
    {
        $simple  = $request->boolean('simple', true);
        $country = Country::getByIso2($code);

        if ($simple && $country) {
            $country = $country->simple();
        }

        return response()->json($country);
    }

    /**
     * Pull the Fleetbase.io blog RSS feed with aggressive caching.
     *
     * @return \Illuminate\Http\Response
     */
    public function fleetbaseBlog(Request $request)
    {
        $limit    = max(1, min($request->integer('limit', 6), 20));
        $cacheKey = $this->getFleetbaseBlogCacheKey($limit);
        $cacheTTL = now()->addDays(1);

        // Try to get from cache
        $posts = Cache::remember($cacheKey, $cacheTTL, function () use ($limit) {
            return $this->fetchBlogPosts($limit);
        });

        // If cache failed and we have no posts, try to fetch directly
        if (empty($posts)) {
            Log::warning('[Blog] Cache miss and fetch failed, attempting direct fetch');
            $posts = $this->fetchBlogPosts($limit);
        }

        // Return cached response with HTTP cache headers
        return response()->json($posts)
            ->header('Cache-Control', 'public, max-age=345600') // 4 days in seconds
            ->header('X-Cache-Status', Cache::has($cacheKey) ? 'HIT' : 'MISS');
    }

    /**
     * Fetch blog posts from RSS feed.
     */
    protected function fetchBlogPosts(int $limit): array
    {
        $limit  = max(1, min($limit, 20));
        $rssUrl = $this->getFleetbaseBlogFeedUrl();
        $posts  = [];

        try {
            // Use HTTP client with timeout instead of simplexml_load_file
            $response = \Illuminate\Support\Facades\Http::timeout(5) // 5 second timeout
                ->retry(2, 100) // Retry twice with 100ms delay
                ->get($rssUrl);

            // PendingRequest::retry() throws final unsuccessful responses by
            // default, so this branch is only reachable if that behavior changes.
            // @codeCoverageIgnoreStart
            if (!$response->successful()) {
                Log::error('[Blog] Failed to fetch RSS feed', [
                    'status' => $response->status(),
                    'url'    => $rssUrl,
                ]);

                return [];
            }
            // @codeCoverageIgnoreEnd

            $posts = $this->parseBlogPostsFromRss($response->body(), $limit);

            Log::info('[Blog] Successfully fetched blog posts', ['count' => count($posts)]);
        } catch (\Exception $e) {
            Log::error('[Blog] Exception fetching RSS feed', [
                'error' => $e->getMessage(),
                'url'   => $rssUrl,
            ]);
        }

        return array_slice($posts, 0, $limit);
    }

    /**
     * Parse blog posts from an RSS payload.
     */
    protected function parseBlogPostsFromRss(string $rssXml, int $limit): array
    {
        return FleetbaseBlog::parseRss($rssXml, $limit, $this->getFleetbaseBlogUrl());
    }

    /**
     * Get the cache key for the Fleetbase blog feed.
     */
    protected function getFleetbaseBlogCacheKey(int $limit): string
    {
        $sourceHash = md5($this->getFleetbaseBlogFeedUrl() . '|' . $this->getFleetbaseBlogUrl());

        return "fleetbase_blog_posts_{$limit}_{$sourceHash}";
    }

    /**
     * Get the public Fleetbase blog RSS feed URL.
     */
    protected function getFleetbaseBlogFeedUrl(): string
    {
        return FleetbaseBlog::getFeedUrl();
    }

    /**
     * Get the canonical Fleetbase blog URL.
     */
    protected function getFleetbaseBlogUrl(): string
    {
        return FleetbaseBlog::getBlogUrl();
    }

    /**
     * Rewrite Ghost publication links to the canonical Fleetbase.io blog URL.
     */
    protected function normalizeFleetbaseBlogLink(?string $link): string
    {
        return FleetbaseBlog::normalizeLink($link, $this->getFleetbaseBlogUrl());
    }

    /**
     * Manually refresh blog cache (can be called via webhook or admin panel).
     *
     * @return \Illuminate\Http\Response
     */
    public function refreshBlogCache()
    {
        // Clear all blog caches
        Cache::forget($this->getFleetbaseBlogCacheKey(6));
        Cache::forget($this->getFleetbaseBlogCacheKey(10));
        Cache::forget($this->getFleetbaseBlogCacheKey(20));

        // Warm up cache with default limit
        $posts = $this->fetchBlogPosts(6);
        Cache::put($this->getFleetbaseBlogCacheKey(6), $posts, now()->addDays(4));

        return response()->json([
            'status'      => 'success',
            'message'     => 'Blog cache refreshed',
            'posts_count' => count($posts),
        ]);
    }

    /**
     * Get a list of all timezones.
     *
     * @return \Illuminate\Http\Response
     */
    public function timezones()
    {
        $timezones = \DateTimeZone::listIdentifiers();

        return response()->json($timezones);
    }
}
