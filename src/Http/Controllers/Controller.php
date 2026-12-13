<?php

namespace Fleetbase\Http\Controllers;

use Composer\InstalledVersions;
use Fleetbase\Support\UpdateChecker;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Foundation\Bus\DispatchesJobs;
use Illuminate\Foundation\Validation\ValidatesRequests;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller as BaseController;

class Controller extends BaseController
{
    use AuthorizesRequests;
    use DispatchesJobs;
    use ValidatesRequests;

    /**
     * Welcome message only.
     */
    public function hello(Request $request)
    {
        $response = [
            'message'   => 'Fleetbase API',
            'version'   => config('fleetbase.api.version'),
            'fleetbase' => UpdateChecker::reportedVersion(),
            'ms'        => microtime(true) - $request->attributes->get('request_start_time'),
        ];

        // Installed package versions are opt-in (`GET /?packages=1`) to keep the
        // default response small. To include them by default, change `false` to
        // `true`; `?packages=0` would then leave them out.
        if ($request->boolean('packages', false)) {
            $response['packages'] = static::fleetbasePackageVersions();
        }

        return response()->json($response);
    }

    /**
     * The installed `fleetbase/*` Composer packages and their versions, such as
     * `['fleetbase/core-api' => '2.0.9', 'fleetbase/fleetops-api' => '0.7.5']`.
     *
     * Returned by the home response when asked for with `?packages=1`. Apps
     * built for Fleetbase (AppHelm reads this) compare these against the
     * minimum package versions they need. A leading `v` is stripped, packages
     * with no version (replaced or provided ones) are left out, and the root
     * project is left out because its version isn't a release.
     *
     * @param array<string, string|null>|null $installed package name => pretty version; read from Composer when null
     *
     * @return array<string, string>
     */
    public static function fleetbasePackageVersions(?array $installed = null): array
    {
        if ($installed === null) {
            $installed = [];
            $root      = InstalledVersions::getRootPackage()['name'] ?? null;

            foreach (InstalledVersions::getInstalledPackages() as $name) {
                if ($name === $root || !str_starts_with($name, 'fleetbase/')) {
                    continue;
                }

                $installed[$name] = InstalledVersions::getPrettyVersion($name);
            }
        }

        $packages = [];
        foreach ($installed as $name => $version) {
            if (!is_string($name) || !str_starts_with($name, 'fleetbase/') || !is_string($version) || $version === '') {
                continue;
            }

            $packages[$name] = preg_replace('/^v(?=\d)/i', '', $version);
        }

        ksort($packages);

        return $packages;
    }

    /**
     * Response time only.
     */
    public function time(Request $request)
    {
        return response()->json(
            [
                'ms' => microtime(true) - $request->attributes->get('request_start_time'),
            ]
        );
    }

    /**
     * Use this route for arbitrary testing.
     */
    public function test(Request $request)
    {
        return response()->json([
            'status' => 'ok',
            'ms'     => microtime(true) - $request->attributes->get('request_start_time'),
        ]);
    }
}
