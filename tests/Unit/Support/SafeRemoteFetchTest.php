<?php

use Fleetbase\Exceptions\RemoteFetchException;
use Fleetbase\Support\NetworkAddress;
use Fleetbase\Support\SafeRemoteFetch;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;

function safe_fetch_png(): string
{
    return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAFgwJ/lvS1WQAAAABJRU5ErkJggg==');
}

/**
 * Fake DNS (a map of host => answers, or a callable) and HTTP; returns the recorded requests.
 */
function safe_fetch_fake(array|callable $dns, array $responses = []): ArrayObject
{
    $container = bind_test_container(['fleetbase.file_resolver' => []]);
    $container->instance(HttpFactory::class, new HttpFactory());
    Facade::clearResolvedInstances();

    SafeRemoteFetch::resolveUsing(is_callable($dns) ? $dns : fn (string $host) => $dns[$host] ?? []);

    $sent = new ArrayObject();
    Http::fake(function ($request, $options) use ($responses, $sent) {
        $sent->append(['url' => $request->url(), 'options' => $options]);

        return $responses[$request->url()] ?? Http::response(safe_fetch_png(), 200, ['Content-Type' => 'image/png']);
    });

    return $sent;
}

function safe_fetch_refusal(callable $fn): ?string
{
    try {
        $fn();
    } catch (RemoteFetchException $e) {
        return $e->getMessage();
    }

    return null;
}

afterEach(function () {
    // drop this file's DNS and HTTP fakes so they never answer for later test files
    SafeRemoteFetch::resolveUsing(null);
    Illuminate\Container\Container::getInstance()->instance(HttpFactory::class, new HttpFactory());
    Facade::clearResolvedInstances();
});

test('network address blocks every non public ipv4 and ipv6 form', function (string $ip) {
    expect(NetworkAddress::isBlockedIp($ip))->toBeTrue()
        ->and(NetworkAddress::isPublicIp($ip))->toBeFalse();
})->with([
    'unspecified v4'        => ['0.0.0.0'],
    'loopback'              => ['127.0.0.1'],
    'loopback range'        => ['127.255.0.9'],
    'private 10'            => ['10.20.30.40'],
    'private 172'           => ['172.31.255.255'],
    'private 192'           => ['192.168.0.1'],
    'cgnat'                 => ['100.127.0.1'],
    'link local'            => ['169.254.10.10'],
    'aws metadata'          => ['169.254.169.254'],
    'ietf'                  => ['192.0.0.170'],
    'benchmark'             => ['198.19.0.1'],
    'documentation'         => ['203.0.113.7'],
    'multicast'             => ['239.1.1.1'],
    'reserved'              => ['250.0.0.1'],
    'broadcast'             => ['255.255.255.255'],
    'unspecified v6'        => ['::'],
    'loopback v6'           => ['::1'],
    'unique local'          => ['fd12:3456::1'],
    'aws metadata v6'       => ['fd00:ec2::254'],
    'link local v6'         => ['fe80::1'],
    'site local v6'         => ['fec0::1'],
    'multicast v6'          => ['ff02::1'],
    'documentation v6'      => ['2001:db8::1'],
    'teredo'                => ['2001:0:4136:e378::1'],
    'mapped loopback'       => ['::ffff:127.0.0.1'],
    'mapped metadata hex'   => ['::ffff:a9fe:a9fe'],
    'mapped private'        => ['::ffff:10.0.0.1'],
    'compatible loopback'   => ['::127.0.0.1'],
    'nat64 private'         => ['64:ff9b::10.0.0.1'],
    '6to4 private'          => ['2002:0a00:0001::1'],
    'bracketed v6 loopback' => ['[::1]'],
    'not an ip'             => ['example.com'],
    // PHP's reserved-range floor refuses every IPv4-mapped / NAT64 form, public or not
    'mapped public'         => ['::ffff:93.184.216.34'],
    'nat64 public'          => ['64:ff9b::93.184.216.34'],
]);

test('network address allows public unicast addresses', function (string $ip) {
    expect(NetworkAddress::isPublicIp($ip))->toBeTrue();
})->with([
    'public v4'       => ['93.184.216.34'],
    'public v6'       => ['2606:2800:220:1:248:1893:25c8:1946'],
    'edge of 172/12'  => ['172.32.0.1'],
    'edge of cgnat'   => ['100.128.0.1'],
]);

