<?php

namespace Fleetbase\Providers;

use Fleetbase\Contracts\ResourceTransformer;
use Fleetbase\Models\Setting;
use Fleetbase\Support\EnvironmentMapper;
use Fleetbase\Support\NotificationRegistry;
use Fleetbase\Support\Reporting\ReportSchemaRegistry;
use Fleetbase\Support\ResourceTransformerRegistry;
use Fleetbase\Support\Telemetry;
use Fleetbase\Support\Utils;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

/**
 * CoreServiceProvider.
 */
class CoreServiceProvider extends ServiceProvider
{
    /**
     * The observers registered with the service provider.
     *
     * @var array
     */
    public $observers = [
        \Fleetbase\Models\Company::class                 => \Fleetbase\Observers\CompanyObserver::class,
        \Fleetbase\Models\User::class                    => \Fleetbase\Observers\UserObserver::class,
        \Fleetbase\Models\ApiCredential::class           => \Fleetbase\Observers\ApiCredentialObserver::class,
        \Fleetbase\Models\Notification::class            => \Fleetbase\Observers\NotificationObserver::class,
        \Fleetbase\Models\ChatParticipant::class         => \Fleetbase\Observers\ChatParticipantObserver::class,
        \Spatie\Activitylog\Models\Activity::class       => \Fleetbase\Observers\ActivityObserver::class,
    ];

    /**
     * The global middlewares to be registered with the service provider.
     *
     * @var array
     */
    public $globalMiddlewares = [
        \Fleetbase\Http\Middleware\RequestTimer::class,
        \Fleetbase\Http\Middleware\ResetJsonResourceWrap::class,
        \Fleetbase\Http\Middleware\MergeConfigFromSettings::class,
        \Fleetbase\Http\Middleware\EnsureFleetbaseConfigured::class,
        \Fleetbase\Http\Middleware\AttachCacheHeaders::class,
    ];

    /**
     * The middleware groups registered with the service provider.
     *
     * @var array
     */
    public $middleware = [
        'fleetbase.protected' => [
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            'auth:sanctum',
            \Fleetbase\Http\Middleware\SetupFleetbaseSession::class,
            // Suspended accounts (403) and impersonation tokens (expiry, read-only, tagging).
            \Fleetbase\Http\Middleware\GuardImpersonation::class,
            \Fleetbase\Http\Middleware\AuthorizationGuard::class,
            \Fleetbase\Http\Middleware\TrackPresence::class,
            \Fleetbase\Http\Middleware\ValidateETag::class,
        ],
        'fleetbase.api' => [
            \Fleetbase\Http\Middleware\ThrottleRequests::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Fleetbase\Http\Middleware\AuthenticateOnceWithBasicAuth::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \Fleetbase\Http\Middleware\LogApiRequests::class,
            // A person's own token (a driver's, a customer's) acts only as that person.
            \Fleetbase\Http\Middleware\GatePersonalAccessToken::class,
            \Fleetbase\Http\Middleware\IdempotentRequest::class,
        ],
        'fleetbase.platform-api' => [
            \Fleetbase\Http\Middleware\ThrottleRequests::class,
            \Fleetbase\Http\Middleware\AuthenticatePlatformApiToken::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
        ],
        // "fleetbase.api" that also accepts the platform token: for the routes an app
        // calls before its user has signed in.
        'fleetbase.api-or-platform' => [
            \Fleetbase\Http\Middleware\ThrottleRequests::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Fleetbase\Http\Middleware\AuthenticateApiOrPlatformToken::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \Fleetbase\Http\Middleware\LogApiRequests::class,
            \Fleetbase\Http\Middleware\GatePersonalAccessToken::class,
            \Fleetbase\Http\Middleware\IdempotentRequest::class,
        ],
    ];

    /**
     * Admin console capabilities core's moderation routes provide (PR B).
     *
     * @var array<int, string>
     */
    public const ADMIN_MODERATION_CAPABILITIES = [
        'org_moderation', 'org_archive', 'org_limits', 'org_update',
        'user_directory', 'user_moderation', 'user_sessions', 'user_two_fa_reset', 'user_admin_grant',
        'user_password_reset', 'user_verify', 'user_activity', 'impersonation',
    ];

