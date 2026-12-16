<?php

namespace Fleetbase\Support;

use Fleetbase\Exceptions\RemoteFetchException;
use GuzzleHttp\Psr7\UriResolver;
use GuzzleHttp\Psr7\Utils as Psr7Utils;
use Illuminate\Support\Facades\Http;

/**
 * Downloads a user-supplied URL without letting it reach internal services.
 *
 * Rules, applied to the first URL and again to every redirect target:
 * - http and https only, no user:password@ part, only the allowed ports (80 and 443 by default);
 * - the hostname must not be localhost, *.localhost, *.internal or a cloud metadata name,
 *   and must not be a numeric shorthand for an IP address (e.g. 2130706433, 0x7f.1);
 * - the host is resolved once and refused if ANY address is not public
 *   (see NetworkAddress for the ranges);
 * - the connection is pinned to the vetted address with CURLOPT_RESOLVE, so a second
 *   DNS answer (DNS rebinding) cannot send the request somewhere else;
 * - redirects are never followed automatically; at most `maxRedirects` are followed here;
 * - short connect and total timeouts, and the transfer is aborted as soon as the
 *   declared or downloaded size passes `maxBytes`.
 *
 * Every refusal throws RemoteFetchException with a message saying what was wrong.
 */
class SafeRemoteFetch
{
    public const DEFAULT_MAX_BYTES     = 10 * 1024 * 1024;
    public const DEFAULT_MAX_REDIRECTS = 3;
    public const DEFAULT_PORTS         = [80, 443];

    protected const REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    /**
     * Test hook: replaces DNS resolution. Receives a hostname, returns a list of IP strings.
     *
     * @var callable|null
     */
    protected static $resolver;

    public function __construct(
        protected int $maxBytes = self::DEFAULT_MAX_BYTES,
        protected array $allowedPorts = self::DEFAULT_PORTS,
        protected array $allowedHosts = [],
        protected int $maxRedirects = self::DEFAULT_MAX_REDIRECTS,
        protected int $connectTimeout = 5,
        protected int $timeout = 15,
        protected bool $enabled = true,
    ) {
    }

    /**
     * Build a fetcher from `fleetbase.file_resolver` config.
     */
    public static function fromConfig(): static
    {
        $config = (array) config('fleetbase.file_resolver', []);

        $ports = array_values(array_filter(array_map('intval', static::listFrom($config['allowed_ports'] ?? self::DEFAULT_PORTS))));
        $hosts = array_values(array_filter(array_map(fn ($host) => rtrim(strtolower(trim((string) $host)), '.'), static::listFrom($config['allowed_hosts'] ?? []))));

        return new static(
            maxBytes: max(1, (int) ($config['max_bytes'] ?? self::DEFAULT_MAX_BYTES)),
            allowedPorts: $ports ?: self::DEFAULT_PORTS,
            allowedHosts: $hosts,
            enabled: filter_var($config['allow_remote_urls'] ?? true, FILTER_VALIDATE_BOOLEAN),
        );
    }

    /**
     * Replace DNS resolution (tests). Pass null to restore the system resolver.
     */
    public static function resolveUsing(?callable $resolver): void
    {
        static::$resolver = $resolver;
    }

    /**
     * Download a URL, following at most `maxRedirects` vetted redirects.
     *
     * @throws RemoteFetchException when the URL, an address, a redirect or the body is refused
     */
    public function fetch(string $url, array $headers = []): RemoteFile
    {
        if (!$this->enabled) {
            throw RemoteFetchException::refused('Downloading files from URLs is turned off on this server (fleetbase.file_resolver.allow_remote_urls).');
        }

        $redirects = 0;

        while (true) {
            $target   = $this->vet($url);
            $exceeded = false;

            try {
                $response = Http::withHeaders($headers)
                    ->withoutRedirecting()
                    ->connectTimeout($this->connectTimeout)
                    ->timeout($this->timeout)
                    ->withOptions($this->requestOptions($target, $exceeded))
                    ->get($target['url']);
            } catch (\Throwable $e) {
                // cURL aborted the transfer from the progress callback: the body passed the cap
                if ($exceeded) {
                    throw $this->tooLarge();
                }

                throw $e;
            }

            $status = $response->status();

            if (in_array($status, self::REDIRECT_STATUSES, true) && $response->header('Location') !== '') {
                if ($redirects >= $this->maxRedirects) {
                    throw RemoteFetchException::refused('The URL redirected more than ' . $this->maxRedirects . ' times.');
                }

                $redirects++;
                $url = (string) UriResolver::resolve(Psr7Utils::uriFor($target['url']), Psr7Utils::uriFor($response->header('Location')));

                continue;
            }

            if ($status < 200 || $status >= 300) {
                throw RemoteFetchException::httpStatus($status);
            }

            $contentLength = $response->header('Content-Length');
            if ($contentLength !== '' && ctype_digit($contentLength) && (int) $contentLength > $this->maxBytes) {
                throw $this->tooLarge();
            }

            // cURL aborts oversize transfers while downloading (see requestOptions());
            // this re-check covers any handler that does not honour the cURL options.
            $body = $response->body();
            if (strlen($body) > $this->maxBytes) {
                throw $this->tooLarge();
            }

            return new RemoteFile($body, $response->header('Content-Type') ?: 'application/octet-stream', $target['url']);
        }
    }