test('network address blocks local and cloud internal hostnames', function () {
    expect(NetworkAddress::isBlockedHostname('localhost'))->toBeTrue()
        ->and(NetworkAddress::isBlockedHostname('LOCALHOST.'))->toBeTrue()
        ->and(NetworkAddress::isBlockedHostname('app.localhost'))->toBeTrue()
        ->and(NetworkAddress::isBlockedHostname('metadata.google.internal'))->toBeTrue()
        ->and(NetworkAddress::isBlockedHostname('metadata'))->toBeTrue()
        ->and(NetworkAddress::isBlockedHostname('db.prod.internal'))->toBeTrue()
        ->and(NetworkAddress::isBlockedHostname('cdn.example.com'))->toBeFalse();
});

test('network address ipv6 checks fail closed on input they cannot read', function () {
    $isBlockedIpv6 = new ReflectionMethod(NetworkAddress::class, 'isBlockedIpv6');
    $packedInCidr  = new ReflectionMethod(NetworkAddress::class, 'packedInCidr');

    // isBlockedIp() only hands these a valid IPv6 address past PHP's own range checks, so
    // the guards are reached directly: what can't be read is blocked, and :: and ::1 are
    // blocked before the IPv4-compatible ::/96 range could read them as 0.0.0.0 or 0.0.0.1
    expect($isBlockedIpv6->invoke(null, 'not-an-address'))->toBeTrue()
        ->and($isBlockedIpv6->invoke(null, '93.184.216.34'))->toBeTrue()
        ->and($isBlockedIpv6->invoke(null, '::'))->toBeTrue()
        ->and($isBlockedIpv6->invoke(null, '::1'))->toBeTrue()
        ->and($isBlockedIpv6->invoke(null, '2606:2800:220:1:248:1893:25c8:1946'))->toBeFalse()
        // A range of the other address family, or one that can't be read, never matches
        ->and($packedInCidr->invoke(null, inet_pton('::1'), '127.0.0.0/8'))->toBeFalse()
        ->and($packedInCidr->invoke(null, inet_pton('::1'), 'not-a-range/8'))->toBeFalse();
});

test('safe remote fetch pins the connection to the vetted address', function () {
    $sent = safe_fetch_fake([
        'cdn.example.com' => ['93.184.216.34'],
        'v6.example.com'  => ['2606:2800:220:1:248:1893:25c8:1946'],
    ]);

    $image = (new SafeRemoteFetch())->fetchImage('https://cdn.example.com/a/b.png?size=2');
    (new SafeRemoteFetch())->fetchImage('http://v6.example.com/b.png');
    (new SafeRemoteFetch())->fetchImage('https://93.184.216.34/c.png');

    $options = array_column($sent->getArrayCopy(), 'options');

    expect($image->contentType)->toBe('image/png')
        ->and($image->extension)->toBe('png')
        ->and($sent[0]['url'])->toBe('https://cdn.example.com/a/b.png?size=2')
        ->and($options[0]['allow_redirects'])->toBeFalse()
        ->and($options[0]['curl'][CURLOPT_FOLLOWLOCATION])->toBeFalse()
        ->and($options[0]['curl'][CURLOPT_RESOLVE])->toBe(['cdn.example.com:443:93.184.216.34'])
        ->and($options[0]['curl'][CURLOPT_PROTOCOLS])->toBe(CURLPROTO_HTTP | CURLPROTO_HTTPS)
        ->and($options[1]['curl'][CURLOPT_RESOLVE])->toBe(['v6.example.com:80:[2606:2800:220:1:248:1893:25c8:1946]'])
        ->and($options[2]['curl'])->not->toHaveKey(CURLOPT_RESOLVE);
});

test('safe remote fetch defeats dns rebinding by resolving once and pinning', function () {
    $answers = [['93.184.216.34'], ['127.0.0.1']];
    $lookups = 0;
    $sent    = safe_fetch_fake(function (string $host) use (&$answers, &$lookups) {
        $lookups++;

        return array_shift($answers) ?? [];
    });

    (new SafeRemoteFetch())->fetchImage('https://rebind.example.com/a.png');

    // one lookup, and the request is pinned to the public answer, so a second
    // DNS answer of 127.0.0.1 is never used for the connection
    expect($lookups)->toBe(1)
        ->and($sent[0]['options']['curl'][CURLOPT_RESOLVE])->toBe(['rebind.example.com:443:93.184.216.34']);
});