    /**
     * Route middleware aliases registered with the service provider.
     *
     * - `admin.confirmed`: the route needs a live 2FA re-confirm token in `X-Admin-Confirm` (428 otherwise)
     * - `admin.two_fa`: system admins past their 2FA grace period get 403 `admin_two_fa_required`
     *
     * @var array<string, class-string>
     */
    public $middlewareAliases = [
        'admin.confirmed' => \Fleetbase\Http\Middleware\RequireAdminConfirmation::class,
        'admin.two_fa'    => \Fleetbase\Http\Middleware\EnforceAdminTwoFa::class,
    ];

    /**
     * The console commands registered with the service provider.
     *
     * @var array
     */
    public $commands = [
        \Fleetbase\Console\Commands\Recovery::class,
        \Fleetbase\Console\Commands\QueueStatusCommand::class,
        \Fleetbase\Console\Commands\AssignAdminRoles::class,
        \Fleetbase\Console\Commands\ForceResetDatabase::class,
        \Fleetbase\Console\Commands\CreateDatabase::class,
        \Fleetbase\Console\Commands\SeedDatabase::class,
        \Fleetbase\Console\Commands\MigrateSandbox::class,
        \Fleetbase\Console\Commands\InitializeSandboxKeyColumn::class,
        \Fleetbase\Console\Commands\SyncSandbox::class,
        \Fleetbase\Console\Commands\CreatePermissions::class,
        \Fleetbase\Console\Commands\NotifyInstalled::class,
        \Fleetbase\Console\Commands\FixUserCompanies::class,
        \Fleetbase\Console\Commands\PurgeApiLogs::class,
        \Fleetbase\Console\Commands\PurgeWebhookLogs::class,
        \Fleetbase\Console\Commands\PurgeActivityLogs::class,
        \Fleetbase\Console\Commands\PurgeScheduledTaskLogs::class,
        \Fleetbase\Console\Commands\PurgeAdminAuditLogs::class,
        \Fleetbase\Console\Commands\PurgeArchivedOrganizations::class,
        \Fleetbase\Console\Commands\ExpireAdminAccess::class,
        \Fleetbase\Console\Commands\PurgeOrphanedModelRecords::class,
        \Fleetbase\Console\Commands\DeleteUser::class,
        \Fleetbase\Console\Commands\CreateFirstAdmin::class,
        \Fleetbase\Console\Commands\BackupDatabase::class,
        \Fleetbase\Console\Commands\TelemetryPing::class,
        \Fleetbase\Console\Commands\CheckForUpdates::class,
        \Fleetbase\Console\Commands\RegisterHostedRoutingCommand::class,
        \Fleetbase\Console\Commands\SmsGuardMode::class,
        \Fleetbase\Console\Commands\SmsGuardPause::class,
        \Fleetbase\Console\Commands\SmsGuardUnpause::class,
        \Fleetbase\Console\Commands\SmsLedgerPrune::class,
        \Fleetbase\Console\Commands\OAuthServerKeys::class,
        \Fleetbase\Console\Commands\OAuthServerClient::class,
        \Fleetbase\Console\Commands\OAuthServerPrune::class,
    ];

    /**
     * Resource transformers to register, as classes implementing
     * `Fleetbase\Contracts\ResourceTransformer` or `class => options` entries.
     *
     * @var array<int|string, mixed>
     */
    public $transformers = [];

