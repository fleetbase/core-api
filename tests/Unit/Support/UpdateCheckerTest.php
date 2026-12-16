<?php

use Fleetbase\Console\Commands\CheckForUpdates;
use Fleetbase\Http\Controllers\Internal\v1\UpdateController;
use Fleetbase\Http\Requests\AdminRequest;
use Fleetbase\Support\UpdateChecker;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository as CacheRepository;
use Illuminate\Container\Container;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Psr\Log\NullLogger;

const UPDATE_CHECKER_MANIFEST_URL = 'https://releases.fleetbase.test/release-manifest.json';

class CheckForUpdatesOutputFake extends CheckForUpdates
{
    public array $messages = [];

    public function info($string, $verbosity = null): void
    {
        $this->messages[] = ['info', $string];
    }

    public function error($string, $verbosity = null): void
    {
        $this->messages[] = ['error', $string];
    }
}

function update_checker_fixture(array $config = []): void
{
    $container = bind_test_container(array_merge([
        'fleetbase.updates.enabled'         => true,
        'fleetbase.updates.manifest_url'    => UPDATE_CHECKER_MANIFEST_URL,
        'fleetbase.updates.current_version' => '0.9.0',
        'fleetbase.updates.version_file'    => null,
    ], $config));

    $container->instance(HttpFactory::class, new HttpFactory());
    $container->instance('cache', new CacheRepository(new ArrayStore()));
    $container->instance('log', new NullLogger());
    Facade::clearResolvedInstances();
}

function update_checker_manifest(array $overrides = []): array
{
    return array_merge([
        'version'           => 'v0.9.4',
        'released_at'       => '2025-01-15',
        'release_notes_url' => 'https://github.com/fleetbase/fleetbase/releases/tag/v0.9.4',
        'upgrade_guide_url' => 'https://docs.fleetbase.io/upgrading',
        'minimum_supported' => '0.8.0',
        'security'          => [],
    ], $overrides);
}

function update_checker_version_file(string $contents): string
{
    $file = tempnam(sys_get_temp_dir(), 'fleetbase-version-');
    file_put_contents($file, $contents);

    return $file;
}

afterEach(function () {
    Facade::clearResolvedInstances();
});

test('update checker reports nothing to do when the running version is the latest', function () {
    $status = UpdateChecker::evaluate('0.9.4', update_checker_manifest());

    expect($status)->toMatchArray([
        'enabled'             => true,
        'checked'             => true,
        'current'             => '0.9.4',
        'latest'              => '0.9.4',
        'released_at'         => '2025-01-15',
        'minimum_supported'   => '0.8.0',
        'update_available'    => false,
        'unsupported'         => false,
        'security'            => false,
        'security_advisories' => [],
        'level'               => 'none',
        'release_notes_url'   => 'https://github.com/fleetbase/fleetbase/releases/tag/v0.9.4',
        'upgrade_guide_url'   => 'https://docs.fleetbase.io/upgrading',
    ]);
});

test('update checker reports a newer release as information', function () {
    $status = UpdateChecker::evaluate('0.9.0', update_checker_manifest());

    expect($status['update_available'])->toBeTrue()
        ->and($status['unsupported'])->toBeFalse()
        ->and($status['security'])->toBeFalse()
        ->and($status['level'])->toBe('info');
});

test('update checker warns when the running version is older than the oldest supported release', function () {
    $status = UpdateChecker::evaluate('0.7.9', update_checker_manifest());

    expect($status['update_available'])->toBeTrue()
        ->and($status['unsupported'])->toBeTrue()
        ->and($status['level'])->toBe('warning');
});

test('update checker is critical only for security fixes the running version is missing', function () {
    $status = UpdateChecker::evaluate('0.9.1', update_checker_manifest([
        'security' => [
            ['fixed_in' => '0.9.0', 'summary' => 'Already fixed here', 'url' => 'https://github.com/fleetbase/fleetbase/security/advisories/1'],
            ['fixed_in' => 'v0.9.2', 'summary' => ' <b>Token</b> leak in webhooks ', 'url' => 'https://github.com/fleetbase/fleetbase/security/advisories/2'],
            ['fixed_in' => '0.9.3', 'summary' => ['not', 'text'], 'url' => 'https://evil.example/advisory'],
            ['fixed_in' => 'soon', 'summary' => 'Unusable entry'],
            'not an advisory',
        ],
    ]));

    expect($status['security'])->toBeTrue()
        ->and($status['level'])->toBe('critical')
        ->and($status['security_advisories'])->toBe([
            ['fixed_in' => '0.9.2', 'summary' => 'Token leak in webhooks', 'url' => 'https://github.com/fleetbase/fleetbase/security/advisories/2'],
            ['fixed_in' => '0.9.3', 'summary' => null, 'url' => null],
        ]);
});