    /**
     * Download a URL that must be an image (JPEG, PNG, GIF, WebP, BMP or AVIF).
     *
     * The upstream Content-Type must be image/*, and the bytes must parse as one of the
     * supported image types. The returned content type and extension come from the bytes.
     *
     * @throws RemoteFetchException
     */
    public function fetchImage(string $url): RemoteFile
    {
        $file = $this->fetch($url, ['Accept' => 'image/*']);

        $declared = strtolower(trim(explode(';', $file->contentType)[0]));
        if (!str_starts_with($declared, 'image/')) {
            throw RemoteFetchException::refused('The URL did not return an image (Content-Type: ' . $declared . ').');
        }

        $type = static::detectImageType($file->body);
        if ($type === null) {
            throw RemoteFetchException::refused('The URL did not return a supported image (JPEG, PNG, GIF, WebP, BMP or AVIF).');
        }

        return new RemoteFile($file->body, $type['mime'], $file->url, $type['extension']);
    }

    /**
     * Detect a supported image type from raw bytes.
     *
     * @return array{mime: string, extension: string}|null
     */
    public static function detectImageType(string $bytes): ?array
    {
        if ($bytes === '') {
            return null;
        }

        $info = @getimagesizefromstring($bytes);
        if (!is_array($info) || !isset($info[2])) {
            return null;
        }

        $types = [
            IMAGETYPE_JPEG => ['mime' => 'image/jpeg', 'extension' => 'jpg'],
            IMAGETYPE_PNG  => ['mime' => 'image/png', 'extension' => 'png'],
            IMAGETYPE_GIF  => ['mime' => 'image/gif', 'extension' => 'gif'],
            IMAGETYPE_WEBP => ['mime' => 'image/webp', 'extension' => 'webp'],
            IMAGETYPE_BMP  => ['mime' => 'image/bmp', 'extension' => 'bmp'],
        ];

        if (defined('IMAGETYPE_AVIF')) {
            $types[IMAGETYPE_AVIF] = ['mime' => 'image/avif', 'extension' => 'avif'];
        }

        return $types[$info[2]] ?? null;
    }