    /**
     * Register any application services.
     *
     * Within the register method, you should only bind things into the
     * service container. You should never attempt to register any event
     * listeners, routes, or any other piece of functionality within the
     * register method.
     *
     * More information on this can be found in the Laravel documentation:
     * https://laravel.com/docs/8.x/providers
     *
     * @return void
     */
    public function register()
    {
        // Apple pushes go to each device through the service its token belongs to (sandbox or production).
        $this->app->bind(\NotificationChannels\Apn\ApnChannel::class, \Fleetbase\Notifications\Channels\ApnChannel::class);

        $this->mergeConfigFrom(__DIR__ . '/../../config/database.connections.php', 'database.connections');
        $this->mergeConfigFrom(__DIR__ . '/../../config/database.redis.php', 'database.redis');
        $this->mergeConfigFrom(__DIR__ . '/../../config/broadcasting.connections.php', 'broadcasting.connections');
        $this->mergeConfigFrom(__DIR__ . '/../../config/fleetbase.php', 'fleetbase');
        $this->mergeConfigFrom(__DIR__ . '/../../config/api.php', 'api');
        $this->mergeConfigFrom(__DIR__ . '/../../config/auth.php', 'auth');
        $this->mergeConfigFrom(__DIR__ . '/../../config/sanctum.php', 'sanctum');
        $this->mergeConfigFrom(__DIR__ . '/../../config/twilio.php', 'twilio');
        $this->mergeConfigFrom(__DIR__ . '/../../config/twilio-notification-channel.php', 'twilio-notification-channel');
        $this->mergeConfigFrom(__DIR__ . '/../../config/firebase.php', 'firebase');
        $this->mergeConfigFrom(__DIR__ . '/../../config/webhook-server.php', 'webhook-server');
        $this->mergeConfigFrom(__DIR__ . '/../../config/permission.php', 'permission');
        $this->mergeConfigFrom(__DIR__ . '/../../config/activitylog.php', 'activitylog');
        $this->mergeConfigFrom(__DIR__ . '/../../config/schedule-monitor.php', 'schedule-monitor');
        $this->mergeConfigFrom(__DIR__ . '/../../config/excel.php', 'excel');
        $this->mergeConfigFrom(__DIR__ . '/../../config/sentry.php', 'sentry');
        $this->mergeConfigFrom(__DIR__ . '/../../config/database-backups.php', 'database-backups');
        $this->mergeConfigFrom(__DIR__ . '/../../config/responsecache.php', 'responsecache');
        $this->mergeConfigFrom(__DIR__ . '/../../config/image.php', 'image');
        $this->mergeConfigFrom(__DIR__ . '/../../config/sms.php', 'sms');
        $this->mergeConfigFrom(__DIR__ . '/../../config/oauth.php', 'oauth');
        $this->mergeConfigFrom(__DIR__ . '/../../config/oauth-server.php', 'oauth-server');

        // setup report schema registry
        $this->app->singleton(ReportSchemaRegistry::class, function () {
            return new ReportSchemaRegistry();
        });

        // Resource transformer registry: extensions register transformers against it during boot.
        $this->app->singleton(ResourceTransformerRegistry::class, function () {
            return new ResourceTransformerRegistry();
        });

        // OAuth services.
        //
        // scoped() rather than singleton(): Octane keeps workers alive across requests and
        // flushes scoped bindings between them. These services read settings and the current
        // request, so a singleton would carry one request's state (and one admin's
        // pre-save configuration) into the next.
        $this->app->scoped(\Fleetbase\Services\OAuth\OAuthStateService::class);
        $this->app->scoped(\Fleetbase\Services\OAuth\OAuthIdentityService::class);
        $this->app->scoped(\Fleetbase\Services\OAuth\OAuthConfigRepository::class);
        $this->app->scoped(\Fleetbase\Auth\OAuth\OAuthProviderRegistry::class);
        $this->app->scoped(\Fleetbase\Services\OAuth\OAuthFlowService::class);

        // Stateless collaborators — safe to share for the lifetime of the worker.
        $this->app->singleton(\Fleetbase\Auth\OAuth\IdTokenVerifier::class);
        $this->app->singleton(\Fleetbase\Auth\OAuth\AppleClientSecretFactory::class);

        // register file resolver service
        $this->app->singleton(\Fleetbase\Services\FileResolverService::class, function ($app) {
            return new \Fleetbase\Services\FileResolverService();
        });

        // register template render service
        $this->app->singleton(\Fleetbase\Services\TemplateRenderService::class, function ($app) {
            return new \Fleetbase\Services\TemplateRenderService();
        });
    }

