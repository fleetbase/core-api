<?php

namespace Fleetbase\Support\SocketCluster;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Phrity\Net\Context;
use WebSocket\Client;
use WebSocket\Configuration;
use WebSocket\Message\Binary;
use WebSocket\Message\Close;
use WebSocket\Message\Text;
use WebSocket\Middleware\PingResponder;

/**
 * Class SocketClusterService.
 *
 * Service class for managing SocketCluster connections and messages.
 *
 * With SOCKETCLUSTER_AUTH_KEY configured, messages are published with one signed HTTP
 * request to the socket server's internal publish endpoint. Without it they are sent over
 * the websocket as before.
 */
class SocketClusterService
{
    /**
     * Seconds to wait for the socket server when no `timeout` option is set.
     */
    public const DEFAULT_TIMEOUT = 5;

    /**
     * WebSocket client instance.
     */
    protected Client $client;

    /**
     * The URI for the WebSocket connection.
     */
    protected string $uri;

    /**
     * Connection options.
     */
    protected array $options = [];

    /**
     * Indicates whether the message was sent.
     */
    protected ?bool $sent = null;

    /**
     * The response received, if any.
     */
    protected ?string $response = null;

    /**
     * Error message, if any.
     */
    protected ?string $error = null;

    /**
     * Indicates whether the handshake was sent.
     */
    protected ?bool $handshakeSent = null;

    /**
     * The handshake response received, if any.
     */
    protected ?string $handshakeResponse = null;

    /**
     * Handshake error message, if any.
     */
    protected ?string $handshakeError = null;

    /**
     * Socket protocol error statuses.
     */
    public array $socketProtocolErrorStatuses = [
        1001 => 'Socket was disconnected',
        1002 => 'A WebSocket protocol error was encountered',
        1003 => 'Server terminated socket because it received invalid data',
        1005 => 'Socket closed without status code',
        1006 => 'Socket hung up',
        1007 => 'Message format was incorrect',
        1008 => 'Encountered a policy violation',
        1009 => 'Message was too big to process',
        1010 => 'Client ended the connection because the server did not comply with extension requirements',
        1011 => 'Server encountered an unexpected fatal condition',
        4000 => 'Server ping timed out',
        4001 => 'Client pong timed out',
        4002 => 'Server failed to sign auth token',
        4003 => 'Failed to complete handshake',
        4004 => 'Client failed to save auth token',
        4005 => 'Did not receive #handshake from client before timeout',
        4006 => 'Failed to bind socket to message broker',
        4007 => 'Client connection establishment timed out',
        4008 => 'Server rejected handshake from client',
        4009 => 'Server received a message before the client handshake',
    ];

    /**
     * Create a new SocketClusterService instance.
     *
     * @param array|string $options connection options or URI
     */
    public function __construct($options = [])
    {
        $this->options = $options = $this->getOptions($options);
        $this->uri     = $uri = $this->parseOptions($options);
        $this->client  = static::createClient($uri, $options);
    }

    /**
     * Create the websocket client from the connection options: `timeout` (seconds), `headers`,
     * `origin`, `context` (stream context or its options), `fragment_size`, `persistent` and `logger`.
     */
    protected static function createClient(string $uri, array $options): Client
    {
        $context = $options['context'] ?? null;
        $timeout = $options['timeout'] ?? null;
        $headers = array_merge(isset($options['origin']) ? ['Origin' => $options['origin']] : [], $options['headers'] ?? []);

        $client = new Client($uri, new Configuration(
            logger: $options['logger'] ?? null,
            context: is_array($context) ? (new Context())->setOptions($context) : new Context($context),
            timeout: is_numeric($timeout) ? (float) $timeout : self::DEFAULT_TIMEOUT,
            frameSize: $options['fragment_size'] ?? null,
            persistent: ($options['persistent'] ?? false) === true,
        ));

        foreach ($headers as $name => $value) {
            $client->addHeader($name, is_array($value) ? implode(', ', $value) : (string) $value);
        }

        return $client->addMiddleware(new PingResponder());
    }

    /**
     * Get the WebSocket client instance.
     *
     * @return Client
     */
    public function getClient()
    {
        return $this->client;
    }

    /**
     * Get the WebSocket server URI.
     *
     * @return Client
     */
    public function getUri()
    {
        return $this->uri;
    }

    /**
     * Create a new SocketClusterService instance.
     *
     * @param array|string $options connection options or URI
     */
    public static function instance($options = []): SocketClusterService
    {
        return new static($options);
    }

    /**
     * Publishes a message to the specified channel.
     *
     * @param string $channel the channel to publish the message to
     * @param array  $data    the data to send in the message (optional)
     * @param array  $options additional options for the message (optional)
     *
     * @return bool returns true if the message was sent successfully, false otherwise
     */
    public static function publish($channel, array $data = [], $options = []): bool
    {
        return static::instance($options)->send($channel, $data);
    }

