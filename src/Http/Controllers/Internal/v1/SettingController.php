<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Auth\OAuth\AppleClientSecretFactory;
use Fleetbase\Auth\OAuth\Contracts\OAuthProviderDriver;
use Fleetbase\Auth\OAuth\CredentialCheck;
use Fleetbase\Auth\OAuth\Drivers\AppleDriver;
use Fleetbase\Auth\OAuth\Exceptions\OAuthProviderNotConfiguredException;
use Fleetbase\Auth\OAuth\Exceptions\UnknownOAuthProviderException;
use Fleetbase\Auth\OAuth\OAuthProviderConfig;
use Fleetbase\Auth\OAuth\OAuthProviderRegistry;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Http\Requests\Admin\SaveOAuthConfigRequest;
use Fleetbase\Http\Requests\AdminRequest;
use Fleetbase\Models\File;
use Fleetbase\Models\Setting;
use Fleetbase\Notifications\TestPushNotification;
use Fleetbase\Services\OAuth\OAuthConfigRepository;
use Fleetbase\Services\OAuth\OAuthFlowService;
use Fleetbase\Services\SmsService;
use Fleetbase\Support\AdminAudit;
use Fleetbase\Support\PlatformApi;
use Fleetbase\Support\SocketCluster\SocketClusterService;
use Fleetbase\Support\SocketCluster\SocketSettings;
use Fleetbase\Support\SocketCluster\SocketToken;
use Fleetbase\Support\Utils;
use Fleetbase\Twilio\Manager as TwilioManager;
use Fleetbase\Twilio\Support\Laravel\Facade as TwilioFacade;
use Fleetbase\Twilio\TwilioInterface;
use Illuminate\Http\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class SettingController extends Controller
{
    /**
     * Simple admin overview metrics -- v1.
     *
     * @return void
     */
    public function adminOverview(AdminRequest $request)
    {
        $metrics                        = [];
        $metrics['total_users']         = \Fleetbase\Models\User::all()->count();
        $metrics['total_organizations'] = \Fleetbase\Models\Company::all()->count();
        $metrics['total_transactions']  = \Fleetbase\Models\Transaction::all()->count();

        return response()->json($metrics);
    }

    /**
     * Get platform API token status.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getPlatformApiToken(AdminRequest $request)
    {
        return response()->json(PlatformApi::status());
    }

    /**
     * Rotate the platform API token.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function rotatePlatformApiToken(AdminRequest $request)
    {
        $before = PlatformApi::status();
        $token  = PlatformApi::rotateToken();

        AdminAudit::record('platform_token.rotated', [
            'subject_type' => 'token',
            'subject_uuid' => 'platform_api',
            'subject_name' => 'Platform API token',
            'before'       => $before,
            'after'        => PlatformApi::status(),
        ]);

        return response()->json(array_merge(PlatformApi::status(), [
            'token' => $token,
        ]));
    }

    /**
     * Revoke the platform API token.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function revokePlatformApiToken(AdminRequest $request)
    {
        $before = PlatformApi::status();
        PlatformApi::revokeToken();

        AdminAudit::record('platform_token.revoked', [
            'subject_type' => 'token',
            'subject_uuid' => 'platform_api',
            'subject_name' => 'Platform API token',
            'before'       => $before,
            'after'        => PlatformApi::status(),
        ]);

        return response()->json(PlatformApi::status());
    }

    /**
     * Retrieves the current filesystem configuration including details about configured storage drivers.
     * It specifically fetches configurations for AWS S3 and Google Cloud Storage (GCS).
     *
     * @param AdminRequest $request the incoming request
     *
     * @return \Illuminate\Http\JsonResponse JSON response containing the filesystem configuration details
     */
    public function getFilesystemConfig(AdminRequest $request)
    {
        $driver = config('filesystems.default');
        $disks  = array_keys(config('filesystems.disks', []));

        // additional configurables
        $s3Bucket   = config('filesystems.disks.s3.bucket');
        $s3Url      = config('filesystems.disks.s3.url');
        $s3Endpoint = config('filesystems.disks.s3.endpoint');

        // Get GCS bucket
        $gcsBucket   = config('filesystems.disks.gcs.bucket');

        // Get GCS configurations
        $isGoogleCloudStorageEnvConfigued = (!empty(env('GOOGLE_CLOUD_STORAGE_BUCKET')) && !empty(env('GOOGLE_CLOUD_PROJECT_ID'))) || !empty(env('GOOGLE_APPLICATION_CREDENTIALS')) || !empty(env('GOOGLE_CLOUD_KEY_FILE'));

        // Get the GCS configuration file if any
        $gcsCredentialsFileId = config('filesystems.disks.gcs.key_file_id');
        $gcsCredentialsFile   = null;
        if (Str::isUuid($gcsCredentialsFileId)) {
            $gcsCredentialsFile = File::where('uuid', $gcsCredentialsFileId)->first();
        }

        return response()->json([
            'driver'                           => $driver,
            'disks'                            => $disks,
            's3Bucket'                         => $s3Bucket,
            's3Url'                            => $s3Url,
            's3Endpoint'                       => $s3Endpoint,
            'gcsBucket'                        => $gcsBucket,
            'isGoogleCloudStorageEnvConfigued' => $isGoogleCloudStorageEnvConfigued,
            'gcsCredentialsFileId'             => $gcsCredentialsFileId,
            'gcsCredentialsFile'               => $gcsCredentialsFile,
        ]);
    }

    /**
     * Saves the updated filesystem configuration based on the incoming request.
     * It handles the settings for various filesystem drivers like local, AWS S3, and GCS.
     *
     * @param AdminRequest $request the incoming request containing filesystem configuration data
     *
     * @return \Illuminate\Http\JsonResponse JSON response indicating the success status of the operation
     */
    public function saveFilesystemConfig(AdminRequest $request)
    {
        $driver = $request->input('driver', 'local');
        $s3     = $request->input('s3', config('filesystems.disks.s3'));
        $gcs    = static::_getGcsConfigWithIcomingRequest($request);

        AdminAudit::settings('filesystem', ['system.filesystem.driver', 'system.filesystem.gcs', 'system.filesystem.s3'], function () use ($driver, $gcs, $s3) {
            Setting::configureSystem('filesystem.driver', $driver);
            Setting::configureSystem('filesystem.gcs', $gcs);
            Setting::configureSystem('filesystem.s3', array_merge(config('filesystems.disks.s3', []), $s3));
        });

        // Refresh config
        $this->refreshConfigCache();

        return response()->json(['status' => 'OK']);
    }

    /**
     * Extracts the Google Cloud Storage (GCS) configuration from the incoming request.
     * Updates the GCS configuration based on the provided bucket information and credentials file ID.
     *
     * @param Request $request the incoming request with GCS configuration details
     *
     * @return array the updated GCS configuration array
     */
    private static function _getGcsConfigWithIcomingRequest(Request $request): array
    {
        $gcsBucket                  = $request->input('gcsBucket');
        $gcsCredentialsFileId       = $request->input('gcsCredentialsFileId');
        $gcsConfig                  = config('filesystems.disks.gcs');
        $gcsConfig['bucket']        = $gcsBucket;
        if ($gcsCredentialsFileId) {
            $gcsCredentialsContent = static::_setupGcsConfigUsingFileId($gcsCredentialsFileId);
            if (is_array($gcsCredentialsContent)) {
                $gcsConfig['key_file']    = $gcsCredentialsContent;
                $gcsConfig['key_file_id'] = $gcsCredentialsFileId;
                if (isset($gcsCredentialsContent['project_id'])) {
                    $gcsConfig['project_id'] = $gcsCredentialsContent['project_id'];
                }
            }
        } else {
            unset($gcsConfig['key_file_id']);
            $gcsConfig['key_file'] = [];
        }

        return $gcsConfig;
    }

    /**
     * Sets up the Google Cloud Storage (GCS) configuration using a given file ID.
     * Retrieves the credentials file for GCS and decodes its contents to use in the GCS configuration.
     *
     * @param string $fileId the UUID of the file containing GCS credentials
     *
     * @return array an array containing the parsed content of the GCS credentials file
     */
    private static function _setupGcsConfigUsingFileId(string $fileId): array
    {
        if (!Str::isUuid($fileId)) {
            return [];
        }

        // Get the "GOOGLE_APPLICATION_CREDENTIALS" file
        $gcsCredentialsFile = File::where('uuid', $fileId)->first();
        if ($gcsCredentialsFile) {
            $gcsCredentialsFileContents = Storage::disk($gcsCredentialsFile->disk)->get($gcsCredentialsFile->path);
            if (is_string($gcsCredentialsFileContents)) {
                $gcsCredentialsFileContents = json_decode($gcsCredentialsFileContents, true);

                return $gcsCredentialsFileContents;
            }
        }

        return [];
    }

    /**
     * Creates a file and uploads it to the users default disks.
     *
     * @param Request $request the incoming HTTP request containing the authenticated user
     *
     * @return \Illuminate\Http\JsonResponse returns a JSON response with a success message and HTTP status 200
     */
    public function testFilesystemConfig(AdminRequest $request)
    {
        $disk     = $request->input('disk', config('filesystems.default'));
        $message  = 'Filesystem configuration is successful, test file uploaded.';
        $status   = 'success';
        $uploaded = false;

        // set config values from input
        config(['filesystems.default' => $disk]);
        try {
            Storage::disk($disk)->put('testfile.txt', 'Hello World');
        } catch (\Aws\S3\Exception\S3Exception $e) {
            $message = $e->getMessage();
            $status  = 'error';
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            $status  = 'error';
        }

        // confirm file uploaded
        try {
            $uploaded = Storage::disk($disk)->exists('testfile.txt');
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            $status  = 'error';
        }

        // sometimes there is no error but file is not uploaded
        if (!$uploaded) {
            $status  = 'error';
            $message = 'Configuration is working, but test file upload failed for uknown reasons.';
        }

        return response()->json(['status' => $status, 'message' => $message, 'uploaded' => $uploaded]);
    }

    /**
     * Loads and sends the mail configuration.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getMailConfig(AdminRequest $request)
    {
        $mailer                   = config('mail.default');
        $from                     = config('mail.from');
        $mailers                  = Arr::except(array_keys(config('mail.mailers', [])), ['log', 'array', 'failover']);
        $smtpConfig               = config('mail.mailers.smtp');
        $microsoftGraphConfig     = config('mail.mailers.microsoft-graph');
        $mailgunConfig            = config('services.mailgun');
        $postmarkConfig           = config('services.postmark');
        $sendgridConfig           = config('services.sendgrid');
        $resendConfig             = config('services.resend');

        $config = [
            'mailer'      => $mailer,
            'mailers'     => $mailers,
            'fromAddress' => data_get($from, 'address'),
            'fromName'    => data_get($from, 'name'),
        ];

        foreach ($smtpConfig as $key => $value) {
            if ($key === 'transport') {
                continue;
            }

            $config['smtp' . ucfirst($key)] = $value;
        }

        foreach ($microsoftGraphConfig as $key => $value) {
            if ($key === 'transport') {
                continue;
            }

            $config['microsoftGraph' . ucfirst($key)] = $value;
        }

        foreach ($mailgunConfig as $key => $value) {
            $config['mailgun' . ucfirst($key)] = $value;
        }

        foreach ($postmarkConfig as $key => $value) {
            $config['postmark' . ucfirst($key)] = $value;
        }

        foreach ($sendgridConfig as $key => $value) {
            $config['sendgrid' . ucfirst($key)] = $value;
        }

        foreach ($resendConfig as $key => $value) {
            $config['resend' . ucfirst($key)] = $value;
        }

        return response()->json($config);
    }

    /**
     * Saves mail configuration.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveMailConfig(AdminRequest $request)
    {
        $mailer             = $request->input('mailer', 'smtp');
        $from               = $request->inputArray('from', []);
        $smtp               = $request->inputArray('smtp');
        $mailgun            = $request->inputArray('mailgun');
        $postmark           = $request->inputArray('postmark');
        $sendgrid           = $request->inputArray('sendgrid');
        $resend             = $request->inputArray('resend');
        $microsoftGraph     = $request->inputArray('microsoftGraph');

        $keys = ['system.mail.mailer', 'system.mail.from', 'system.mail.mailers.smtp', 'system.mail.mailers.microsoft-graph', 'system.services.mailgun', 'system.services.postmark', 'system.services.sendgrid', 'system.services.resend'];
        AdminAudit::settings('mail', $keys, function () use ($mailer, $from, $smtp, $microsoftGraph, $mailgun, $postmark, $sendgrid, $resend) {
            Setting::configureSystem('mail.mailer', $mailer);
            Setting::configureSystem('mail.from', $from);
            Setting::configureSystem('mail.mailers.smtp', array_merge(['transport' => 'smtp'], $smtp));
            Setting::configureSystem('mail.mailers.microsoft-graph', array_merge(['transport' => 'microsoft-graph'], $microsoftGraph));
            Setting::configureSystem('services.mailgun', $mailgun);
            Setting::configureSystem('services.postmark', $postmark);
            Setting::configureSystem('services.sendgrid', $sendgrid);
            Setting::configureSystem('services.resend', $resend);
        });

        // Refresh config
        $this->refreshConfigCache();

        return response()->json(['status' => 'OK']);
    }

    /**
     * Sends a test email to the authenticated user.
     *
     * This function retrieves the authenticated user from the given request and sends a
     * test email to the user's email address. It returns a JSON response indicating whether
     * the email was sent successfully.
     *
     * @param Request $request the incoming HTTP request containing the authenticated user
     *
     * @return \Illuminate\Http\JsonResponse returns a JSON response with a success message and HTTP status 200
     */
    public function testMailConfig(AdminRequest $request)
    {
        $mailer = $request->input('mailer', 'smtp');
        $from   = $request->input(
            'from',
            [
                'address' => Utils::getDefaultMailFromAddress(),
                'name'    => 'Fleetbase',
            ]
        );
        $smtp           = $request->input('smtp', []);
        $microsoftGraph = $request->inputArray('microsoftGraph');
        $mailgun        = $request->inputArray('mailgun');
        $postmark       = $request->inputArray('postmark');
        $sendgrid       = $request->inputArray('sendgrid');
        $resend         = $request->inputArray('resend');
        $user           = $request->user();
        $message        = 'Mail configuration is successful, check your inbox for the test email to confirm.';
        $status         = 'success';

        // set config values from input
        config(['mail.default' => $mailer, 'mail.from' => $from, 'mail.mailers.smtp' => array_merge(['transport' => 'smtp'], $smtp)]);

        // set mailer configs
        if ($mailer === 'microsoft-graph') {
            config(['mail.mailers.microsoft-graph' => array_merge(['transport' => 'microsoft-graph'], $microsoftGraph)]);
        }

        if ($mailer === 'mailgun') {
            config(['services.mailgun' => $mailgun]);
        }

        if ($mailer === 'postmark') {
            config(['services.postmark' => $postmark]);
        }

        if ($mailer === 'sendgrid') {
            config(['services.sendgrid' => $sendgrid]);
        }

        if ($mailer === 'resend') {
            config(['services.resend' => $resend]);
        }

        try {
            Mail::send(new \Fleetbase\Mail\TestMail($user, $mailer));
        } catch (\Aws\Ses\Exception\SesException|\Exception $e) {
            $message = $e->getMessage();
            $status  = 'error';
        }

        return response()->json(['status' => $status, 'message' => $message]);
    }

    /**
     * Loads and sends the queue configuration.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getQueueConfig(AdminRequest $request)
    {
        $driver      = config('queue.default');
        $connections = array_keys(config('queue.connections', []));

        // additional configurables
        $beanstalkdHost  = config('queue.connections.beanstalkd.host');
        $beanstalkdQueue = config('queue.connections.beanstalkd.queue');
        $sqsPrefix       = config('queue.connections.sqs.prefix');
        $sqsQueue        = config('queue.connections.sqs.queue');
        $sqsSuffix       = config('queue.connections.sqs.suffix');

        return response()->json([
            'driver'          => $driver,
            'connections'     => $connections,
            'beanstalkdHost'  => $beanstalkdHost,
            'beanstalkdQueue' => $beanstalkdQueue,
            'sqsPrefix'       => $sqsPrefix,
            'sqsQueue'        => $sqsQueue,
            'sqsSuffix'       => $sqsSuffix,
        ]);
    }

    /**
     * Saves queue configuration.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveQueueConfig(AdminRequest $request)
    {
        $driver     = $request->input('driver', 'sync');
        $sqs        = $request->input('sqs', config('queue.connections.sqs'));
        $beanstalkd = $request->input('beanstalkd', config('queue.connections.beanstalkd'));

        AdminAudit::settings('queue', ['system.queue.driver', 'system.queue.sqs', 'system.queue.beanstalkd'], function () use ($driver, $sqs, $beanstalkd) {
            Setting::configureSystem('queue.driver', $driver);
            Setting::configureSystem('queue.sqs', array_merge(config('queue.connections.sqs'), $sqs));
            Setting::configureSystem('queue.beanstalkd', array_merge(config('queue.connections.beanstalkd'), $beanstalkd));
        });

        // Refresh config
        $this->refreshConfigCache();

        return response()->json(['status' => 'OK']);
    }

    /**
     * Sends a test message to the queue .
     *
     * @param Request $request the incoming HTTP request containing the authenticated user
     *
     * @return \Illuminate\Http\JsonResponse returns a JSON response with a success message and HTTP status 200
     */
    public function testQueueConfig(AdminRequest $request)
    {
        $queue   = $request->input('queue', config('queue.connections.sqs.queue'));
        $message = 'Queue configuration is successful, message sent to queue.';
        $status  = 'success';

        // set config values from input
        config(['queue.default' => $queue]);

        try {
            Queue::pushRaw(json_encode(['message' => 'Hello World']));
        } catch (\Aws\Sqs\Exception\SqsException $e) {
            $message = $e->getMessage();
            $status  = 'error';
        } catch (\Throwable $e) {
            $message = $e->getMessage();
            $status  = 'error';
        }

        return response()->json(['status' => $status, 'message' => $message]);
    }

    /**
     * Loads and sends the services configuration.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getServicesConfig(AdminRequest $request)
    {
        /** aws service */
        $awsKey    = config('services.aws.key', env('AWS_ACCESS_KEY_ID'));
        $awsSecret = config('services.aws.secret', env('AWS_SECRET_ACCESS_KEY'));
        $awsRegion = config('services.aws.region', env('AWS_DEFAULT_REGION', 'us-east-1'));

        /** ipinfo service */
        $ipinfoApiKey = config('services.ipinfo.api_key', env('IPINFO_API_KEY'));

        /** google maps service */
        $googleMapsApiKey = config('services.google_maps.api_key', env('GOOGLE_MAPS_API_KEY'));
        $googleMapsLocale = config('services.google_maps.locale', env('GOOGLE_MAPS_LOCALE', 'us'));

        /** twilio service */
        $twilioSid   = config('services.twilio.sid', env('TWILIO_SID'));
        $twilioToken = config('services.twilio.token', env('TWILIO_TOKEN'));
        $twilioFrom  = config('services.twilio.from', env('TWILIO_FROM'));
        $sms         = $this->getSmsServicesConfig();

        /** sentry service */
        $sentryDsn = config('sentry.dsn', env('SENTRY_LARAVEL_DSN', env('SENTRY_DSN')));

        return response()->json([
            'awsKey'           => $awsKey,
            'awsSecret'        => $awsSecret,
            'awsRegion'        => $awsRegion,
            'ipinfoApiKey'     => $ipinfoApiKey,
            'googleMapsApiKey' => $googleMapsApiKey,
            'googleMapsLocale' => $googleMapsLocale,
            'twilioSid'        => $twilioSid,
            'twilioToken'      => $twilioToken,
            'twilioFrom'       => $twilioFrom,
            'sms'              => $sms,
            'sentryDsn'        => $sentryDsn,
        ]);
    }

    /**
     * Saves services configuration.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveServicesConfig(AdminRequest $request)
    {
        $aws                = $request->input('aws', config('services.aws'));
        $ipinfo             = $request->input('ipinfo', config('services.ipinfo'));
        $googleMaps         = $request->input('googleMaps', config('services.google_maps'));
        $twilio             = $request->input('twilio', config('services.twilio'));
        $sentry             = $request->input('sentry', config('sentry.dsn'));
        $smsProviders       = $request->input('sms.providers', config('services.sms.providers', config('sms.providers', [])));
        $smsDefaultProvider = $request->input('sms.defaultProvider', config('sms.default_provider'));
        $smsRoutingRules    = $request->input('sms.routingRules', config('sms.routing_rules', []));

        $keys = ['system.services.aws', 'system.services.ipinfo', 'system.services.google_maps', 'system.services.twilio', 'system.services.sms', 'system.sms.default_provider', 'system.sms.routing_rules', 'system.services.sentry'];
        AdminAudit::settings('services', $keys, function () use ($aws, $ipinfo, $googleMaps, $twilio, $smsProviders, $smsDefaultProvider, $smsRoutingRules, $sentry) {
            Setting::configureSystem('services.aws', array_merge(config('services.aws', []), $aws));
            Setting::configureSystem('services.ipinfo', array_merge(config('services.ipinfo', []), $ipinfo));
            Setting::configureSystem('services.google_maps', array_merge(config('services.google_maps', []), $googleMaps));
            Setting::configureSystem('services.twilio', array_merge(config('services.twilio', []), $twilio));
            Setting::configureSystem('services.sms', array_merge(config('services.sms', []), [
                'providers' => $smsProviders,
            ]));
            Setting::configureSystem('sms.default_provider', $smsDefaultProvider);
            Setting::configureSystem('sms.routing_rules', $smsRoutingRules);
            Setting::configureSystem('services.sentry', array_merge(config('sentry', []), $sentry));
        });

        // Refresh config
        $this->refreshConfigCache();

        return response()->json(['status' => 'OK']);
    }

    /**
     * Sends a test SMS message using any configured SMS provider.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function testSmsProviderConfig(AdminRequest $request)
    {
        $provider = $request->input('provider', config('sms.default_provider', SmsService::PROVIDER_TWILIO));
        $phone    = $request->input('phone');
        $message  = $request->input('message', 'This is a Fleetbase SMS test.');
        $config   = $request->input('config', []);

        if (!$phone) {
            return response()->json(['status' => 'error', 'message' => 'No test phone number provided!']);
        }

        $this->setTemporarySmsProviderConfig($provider, is_array($config) ? $config : []);

        $status          = 'success';
        $responseMessage = 'SMS configuration is successful, SMS sent to ' . $phone . '.';
        $result          = null;

        try {
            $result = app(SmsService::class)->send($phone, $message, ['purpose' => 'admin_test'], $provider);
            if (is_array($result) && data_get($result, 'success') === false) {
                $status          = 'error';
                $responseMessage = data_get($result, 'error', 'SMS provider returned an error.');
            }
        } catch (\Throwable $e) {
            $responseMessage = $e->getMessage();
            $status          = 'error';
        } finally {
            $this->releaseTwilioClient();
        }

        return response()->json([
            'status'   => $status,
            'message'  => $responseMessage,
            'provider' => $provider,
            'result'   => $result,
        ]);
    }

    /**
     * Loads and sends the notification channel configurations.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getNotificationChannelsConfig(AdminRequest $request)
    {
        // get apn config
        $apn = config('broadcasting.connections.apn');

        if (is_array($apn) && isset($apn['private_key_file_id'])) {
            $apn['private_key_file'] = File::where('uuid', $apn['private_key_file_id'])->first();
        }

        // get firebase config
        $firebase = config('firebase.projects.app');

        if (is_array($firebase) && isset($firebase['credentials_file_id'])) {
            $firebase['credentials_file'] = File::where('uuid', $firebase['credentials_file_id'])->first();
        }

        return response()->json([
            'apn'      => $apn,
            'firebase' => $firebase,
        ]);
    }

    /**
     * Saves notification channels configuration.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveNotificationChannelsConfig(AdminRequest $request)
    {
        $apn         = array_merge(config('broadcasting.connections.apn', []), $request->inputArray('apn', []));
        $firebase    = array_merge(config('firebase.projects.app', []), $request->inputArray('firebase', []));

        // Get the APN key file and it's contents and store to config
        $apn = static::_setupApnConfigUsingFileId($apn);

        // Get credentials config array from file contents
        $firebase = static::_setupFcmConfigUsingFileId($firebase);

        AdminAudit::settings('notification_channels', ['system.broadcasting.apn', 'system.firebase.app'], function () use ($apn, $firebase) {
            Setting::configureSystem('broadcasting.apn', $apn);
            Setting::configureSystem('firebase.app', $firebase);
        });

        // Refresh config
        $this->refreshConfigCache();

        return response()->json(['status' => 'OK']);
    }

    /**
     * Test notification channels configuration.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function testNotificationChannelsConfig(AdminRequest $request)
    {
        $title         = $request->input('title', 'Hello World from Fleetbase 🚀');
        $message       = $request->input('message', 'This is a test push notification!');
        $apnToken      = $request->input('apnToken');
        $fcmToken      = $request->input('fcmToken');
        $apn           = $request->inputArray('apn', config('broadcasting.connections.apn'));
        $firebase      = $request->inputArray('firebase', config('firebase.projects.app'));

        // Get the APN key file and it's contents and store to config
        $apn = static::_setupApnConfigUsingFileId($apn);

        // Get credentials config array from file contents
        $firebase = static::_setupFcmConfigUsingFileId($firebase);

        // temporarily set apn config here
        config(['broadcasting.connections.apn' => $apn]);

        // temporarily set apn config here
        config(['firebase.projects.app' => $firebase]);

        // trigger test notification
        $notifiable = (new AnonymousNotifiable());

        if ($apnToken) {
            $notifiable->route('apn', $apnToken);
        }

        if ($fcmToken) {
            $notifiable->route('fcm', $fcmToken);
        }

        $status          = 'success';
        $responseMessage = 'Notification sent successfully.';

        try {
            $notifiable->notify(new TestPushNotification($title, $message));
        } catch (\Throwable $e) {
            $responseMessage = $e->getMessage();
            $status          = 'error';
        }

        return response()->json(['status' => $status, 'message' => $responseMessage]);
    }

    /**
     * Sets up the Apple Push Notification (APN) configuration using a specified file ID.
     *
     * This function retrieves the APN key file based on the provided file ID, extracts its contents,
     * and stores them in the configuration array. The function expects an array with at least the
     * 'private_key_file_id' element, which should be a valid UUID. The function modifies the
     * input array by setting the 'private_key_content' and unsetting 'private_key_path' and
     * 'private_key_file'.
     *
     * @param array $apn an associative array containing the APN configuration,
     *                   specifically the 'private_key_file_id'
     *
     * @return array the modified APN configuration array with 'private_key_content' set
     *
     * @throws Exception if file retrieval or processing fails
     */
    private static function _setupApnConfigUsingFileId(array $apn = []): array
    {
        // Get the APN key file and it's contents and store to config
        if (is_array($apn) && isset($apn['private_key_file_id']) && Str::isUuid($apn['private_key_file_id'])) {
            $apnKeyFile = File::where('uuid', $apn['private_key_file_id'])->first();
            if ($apnKeyFile) {
                $apnKeyFileContents = Storage::disk($apnKeyFile->disk)->get($apnKeyFile->path);
                if ($apnKeyFileContents) {
                    $apn['private_key_content'] = str_replace('\\n', "\n", trim($apnKeyFileContents));
                }
            }
        }

        // Always set apn `private_key_path` and `private_key_file`
        unset($apn['private_key_path'], $apn['private_key_file']);

        return $apn;
    }

    /**
     * Sets up Firebase Cloud Messaging (FCM) configuration using a specified file ID.
     *
     * This function retrieves the FCM credentials file based on the provided file ID, extracts
     * its contents, and decodes it into an array. It expects an array with at least the
     * 'credentials_file_id' element, which should be a valid UUID. The function modifies the
     * input array by setting the 'credentials' element with the extracted and processed credentials
     * content and unsetting 'credentials_file'.
     *
     * @param array $firebase an associative array containing the Firebase configuration,
     *                        specifically the 'credentials_file_id'
     *
     * @return array the modified Firebase configuration array with 'credentials' set
     *
     * @throws Exception if file retrieval or processing fails
     */
    private static function _setupFcmConfigUsingFileId(array $firebase = []): array
    {
        if (is_array($firebase) && isset($firebase['credentials_file_id']) && Str::isUuid($firebase['credentials_file_id'])) {
            $firebaseCredentialsFile = File::where('uuid', $firebase['credentials_file_id'])->first();
            if ($firebaseCredentialsFile) {
                $firebaseCredentialsContent = Storage::disk($firebaseCredentialsFile->disk)->get($firebaseCredentialsFile->path);
                if ($firebaseCredentialsContent) {
                    $firebaseCredentialsContentArray = json_decode($firebaseCredentialsContent, true);
                    if (is_array($firebaseCredentialsContentArray)) {
                        $firebaseCredentialsContentArray['private_key'] =  str_replace('\\n', "\n", trim($firebaseCredentialsContentArray['private_key']));
                    }
                    $firebase['credentials'] = $firebaseCredentialsContentArray;
                }
            }
        }

        // Always set apn `credentials_file`
        unset($firebase['credentials_file']);

        return $firebase;
    }

    /**
     * Get branding settings.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getBrandingSettings()
    {
        $brandingSettings = Setting::getBranding();

        return response()->json(['brand' => $brandingSettings]);
    }

    /**
     * Saves branding settings.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveBrandingSettings(AdminRequest $request)
    {
        $iconUuid     = $request->input('brand.icon_uuid');
        $logoUuid     = $request->input('brand.logo_uuid');
        $defaultTheme = $request->input('brand.default_theme');

        AdminAudit::settings('branding', ['branding.default_theme', 'branding.icon_uuid', 'branding.logo_uuid', 'branding.onboarding_text'], function () use ($request, $defaultTheme, $iconUuid, $logoUuid) {
            if ($defaultTheme) {
                Setting::configure('branding.default_theme', $defaultTheme);
            }

            if ($iconUuid) {
                Setting::configure('branding.icon_uuid', $iconUuid);
            } else {
                Setting::configure('branding.icon_uuid', null);
            }

            if ($logoUuid) {
                Setting::configure('branding.logo_uuid', $logoUuid);
            } else {
                Setting::configure('branding.logo_uuid', null);
            }

            // A console from before this setting does not send it: leave what is saved alone.
            if ($request->has('brand.onboarding_text')) {
                $onboardingText = $request->input('brand.onboarding_text');
                Setting::configure('branding.onboarding_text', is_string($onboardingText) && trim($onboardingText) !== '' ? trim($onboardingText) : null);
            }
        });

        $brandingSettings = Setting::getBranding();

        return response()->json(['brand' => $brandingSettings]);
    }

    /**
     * Sends a test SMS message using Twilio.
     *
     * @param Request $request the incoming HTTP request containing the authenticated user
     *
     * @return \Illuminate\Http\JsonResponse returns a JSON response with a success message and HTTP status 200
     */
    public function testTwilioConfig(AdminRequest $request)
    {
        $sid   = $request->input('sid');
        $token = $request->input('token');
        $from  = $request->input('from');
        $phone = $request->input('phone');

        if (!$phone) {
            return response()->json(['status' => 'error', 'message' => 'No test phone number provided!']);
        }

        // Set config from request
        config(['twilio.twilio.connections.twilio.sid' => $sid, 'twilio.twilio.connections.twilio.token' => $token, 'twilio.twilio.connections.twilio.from' => $from]);
        $this->refreshTwilioClient();

        $message = 'Twilio configuration is successful, SMS sent to ' . $phone . '.';
        $status  = 'success';

        try {
            TwilioFacade::message($phone, 'This is a Twilio test from Fleetbase');
        } catch (\Twilio\Exceptions\RestException $e) {
            $message = $e->getMessage();
            $status  = 'error';
        } catch (\ErrorException $e) {
            $message = $e->getMessage();
            $status  = 'error';
        } catch (\Exception $e) {
            $message = $e->getMessage();
            $status  = 'error';
        } catch (\Error $e) {
            $message = $e->getMessage();
            $status  = 'error';
        } finally {
            $this->releaseTwilioClient();
        }

        return response()->json(['status' => $status, 'message' => $message]);
    }

    protected function getSmsServicesConfig(): array
    {
        $providers = array_replace_recursive(config('sms.providers', []), config('services.sms.providers', []));

        if (!isset($providers[SmsService::PROVIDER_TWILIO])) {
            $providers[SmsService::PROVIDER_TWILIO] = [];
        }

        $providers[SmsService::PROVIDER_TWILIO] = array_replace_recursive($providers[SmsService::PROVIDER_TWILIO], config('services.twilio', []));

        return [
            'defaultProvider' => config('sms.default_provider', SmsService::PROVIDER_TWILIO),
            'routingRules'    => config('sms.routing_rules', []),
            'providers'       => $providers,
            'available'       => app(SmsService::class)->getAvailableProviders(),
        ];
    }

    protected function setTemporarySmsProviderConfig(string $provider, array $providerConfig): void
    {
        $providers            = array_replace_recursive(config('sms.providers', []), config('services.sms.providers', []));
        $providers[$provider] = array_replace_recursive($providers[$provider] ?? [], $providerConfig);

        config([
            'services.sms.providers' => $providers,
            'sms.providers'          => array_replace_recursive(config('sms.providers', []), $providers),
        ]);

        if ($provider === SmsService::PROVIDER_TWILIO) {
            config([
                'services.twilio'                  => array_replace_recursive(config('services.twilio', []), $providerConfig),
                'twilio.twilio.connections.twilio' => array_replace_recursive(config('twilio.twilio.connections.twilio', []), $providerConfig),
            ]);
            $this->refreshTwilioClient();
        }

        if ($provider === SmsService::PROVIDER_CALLPRO) {
            config([
                'services.callpromn' => array_replace_recursive(config('services.callpromn', []), $providerConfig),
            ]);
        }
    }

    /**
     * Rebuild the Twilio client from the config just applied.
     *
     * The Twilio manager copies its connection settings when it is built, and both the
     * container singleton and the facade's static cache keep the built manager. Under
     * Octane the facade cache outlives the request, so a test send kept using the
     * credentials the worker first saw: it failed with "Credentials are required to create
     * a Client" when none were saved, or quietly used the saved ones instead of those just
     * entered. A stand-in bound in place of the real manager is left alone.
     */
    protected function refreshTwilioClient(): void
    {
        TwilioFacade::clearResolvedInstance('twilio');

        if (!app()->bound('twilio')) {
            return;
        }

        $current = app()->resolved('twilio') ? app('twilio') : null;
        if ($current !== null && !($current instanceof TwilioManager)) {
            return;
        }

        // Build it here from this request's config: the provider's singleton closure reads
        // the config of the application it was registered on, which under Octane is the
        // worker's base application, not the copy this request just changed.
        $manager = $current ? get_class($current) : TwilioManager::class;
        $config  = config('twilio.twilio', []);

        app()->instance('twilio', new $manager($config['default'] ?? 'twilio', $config['connections'] ?? []));
        app()->forgetInstance(TwilioInterface::class);
    }

    /**
     * Forget the facade's cached Twilio client once a test send is done, so the credentials
     * under test don't outlive this request in a long-running worker and get used for real
     * messages (verification codes, notifications) sent by later requests.
     */
    protected function releaseTwilioClient(): void
    {
        TwilioFacade::clearResolvedInstance('twilio');
    }

    /**
     * Sends a test exception to Sentry.
     *
     * @param Request $request the incoming HTTP request containing the authenticated user
     *
     * @return \Illuminate\Http\JsonResponse returns a JSON response with a success message and HTTP status 200
     */
    public function testSentryConfig(AdminRequest $request)
    {
        $dsn       = $request->input('dsn');
        $clientDsn = $dsn;

        // Set config from request
        config(['sentry.dsn' => $dsn]);

        if (is_string($dsn) && $dsn !== '') {
            try {
                $clientDsn = \Sentry\Dsn::createFromString($dsn);
            } catch (\InvalidArgumentException) {
                return response()->json([
                    'status'  => 'error',
                    'message' => 'The provided Sentry DSN is invalid.',
                ]);
            }
        }

        $message       = 'Sentry configuration is successful, test Exception sent.';
        $status        = 'success';
        $clientBuilder = null;

        try {
            $clientBuilder = \Sentry\ClientBuilder::create([
                'dsn'                => $clientDsn,
                'release'            => env('SENTRY_RELEASE'),
                'environment'        => app()->environment(),
                'traces_sample_rate' => 1.0,
            ]);
            // @codeCoverageIgnoreStart
            // Sentry client construction errors depend on SDK versions that throw instead of normalizing invalid options.
        } catch (\Exception $e) {
            $message = $e->getMessage();
            $status  = 'error';
        }
        // @codeCoverageIgnoreEnd

        if ($clientBuilder) {
            // Set the Laravel SDK identifier and version
            $clientBuilder->setSdkIdentifier(\Sentry\Laravel\Version::SDK_IDENTIFIER);
            $clientBuilder->setSdkVersion(\Sentry\Laravel\Version::SDK_VERSION);

            // Create hub
            $hub = new \Sentry\State\Hub($clientBuilder->getClient());

            // Create test exception
            $testException = null;

            try {
                throw new \Exception('This is a test exception sent from the Sentry Laravel SDK.');
            } catch (\Exception $exception) {
                $testException = $exception;
            }

            try {
                // Capture test exception
                $hub->captureException($testException);
                // @codeCoverageIgnoreStart
                // Sentry capture failures depend on the external SDK transport after the client is built.
            } catch (\Exception $e) {
                $message = $e->getMessage();
                $status  = 'error';
            }
            // @codeCoverageIgnoreEnd
        }

        return response()->json(['status' => $status, 'message' => $message]);
    }

    /**
     * Test SocketCluster Configuration.
     *
     * With socket authentication on, publishes only to the signed-in user's own
     * `test.{user uuid}` channel and ignores any channel in the request. With it off, publishes
     * to the requested channel (default `test`) as before, so existing consoles keep working.
     * The channel used is returned so the console can subscribe to it.
     *
     * @param Request $request the incoming HTTP request containing the authenticated user
     *
     * @return \Illuminate\Http\JsonResponse returns a JSON response with a success message and HTTP status 200
     */
    public function testSocketcluster(AdminRequest $request)
    {
        $userUuid = session('user');
        $scoped   = SocketToken::enabled();

        if ($scoped && (!is_string($userUuid) || $userUuid === '')) {
            return response()->json([
                'status'   => 'error',
                'message'  => 'No signed-in user to publish the test message for.',
                'channel'  => null,
                'response' => null,
            ]);
        }

        // Get the channel to publish to
        $channel  = $scoped ? 'test.' . $userUuid : (string) $request->input('channel', 'test');
        $message  = 'Socket broadcasted message successfully.';
        $status   = 'success';
        $sent     = false;
        $response = null;

        $socketClusterClient = new SocketClusterService();

        try {
            $sent = $socketClusterClient->send($channel, [
                'message' => 'Hello World',
                'sender'  => 'Fleetbase',
            ]);
            $response = $socketClusterClient->response();
            // @codeCoverageIgnoreStart
            // SocketClusterService::send() catches these transport failures internally and returns false.
        } catch (\WebSocket\ConnectionException $e) {
            $message = $e->getMessage();
        } catch (\WebSocket\TimeoutException $e) {
            $message = $e->getMessage();
        } catch (\Throwable $e) {
            $message = $e->getMessage();
        }
        // @codeCoverageIgnoreEnd

        if (!$sent) {
            $status = 'error';
        }

        return response()->json(
            [
                'status'   => $status,
                'message'  => $message,
                'channel'  => $channel,
                'response' => $response,
            ]
        );
    }

    /**
     * Socket server settings: the effective values with their sources, and the socket
     * server's live status.
     *
     * The auth key is never part of the response; `settings.key_configured` says whether it is set.
     */
    public function getSocketSettings(AdminRequest $request)
    {
        return response()->json($this->socketSettingsPayload());
    }

    /**
     * Save any subset of the socket settings; a null value clears it back to the environment.
     *
     * Switching socket authentication on needs SOCKETCLUSTER_AUTH_KEY, which can only be set in
     * the environment, so it is refused (422 `key_missing`) without one.
     */
    public function saveSocketSettings(AdminRequest $request)
    {
        $validated = $request->validate(SocketSettings::rules());

        if (($validated['enabled'] ?? null) !== null && filter_var($validated['enabled'], FILTER_VALIDATE_BOOLEAN) && SocketToken::key() === null) {
            return response()->error('Socket authentication cannot be switched on until SOCKETCLUSTER_AUTH_KEY is set on the API and the socket server.', 422, ['code' => 'key_missing']);
        }

        $change = SocketSettings::store($validated);

        activity('settings')
            ->causedBy($request->user())
            ->event('socket_settings_updated')
            ->withProperties(['fields' => array_keys(array_intersect_key($validated, array_flip(SocketSettings::FIELDS))), 'old' => $change['before'], 'new' => $change['after']])
            ->log('Socket settings updated');

        [$before, $after] = AdminAudit::changes((array) $change['before'], (array) $change['after']);
        AdminAudit::record('settings.socket.updated', [
            'subject_type' => 'setting',
            'subject_uuid' => 'socket',
            'subject_name' => 'Socket settings',
            'before'       => $before,
            'after'        => $after,
        ]);

        return response()->json($this->socketSettingsPayload());
    }

    /**
     * @return array{settings: array, status: ?array, status_error: ?string}
     */
    protected function socketSettingsPayload(): array
    {
        $stats = SocketClusterService::stats();

        return [
            'settings'     => SocketSettings::effective(),
            'status'       => $stats['status'],
            'status_error' => $stats['error'],
        ];
    }

    /**
     * OAuth configuration, as an administrator should see it.
     *
     * No secret value is ever returned — not even to an admin. Each secret is reduced
     * to whether it is set plus a short trailing hint, which is enough to tell two
     * credentials apart when rotating without disclosing either.
     *
     * The response carries the provider schemas and the computed redirect URIs so the
     * console can render the form without hardcoding any provider, and so an operator
     * can copy the exact callback URL each provider's console requires.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function getOAuthConfig(AdminRequest $request, OAuthProviderRegistry $registry, OAuthConfigRepository $config, OAuthFlowService $flow)
    {
        return response()->json($this->oauthConfigPayload($registry, $config, $flow));
    }

    /**
     * Save OAuth configuration.
     *
     * Every field is filtered against the driver schemas before anything is written:
     * an unknown provider id, or a field a driver does not declare, is ignored. That is
     * what guarantees nothing but declared configuration — and in particular never a
     * driver class name — can reach the settings row.
     *
     * Secrets are encrypted by the repository. An empty secret means "keep the stored
     * one", because the form never receives the real value and so cannot echo it back.
     *
     * Deliberately does not call refreshConfigCache(): nothing here lives in config()
     * at runtime, so rewriting the config cache mid-request under a booted Octane worker
     * would be pure risk.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function saveOAuthConfig(SaveOAuthConfigRequest $request, OAuthProviderRegistry $registry, OAuthConfigRepository $config, OAuthFlowService $flow, AppleClientSecretFactory $apple)
    {
        $global = [];

        foreach (['enabled', 'allow_registration', 'auto_link'] as $key) {
            if ($request->has($key)) {
                $global[$key] = $request->boolean($key);
            }
        }

        $providers  = [];
        $secretKeys = [];

        foreach ($registry->schemas() as $id => $schema) {
            $input = $request->input('providers.' . $id);

            if (!is_array($input)) {
                continue;
            }

            $values = [];

            if (array_key_exists('enabled', $input)) {
                $values['enabled'] = filter_var($input['enabled'], FILTER_VALIDATE_BOOL);
            }

            foreach (array_keys($schema) as $field) {
                if (!array_key_exists($field, $input)) {
                    continue;
                }

                $value          = $input[$field];
                $values[$field] = is_string($value) ? trim($value) : null;
            }

            $providers[$id]  = $values;
            $secretKeys[$id] = $this->oauthSecretKeys($schema);
        }

        // A provider only goes live, or changes credentials while live, once the
        // provider itself has accepted those credentials. Checked before anything is
        // written, so a rejected save leaves every provider as it was.
        foreach ($providers as $id => $values) {
            $stored = $config->forProvider($id);
            $draft  = $config->draftFor($id, $values, $secretKeys[$id]);

            if (!$draft->enabled() || ($stored->enabled() && !$this->oauthCredentialsChanged($stored, $values, $secretKeys[$id]))) {
                continue;
            }

            $check = $this->checkOAuthProvider($registry->driverWith($id, $draft), $draft, $registry->schemas()[$id], $flow->redirectUri($id), $apple);

            if ($check['problem'] !== null) {
                return response()->error($check['message'], 422, ['code' => 'oauth_provider_check_failed', 'provider' => $id, 'problem' => $check['problem']]);
            }
        }

        AdminAudit::settings('oauth', ['system.' . OAuthConfigRepository::SETTINGS_KEY], fn () => $config->save($global, $providers, $secretKeys));

        return response()->json($this->oauthConfigPayload($registry, $config, $flow));
    }

    /**
     * Check a provider's configuration without signing anyone in.
     *
     * Runs against the form as it currently stands: `values` (the unsaved fields for
     * this provider) are layered over what is stored, so an administrator can check
     * credentials before saving them. Nothing is written.
     *
     * Confirms every required credential is present, that an Apple signing key
     * actually mints a client secret, and then asks the provider itself whether it
     * accepts the client credentials — see CredentialCheck.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function testOAuthConfig(AdminRequest $request, OAuthProviderRegistry $registry, OAuthConfigRepository $config, OAuthFlowService $flow, AppleClientSecretFactory $apple)
    {
        $id = (string) $request->input('provider');

        try {
            $registry->driver($id);
        } catch (UnknownOAuthProviderException $e) {
            return response()->error('Unknown sign-in provider.', 404, ['code' => 'unknown_provider']);
        }

        $schema = $registry->schemas()[$id];
        $input  = $request->input('values');
        $values = [];

        // Same filtering as a save: only fields the driver declares, only strings.
        foreach (array_keys($schema) as $field) {
            if (is_array($input) && array_key_exists($field, $input)) {
                $values[$field] = is_string($input[$field]) ? $input[$field] : null;
            }
        }

        $draft       = $config->draftFor($id, $values, $this->oauthSecretKeys($schema));
        $redirectUri = $flow->redirectUri($id);
        $check       = $this->checkOAuthProvider($registry->driverWith($id, $draft), $draft, $schema, $redirectUri, $apple);

        return response()->json(array_merge(['provider' => $id], $check, ['redirect_uri' => $redirectUri]));
    }

    /**
     * Everything that has to be true before a provider can be offered on the sign-in
     * page, cheapest first. Stops at the first problem.
     *
     * @param array<string, array{label?: string, secret?: bool, required?: bool}> $schema
     *
     * @return array{configured: bool, verified: bool, problem: ?string, missing: array<int, string>, message: string}
     */
    private function checkOAuthProvider(OAuthProviderDriver $driver, OAuthProviderConfig $config, array $schema, string $redirectUri, AppleClientSecretFactory $apple): array
    {
        $label   = $driver::label();
        $missing = [];

        foreach ($schema as $field => $definition) {
            if (($definition['required'] ?? false) !== true) {
                continue;
            }

            $present = ($definition['secret'] ?? false) === true ? $config->hasSecret($field) : $config->get($field) !== null;

            if (!$present) {
                $missing[] = $definition['label'] ?? $field;
            }
        }

        if ($missing !== [] || !$driver->isConfigured()) {
            return $this->oauthCheckResult(false, false, 'missing_credentials', $missing, 'Missing: ' . implode(', ', $missing ?: ['a required credential']) . '.');
        }

        if ($driver instanceof AppleDriver) {
            try {
                $apple->make($config);
            } catch (OAuthProviderNotConfiguredException $e) {
                return $this->oauthCheckResult(false, false, 'invalid_signing_key', [], 'The signing key could not be used to mint a client secret. Check that it is the full .p8 file for this Key ID.');
            }
        }

        return match ($driver->verifyCredentials($redirectUri)) {
            CredentialCheck::Verified            => $this->oauthCheckResult(true, true, null, [], $label . ' accepted these credentials.'),
            CredentialCheck::InvalidClient       => $this->oauthCheckResult(true, false, 'invalid_client', [], $label . ' rejected these credentials. Check the Client ID and Client Secret.'),
            CredentialCheck::RedirectUriMismatch => $this->oauthCheckResult(true, false, 'redirect_uri_mismatch', [], $label . ' does not recognise the callback URL. Register it exactly as shown below.'),
            CredentialCheck::Unreachable         => $this->oauthCheckResult(true, false, 'unreachable', [], $label . ' could not be reached to check these credentials. Try again shortly.'),
            CredentialCheck::Inconclusive        => $this->oauthCheckResult(true, false, 'inconclusive', [], $label . ' gave an unexpected answer, so these credentials could not be confirmed.'),
        };
    }

    /**
     * @param array<int, string> $missing
     *
     * @return array{configured: bool, verified: bool, problem: ?string, missing: array<int, string>, message: string}
     */
    private function oauthCheckResult(bool $configured, bool $verified, ?string $problem, array $missing, string $message): array
    {
        return ['configured' => $configured, 'verified' => $verified, 'problem' => $problem, 'missing' => $missing, 'message' => $message];
    }

    /**
     * Whether a save changes anything the provider authenticates — a new secret, or a
     * different value for any other field.
     *
     * @param array<string, mixed> $values
     * @param array<int, string>   $secretKeys
     */
    private function oauthCredentialsChanged(OAuthProviderConfig $stored, array $values, array $secretKeys): bool
    {
        foreach ($values as $key => $value) {
            if ($key === 'enabled') {
                continue;
            }

            if (in_array($key, $secretKeys, true)) {
                if (is_string($value) && trim($value) !== '') {
                    return true;
                }

                continue;
            }

            $value = is_string($value) && trim($value) !== '' ? trim($value) : null;

            if ($value !== $stored->get($key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, array{secret?: bool}> $schema
     *
     * @return array<int, string>
     */
    private function oauthSecretKeys(array $schema): array
    {
        return array_keys(array_filter($schema, fn (array $definition): bool => ($definition['secret'] ?? false) === true));
    }

    /**
     * @return array<string, mixed>
     */
    private function oauthConfigPayload(OAuthProviderRegistry $registry, OAuthConfigRepository $config, OAuthFlowService $flow): array
    {
        $definitions  = $registry->definitions();
        $schemas      = [];
        $redirectUris = [];

        foreach ($definitions as $definition) {
            $schemas[$definition['id']]      = $definition['schema'];
            $redirectUris[$definition['id']] = $flow->redirectUri($definition['id']);
        }

        return [
            'oauth'         => $config->toAdminArray($schemas),
            'providers'     => $definitions,
            'redirect_uris' => $redirectUris,
        ];
    }

    /**
     * Refresh config cache.
     */
    private function refreshConfigCache()
    {
        try {
            Artisan::call('config:clear');
            Artisan::call('config:cache');
        } catch (\Exception $e) {
            Log::error('Failed to refresh config cache.', ['error' => $e->getMessage()]);
        }
    }
}