test('update checker ignores a security list that is not a list', function () {
    $status = UpdateChecker::evaluate('0.9.0', update_checker_manifest(['security' => 'none']));

    expect($status['security_advisories'])->toBe([])
        ->and($status['level'])->toBe('info');
});

test('update checker only passes through https links to trusted hosts', function (mixed $url, ?string $expected) {
    $status = UpdateChecker::evaluate('0.9.0', update_checker_manifest(['release_notes_url' => $url]));

    expect($status['release_notes_url'])->toBe($expected);
})->with([
    'github'           => ['https://github.com/fleetbase/fleetbase/releases', 'https://github.com/fleetbase/fleetbase/releases'],
    'fleetbase'        => ['https://fleetbase.io/changelog', 'https://fleetbase.io/changelog'],
    'subdomain'        => ['https://docs.fleetbase.io/upgrading', 'https://docs.fleetbase.io/upgrading'],
    'plain http'       => ['http://github.com/fleetbase/fleetbase', null],
    'other host'       => ['https://example.com/release', null],
    'lookalike host'   => ['https://github.com.example.com/release', null],
    'lookalike suffix' => ['https://notfleetbase.io/release', null],
    'script scheme'    => ['javascript:alert(1)', null],
    'no host'          => ['/releases', null],
    'not a string'     => [['https://github.com'], null],
    'missing'          => [null, null],
]);

test('update checker reports the latest release without flags when the running version is unknown', function () {
    $status = UpdateChecker::evaluate(null, update_checker_manifest(['released_at' => 20250115]));

    expect($status['checked'])->toBeTrue()
        ->and($status['current'])->toBeNull()
        ->and($status['latest'])->toBe('0.9.4')
        ->and($status['released_at'])->toBeNull()
        ->and($status['update_available'])->toBeFalse()
        ->and($status['level'])->toBe('none');
});

test('update checker stays unchecked without a usable manifest', function (?array $manifest) {
    $status = UpdateChecker::evaluate('0.9.0', $manifest);

    expect($status['checked'])->toBeFalse()
        ->and($status['latest'])->toBeNull()
        ->and($status['level'])->toBe('none');
})->with([
    'no manifest'    => [null],
    'empty manifest' => [[]],
    'bad version'    => [['version' => 'latest']],
    'not a string'   => [['version' => 94]],
]);

test('update checker normalizes version strings', function () {
    expect(UpdateChecker::normalizeVersion('v0.9.4'))->toBe('0.9.4')
        ->and(UpdateChecker::normalizeVersion(' V2.0 '))->toBe('2.0')
        ->and(UpdateChecker::normalizeVersion('1.2.3.4'))->toBe('1.2.3.4')
        ->and(UpdateChecker::normalizeVersion('1.0.0-beta.1'))->toBe('1.0.0-beta.1')
        ->and(UpdateChecker::normalizeVersion('1'))->toBeNull()
        ->and(UpdateChecker::normalizeVersion('1.0.0; rm -rf'))->toBeNull()
        ->and(UpdateChecker::normalizeVersion(''))->toBeNull()
        ->and(UpdateChecker::normalizeVersion(null))->toBeNull();
});

test('update checker falls back to the default manifest url', function () {
    update_checker_fixture(['fleetbase.updates.manifest_url' => '']);

    expect(UpdateChecker::manifestUrl())->toBe(UpdateChecker::DEFAULT_MANIFEST_URL);

    update_checker_fixture();

    expect(UpdateChecker::manifestUrl())->toBe(UPDATE_CHECKER_MANIFEST_URL);
});

test('update checker prefers the stamped version and falls back to the source version file', function () {
    $file = update_checker_version_file(json_encode(['name' => '@fleetbase/console', 'version' => '0.8.3']));

    try {
        update_checker_fixture(['fleetbase.updates.version_file' => $file]);
        expect(UpdateChecker::currentVersion())->toBe('0.9.0');

        update_checker_fixture(['fleetbase.updates.current_version' => null, 'fleetbase.updates.version_file' => $file]);
        expect(UpdateChecker::currentVersion())->toBe('0.8.3');

        update_checker_fixture(['fleetbase.updates.current_version' => 'not-a-version', 'fleetbase.updates.version_file' => $file]);
        expect(UpdateChecker::currentVersion())->toBe('0.8.3');
    } finally {
        unlink($file);
    }
});

