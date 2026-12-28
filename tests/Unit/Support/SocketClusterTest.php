<?php

use Fleetbase\Support\SocketCluster\SocketClusterBroadcaster;
use Fleetbase\Support\SocketCluster\SocketClusterHandshake;
use Fleetbase\Support\SocketCluster\SocketClusterMessage;
use Fleetbase\Support\SocketCluster\SocketClusterService;
use Illuminate\Broadcasting\Channel;
use WebSocket\Client;
use WebSocket\Exception\ConnectionClosedException;
use WebSocket\Exception\ConnectionTimeoutException;
use WebSocket\Message\Binary;
use WebSocket\Message\Close;
use WebSocket\Message\Message;
use WebSocket\Message\Ping;
use WebSocket\Message\Text;

class SocketClusterServiceProbe extends SocketClusterService
{
    public function __construct(array $options = [])
    {
        $this->options = $options;
    }

    public function exposeGetOptions($options): array
    {
        return $this->getOptions($options);
    }

    public function exposeParseOptions($options): string
    {
        return $this->parseOptions($options);
    }
}

class SocketClusterClientFake extends Client
{
    public array $sent      = [];
    public int $disconnects = 0;
    private bool $connected = false;

    public function __construct(private array $receives = [], private ?Throwable $sendException = null, private ?Throwable $receiveException = null)
    {
    }

    public function send(Message $message): Message
    {
        $this->connected = true;

        if ($this->sendException) {
            throw $this->sendException;
        }

        return $this->sent[] = $message;
    }

    public function receive(): Message
    {
        if ($this->receiveException) {
            throw $this->receiveException;
        }

        return array_shift($this->receives) ?? throw new ConnectionTimeoutException();
    }

    public function isConnected(): bool
    {
        return $this->connected;
    }

    public function disconnect(): void
    {
        $this->connected = false;
        $this->disconnects++;
    }
}

class SocketClusterServiceHarness extends SocketClusterService
{
    public function __construct(Client $client, array $options = [])
    {
        $this->client  = $client;
        $this->options = $options;
        $this->uri     = 'ws://socket.test/';
    }

    public function handshakeError(): ?string
    {
        return $this->handshakeError;
    }
}

class RecordingSocketClusterService extends SocketClusterService
{
    public array $sentMessages = [];

    public function __construct()
    {
    }

    public function send($channel, array $data = []): bool
    {
        $this->sentMessages[] = [$channel, $data];

        return true;
    }
}

class StaticRecordingSocketClusterService extends SocketClusterService
{
    public static ?self $lastInstance = null;

    public array $sentMessages = [];

    public function __construct(public array|string $capturedOptions = [])
    {
    }

    public function send($channel, array $data = []): bool
    {
        $this->sentMessages[] = [$channel, $data];

        return true;
    }

    public static function instance($options = []): SocketClusterService
    {
        return static::$lastInstance = new static($options);
    }
}

function decode_socket_cluster_payload(string $payload): array
{
    return json_decode($payload, true, flags: JSON_THROW_ON_ERROR);
}

it('creates publish payloads for string and laravel channels', function () {
    $payload        = SocketClusterMessage::createSocketClusterPayload(['id' => 123], 'orders.created', 44);
    $channelPayload = SocketClusterMessage::createSocketClusterPayload(['status' => 'ready'], new Channel('dispatch'), 45);

    expect(decode_socket_cluster_payload($payload))->toBe([
        'event' => '#publish',
        'data'  => [
            'channel' => 'orders.created',
            'data'    => ['id' => 123],
        ],
        'cid' => 44,
    ])->and(decode_socket_cluster_payload($channelPayload))->toBe([
        'event' => '#publish',
        'data'  => [
            'channel' => 'dispatch',
            'data'    => ['status' => 'ready'],
        ],
        'cid' => 45,
    ]);
});

it('omits the channel key for channel-less publish payloads', function () {
    $payload = SocketClusterMessage::createSocketClusterPayload(['ok' => true], '', 7);

    expect(decode_socket_cluster_payload($payload))->toBe([
        'event' => '#publish',
        'data'  => [
            'data' => ['ok' => true],
        ],
        'cid' => 7,
    ]);
});

it('creates handshake payloads without publish data', function () {
    $payload   = SocketClusterMessage::createSocketClusterHandshake(98);
    $handshake = new SocketClusterHandshake(99);

    expect(decode_socket_cluster_payload($payload))->toBe([
        'event' => '#handshake',
        'data'  => [],
        'cid'   => 98,
    ])->and($handshake->getOpcode())->toBe('text')
        ->and(decode_socket_cluster_payload($handshake->getContent()))->toBe([
            'event' => '#handshake',
            'data'  => [],
            'cid'   => 99,
        ]);
});