test('safe remote fetch refuses hosts that resolve to any private address', function () {
    $sent = safe_fetch_fake([
        'private.example.com' => ['10.0.0.8'],
        'mixed.example.com'   => ['93.184.216.34', '::1'],
        'nowhere.example.com' => [],
    ]);

    $fetch = new SafeRemoteFetch();

    expect(safe_fetch_refusal(fn () => $fetch->fetch('https://private.example.com/a.png')))
        ->toBe('The host private.example.com resolves to 10.0.0.8, which is a private, local or reserved address.')
        ->and(safe_fetch_refusal(fn () => $fetch->fetch('https://mixed.example.com/a.png')))
        ->toBe('The host mixed.example.com resolves to ::1, which is a private, local or reserved address.')
        ->and(safe_fetch_refusal(fn () => $fetch->fetch('https://nowhere.example.com/a.png')))
        ->toBe('The host nowhere.example.com could not be resolved.')
        ->and($sent->getArrayCopy())->toBeEmpty();
});

test('safe remote fetch refuses unsafe url shapes before any request', function (string $url, string $message) {
    $sent = safe_fetch_fake(['cdn.example.com' => ['93.184.216.34']]);

    expect(safe_fetch_refusal(fn () => (new SafeRemoteFetch())->fetch($url)))->toBe($message)
        ->and($sent->getArrayCopy())->toBeEmpty();
})->with([
    'file scheme'       => ['file:///etc/passwd', 'Only http and https URLs can be downloaded.'],
    'gopher scheme'     => ['gopher://cdn.example.com/', 'Only http and https URLs can be downloaded.'],
    'credentials'       => ['https://a:b@cdn.example.com/x.png', 'URLs with a user name or password cannot be downloaded.'],
    'backslash'         => ['https://127.0.0.1\@cdn.example.com/x.png', 'The URL contains whitespace, control characters or backslashes.'],
    'custom port'       => ['https://cdn.example.com:8080/x.png', 'Port 8080 is not allowed; only ports 80, 443 can be used.'],
    'ssh port'          => ['https://cdn.example.com:22/x.png', 'Port 22 is not allowed; only ports 80, 443 can be used.'],
    'decimal ip'        => ['http://2130706433/x.png', 'The host 2130706433 is a numeric address in a non-standard form.'],
    'short ip'          => ['http://127.1/x.png', 'The host 127.1 is a numeric address in a non-standard form.'],
    'hex ip'            => ['http://0x7f.0.0.1/x.png', 'The host 0x7f.0.0.1 is a numeric address in a non-standard form.'],
    'localhost'         => ['http://localhost/x.png', 'The host localhost is a local or internal name and cannot be downloaded from.'],
    'trailing dot'      => ['http://localhost./x.png', 'The host localhost is a local or internal name and cannot be downloaded from.'],
    'metadata name'     => ['http://metadata.google.internal/', 'The host metadata.google.internal is a local or internal name and cannot be downloaded from.'],
    'mapped literal'    => ['http://[::ffff:169.254.169.254]/', 'The host ::ffff:169.254.169.254 resolves to ::ffff:169.254.169.254, which is a private, local or reserved address.'],
    'no host'           => ['http:///x.png', 'The URL is not a valid absolute URL.'],
    'relative'          => ['/x.png', 'The URL is not a valid absolute URL.'],
    // PHP's URL check allows a hyphen at the end of the last label when a trailing dot follows
    'trailing hyphen'   => ['http://cdn-./x.png', 'The host cdn- is not a valid hostname.'],
]);