    /**
     * Turn MySQL 8.4's `restrict_fk_on_non_standard_key` off for the connections a migration run
     * uses, so installs and upgrades don't fail on foreign keys that point at non-unique keys.
     *
     * @see \Fleetbase\Support\MigrationForeignKeyCompatibility
     */
    public function registerMigrationCompatibility(): void
    {
        if (!$this->app->bound('events') || !$this->app->bound('db')) {
            return;
        }

        \Fleetbase\Support\MigrationForeignKeyCompatibility::register($this->app['events'], $this->app['db']);
    }

    /**
     * Bootstrap any package services.
     *
     * @return void
     */
    public function boot()
    {
        $this->__hotfixCommonmarkDeprecation();
        $this->registerCommands();
        $this->scheduleCommands(function ($schedule) {
            $schedule->command('cache:prune-stale-tags')->hourly();
            // Log purges keep what Admin → Data retention says (Fleetbase\Support\AdminRetention):
            // `--retention` makes each command read its row's days when it runs, so the schedule
            // itself never reads settings. The defaults are the values these used before.
            $schedule->command('purge:api-logs --force --no-interaction --retention --keep-backups=30')->twiceDaily(1, 13);
            $schedule->command('purge:webhook-logs --force --no-interaction --retention --keep-backups=30')->twiceDaily(1, 13);
            $schedule->command('purge:activity-logs --force --no-interaction --retention --keep-backups=30')->twiceDaily(1, 13);
            $schedule->command('purge:scheduled-task-logs --force --no-interaction --retention --keep-backups=30')->twiceDaily(1, 13);
            $schedule->command('purge:admin-audit-logs --force --no-interaction --retention --keep-backups=30')->dailyAt('02:30');
            // Archived organizations: the owner is emailed 7 days before, then the data is backed
            // up and deleted once purge_at (archived_at + the archived_organizations retention) passes.
            $schedule->command('purge:archived-organizations --force --no-interaction')->dailyAt('03:00')->withoutOverlapping();
            // Admin grants past their expiry and impersonations past theirs are closed and logged.
            $schedule->command('admin:expire-access')->hourly()->withoutOverlapping();
            // Expired OAuth state/handoff/registration-intent rows. Hourly because these
            // are high-churn and short-lived; the model keeps a day's grace past expiry so a
            // support investigation can still tell an expired token from one that never existed.
            $schedule->command('model:prune', ['--model' => \Fleetbase\Models\OAuthState::class])->hourly();
            $schedule->command('oauth-server:prune')->daily();
            $schedule->command('telemetry:ping')->daily();
            // Refreshes the administrator's update notice; reads a public manifest, sends nothing.
            $schedule->command('updates:check')->daily();
            $schedule->job(new \Fleetbase\Jobs\MaterializeSchedulesJob())->dailyAt('01:00')->name('materialize-schedules')->withoutOverlapping();
            // Keep sandbox users/companies in sync with production so that
            // test-mode API key creation (and other sandbox operations) never
            // fail due to missing foreign-key referenced rows. Hourly cadence
            // is a good balance: frequent enough that new users/companies are
            // available in sandbox within an hour of being created in
            // production, but infrequent enough to avoid unnecessary DB load.
            $schedule->command('sandbox:sync')->hourly()->name('sandbox-sync')->withoutOverlapping();
            // Database backups run on the schedule an administrator sets under Admin → Database
            // Backups (or the DB_BACKUP_* environment defaults), and not at all while disabled.
            \Fleetbase\Support\DatabaseBackupSettings::schedule($schedule);
        });
        $this->registerObservers();
        $this->registerAdminModeration();
        $this->registerMigrationCompatibility();
        $this->registerExpansionsFrom();
        $this->registerTransformers();
        $this->registerTransformersFrom();
        $this->registerMiddleware();
        $this->registerAdminOperations();
        $this->registerNotifications();
        \Fleetbase\Auth\OAuthServer\OAuthScopes::registerDefaults();
        $this->loadRoutesFrom(__DIR__ . '/../routes.php');
        $this->loadMigrationsFrom(__DIR__ . '/../../migrations');
        $this->loadViewsFrom(__DIR__ . '/../../views', 'fleetbase');
        $this->registerCustomBladeComponents();
        $this->mergeConfigFromSettings();
        $this->pingTelemetry();
    }

