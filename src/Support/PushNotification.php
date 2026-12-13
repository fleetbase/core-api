<?php

namespace Fleetbase\Support;

use Fleetbase\Models\File;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Kreait\Firebase\Contract\Messaging;
use Kreait\Laravel\Firebase\FirebaseProjectManager;
use NotificationChannels\Apn\ApnMessage;
use NotificationChannels\Fcm\FcmMessage;
use NotificationChannels\Fcm\Resources\Notification as FcmNotification;
use Pushok\AuthProvider\Token as PuskOkToken;
use Pushok\Client as PushOkClient;

class PushNotification
{
    /**
     * @param string|null $category the iOS notification category (`aps.category`), which picks the
     *                              buttons the app registered for it (Navigator: `chat_message_received`,
     *                              `order_ping`). Null leaves the push without buttons, as before.
     */
    public static function createApnMessage(string $title, string $body, array $data = [], ?string $action = null, ?string $category = null): ApnMessage
    {
        $client = static::getApnClient();
        $custom = $data;

        if ($action) {
            $custom['action'] = ['action' => $action, 'params' => $data];
        }

        // Title, body, custom data and badge go in through create(), which is the same in
        // laravel-notification-channels/apn 5 and 6. The setters are not: 6 removed action()
        // and changed custom($key, $value) to custom(array $custom).
        $message = ApnMessage::create($title, $body, $custom, 1);

        if ($category) {
            $message->category($category);
        }

        $message->via($client);

        return $message;
    }

    /**
     * @param string|null $category a push the driver answers from the notification (Navigator:
     *                              `chat_message_received`, `order_ping`). Android only adds buttons to a
     *                              notification the app posts itself, so such a push is sent to Android as
     *                              data only (`title`, `body` and `category` in the data) and the app shows
     *                              it; iOS gets the alert with `aps.category`. See createActionableFcmMessage().
     */
    public static function createFcmMessage(string $title, string $body, array $data = [], ?string $category = null): FcmMessage
    {
        if ($category) {
            return static::createActionableFcmMessage($title, $body, $data, $category);
        }

        // Configure FCM
        static::configureFcmClient();

        // Create Notification
        $notification = new FcmNotification(
            title: $title,
            body: $body
        );

        return (new FcmMessage(notification: $notification))
            ->data($data)
            ->custom([
                'android' => [
                    // High priority so the push is delivered while the device is in Doze
                    'priority'     => 'high',
                    'notification' => [
                        'color' => '#4391EA',
                        'sound' => 'default',
                    ],
                    'fcm_options' => [
                        'analytics_label' => 'analytics',
                    ],
                ],
                'apns' => [
                    'payload' => [
                        'aps' => [
                            'sound' => 'default',
                        ],
                    ],
                    'fcm_options' => [
                        'analytics_label' => 'analytics',
                    ],
                ],
            ])
            ->usingClient(static::getFcmMessagingClient());
    }

    /**
     * A push with answer buttons, through FCM. With a `notification` block Android shows the push
     * itself while the app is in the background, and it can't carry buttons; without one, the app
     * receives it and posts the notification with the category's buttons (and, for an offer, its
     * countdown). An iOS device reached through FCM still gets an ordinary alert, with the category.
     */
    public static function createActionableFcmMessage(string $title, string $body, array $data, string $category): FcmMessage
    {
        static::configureFcmClient();

        $strings = [];
        foreach ($data as $key => $value) {
            if ($value === null) {
                continue;
            }
            $strings[(string) $key] = is_scalar($value) ? (is_bool($value) ? ($value ? 'true' : 'false') : (string) $value) : json_encode($value);
        }
        $strings = array_merge($strings, ['title' => $title, 'body' => $body, 'category' => $category]);

        return (new FcmMessage(notification: null))
            ->data($strings)
            ->custom([
                'android' => [
                    // High priority so the push is delivered (and shown) while the device is in Doze
                    'priority'    => 'high',
                    'fcm_options' => [
                        'analytics_label' => 'analytics',
                    ],
                ],
                'apns' => [
                    'payload' => [
                        'aps' => [
                            'alert'    => ['title' => $title, 'body' => $body],
                            'sound'    => 'default',
                            'category' => $category,
                        ],
                    ],
                    'fcm_options' => [
                        'analytics_label' => 'analytics',
                    ],
                ],
            ])
            ->usingClient(static::getFcmMessagingClient());
    }

    /**
     * @param bool|null $production which of Apple's services to use; the configured one when null
     */
    public static function getApnClient(?bool $production = null): PushOkClient
    {
        $forced = $production;
        $config = config('broadcasting.connections.apn');

        // Get the APN key file and it's contents and store to config
        if (is_array($config) && isset($config['private_key_file_id']) && Str::isUuid($config['private_key_file_id'])) {
            $apnKeyFile = File::where('uuid', $config['private_key_file_id'])->first();
            if ($apnKeyFile) {
                $apnKeyFileContents = Storage::disk($apnKeyFile->disk)->get($apnKeyFile->path);
                if ($apnKeyFileContents) {
                    $config['private_key_content'] = str_replace('\\n', "\n", trim($apnKeyFileContents));
                }
            }
        }

        // Always unsetset apn `private_key_path` and `private_key_file`
        unset($config['private_key_path'], $config['private_key_file']);

        $production = data_get($config, 'production');
        if ($production === null) {
            $production = app()->isProduction();
        }
        $isProductionEnv = $forced ?? Utils::castBoolean($production);

        return new PushOkClient(PuskOkToken::create($config), $isProductionEnv);
    }

    public static function configureFcmClient()
    {
        $config = config('firebase.projects.app');

        if (is_array($config) && isset($config['credentials_file_id']) && Str::isUuid($config['credentials_file_id'])) {
            $firebaseCredentialsFile = File::where('uuid', $config['credentials_file_id'])->first();
            if ($firebaseCredentialsFile) {
                $firebaseCredentialsContent = Storage::disk($firebaseCredentialsFile->disk)->get($firebaseCredentialsFile->path);
                if ($firebaseCredentialsContent) {
                    $firebaseCredentialsContentArray = json_decode($firebaseCredentialsContent, true);
                    if (is_array($firebaseCredentialsContentArray)) {
                        $firebaseCredentialsContentArray['private_key'] =  str_replace('\\n', "\n", trim($firebaseCredentialsContentArray['private_key']));
                    }
                    $config['credentials'] = $firebaseCredentialsContentArray;
                }
            }
        }

        // Always unset apn `credentials_file`
        unset($config['credentials_file']);

        // Update config
        config(['firebase.projects.app' => $config]);

        return $config;
    }

    protected static function getFcmMessagingClient(): Messaging
    {
        $container      = Container::getInstance();
        $projectManager = new FirebaseProjectManager($container, $container->make('config'));

        return $projectManager->project('app')->messaging();
    }
}