test('safe remote fetch re-validates every redirect and caps the chain', function () {
    $sent = safe_fetch_fake(['cdn.example.com' => ['93.184.216.34'], 'evil.example.com' => ['192.168.1.10']], [
        'https://cdn.example.com/to-private'  => Http::response('', 302, ['Location' => 'https://evil.example.com/x.png']),
        'https://cdn.example.com/to-port'     => Http::response('', 302, ['Location' => 'https://cdn.example.com:6379/']),
        'https://cdn.example.com/to-file'     => Http::response('', 302, ['Location' => 'file:///etc/passwd']),
        'https://cdn.example.com/1'           => Http::response('', 302, ['Location' => '/2']),
        'https://cdn.example.com/2'           => Http::response('', 302, ['Location' => '/3']),
        'https://cdn.example.com/3'           => Http::response('', 302, ['Location' => '/4']),
        'https://cdn.example.com/4'           => Http::response('', 302, ['Location' => '/done.png']),
        'https://cdn.example.com/relative/a'  => Http::response('', 303, ['Location' => '../done.png']),
    ]);

    $fetch = new SafeRemoteFetch();

    expect(safe_fetch_refusal(fn () => $fetch->fetch('https://cdn.example.com/to-private')))
        ->toBe('The host evil.example.com resolves to 192.168.1.10, which is a private, local or reserved address.')
        ->and(safe_fetch_refusal(fn () => $fetch->fetch('https://cdn.example.com/to-port')))
        ->toBe('Port 6379 is not allowed; only ports 80, 443 can be used.')
        ->and(safe_fetch_refusal(fn () => $fetch->fetch('https://cdn.example.com/to-file')))
        ->toBe('Only http and https URLs can be downloaded.')
        ->and(safe_fetch_refusal(fn () => $fetch->fetch('https://cdn.example.com/1')))
        ->toBe('The URL redirected more than 3 times.')
        ->and($fetch->fetch('https://cdn.example.com/2')->url)->toBe('https://cdn.example.com/done.png')
        ->and($fetch->fetch('https://cdn.example.com/relative/a')->url)->toBe('https://cdn.example.com/done.png');

    expect(collect($sent->getArrayCopy())->pluck('url')->all())
        ->not->toContain('https://evil.example.com/x.png')
        ->not->toContain('https://cdn.example.com:6379/');
});

test('safe remote fetch tells curl to abort transfers past the size cap', function () {
    $sent = safe_fetch_fake(['cdn.example.com' => ['93.184.216.34']]);

    (new SafeRemoteFetch(maxBytes: 100))->fetch('https://cdn.example.com/a.png');

    $curl     = $sent[0]['options']['curl'];
    $progress = $curl[CURLOPT_XFERINFOFUNCTION];

    expect($curl[CURLOPT_NOPROGRESS])->toBeFalse()
        ->and($progress(null, 0, 50, 0, 0))->toBe(0)
        ->and($progress(null, 100, 100, 0, 0))->toBe(0)
        ->and($progress(null, 0, 101, 0, 0))->toBe(1)
        ->and($progress(null, 5000, 0, 0, 0))->toBe(1);
});

test('safe remote fetch caps the body size and reports upstream errors', function () {
    safe_fetch_fake(['cdn.example.com' => ['93.184.216.34']], [
        'https://cdn.example.com/big'     => Http::response(str_repeat('x', 200), 200, ['Content-Type' => 'image/png']),
        'https://cdn.example.com/exact'   => Http::response(str_repeat('x', 100), 200, ['Content-Type' => 'image/png']),
        'https://cdn.example.com/missing' => Http::response('', 404),
    ]);

    $fetch = new SafeRemoteFetch(maxBytes: 100);

    try {
        $fetch->fetch('https://cdn.example.com/missing');
        $status = null;
    } catch (RemoteFetchException $e) {
        $status = $e->status();
    }

    expect(safe_fetch_refusal(fn () => $fetch->fetch('https://cdn.example.com/big')))->toBe('The file is larger than the 100 byte limit.')
        ->and($fetch->fetch('https://cdn.example.com/exact')->size())->toBe(100)
        ->and($status)->toBe(404);
});