test('update checker does not guess a version it cannot read', function () {
    $file = update_checker_version_file('not json');

    try {
        update_checker_fixture(['fleetbase.updates.current_version' => null, 'fleetbase.updates.version_file' => $file]);
        expect(UpdateChecker::currentVersion())->toBeNull();

        update_checker_fixture(['fleetbase.updates.current_version' => null, 'fleetbase.updates.version_file' => $file . '.missing']);
        expect(UpdateChecker::currentVersion())->toBeNull();

        update_checker_fixture(['fleetbase.updates.current_version' => null]);
        expect(UpdateChecker::currentVersion())->toBeNull();
    } finally {
        unlink($file);
    }
});

test('reported version is the stamped version, else the console package version, else the configured default', function () {
    $file = update_checker_version_file(json_encode(['name' => '@fleetbase/console', 'version' => '0.9.6']));

    try {
        // FLEETBASE_VERSION stamped by the build wins over the package file.
        update_checker_fixture(['fleetbase.updates.current_version' => '0.9.0', 'fleetbase.updates.version_file' => $file, 'fleetbase.version' => '0.9.0']);
        expect(UpdateChecker::reportedVersion())->toBe('0.9.0');

        update_checker_fixture(['fleetbase.updates.current_version' => 'v0.9.1', 'fleetbase.updates.version_file' => $file, 'fleetbase.version' => 'v0.9.1']);
        expect(UpdateChecker::reportedVersion())->toBe('0.9.1');

        // A source install without FLEETBASE_VERSION reports the console's package version, not the old default.
        update_checker_fixture(['fleetbase.updates.current_version' => null, 'fleetbase.updates.version_file' => $file, 'fleetbase.version' => '0.7.1']);
        expect(UpdateChecker::reportedVersion())->toBe('0.9.6');

        // Neither known: the configured version, as before.
        update_checker_fixture(['fleetbase.updates.current_version' => null, 'fleetbase.updates.version_file' => $file . '.missing', 'fleetbase.version' => '0.7.1']);
        expect(UpdateChecker::reportedVersion())->toBe('0.7.1');

        update_checker_fixture(['fleetbase.updates.current_version' => null, 'fleetbase.updates.version_file' => null, 'fleetbase.version' => '0.7.1']);
        expect(UpdateChecker::reportedVersion())->toBe('0.7.1');
    } finally {
        unlink($file);
    }
});

test('source version is kept in the cache until the package file changes', function () {
    $file = update_checker_version_file(json_encode(['version' => '0.9.6']));

    try {
        update_checker_fixture(['fleetbase.updates.current_version' => null, 'fleetbase.updates.version_file' => $file]);
        expect(UpdateChecker::reportedVersion())->toBe('0.9.6');

        // Same size and modified time: served from the cache, the file is not read again.
        $mtime = filemtime($file);
        file_put_contents($file, json_encode(['version' => '0.9.7']));
        touch($file, $mtime);
        clearstatcache();
        expect(UpdateChecker::reportedVersion())->toBe('0.9.6');

        // An upgrade rewrites the file: the new version is reported straight away.
        touch($file, $mtime + 60);
        clearstatcache();
        expect(UpdateChecker::reportedVersion())->toBe('0.9.7');
    } finally {
        unlink($file);
    }
});

test('source version is read directly when the cache cannot be used', function () {
    $file = update_checker_version_file(json_encode(['version' => '0.9.6']));

    try {
        update_checker_fixture(['fleetbase.updates.current_version' => null, 'fleetbase.updates.version_file' => $file]);
        Container::getInstance()->instance('cache', new class {
            public function remember(): never
            {
                throw new RuntimeException('cache store is down');
            }
        });
        Facade::clearResolvedInstances();

        expect(UpdateChecker::reportedVersion())->toBe('0.9.6');
    } finally {
        unlink($file);
    }
});

test('update checker does not read the manifest when disabled', function () {
    update_checker_fixture(['fleetbase.updates.enabled' => 'false']);
    Http::fake();

    $status = UpdateChecker::status();

    expect(UpdateChecker::isEnabled())->toBeFalse()
        ->and($status['enabled'])->toBeFalse()
        ->and($status['checked'])->toBeFalse()
        ->and($status['current'])->toBe('0.9.0');

    Http::assertNothingSent();
});