    /**
     * Registers Fleetbase provided blade components.
     *
     * @return void
     */
    public function registerCustomBladeComponents()
    {
        Blade::component('fleetbase::layout.mail', 'mail-layout');
    }

    /**
     * Merge configuration values from application settings.
     *
     * This function iterates through a predefined list of settings keys,
     * retrieves their values from the system settings, and updates the
     * Laravel configuration values accordingly. For some settings, it
     * also updates corresponding environment variables.
     *
     * The settings keys and the corresponding config keys are defined
     * in the $settings array. The $putsenv array defines the settings
     * keys that also need to update environment variables and maps each
     * settings key to the environment variables that need to be updated.
     *
     * @return void
     */
    public function mergeConfigFromSettings()
    {
        EnvironmentMapper::mergeConfigFromSettingsOptimized();
    }

    /**
     * Registers all class extension macros from the specified path and namespace.
     *
     * @param string|null $from      The path to load the macros from. If null, the default path is used.
     * @param string|null $namespace The namespace to load the macros from. If null, the default namespaces are used.
     */
    public function registerExpansionsFrom($from = null, $namespace = null): void
    {
        if (is_array($from)) {
            foreach ($from as $frm) {
                $this->registerExpansionsFrom($frm, $namespace);
            }

            return;
        }

        try {
            $macros = new \DirectoryIterator($from ?? __DIR__ . '/../Expansions');
        } catch (\UnexpectedValueException $e) {
            // no expansions
            return;
        }

        $packageNamespace = $this->findPackageNamespace($from);

        foreach ($macros as $macro) {
            if (!$macro->isFile()) {
                continue;
            }

            $className = $macro->getBasename('.php');

            // Resolve the namespace for each file: a folder can mix Expansions,
            // Macros and Mixins classes, so the first file's namespace is not
            // necessarily the next one's.
            $classNamespace = $namespace;
            if ($classNamespace === null) {
                $namespaces = ['Fleetbase\\Expansions\\', 'Fleetbase\\Macros\\', 'Fleetbase\\Mixins\\'];

                if ($packageNamespace) {
                    $namespaces[] = $packageNamespace . '\\Expansions\\';
                    $namespaces[] = $packageNamespace . '\\Macros\\';
                    $namespaces[] = $packageNamespace . '\\Mixins\\';
                }

                $classNamespace = Arr::first(
                    $namespaces,
                    function ($ns) use ($className) {
                        return Utils::classExists($ns . $className);
                    }
                );

                if (!$classNamespace) {
                    continue;
                }
            }

            $class  = $classNamespace . $className;
            $target = $class::target();

            if (!Utils::classExists($target)) {
                continue;
            }

            try {
                $target::expand(new $class());
            } catch (\Throwable $e) {
                try {
                    $target::mixin(new $class());
                } catch (\Throwable $e) {
                }
            }
        }
    }

    /**
     * Register the resource transformers declared by the service provider's `$transformers` property.
     *
     * @param array<int|string, mixed>|null $transformers overrides the property when given
     */
    public function registerTransformers(?array $transformers = null): void
    {
        $transformers ??= $this->transformers;

        if (empty($transformers)) {
            return;
        }

        ResourceTransformerRegistry::register($transformers);
    }