    /**
     * Sends a message to the specified channel.
     *
     * @param string $channel the channel to send the message to
     * @param array  $data    the data to send in the message (optional)
     *
     * @return bool Returns true if the message was sent successfully, false otherwise. Failures are
     *              not thrown; `error()` gives the reason.
     */
    public function send($channel, array $data = []): bool
    {
        if (static::publishesOverHttp()) {
            return $this->sendMany([$channel], $data);
        }

        $cid        = rand();
        $message    = new SocketClusterMessage($channel, $data, $cid);
        $this->sent = false;

        try {
            $this->handshake($cid);
            $this->client->send($message);
            $this->response = $this->receive();
            $this->close();
            $this->sent = true;
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
            $this->client->disconnect();
        }

        return $this->sent;
    }

    /**
     * Waits for the next text or binary message and returns its content, or null when the
     * server closes the connection instead. Pings are answered by the client's PingResponder.
     */
    protected function receive(): ?string
    {
        while (true) {
            $message = $this->client->receive();

            if ($message instanceof Text || $message instanceof Binary) {
                return $message->getContent();
            }

            if ($message instanceof Close) {
                // A close frame without a status reads as 0, which must not be sent back.
                $status = $message->getCloseStatus() ?: 1000;

                $this->client->send(new Close($status, 'Close acknowledged: ' . $status));
                $this->client->disconnect();

                return null;
            }
        }
    }

    /**
     * Closes the connection and waits for the server to acknowledge it.
     *
     * The library's CloseHandler is not used because it shuts down the writing side of the
     * socket first, and a proxy in front of the socket server may then drop the connection
     * before the acknowledgement arrives.
     */
    protected function close(): void
    {
        if (!$this->client->isConnected()) {
            return;
        }

        $this->client->close();

        while (!$this->client->receive() instanceof Close) {
            // Messages still on their way when the close was sent are dropped.
        }

        $this->client->disconnect();
    }

    /**
     * Sends one message to several channels.
     *
     * Channels with an empty suffix (for example "company." from a session read in a queue
     * worker) are dropped. Over HTTP all channels go in a single request; over the websocket
     * each channel is sent in turn. Returns true when every send succeeded.
     */
    public function sendMany(array $channels, array $data = []): bool
    {
        $channels = static::filterChannels($channels);

        if ($channels === []) {
            return true;
        }

        if (static::publishesOverHttp()) {
            return $this->publishOverHttp($channels, $data);
        }

        $sent = true;

        foreach ($channels as $channel) {
            $sent = $this->send($channel, $data) && $sent;
        }

        return $sent;
    }

    /**
     * Normalizes channels to unique names, dropping those ending in "." and any the socket
     * server would reject (empty, longer than 255 characters or containing whitespace).
     */
    public static function filterChannels(array $channels): array
    {
        $names = array_map(fn ($channel) => trim((string) $channel), $channels);

        return array_values(array_unique(array_filter($names, fn ($name) => ChannelAuthorizer::isValidChannel($name) && !str_ends_with($name, '.'))));
    }

    /**
     * Whether messages are published over the signed HTTP endpoint rather than the websocket.
     */
    public static function publishesOverHttp(): bool
    {
        return SocketToken::enabled();
    }

    /**
     * The socket server's internal publish endpoint.
     */
    public static function publishUrl(): string
    {
        return static::internalUrl('/publish');
    }

    /**
     * A path on the socket server's internal listener (SOCKETCLUSTER_PUBLISH_URL).
     */
    public static function internalUrl(string $path): string
    {
        $base = config('broadcasting.connections.socketcluster.publish_url');

        if (!is_string($base) || $base === '') {
            $base = 'http://' . config('broadcasting.connections.socketcluster.options.host', 'socket') . ':8001';
        }

        return rtrim($base, '/') . $path;
    }

    /**
     * The socket server's counters from its internal `/stats` endpoint, signed with the publish key.
     *
     * Never throws: when the key is not configured or the server cannot be reached within two
     * seconds, `status` is null and `error` gives a short reason.
     *
     * @return array{status: ?array, error: ?string}
     */
    public static function stats(): array
    {
        if (SocketToken::key() === null) {
            return ['status' => null, 'error' => 'SOCKETCLUSTER_AUTH_KEY is not configured.'];
        }

        try {
            $response = Http::withHeaders(SocketSignature::headers(SocketSignature::PUBLISH, ''))
                ->acceptJson()
                ->connectTimeout(2)
                ->timeout(2)
                ->get(static::internalUrl('/stats'));
        } catch (ConnectionException $e) {
            return ['status' => null, 'error' => 'The socket server could not be reached or did not answer within 2 seconds.'];
        } catch (\Throwable $e) {
            return ['status' => null, 'error' => 'The socket server status request failed.'];
        }

        if (!$response->successful()) {
            return ['status' => null, 'error' => 'The socket server answered with HTTP status ' . $response->status() . '.'];
        }

        $status = $response->json();

        if (!is_array($status)) {
            return ['status' => null, 'error' => 'The socket server returned an invalid status response.'];
        }

        return ['status' => $status, 'error' => null];
    }