it('stores message state and exposes a concrete text websocket message', function () {
    $message = new SocketClusterMessage('activity', ['count' => 2], 51);
    $text    = SocketClusterMessage::create('activity', ['count' => 3]);

    expect($message->channel)->toBe('activity')
        ->and($message->data)->toBe(['count' => 2])
        ->and($message->cid)->toBe(51)
        ->and($message->getOpcode())->toBe('text')
        ->and(decode_socket_cluster_payload($message->getContent()))->toBe([
            'event' => '#publish',
            'data'  => [
                'channel' => 'activity',
                'data'    => ['count' => 2],
            ],
            'cid' => 51,
        ])
        ->and($text)->toBeInstanceOf(Text::class)
        ->and($text->getOpcode())->toBe('text')
        ->and(decode_socket_cluster_payload($text->getContent()))->toBe([
            'event' => '#publish',
            'data'  => [
                'channel' => 'activity',
                'data'    => ['count' => 3],
            ],
            'cid' => 1,
        ]);
});

it('merges configured options and normalizes socket cluster uris', function () {
    bind_test_container([
        'broadcasting.connections.socketcluster.options' => [
            'host'    => ' configured.test ',
            'port'    => 8000,
            'path'    => '/socketcluster/',
            'query'   => ['token' => 'abc'],
            'timeout' => 5,
        ],
    ]);

    $probe = new SocketClusterServiceProbe([
        'nested' => ['trimmed' => ' value '],
    ]);

    expect($probe->exposeGetOptions(['secure' => true, 'host' => 'override.test']))->toMatchArray([
        'secure' => true,
        'host'   => 'override.test',
        'port'   => 8000,
        'path'   => '/socketcluster/',
    ])->and($probe->exposeGetOptions('https://fleetbase.test:443/realtime?tenant=acme'))->toMatchArray([
        'scheme' => 'https',
        'host'   => 'fleetbase.test',
        'port'   => 443,
        'path'   => '/realtime',
        'query'  => 'tenant=acme',
    ])->and($probe->exposeParseOptions([
        'scheme' => 'https',
        'host'   => '/socket.test/',
        'port'   => 443,
        'path'   => '/ws/',
        'query'  => 'tenant=acme&token=xyz',
    ]))->toBe('wss://socket.test:443/ws/?tenant=acme&token=xyz')
        ->and($probe->exposeParseOptions([
            'secure' => false,
            'host'   => 'socket.test',
            'query'  => ['tenant' => 'acme'],
        ]))->toBe('ws://socket.test/?tenant=acme')
        ->and($probe->getOption('nested'))->toBe(['trimmed' => ' value '])
        ->and($probe->getOption('nested.trimmed'))->toBe('value')
        ->and($probe->getOption('missing', 'fallback'))->toBe('fallback');
});

it('creates socket cluster service instances and publishes through the static service contract', function () {
    $probe = SocketClusterServiceProbe::instance(['host' => 'socket.test']);

    expect($probe)->toBeInstanceOf(SocketClusterServiceProbe::class);

    expect(StaticRecordingSocketClusterService::publish('company.1', ['event' => 'updated'], ['host' => 'socket.test']))->toBeTrue()
        ->and(StaticRecordingSocketClusterService::$lastInstance)->toBeInstanceOf(StaticRecordingSocketClusterService::class)
        ->and(StaticRecordingSocketClusterService::$lastInstance->capturedOptions)->toBe(['host' => 'socket.test'])
        ->and(StaticRecordingSocketClusterService::$lastInstance->sentMessages)->toBe([
            ['company.1', ['event' => 'updated']],
        ]);
});

it('constructs socket cluster clients from normalized connection options without connecting immediately', function () {
    $service = new SocketClusterService([
        'secure' => false,
        'host'   => 'socket.test',
        'path'   => '/socketcluster/',
        'query'  => ['tenant' => 'acme'],
    ]);

    expect($service->getUri())->toBe('ws://socket.test:8000/socketcluster/?tenant=acme')
        ->and($service->getClient())->toBeInstanceOf(Client::class);
});

it('sends configured handshake headers such as Origin to the websocket client', function () {
    $service = new SocketClusterService([
        'secure'  => false,
        'host'    => 'socket.test',
        'headers' => ['Origin' => 'https://console.example.test'],
    ]);

    $headers = (fn () => $this->headers)->call($service->getClient());

    expect($headers)->toBe(['Origin' => 'https://console.example.test']);
});

it('applies the connection options to the websocket client', function () {
    $service = new SocketClusterService([
        'host'          => 'socket.test',
        'timeout'       => '3',
        'fragment_size' => 1024,
        'persistent'    => true,
        'context'       => ['ssl' => ['verify_peer' => false]],
        'origin'        => 'https://console.example.test',
        'headers'       => ['X-Forwarded-For' => ['10.0.0.1', '10.0.0.2']],
    ]);

    $configuration = (fn () => $this->configuration)->call($service->getClient());
    $headers       = (fn () => $this->headers)->call($service->getClient());

    expect($configuration->getTimeout())->toBe(3.0)
        ->and($configuration->getFrameSize())->toBe(1024)
        ->and($configuration->isPersistent())->toBeTrue()
        ->and($configuration->getContext()->getOption('ssl', 'verify_peer'))->toBeFalse()
        ->and($headers)->toBe(['Origin' => 'https://console.example.test', 'X-Forwarded-For' => '10.0.0.1, 10.0.0.2']);
});