test('update checker caches the status until a refresh or a version change', function () {
    update_checker_fixture();
    Http::fake([UPDATE_CHECKER_MANIFEST_URL => Http::response(update_checker_manifest(), 200)]);

    $first  = UpdateChecker::status();
    $second = UpdateChecker::status();

    expect($first['level'])->toBe('info')
        ->and($first['checked_at'])->not->toBeNull()
        ->and($second)->toBe($first);
    Http::assertSentCount(1);

    UpdateChecker::status(true);
    Http::assertSentCount(2);

    // An upgrade changes the running version, so the status cached for the old one is not served.
    config(['fleetbase.updates.current_version' => '0.9.4']);

    expect(UpdateChecker::status()['level'])->toBe('none');
    Http::assertSentCount(3);
});

test('update checker leaves the install alone when the manifest cannot be read', function (string $failure) {
    update_checker_fixture();

    match ($failure) {
        'server error' => Http::fake([UPDATE_CHECKER_MANIFEST_URL => Http::response('down', 503)]),
        'not json'     => Http::fake([UPDATE_CHECKER_MANIFEST_URL => Http::response('<html></html>', 200)]),
        'unreachable'  => Http::fake(function () {
            throw new RuntimeException('connection refused');
        }),
    };

    $status = UpdateChecker::status();

    expect($status['enabled'])->toBeTrue()
        ->and($status['checked'])->toBeFalse()
        ->and($status['level'])->toBe('none')
        ->and($status['checked_at'])->not->toBeNull()
        ->and(Cache::get(UpdateChecker::CACHE_KEY))->toBe($status);
})->with(['server error', 'not json', 'unreachable']);

test('updates check command reports each outcome', function (array $config, ?array $manifest, array $messages) {
    update_checker_fixture($config);
    Http::fake([UPDATE_CHECKER_MANIFEST_URL => $manifest === null ? Http::response('down', 503) : Http::response($manifest, 200)]);

    $command = new CheckForUpdatesOutputFake();

    expect($command->handle())->toBeNull()
        ->and($command->messages)->toBe($messages);
})->with([
    // disabled
    [
        ['fleetbase.updates.enabled' => false],
        update_checker_manifest(),
        [['info', 'Update checks are disabled (UPDATE_CHECK_ENABLED=false).']],
    ],
    // manifest unavailable
    [
        [],
        null,
        [['error', 'The release manifest could not be read, check logs for details...']],
    ],
    // unknown version
    [
        ['fleetbase.updates.current_version' => null],
        update_checker_manifest(),
        [['info', 'The latest Fleetbase release is 0.9.4. The running version is unknown; set FLEETBASE_VERSION to compare.']],
    ],
    // up to date
    [
        ['fleetbase.updates.current_version' => '0.9.4'],
        update_checker_manifest(),
        [['info', 'Fleetbase 0.9.4 is up to date.']],
    ],
    // update available
    [
        [],
        update_checker_manifest(),
        [['info', 'Fleetbase 0.9.4 is available (running 0.9.0).']],
    ],
    // unsupported with a security fix
    [
        ['fleetbase.updates.current_version' => '0.7.9'],
        update_checker_manifest(['security' => [['fixed_in' => '0.9.2', 'summary' => 'Token leak in webhooks']]]),
        [
            ['info', 'Fleetbase 0.9.4 is available (running 0.7.9).'],
            ['error', 'Fleetbase 0.7.9 is no longer supported; 0.8.0 is the oldest supported release.'],
            ['error', 'Security fix in 0.9.2: Token leak in webhooks'],
        ],
    ],
]);

test('update controller returns the cached status and re-checks on demand', function () {
    update_checker_fixture();
    Http::fake([UPDATE_CHECKER_MANIFEST_URL => Http::response(update_checker_manifest(), 200)]);

    $controller = new UpdateController();
    $status     = $controller->status(AdminRequest::create('/int/v1/updates/status', 'GET'));
    $again      = $controller->status(AdminRequest::create('/int/v1/updates/status', 'GET'));

    expect($status->getStatusCode())->toBe(200)
        ->and($status->getData(true))->toMatchArray(['current' => '0.9.0', 'latest' => '0.9.4', 'level' => 'info'])
        ->and($again->getData(true))->toBe($status->getData(true));
    Http::assertSentCount(1);

    $checked = $controller->check(AdminRequest::create('/int/v1/updates/check', 'POST'));

    expect($checked->getStatusCode())->toBe(200)
        ->and($checked->getData(true)['level'])->toBe('info');
    Http::assertSentCount(2);
});