    /**
     * Check one URL and resolve its host to a vetted address.
     *
     * @return array{url: string, host: string, port: int, ip: string}
     *
     * @throws RemoteFetchException
     */
    protected function vet(string $url): array
    {
        if (preg_match('/[\s\\\\\x00-\x1f\x7f]/', $url)) {
            throw RemoteFetchException::refused('The URL contains whitespace, control characters or backslashes.');
        }

        $parts = parse_url($url);
        if (!is_array($parts) || !filter_var($url, FILTER_VALIDATE_URL)) {
            throw RemoteFetchException::refused('The URL is not a valid absolute URL.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw RemoteFetchException::refused('Only http and https URLs can be downloaded.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw RemoteFetchException::refused('URLs with a user name or password cannot be downloaded.');
        }

        $host = rtrim(strtolower((string) ($parts['host'] ?? '')), '.');
        $bare = trim($host, '[]');
        // Unreachable guard: FILTER_VALIDATE_URL above already refuses an http(s) URL without a host.
        // @codeCoverageIgnoreStart
        if ($bare === '') {
            throw RemoteFetchException::refused('The URL has no host.');
        }
        // @codeCoverageIgnoreEnd

        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if (!in_array($port, $this->allowedPorts, true)) {
            throw RemoteFetchException::refused('Port ' . $port . ' is not allowed; only ports ' . implode(', ', $this->allowedPorts) . ' can be used.');
        }

        if (NetworkAddress::isBlockedHostname($bare)) {
            throw RemoteFetchException::refused('The host ' . $bare . ' is a local or internal name and cannot be downloaded from.');
        }

        $isIp = (bool) filter_var($bare, FILTER_VALIDATE_IP);
        if (!$isIp && !preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/', $bare)) {
            throw RemoteFetchException::refused('The host ' . $bare . ' is not a valid hostname.');
        }

        // A numeric last label (2130706433, 127.1, 0x7f.0.0.1) is an IP shorthand, not a hostname.
        $labels = explode('.', $bare);
        if (!$isIp && preg_match('/^(0x[0-9a-f]*|[0-9]+)$/', end($labels))) {
            throw RemoteFetchException::refused('The host ' . $bare . ' is a numeric address in a non-standard form.');
        }

        if ($this->allowedHosts && !$this->hostIsAllowed($bare)) {
            throw RemoteFetchException::refused('The host ' . $bare . ' is not in the allowed hosts list (fleetbase.file_resolver.allowed_hosts).');
        }

        $addresses = $isIp ? [$bare] : $this->resolve($bare);
        if (!$addresses) {
            throw RemoteFetchException::refused('The host ' . $bare . ' could not be resolved.');
        }

        foreach ($addresses as $address) {
            if (NetworkAddress::isBlockedIp($address)) {
                throw RemoteFetchException::refused('The host ' . $bare . ' resolves to ' . $address . ', which is a private, local or reserved address.');
            }
        }

        // Rebuild the URL from the parsed parts so the client sees exactly what was vetted.
        $path     = $parts['path'] ?? '/';
        $query    = isset($parts['query']) ? '?' . $parts['query'] : '';
        $hostPart = str_contains($bare, ':') ? '[' . $bare . ']' : $bare;
        $portPart = isset($parts['port']) ? ':' . $port : '';

        return [
            'url'  => $scheme . '://' . $hostPart . $portPart . $path . $query,
            'host' => $bare,
            'port' => $port,
            'ip'   => $addresses[0],
            'isIp' => $isIp,
        ];
    }

    /**
     * Guzzle/cURL options: pin the connection to the vetted address, allow only
     * http(s), never follow redirects, and abort the transfer once the declared
     * or downloaded size passes the cap (sets $exceeded so the caller can say so).
     */
    protected function requestOptions(array $target, bool &$exceeded): array
    {
        // Defensive: only a PHP build without the cURL extension gets here.
        // @codeCoverageIgnoreStart
        if (!defined('CURLOPT_RESOLVE') || !defined('CURLOPT_XFERINFOFUNCTION')) {
            throw RemoteFetchException::refused('The PHP cURL extension is required to download files from URLs safely.');
        }
        // @codeCoverageIgnoreEnd

        $maxBytes = $this->maxBytes;
        $curl     = [
            CURLOPT_PROTOCOLS         => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS   => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION    => false,
            CURLOPT_NOPROGRESS        => false,
            CURLOPT_XFERINFOFUNCTION  => static function ($handle, $downloadTotal, $downloaded) use ($maxBytes, &$exceeded): int {
                if ($downloadTotal > $maxBytes || $downloaded > $maxBytes) {
                    $exceeded = true;

                    return 1; // non-zero aborts the transfer
                }

                return 0;
            },
        ];

        if (!$target['isIp']) {
            $ip                    = str_contains($target['ip'], ':') ? '[' . $target['ip'] . ']' : $target['ip'];
            $curl[CURLOPT_RESOLVE] = [$target['host'] . ':' . $target['port'] . ':' . $ip];
        }

        return [
            'allow_redirects' => false,
            'curl'            => $curl,
        ];
    }

    /**
     * @return string[]
     */
    protected function resolve(string $host): array
    {
        if (static::$resolver) {
            $addresses = (array) call_user_func(static::$resolver, $host);
        } else {
            // A live DNS lookup; tests set a resolver and never touch the network.
            // @codeCoverageIgnoreStart
            $addresses = [];
            $records   = @dns_get_record($host, DNS_A + DNS_AAAA);

            foreach (is_array($records) ? $records : [] as $record) {
                $addresses[] = $record['ip'] ?? $record['ipv6'] ?? null;
            }

            if (!array_filter($addresses)) {
                $addresses = @gethostbynamel($host) ?: [];
            }
            // @codeCoverageIgnoreEnd
        }

        $addresses = array_values(array_unique(array_filter(array_map('strval', $addresses))));

        // Prefer IPv4 for the pinned connection; all addresses are still vetted.
        usort($addresses, fn ($a, $b) => str_contains($a, ':') <=> str_contains($b, ':'));

        return $addresses;
    }

    protected function hostIsAllowed(string $host): bool
    {
        foreach ($this->allowedHosts as $allowed) {
            if ($host === $allowed || str_ends_with($host, '.' . $allowed)) {
                return true;
            }
        }

        return false;
    }

    protected function tooLarge(): RemoteFetchException
    {
        return RemoteFetchException::refused('The file is larger than the ' . $this->maxBytes . ' byte limit.');
    }

    protected static function listFrom(mixed $value): array
    {
        if (is_string($value)) {
            return array_map('trim', explode(',', $value));
        }

        return is_array($value) ? $value : [];
    }
}