test('safe remote fetch reads limits allowlist and switch from config', function () {
    $sent = safe_fetch_fake(['cdn.example.com' => ['93.184.216.34'], 'img.cdn.example.com' => ['93.184.216.35'], 'other.example.org' => ['93.184.216.36']]);

    config(['fleetbase.file_resolver' => [
        'allowed_hosts' => 'cdn.example.com',
        'allowed_ports' => '443,8443',
        'max_bytes'     => 10,
    ]]);
    $fetch = SafeRemoteFetch::fromConfig();

    expect(safe_fetch_refusal(fn () => $fetch->fetch('https://other.example.org/a.png')))
        ->toBe('The host other.example.org is not in the allowed hosts list (fleetbase.file_resolver.allowed_hosts).')
        ->and(safe_fetch_refusal(fn () => $fetch->fetch('http://cdn.example.com/a.png')))
        ->toBe('Port 80 is not allowed; only ports 443, 8443 can be used.')
        ->and(safe_fetch_refusal(fn () => $fetch->fetch('https://img.cdn.example.com:8443/a.png')))
        ->toBe('The file is larger than the 10 byte limit.');

    config(['fleetbase.file_resolver' => ['allow_remote_urls' => false]]);

    expect(safe_fetch_refusal(fn () => SafeRemoteFetch::fromConfig()->fetch('https://cdn.example.com/a.png')))
        ->toBe('Downloading files from URLs is turned off on this server (fleetbase.file_resolver.allow_remote_urls).')
        ->and(collect($sent->getArrayCopy())->pluck('url')->all())->toBe(['https://img.cdn.example.com:8443/a.png']);
});

test('safe remote fetch only returns real images with types taken from the bytes', function () {
    safe_fetch_fake(['cdn.example.com' => ['93.184.216.34']], [
        'https://cdn.example.com/html'  => Http::response('<html></html>', 200, ['Content-Type' => 'image/png']),
        'https://cdn.example.com/svg'   => Http::response('<svg xmlns="http://www.w3.org/2000/svg"/>', 200, ['Content-Type' => 'image/svg+xml']),
        'https://cdn.example.com/json'  => Http::response(safe_fetch_png(), 200, ['Content-Type' => 'application/json; charset=utf-8']),
        'https://cdn.example.com/a.jpg' => Http::response(safe_fetch_png(), 200, ['Content-Type' => 'image/jpeg']),
    ]);

    $fetch = new SafeRemoteFetch();
    $image = $fetch->fetchImage('https://cdn.example.com/a.jpg');

    expect(safe_fetch_refusal(fn () => $fetch->fetchImage('https://cdn.example.com/html')))
        ->toBe('The URL did not return a supported image (JPEG, PNG, GIF, WebP, BMP or AVIF).')
        ->and(safe_fetch_refusal(fn () => $fetch->fetchImage('https://cdn.example.com/svg')))
        ->toBe('The URL did not return a supported image (JPEG, PNG, GIF, WebP, BMP or AVIF).')
        ->and(safe_fetch_refusal(fn () => $fetch->fetchImage('https://cdn.example.com/json')))
        ->toBe('The URL did not return an image (Content-Type: application/json).')
        ->and($image->contentType)->toBe('image/png')
        ->and($image->extension)->toBe('png');
});

test('safe remote fetch refuses a declared size past the cap without reading the body', function () {
    safe_fetch_fake(['cdn.example.com' => ['93.184.216.34']], [
        'https://cdn.example.com/declared' => Http::response(safe_fetch_png(), 200, ['Content-Type' => 'image/png', 'Content-Length' => '5000']),
    ]);

    expect(safe_fetch_refusal(fn () => (new SafeRemoteFetch(maxBytes: 100))->fetch('https://cdn.example.com/declared')))
        ->toBe('The file is larger than the 100 byte limit.');
});

test('safe remote fetch reports a transfer curl aborted at the size cap as too large', function () {
    safe_fetch_fake(['cdn.example.com' => ['93.184.216.34']]);

    // What cURL does when the progress callback returns non-zero: the transfer fails
    Http::fake(function ($request, $options) {
        if ($request->url() === 'https://cdn.example.com/huge.png') {
            $options['curl'][CURLOPT_XFERINFOFUNCTION](null, 0, 5000, 0, 0);
        }

        throw new Illuminate\Http\Client\ConnectionException('cURL error 42: Callback aborted');
    });

    $fetch = new SafeRemoteFetch(maxBytes: 100);

    // Any other failed transfer is passed on as it is
    try {
        $fetch->fetch('https://cdn.example.com/down.png');
        $other = null;
    } catch (Illuminate\Http\Client\ConnectionException $e) {
        $other = $e->getMessage();
    }

    expect(safe_fetch_refusal(fn () => $fetch->fetch('https://cdn.example.com/huge.png')))->toBe('The file is larger than the 100 byte limit.')
        ->and($other)->toBe('cURL error 42: Callback aborted');
});