it('waits five seconds for the socket server unless a timeout is configured', function () {
    bind_test_container(['broadcasting.connections.socketcluster.options' => []]);

    $service       = new SocketClusterService(['host' => 'socket.test']);
    $configuration = (fn () => $this->configuration)->call($service->getClient());

    expect($configuration->getTimeout())->toBe(5)
        ->and($configuration->isPersistent())->toBeFalse();
});

it('frames socket cluster messages as websocket text', function () {
    $message = new SocketClusterMessage('activity', ['count' => 2], 51);
    $frames  = $message->getFrames(16);

    expect(count($frames))->toBeGreaterThan(1)
        ->and($frames[0]->getOpcode())->toBe(1)
        ->and($frames[1]->getOpcode())->toBe(0)
        ->and(implode('', array_map(fn ($frame) => $frame->getPayload(), $frames)))->toBe($message->getContent())
        ->and((new SocketClusterHandshake(1))->getFrames()[0]->getOpcode())->toBe(1);
});

it('broadcasts payloads to every channel through the socket cluster service', function () {
    $service     = new RecordingSocketClusterService();
    $broadcaster = new SocketClusterBroadcaster($service);

    $broadcaster->broadcast(['company.1', 'company.2'], 'IgnoredEventName', ['message' => 'updated']);

    expect($service->sentMessages)->toBe([
        ['company.1', ['message' => 'updated']],
        ['company.2', ['message' => 'updated']],
    ])->and($broadcaster->auth(null))->toBeNull()
        ->and($broadcaster->validAuthenticationResponse(null, true))->toBeNull();
});

it('sends socket cluster handshakes messages and records successful response state', function () {
    $client  = new SocketClusterClientFake([new Text('handshake-ok'), new Ping(), new Binary('publish-ok'), new Text('late'), new Close(1000)]);
    $service = new SocketClusterServiceHarness($client, ['timeout' => ' 5 ']);

    expect($service->getClient())->toBe($client)
        ->and($service->getUri())->toBe('ws://socket.test/')
        ->and($service->getOption('timeout'))->toBe('5')
        ->and($service->send('activity', ['count' => 2]))->toBeTrue()
        ->and($service->response())->toBe('publish-ok')
        ->and($service->error())->toBeNull()
        ->and($client->isConnected())->toBeFalse()
        ->and($client->disconnects)->toBe(1)
        ->and($client->sent)->toHaveCount(3)
        ->and($client->sent[0])->toBeInstanceOf(SocketClusterHandshake::class)
        ->and($client->sent[1])->toBeInstanceOf(SocketClusterMessage::class)
        ->and($client->sent[2])->toBeInstanceOf(Close::class);
});

it('acknowledges a close from the server and reports no response', function (int $received, int $acknowledged) {
    $client  = new SocketClusterClientFake([new Text('handshake-ok'), new Close($received)]);
    $service = new SocketClusterServiceHarness($client);

    expect($service->send('activity'))->toBeTrue()
        ->and($service->response())->toBeNull()
        ->and($client->isConnected())->toBeFalse()
        ->and($client->sent)->toHaveCount(3)
        ->and($client->sent[2])->toBeInstanceOf(Close::class)
        ->and($client->sent[2]->getCloseStatus())->toBe($acknowledged);
})->with([
    'with a status'    => [4009, 4009],
    'without a status' => [0, 1000],
]);

it('captures socket cluster send and handshake failures without throwing', function (Throwable $exception, string $message) {
    $sendClient  = new SocketClusterClientFake([], $exception);
    $sendService = new SocketClusterServiceHarness($sendClient);

    expect($sendService->send('activity'))->toBeFalse()
        ->and($sendService->error())->toBe($message)
        ->and($sendClient->isConnected())->toBeFalse();

    $handshakeClient  = new SocketClusterClientFake([], null, $exception);
    $handshakeService = new SocketClusterServiceHarness($handshakeClient);

    expect($handshakeService->handshake(10))->toBeFalse()
        ->and($handshakeService->handshakeError())->toBe($message)
        ->and($handshakeClient->isConnected())->toBeFalse();
})->with([
    'connection exception' => [new ConnectionClosedException(), 'Connection has unexpectedly closed'],
    'timeout exception'    => [new ConnectionTimeoutException(), 'Connection operation timeout'],
    'generic exception'    => [new RuntimeException('socket failed'), 'socket failed'],
]);