    /**
     * Discover and register resource transformers from a directory.
     *
     * Mirrors `registerExpansionsFrom()`: every instantiable class in the directory that implements
     * `Fleetbase\Contracts\ResourceTransformer` is registered. Unless `$namespace` is given, the class
     * namespace is resolved as `{PackageNamespace}\Http\Transformers\` from the package's composer.json.
     *
     * @param string|array<int, string>|null $from      directory (or directories) to scan; defaults to this package's `src/Http/Transformers`
     * @param string|null                    $namespace explicit namespace of the classes in the directory
     */
    public function registerTransformersFrom($from = null, $namespace = null): void
    {
        if (is_array($from)) {
            foreach ($from as $frm) {
                $this->registerTransformersFrom($frm, $namespace);
            }

            return;
        }

        $from ??= __DIR__ . '/../Http/Transformers';

        try {
            $files = new \DirectoryIterator($from);
        } catch (\UnexpectedValueException $e) {
            // no transformers
            return;
        }

        if ($namespace !== null) {
            $namespaces = [rtrim($namespace, '\\') . '\\'];
        } else {
            $namespaces       = ['Fleetbase\\Http\\Transformers\\'];
            $packageNamespace = $this->findPackageNamespace($from);
            if ($packageNamespace) {
                $namespaces[] = $packageNamespace . '\\Http\\Transformers\\';
            }
        }

        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $className = $file->getBasename('.php');
            $resolved  = Arr::first($namespaces, fn ($ns) => Utils::classExists($ns . $className));

            if (!$resolved) {
                continue;
            }

            $class = ltrim($resolved . $className, '\\');

            if (!is_a($class, ResourceTransformer::class, true) || (new \ReflectionClass($class))->isAbstract()) {
                continue;
            }

            ResourceTransformerRegistry::register($class);
        }
    }

    private function registerNotifications()
    {
        NotificationRegistry::register([
            \Fleetbase\Notifications\UserCreated::class,
            \Fleetbase\Notifications\UserAcceptedCompanyInvite::class,
        ]);
        \Fleetbase\Support\CoreMailPreviews::register();
    }

    /**
     * Register the middleware groups defined by the service provider.
     */
    public function registerMiddleware(): void
    {
        // Global middlewares
        if ($this->globalMiddlewares) {
            $kernel = $this->app->make(\Illuminate\Contracts\Http\Kernel::class);
            foreach ($this->globalMiddlewares as $middleware) {
                $kernel->pushMiddleware($middleware);
            }
        }

        foreach ($this->middlewareAliases as $alias => $middleware) {
            $this->app->router->aliasMiddleware($alias, $middleware);
        }

        foreach ($this->middleware as $group => $middlewares) {
            foreach ($middlewares as $middleware) {
                $this->app->router->pushMiddlewareToGroup($group, $middleware);
            }
        }
    }

    /**
     * System admin operations (Admin → Health, Jobs, Scheduled tasks, Database backups):
     * their capability keys, the queue worker heartbeat, and the restore endpoints that
     * must answer while a restore holds the app in maintenance mode.
     */
    public function registerAdminOperations(): void
    {
        \Fleetbase\Support\AdminCapabilities::register(['health', 'jobs', 'schedule_run', 'backup_download', 'backup_verify', 'mail_previews']);
        \Fleetbase\Support\AdminCapabilities::register('backup_restore', function () {
            return filter_var(config('database-backups.restore_enabled', true), FILTER_VALIDATE_BOOLEAN)
                && (new \Fleetbase\Support\MaintenanceMode())->available();
        });

        if ($this->app->bound('events')) {
            $events = $this->app['events'];
            $events->listen(\Illuminate\Queue\Events\Looping::class, function ($event) {
                \Fleetbase\Support\QueueHeartbeat::beat($event->connectionName ?? null, $event->queue ?? null);
            });
            $events->listen(\Illuminate\Queue\Events\JobProcessed::class, function ($event) {
                \Fleetbase\Support\QueueHeartbeat::beat($event->connectionName ?? null, $event->job?->getQueue());
            });
        }

        $maintenance = \Illuminate\Foundation\Http\Middleware\PreventRequestsDuringMaintenance::class;
        if (class_exists($maintenance) && method_exists($maintenance, 'except')) {
            $maintenance::except(\Fleetbase\Support\MaintenanceMode::reachablePaths());
        }
    }

    /**
     * Register the model observers defined by the service provider.
     */
    /**
     * System admin moderation (organizations, users, impersonation): its capability keys, and
     * activity log entries written during an impersonation carry the impersonation's uuid.
     */
    public function registerAdminModeration(): void
    {
        \Fleetbase\Support\AdminCapabilities::register(static::ADMIN_MODERATION_CAPABILITIES);

        $models = array_unique(array_filter([
            config('activitylog.activity_model'),
            \Spatie\Activitylog\Models\Activity::class,
            \Fleetbase\Models\Activity::class,
        ], fn ($class) => is_string($class) && class_exists($class)));

        foreach ($models as $model) {
            $model::creating(function ($activity) {
                try {
                    $impersonation = request()->attributes->get(\Fleetbase\Support\AdminAudit::IMPERSONATION_ATTRIBUTE);
                } catch (\Throwable $e) {
                    return;
                }

                if ($impersonation) {
                    $properties           = collect($activity->properties ?? []);
                    $activity->properties = $properties->put('impersonation_uuid', $impersonation);
                }
            });
        }
    }

    public function registerObservers(): void
    {
        foreach ($this->observers as $model => $observer) {
            if (Utils::classExists($model)) {
                $model::observe($observer);
            }
        }
    }

    /**
     * Load configuration files from the specified directory.
     *
     * @param string $path
     *
     * @return void
     */
    protected function loadConfigFromDirectory($path)
    {
        $files = glob($path . '/*.php');

        foreach ($files as $file) {
            $this->mergeConfigFrom(
                $file,
                pathinfo($file, PATHINFO_FILENAME)
            );
        }
    }

    /**
     * Register the console commands defined by the service provider.
     */
    public function registerCommands(): void
    {
        $this->commands($this->commands ?? []);
    }

    /**
     * Schedule commands within the service provider.
     *
     * This method allows child service providers to easily schedule their commands
     * by providing a callback that receives the Laravel scheduler instance.
     *
     * @param callable|null $callback A callback function that receives the Laravel scheduler instance.
     *                                The callback is used to define the scheduling of commands.
     *                                If no callback is provided, no scheduling will occur.
     *
     * @example
     * $this->scheduleCommands(function ($schedule) {
     *     $schedule->command('your-package:command')->daily();
     * });
     */
    public function scheduleCommands(?callable $callback = null): void
    {
        // Skip everything in CI / PHPUnit / pest
        if (app()->environment(['testing', 'ci']) || env('CI') || Setting::doesntHaveConnection()) {
            return;
        }

        $this->app->booted(function () use ($callback) {
            $schedule = $this->app->make(Schedule::class);

            if (is_callable($callback)) {
                $callback($schedule);
            }
        });
    }

    /**
     * Find the package namespace for a given path.
     *
     * @param string|null $path The path to search for the package namespace. If null, no namespace is returned.
     *
     * @return string|null the package namespace, or null if the path is not valid
     */
    private function findPackageNamespace($path = null): ?string
    {
        return Utils::findPackageNamespace($path);
    }

    /**
     * Apply a hotfix for a deprecation issue in the league/commonmark package.
     *
     * The league/commonmark package triggers deprecation notices using the `trigger_deprecation` function,
     * which interferes with the normal application flow. This hotfix introduces a custom implementation
     * of `trigger_deprecation` that specifically skips triggering deprecations for the league/commonmark package.
     * This allows the application to continue running without being affected by the league/commonmark deprecations.
     */
    private function __hotfixCommonmarkDeprecation(): void
    {
        if (!function_exists('trigger_deprecation')) {
            // Composer normally provides this function; this fallback only
            // exists for installs without symfony/deprecation-contracts.
            // @codeCoverageIgnoreStart
            /**
             * Custom implementation of trigger_deprecation.
             *
             * @param string $package The name of the Composer package
             * @param string $version The version of the package
             * @param string $message The message of the deprecation
             * @param mixed  ...$args Values to insert in the message using printf() formatting
             */
            function trigger_deprecation(string $package, string $version, string $message, mixed ...$args): void
            {
                // Check if the package is "league/commonmark" and skip triggering the deprecation
                if ($package === 'league/commonmark') {
                    return;
                }

                // Otherwise, trigger the deprecation as usual
                @trigger_error(($package || $version ? "Since $package $version: " : '') . ($args ? vsprintf($message, $args) : $message), \E_USER_DEPRECATED);
            }
            // @codeCoverageIgnoreEnd
        }
    }

    /**
     * Sends telemetry ping.
     *
     * @return void
     */
    public function pingTelemetry()
    {
        if (app()->runningInConsole() || env('CI') || Setting::doesntHaveConnection()) {
            return;
        }

        return Telemetry::ping();
    }
}
