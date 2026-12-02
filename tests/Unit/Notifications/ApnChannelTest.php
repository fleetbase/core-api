<?php

use Fleetbase\Notifications\Channels\ApnChannel;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Events\Dispatcher;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Facade;
use NotificationChannels\Apn\ApnMessage;
use NotificationChannels\Apn\ClientFactory;
use Pushok\AuthProviderInterface;
use Pushok\Client as PushOkClient;
use Pushok\Response as PushOkResponse;

if (!function_exists('report')) {
    function report($exception): void
    {
        $GLOBALS['apn_channel_reported'][] = $exception;
    }
}

class ApnChannelTestAuthProvider implements AuthProviderInterface
{
    public function authenticateClient(Pushok\Request $request)
    {
    }
}

class ApnChannelTestClientFactory extends ClientFactory
{
    public function __construct(public PushOkClient $client)
    {
    }

    public function instance(): PushOkClient
    {
        return $this->client;
    }
}

/** Records what would be sent instead of calling Apple, answering with the responses it is given per token. */
class ApnChannelHarness extends ApnChannel
{
    public array $sent = [];

    /** @var array<string, array{0: int, 1: string}> token => [status, reason] */
    public array $answers = [];

    public bool $failProduction = false;

    protected function sendNotifications(PushOkClient $client, ApnMessage $message, array $tokens): array
    {
        $production = (fn () => $this->isProductionEnv)->call($client);
        if ($production && $this->failProduction) {
            throw new RuntimeException('apple is unreachable');
        }
        $this->sent[] = ['production' => $production, 'tokens' => $tokens];

        return array_map(function (string $token) {
            [$status, $reason] = $this->answers[$token] ?? [PushOkResponse::APNS_SUCCESS, ''];

            return new PushOkResponse($status, "apns-id: id-{$token}", $reason === '' ? '' : json_encode(['reason' => $reason]), $token);
        }, $tokens);
    }
}

class ApnChannelTestNotification extends Notification
{
    public function toApn($notifiable): ApnMessage
    {
        return ApnMessage::create()->title('Dispatch')->body('New order');
    }
}

class ApnChannelTestNotifiable
{
    public function __construct(private array $tokens)
    {
    }

    public function routeNotificationFor(string $channel, $notification = null): array
    {
        return $this->tokens;
    }
}

function apn_channel_fixture(bool $withDevices = true): Capsule
{
    EloquentModel::clearBootedModels();
    EloquentModel::unsetEventDispatcher();
    $GLOBALS['apn_channel_reported'] = [];
    $connection                      = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
    $key                             = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_pkey_export($key, $privateKey);
    $container = bind_test_container([
        'database.default'             => 'mysql',
        'database.connections.mysql'   => $connection,
        'fleetbase.connection.db'      => 'mysql',
        'api.cache.enabled'            => false,
        'broadcasting.connections.apn' => [
            'key_id'              => 'ABC123DEFG',
            'team_id'             => 'TEAM123456',
            'app_bundle_id'       => 'com.fleetbase.test',
            'private_key_content' => trim($privateKey),
            'production'          => true,
        ],
    ]);

    $capsule = new Capsule($container);
    $capsule->addConnection($connection, 'mysql');
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    EloquentModel::unsetEventDispatcher();
    $capsule->getDatabaseManager()->setDefaultConnection('mysql');
    $container->instance('db', $capsule->getDatabaseManager());
    Facade::clearResolvedInstances();

    if ($withDevices) {
        $capsule->getConnection('mysql')->getSchemaBuilder()->create('user_devices', function ($table) {
            $table->increments('id');
            $table->string('uuid')->nullable();
            $table->string('token')->nullable();
            $table->string('environment')->nullable();
            $table->string('status')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        $capsule->getConnection('mysql')->table('user_devices')->insert([
            ['uuid' => 'device-store', 'token' => 'token-store', 'environment' => 'production', 'status' => 'active'],
            ['uuid' => 'device-old', 'token' => 'token-old', 'environment' => null, 'status' => 'active'],
            ['uuid' => 'device-xcode', 'token' => 'token-xcode', 'environment' => 'development', 'status' => 'active'],
            ['uuid' => 'device-gone', 'token' => 'token-gone', 'environment' => 'sandbox', 'status' => 'active'],
        ]);
    }

    return $capsule;
}

function apn_channel(array &$failed = []): ApnChannelHarness
{
    $events = new Dispatcher();
    $events->listen(NotificationFailed::class, function (NotificationFailed $event) use (&$failed) {
        $failed[] = $event->data;
    });

    return new ApnChannelHarness(new ApnChannelTestClientFactory(new PushOkClient(new ApnChannelTestAuthProvider(), true)), $events);
}

afterEach(function () {
    unset($GLOBALS['apn_channel_reported']);
    EloquentModel::clearBootedModels();
    Facade::clearResolvedInstances();
});

test('the apn channel sends development builds through the sandbox and the rest through the configured service', function () {
    $capsule                        = apn_channel_fixture();
    $failed                         = [];
    $channel                        = apn_channel($failed);
    $channel->answers['token-gone'] = [410, 'Unregistered'];
    $channel->answers['token-old']  = [400, 'PayloadEmpty'];

    $responses = $channel->send(new ApnChannelTestNotifiable(['token-store', 'token-old', 'token-xcode', 'token-gone']), new ApnChannelTestNotification());

    expect($channel->sent)->toBe([
        ['production' => true, 'tokens' => ['token-store', 'token-old']],
        ['production' => false, 'tokens' => ['token-xcode', 'token-gone']],
    ])
        ->and($responses)->toHaveCount(4)
        ->and(array_column($failed, 'token'))->toBe(['token-old', 'token-gone'])
        // Only a token Apple says is dead is retired; a bad payload is not the device's fault
        ->and($capsule->getConnection('mysql')->table('user_devices')->pluck('status', 'token')->all())->toBe([
            'token-store' => 'active',
            'token-old'   => 'active',
            'token-xcode' => 'active',
            'token-gone'  => 'invalid',
        ]);
});

test('the apn channel sends nothing without tokens and keeps going when one service fails', function () {
    apn_channel_fixture();
    $channel = apn_channel();

    expect($channel->send(new ApnChannelTestNotifiable([]), new ApnChannelTestNotification()))->toBeNull();

    $channel->failProduction = true;
    $responses               = $channel->send(new ApnChannelTestNotifiable(['token-store', 'token-xcode']), new ApnChannelTestNotification());

    expect($responses)->toHaveCount(1)
        ->and($responses[0]->getDeviceToken())->toBe('token-xcode')
        ->and($GLOBALS['apn_channel_reported'])->toHaveCount(1)
        ->and($GLOBALS['apn_channel_reported'][0]->getMessage())->toBe('apple is unreachable');
});

test('the apn channel sends through the configured service when devices cannot be read and reports a token it cannot retire', function () {
    apn_channel_fixture(false);
    $channel                        = apn_channel();
    $channel->answers['token-gone'] = [410, 'BadDeviceToken'];

    $responses = $channel->send(new ApnChannelTestNotifiable(['token-xcode', 'token-gone']), new ApnChannelTestNotification());

    expect($channel->sent)->toBe([['production' => true, 'tokens' => ['token-xcode', 'token-gone']]])
        ->and($responses)->toHaveCount(2)
        ->and($GLOBALS['apn_channel_reported'])->toHaveCount(1)
        ->and($GLOBALS['apn_channel_reported'][0])->toBeInstanceOf(Illuminate\Database\QueryException::class);
});