    /**
     * Publishes to all channels with one request signed by the derived publish key.
     */
    protected function publishOverHttp(array $channels, array $data): bool
    {
        $this->sent  = false;
        $this->error = null;

        try {
            $body     = json_encode(['channels' => $channels, 'data' => $data === [] ? new \stdClass() : $data], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $response = Http::withHeaders(SocketSignature::headers(SocketSignature::PUBLISH, $body))
                ->withBody($body, 'application/json')
                ->acceptJson()
                ->connectTimeout(2)
                ->timeout(3)
                ->post(static::publishUrl());

            $this->response = $response->body();
            $this->sent     = $response->successful();

            if (!$this->sent) {
                $this->error = 'Socket publish failed with HTTP status ' . $response->status() . '.';
            }
        } catch (\Throwable $e) {
            $this->error = $e->getMessage();
        }

        return $this->sent;
    }

    /**
     * Sends a handshake message to the SocketCluster server.
     *
     * @param int $cid the connection ID for the handshake
     *
     * @return bool returns true if the handshake was sent successfully, false otherwise
     */
    public function handshake($cid)
    {
        $handshake           = new SocketClusterHandshake($cid);
        $this->handshakeSent = false;

        try {
            $this->client->send($handshake);
            $this->handshakeResponse = $this->receive();
            $this->handshakeSent     = true;
        } catch (\Throwable $e) {
            $this->handshakeError = $e->getMessage();
            $this->client->disconnect();
        }

        return $this->handshakeSent;
    }

    /**
     * Get the error message, if any.
     */
    public function error(): ?string
    {
        return $this->error;
    }

    /**
     * Get the response received, if any.
     */
    public function response(): ?string
    {
        return $this->response;
    }

    /**
     * Get a specific option value.
     *
     * @param string $key     the option key
     * @param mixed  $default default value if the option is not set
     */
    public function getOption(string $key, $default = null)
    {
        $value = data_get($this->options, $key, $default);

        if (is_string($value)) {
            return trim($value);
        }

        return $value;
    }

    /**
     * Get the connection options.
     *
     * The handshake Origin is the effective publisher origin (the `system.socket.publisher_origin`
     * setting, else SOCKETCLUSTER_ORIGIN); options passed in still take precedence.
     *
     * @param array|string $options connection options or URI
     */
    public function getOptions($options): array
    {
        $defaultConnectionOptions = config('broadcasting.connections.socketcluster.options', []);
        $publisherOrigin          = SocketSettings::effective()['publisher_origin'];

        if ($publisherOrigin !== null) {
            $defaultConnectionOptions['headers'] = array_merge((array) ($defaultConnectionOptions['headers'] ?? []), ['Origin' => $publisherOrigin]);
        }

        if (is_string($options)) {
            $options = parse_url($options);
        }

        return array_merge($defaultConnectionOptions, $options);
    }

    /**
     * Create a socket server URI from connection options provided.
     *
     * @param string|array $options
     *
     * @return void
     */
    protected function parseOptions($options): string
    {
        $default = [
            'scheme'   => '',
            'host'     => '',
            'port'     => '',
            'path'     => '',
            'query'    => [],
            'fragment' => '',
        ];

        $optArr = !is_array($options) ? parse_url($options) : $options;
        $optArr = array_merge($default, $optArr);

        if (isset($optArr['secure'])) {
            $scheme = ((bool) $optArr['secure']) ? 'wss' : 'ws';
        } else {
            $scheme = in_array($optArr['scheme'], ['wss', 'https']) ? 'wss' : 'ws';
        }

        $query = $optArr['query'];
        if (!is_array($query)) {
            parse_str($optArr['query'], $query);
        }

        $host  = trim($optArr['host'], '/');
        $port  = !empty($optArr['port']) ? ':' . $optArr['port'] : '';
        $path  = trim($optArr['path'], '/');
        $path  = !empty($path) ? $path . '/' : '';
        $query = count($query) ? '?' . http_build_query($query) : '';

        return sprintf('%s://%s%s/%s%s', $scheme, $host, $port, $path, $query);
    }
}
