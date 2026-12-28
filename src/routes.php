<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

// @codeCoverageIgnoreStart
if (env('APP_DEBUG') === true) {
    Route::get('test', 'Fleetbase\Http\Controllers\Controller@test');
}
// @codeCoverageIgnoreEnd

Route::prefix(config('fleetbase.api.routing.prefix', '/'))->namespace('Fleetbase\Http\Controllers')->group(
    function ($router) {
        $router->get('/', 'Controller@hello');

        /*
        |--------------------------------------------------------------------------
        | OAuth 2.0 / OpenID Connect provider ("Continue with Fleetbase")
        |--------------------------------------------------------------------------
        |
        | Apps sign people in with their Fleetbase account and, with consent, act on
        | one organization. The consent screen itself is in the console, backed by
        | the int/v1/oauth-server routes below.
        */
        if (config('oauth-server.enabled', true)) {
            $router->get('.well-known/openid-configuration', [Fleetbase\Http\Controllers\OAuthServer\DiscoveryController::class, 'configuration']);
            $router->get('.well-known/oauth-authorization-server', [Fleetbase\Http\Controllers\OAuthServer\DiscoveryController::class, 'configuration']);
            $router->prefix('oauth')->group(function ($router) {
                $router->get('authorize', [Fleetbase\Http\Controllers\OAuthServer\AuthorizationController::class, 'start']);
                $router->get('jwks', [Fleetbase\Http\Controllers\OAuthServer\DiscoveryController::class, 'jwks']);
                $router->middleware(['throttle:600,1'])->group(function ($router) {
                    $router->post('token', [Fleetbase\Http\Controllers\OAuthServer\TokenController::class, 'token']);
                    $router->post('revoke', [Fleetbase\Http\Controllers\OAuthServer\TokenController::class, 'revoke']);
                });
                // RFC 7591, for software installed on many sites; see config oauth-server.registration.
                $router->post('register', [Fleetbase\Http\Controllers\OAuthServer\RegistrationController::class, 'register'])
                    ->middleware(['throttle:10,1']);
                $router->middleware(['throttle:600,1'])->group(function ($router) {
                    $router->match(['GET', 'POST'], 'userinfo', [Fleetbase\Http\Controllers\OAuthServer\ResourceController::class, 'userinfo'])
                        ->middleware(Fleetbase\Http\Middleware\AuthenticateOAuthToken::class . ':openid');
                    $router->get('v1/organization', [Fleetbase\Http\Controllers\OAuthServer\ResourceController::class, 'organization'])
                        ->middleware(Fleetbase\Http\Middleware\AuthenticateOAuthToken::class . ':organization:read');
                    $router->post('v1/api-key', [Fleetbase\Http\Controllers\OAuthServer\ResourceController::class, 'apiKey'])
                        ->middleware(Fleetbase\Http\Middleware\AuthenticateOAuthToken::class . ':api-key:create');
                    $router->delete('v1/api-key', [Fleetbase\Http\Controllers\OAuthServer\ResourceController::class, 'revokeApiKey'])
                        ->middleware(Fleetbase\Http\Middleware\AuthenticateOAuthToken::class . ':api-key:create');
                    // The scope is checked in the controller: each extension says which scope covers its types.
                    $router->match(['GET', 'PUT', 'DELETE'], 'v1/review-access/{type}/{id}', [Fleetbase\Http\Controllers\OAuthServer\ResourceController::class, 'reviewAccess'])
                        ->middleware(Fleetbase\Http\Middleware\AuthenticateOAuthToken::class);
                });
            });
        }

        /*
        |--------------------------------------------------------------------------
        | Public/Consumable Routes
        |--------------------------------------------------------------------------
        |
        | Routes for users and public applications to consume.
        */
        $router->prefix('v1')
            ->namespace('Api\v1')
            ->middleware(['fleetbase.platform-api'])
            ->group(function ($router) {
                $router->get('organizations', 'OrganizationController@listOrganizations');
            });

        $router->prefix('v1')
            ->namespace('Api\v1')
            ->middleware(['fleetbase.api'])
            ->group(function ($router) {
                // Realtime socket token for an API credential or a Sanctum user token.
                $router->post('socket/token', [Fleetbase\Http\Controllers\SocketAuthController::class, 'apiToken']);
                $router->group(
                    ['prefix' => 'organizations'],
                    function ($router) {
                        $router->get('current', 'OrganizationController@getCurrent');
                    }
                );
                $router->group(
                    ['prefix' => 'files'],
                    function ($router) {
                        $router->post('/', 'FileController@create');
                        $router->post('base64', 'FileController@createFromBase64');
                        $router->put('{id}', 'FileController@update');
                        $router->get('{id}/download', 'FileController@download');
                        $router->get('/', 'FileController@query');
                        $router->get('{id}', 'FileController@find');
                        $router->delete('{id}', 'FileController@delete');
                    }
                );
                $router->group(
                    ['prefix' => 'chat-channels'],
                    function ($router) {
                        $router->get('available-participants', 'ChatChannelController@getAvailablePartificants');
                        $router->post('{id}/send-message', 'ChatChannelController@sendMessage');
                        $router->delete('delete-message/{chatMessageId}', 'ChatChannelController@deleteMessage');
                        $router->post('read-message/{chatMessageId}', 'ChatChannelController@createReadReceipt');
                        $router->post('/', 'ChatChannelController@create');
                        $router->put('{id}', 'ChatChannelController@update');
                        $router->get('/', 'ChatChannelController@query');
                        $router->get('{id}', 'ChatChannelController@find');
                        $router->delete('{id}', 'ChatChannelController@delete');
                        $router->post('{id}/add-participant', 'ChatChannelController@addParticipant');
                        $router->delete('remove-participant/{participantId}', 'ChatChannelController@removeParticipant');
                    }
                );
                // Webhook endpoints for API keys; signing secrets are only returned on create and rotate.
                $router->group(
                    ['prefix' => 'webhook-endpoints'],
                    function ($router) {
                        $router->post('/', 'WebhookEndpointController@create');
                        $router->get('/', 'WebhookEndpointController@query');
                        $router->get('{id}', 'WebhookEndpointController@find');
                        $router->put('{id}', 'WebhookEndpointController@update');
                        $router->post('{id}/rotate-secret', 'WebhookEndpointController@rotateSecret');
                        $router->delete('{id}', 'WebhookEndpointController@delete');
                    }
                );
                $router->group(
                    ['prefix' => 'comments'],
                    function ($router) {
                        $router->post('/', 'CommentController@create');
                        $router->put('{id}', 'CommentController@update');
                        $router->get('/', 'CommentController@query');
                        $router->get('{id}', 'CommentController@find');
                        $router->delete('{id}', 'CommentController@delete');
                    }
                );
            });

        /*
        |--------------------------------------------------------------------------
        | Internal Routes
        |--------------------------------------------------------------------------
        |
        | Primary internal routes for console.
        */
        $router->prefix(config('fleetbase.api.routing.internal_prefix', 'int'))->namespace('Internal')->group(
            function ($router) {
                $router->prefix('v1')->namespace('v1')->group(
                    function ($router) {
                        $router->fleetbaseAuthRoutes(null, function ($router) {
                            // OAuth sign-in. Registered through the macro's public
                            // callback so these inherit the same ThrottleRequests group
                            // as login/sign-up rather than re-declaring middleware.
                            $router->group(['prefix' => 'oauth'], function ($router) {
                                // Literal segments first: otherwise {provider} would
                                // swallow "providers" and "exchange".
                                $router->get('providers', [Fleetbase\Http\Controllers\Internal\v1\OAuthController::class, 'providers']);
                                $router->post('exchange', [Fleetbase\Http\Controllers\Internal\v1\OAuthController::class, 'exchange']);
                                $router->get('{provider}/redirect', [Fleetbase\Http\Controllers\Internal\v1\OAuthController::class, 'redirect']);
                                // GET and POST: Apple form-posts its callback whenever
                                // the name/email scopes are requested.
                                $router->match(['GET', 'POST'], '{provider}/callback', [Fleetbase\Http\Controllers\Internal\v1\OAuthController::class, 'callback']);
                            });
                        }, function ($router) {
                            // Account linking. Protected: every action here acts on the
                            // signed-in user, and completeLink() is what defeats
                            // account-linking CSRF by checking that user.
                            $router->group(['prefix' => 'oauth'], function ($router) {
                                $router->get('identities', [Fleetbase\Http\Controllers\Internal\v1\OAuthController::class, 'identities']);
                                $router->post('link/complete', [Fleetbase\Http\Controllers\Internal\v1\OAuthController::class, 'completeLink']);
                                $router->post('{provider}/link', [Fleetbase\Http\Controllers\Internal\v1\OAuthController::class, 'link']);
                                $router->delete('{provider}/unlink', [Fleetbase\Http\Controllers\Internal\v1\OAuthController::class, 'unlink']);
                            });
                        });
                        $router->group(
                            ['prefix' => 'onboard', 'middleware' => [Fleetbase\Http\Middleware\ThrottleRequests::class]],
                            function ($router) {
                                $router->get('should-onboard', 'OnboardController@shouldOnboard');
                                $router->post('create-account', 'OnboardController@createAccount');
                                $router->post('verify-email', 'OnboardController@verifyEmail');
                                // Anyone with a signup session can ask for the SMS again; a tight
                                // per-address limit sits in front of the guard's own budgets.
                                $router->post('send-verification-sms', 'OnboardController@sendVerificationSms')->middleware(Illuminate\Routing\Middleware\ThrottleRequests::class . ':3,1,onboard-sms');
                                $router->post('send-verification-email', 'OnboardController@sendVerificationEmail');
                            }
                        );
                        $router->group(
                            ['prefix' => 'lookup', 'middleware' => [Fleetbase\Http\Middleware\ThrottleRequests::class]],
                            function ($router) {
                                $router->get('timezones', 'LookupController@timezones');
                                $router->get('whois', 'LookupController@whois');
                                $router->get('currencies', 'LookupController@currencies');
                                $router->get('countries', 'LookupController@countries');
                                $router->get('country/{code}', 'LookupController@country');
                                $router->get('fleetbase-blog', 'LookupController@fleetbaseBlog');
                                $router->get('font-awesome-icons', 'LookupController@fontAwesomeIcons');
                            }
                        );
                        $router->group(
                            ['prefix' => 'users', 'middleware' => [Fleetbase\Http\Middleware\ThrottleRequests::class]],
                            function ($router) {
                                $router->post('accept-company-invite', 'UserController@acceptCompanyInvite');
                                $router->get('company-invite/{uri}', 'UserController@showCompanyInvite');
                            }
                        );
                        $router->group(
                            ['prefix' => 'companies', 'middleware' => [Fleetbase\Http\Middleware\ThrottleRequests::class]],
                            function ($router) {
                                $router->get('find/{id}', 'CompanyController@findCompany');
                            }
                        );
                        $router->group(
                            ['prefix' => 'settings', 'middleware' => [Fleetbase\Http\Middleware\ThrottleRequests::class]],
                            function ($router) {
                                $router->get('branding', 'SettingController@getBrandingSettings');
                            }
                        );
                        // Called by the socket server only: authenticated by its request signature,
                        // never by a session or user token.
                        $router->post('socket/authorize', [Fleetbase\Http\Controllers\SocketAuthController::class, 'authorizeChannel'])
                            ->middleware(Fleetbase\Http\Middleware\VerifySocketSignature::class);
                        // Also socket server only, and answered while the auth switch is off: it is how
                        // the socket server learns the effective settings, including the switch.
                        $router->get('socket/config', [Fleetbase\Http\Controllers\SocketAuthController::class, 'config'])
                            ->middleware(Fleetbase\Http\Middleware\VerifySocketSignature::class . ':' . Fleetbase\Http\Middleware\VerifySocketSignature::KEY_ONLY);
                        // A backup file behind a short-lived signed link from
                        // database-backups/runs/{id}/download: the signature is the authorization.
                        $router->get('database-backups/runs/{id}/file', 'DatabaseBackupController@file')
                            ->middleware(Fleetbase\Http\Middleware\ThrottleRequests::class);
                        $router->group(
                            ['prefix' => 'two-fa', 'middleware' => [Fleetbase\Http\Middleware\ThrottleRequests::class]],
                            function ($router) {
                                $router->get('check', 'TwoFaController@checkTwoFactor');
                                $router->post('validate', 'TwoFaController@validateSession');
                                $router->post('verify', 'TwoFaController@verifyCode');
                                $router->post('resend', 'TwoFaController@resendCode');
                                $router->post('invalidate', 'TwoFaController@invalidateSession');
                            }
                        );
                        $router->group(
                            ['middleware' => ['fleetbase.protected']],
                            function ($router) {
                                // Realtime socket token for the signed-in console user.
                                $router->post('socket/token', [Fleetbase\Http\Controllers\SocketAuthController::class, 'token']);
                                // App Review access for whatever an extension registered (stores, Navigator, ...).
                                $router->get('review-access/{type}/{id}', 'ReviewAccessController@show');
                                $router->put('review-access/{type}/{id}', 'ReviewAccessController@update');
                                // Canvas shell: the user's workspace tabs, and the dock's defaults per role.
                                $router->group(['prefix' => 'workspaces'], function ($router) {
                                    $router->get('/', 'WorkspaceController@index');
                                    $router->post('/', 'WorkspaceController@store');
                                    $router->get('{id}', 'WorkspaceController@show');
                                    $router->match(['PATCH', 'PUT'], '{id}', 'WorkspaceController@update');
                                    $router->delete('{id}', 'WorkspaceController@destroy');
                                    $router->put('{id}/tabs', 'WorkspaceController@replaceTabs');
                                    $router->patch('{id}/activate', 'WorkspaceController@activate');
                                });
                                $router->group(['prefix' => 'dock-defaults'], function ($router) {
                                    $router->get('/', 'DockRoleDefaultController@index');
                                    $router->get('{role}', 'DockRoleDefaultController@show');
                                    $router->put('{role}', 'DockRoleDefaultController@update');
                                    $router->delete('{role}', 'DockRoleDefaultController@destroy');
                                });
                                // "Continue with Fleetbase": the console's consent screen, Connected apps,
                                // and Admin → OAuth Apps (AdminRequest checks for a system admin).
                                $router->group(['prefix' => 'oauth-server'], function ($router) {
                                    $router->get('authorization', 'OAuthConsentController@show');
                                    $router->post('authorization', 'OAuthConsentController@approve');
                                    $router->delete('authorization', 'OAuthConsentController@deny');
                                    $router->get('connected-apps', 'ConnectedAppController@index');
                                    $router->delete('connected-apps/{uuid}', 'ConnectedAppController@destroy');
                                    $router->get('apps', 'OAuthAppController@index');
                                    $router->post('apps', 'OAuthAppController@store');
                                    $router->get('apps/{id}', 'OAuthAppController@show');
                                    $router->put('apps/{id}', 'OAuthAppController@update');
                                    $router->post('apps/{id}/rotate-secret', 'OAuthAppController@rotateSecret');
                                    $router->post('apps/{id}/disable', 'OAuthAppController@disable');
                                    $router->post('apps/{id}/enable', 'OAuthAppController@enable');
                                    $router->get('apps/{id}/grants', 'OAuthAppController@grants');
                                    $router->delete('grants/{uuid}', 'OAuthAppController@revokeGrant');
                                });
                                $router->group(
                                    ['prefix' => 'lookup'],
                                    function ($router) {
                                        $router->post('refresh-blog-cache', 'LookupController@refreshBlogCache');
                                    }
                                );
                                $router->group(
                                    ['prefix' => 'auth'],
                                    function ($router) {
                                        $router->get('bootstrap', 'AuthController@bootstrap');
                                        $router->get('organizations', 'AuthController@getUserOrganizations');
                                        $router->post('change-user-password', 'AuthController@changeUserPassword');
                                        $router->post('impersonate', 'AuthController@impersonate');
                                        $router->delete('impersonate', 'AuthController@endImpersonation');
                                    }
                                );
                                $router->fleetbaseRoutes(
                                    'api-credentials',
                                    function ($router, $controller) {
                                        $router->patch('roll/{id}', $controller('roll'));
                                        $router->get('export', $controller('export'));
                                    }
                                );
                                $router->get('iam/search', 'IamSearchController@search');
                                $router->get('developers/search', 'DeveloperSearchController@search');
                                $router->fleetbaseRoutes('metrics', null, [], function ($router, $controller) {
                                    $router->get('iam', $controller('iam'));
                                    $router->get('iam/kpis', 'IamMetricsController@kpis');
                                    $router->get('iam/identity-health', 'IamMetricsController@identityHealth');
                                    $router->get('iam/access-coverage', 'IamMetricsController@accessCoverage');
                                    $router->get('iam/privileged-access', 'IamMetricsController@privilegedAccess');
                                    $router->get('iam/policy-surface', 'IamMetricsController@policySurface');
                                    $router->get('iam/group-coverage', 'IamMetricsController@groupCoverage');
                                    $router->get('iam/user-lifecycle', 'IamMetricsController@userLifecycle');
                                    $router->get('iam/users-by-type-created', 'IamMetricsController@usersByTypeCreated');
                                    $router->get('iam/activity', 'IamMetricsController@activity');
                                    $router->get('dev/kpis', 'DeveloperMetricsController@kpis');
                                    $router->get('dev/api-traffic', 'DeveloperMetricsController@apiTraffic');
                                    $router->get('dev/webhook-delivery', 'DeveloperMetricsController@webhookDelivery');
                                    $router->get('dev/credentials', 'DeveloperMetricsController@credentials');
                                    $router->get('dev/events', 'DeveloperMetricsController@events');
                                    $router->get('dev/endpoint-health', 'DeveloperMetricsController@endpointHealth');
                                    $router->get('dev/activity', 'DeveloperMetricsController@activity');
                                    $router->get('admin/kpis/{slug}', 'AdminMetricsController@kpi');
                                    $router->get('admin/widgets/{widget}', 'AdminMetricsController@widget');
                                    $router->get('admin/growth', 'AdminMetricsController@growth');
                                }
                                );
                                $router->fleetbaseRoutes('settings', null, [], function ($router, $controller) {
                                    $router->get('overview', $controller('adminOverview'));
                                    $router->get('platform-api-token', $controller('getPlatformApiToken'));
                                    $router->post('platform-api-token', $controller('rotatePlatformApiToken'));
                                    $router->delete('platform-api-token', $controller('revokePlatformApiToken'));
                                    $router->get('filesystem-config', $controller('getFilesystemConfig'));
                                    $router->post('filesystem-config', $controller('saveFilesystemConfig'));
                                    $router->post('test-filesystem-config', $controller('testFilesystemConfig'));
                                    $router->get('mail-config', $controller('getMailConfig'));
                                    $router->post('mail-config', $controller('saveMailConfig'));
                                    $router->post('test-mail-config', $controller('testMailConfig'));
                                    $router->get('oauth-config', $controller('getOAuthConfig'));
                                    $router->post('oauth-config', $controller('saveOAuthConfig'));
                                    $router->post('test-oauth-config', $controller('testOAuthConfig'));
                                    $router->get('queue-config', $controller('getQueueConfig'));
                                    $router->post('queue-config', $controller('saveQueueConfig'));
                                    $router->post('test-queue-config', $controller('testQueueConfig'));
                                    $router->get('services-config', $controller('getServicesConfig'));
                                    $router->post('services-config', $controller('saveServicesConfig'));
                                    $router->post('test-sms-provider-config', $controller('testSmsProviderConfig'));
                                    $router->post('test-twilio-config', $controller('testTwilioConfig'));
                                    $router->post('test-sentry-config', $controller('testSentryConfig'));
                                    $router->post('branding', $controller('saveBrandingSettings'));
                                    $router->put('branding', $controller('saveBrandingSettings'));
                                    $router->post('test-socket', $controller('testSocketcluster'));
                                    $router->get('socket', $controller('getSocketSettings'));
                                    $router->post('socket', $controller('saveSocketSettings'));
                                    $router->get('notification-channels-config', $controller('getNotificationChannelsConfig'));
                                    $router->post('notification-channels-config', $controller('saveNotificationChannelsConfig'));
                                    $router->post('test-notification-channels-config', $controller('testNotificationChannelsConfig'));
                                }
                                );
                                // System admin (system admins only: AdminGuard answers 403 to anyone else,
                                // and admin.two_fa answers 403 admin_two_fa_required once an admin's grace
                                // period under the security policy has passed without 2FA). Destructive
                                // routes added here also take the `admin.confirmed` middleware.
                                $router->group(
                                    ['prefix' => 'admin', 'middleware' => [Fleetbase\Http\Middleware\AdminGuard::class, 'admin.two_fa']],
                                    function ($router) {
                                        $router->get('capabilities', 'AdminCapabilityController@index');
                                        $router->get('audit-logs', 'AdminAuditLogController@index');
                                        $router->get('audit-logs/export', 'AdminAuditLogController@export');
                                        $router->get('audit-logs/{id}', 'AdminAuditLogController@show');
                                        $router->post('confirm/challenge', 'AdminConfirmController@challenge')->middleware(Illuminate\Routing\Middleware\ThrottleRequests::class . ':10,1,admin-confirm-challenge');
                                        $router->post('confirm', 'AdminConfirmController@confirm')->middleware(Illuminate\Routing\Middleware\ThrottleRequests::class . ':10,1,admin-confirm');
                                        $router->get('security-policy', 'AdminSecurityPolicyController@show');
                                        $router->put('security-policy', 'AdminSecurityPolicyController@update');
                                        $router->get('retention', 'AdminRetentionController@index');
                                        $router->put('retention', 'AdminRetentionController@update');
                                        // Moderation: organizations, users, impersonation.
                                        $router->get('organizations', 'AdminOrganizationController@index');
                                        $router->get('organizations/{id}', 'AdminOrganizationController@show');
                                        $router->patch('organizations/{id}', 'AdminOrganizationController@update');
                                        $router->get('organizations/{id}/impact', 'AdminOrganizationController@impact');
                                        $router->post('organizations/{id}/suspend', 'AdminOrganizationController@suspend')->middleware('admin.confirmed');
                                        $router->post('organizations/{id}/unsuspend', 'AdminOrganizationController@unsuspend')->middleware('admin.confirmed');
                                        $router->post('organizations/{id}/archive', 'AdminOrganizationController@archive')->middleware('admin.confirmed');
                                        $router->post('organizations/{id}/restore', 'AdminOrganizationController@restore')->middleware('admin.confirmed');
                                        $router->post('organizations/{id}/cancel-deletion', 'AdminOrganizationController@cancelDeletion');
                                        $router->get('organizations/{id}/limits', 'AdminOrganizationController@limits');
                                        $router->put('organizations/{id}/limits', 'AdminOrganizationController@updateLimits')->middleware('admin.confirmed');
                                        $router->get('users', 'AdminUserController@index');
                                        $router->get('users/{id}', 'AdminUserController@show');
                                        $router->get('users/{id}/sessions', 'AdminUserController@sessions');
                                        $router->post('users/{id}/sessions/revoke', 'AdminUserController@revokeSessions')->middleware('admin.confirmed');
                                        $router->post('users/{id}/suspend', 'AdminUserController@suspend')->middleware('admin.confirmed');
                                        $router->post('users/{id}/unsuspend', 'AdminUserController@unsuspend')->middleware('admin.confirmed');
                                        $router->post('users/{id}/two-fa/reset', 'AdminUserController@resetTwoFa')->middleware('admin.confirmed');
                                        $router->post('users/{id}/admin/grant', 'AdminUserController@grantAdmin')->middleware('admin.confirmed');
                                        $router->post('users/{id}/admin/revoke', 'AdminUserController@revokeAdmin')->middleware('admin.confirmed');
                                        $router->post('users/{id}/password/reset', 'AdminUserController@resetPassword')->middleware('admin.confirmed');
                                        $router->post('users/{id}/verify', 'AdminUserController@verify');
                                        $router->get('users/{id}/activity', 'AdminUserController@activity');
                                        $router->post('users/{id}/organizations', 'AdminUserController@addOrganization');
                                        $router->post('impersonations', 'AdminImpersonationController@store')->middleware('admin.confirmed');
                                    }
                                );
                                // The running impersonation, read and ended with the impersonation token itself
                                // (the impersonated user is no admin, so these stay outside AdminGuard), or with
                                // the admin's own token.
                                $router->get('admin/impersonations/current', 'AdminImpersonationController@current');
                                $router->delete('admin/impersonations/current', 'AdminImpersonationController@destroy');
                                // System admin operations: health, queues and failed jobs, running a
                                // scheduled task now, and downloading, verifying and restoring database
                                // backups. System admins only (AdminGuard, admin.two_fa); destructive
                                // routes also take `admin.confirmed`.
                                $router->group(
                                    ['middleware' => [Fleetbase\Http\Middleware\AdminGuard::class, 'admin.two_fa']],
                                    function ($router) {
                                        $router->get('admin/health', 'AdminHealthController@index');
                                        $router->get('admin/mail-previews', 'AdminMailPreviewController@index');
                                        $router->get('admin/mail-previews/{id}', 'AdminMailPreviewController@show');
                                        $router->get('admin/jobs/queues', 'AdminJobController@queues');
                                        $router->get('admin/jobs/failed', 'AdminJobController@failed');
                                        $router->post('admin/jobs/failed/retry', 'AdminJobController@retry');
                                        $router->post('admin/jobs/failed/flush', 'AdminJobController@flush')->middleware('admin.confirmed');
                                        $router->get('admin/jobs/failed/{uuid}', 'AdminJobController@show');
                                        $router->delete('admin/jobs/failed/{uuid}', 'AdminJobController@destroy');
                                        $router->post('schedule-monitor/{id}/run', 'ScheduleMonitorController@run');
                                        $router->get('database-backups/runs/{id}/download', 'DatabaseBackupController@download');
                                        $router->post('database-backups/runs/{id}/verify', 'DatabaseBackupController@verify');
                                        $router->get('database-backups/restores', 'DatabaseRestoreController@index');
                                        $router->post('database-backups/restores', 'DatabaseRestoreController@store')->middleware('admin.confirmed');
                                        $router->get('database-backups/restores/{id}', 'DatabaseRestoreController@show');
                                        $router->post('database-backups/restores/{id}/maintenance-off', 'DatabaseRestoreController@maintenanceOff')->middleware('admin.confirmed');
                                    }
                                );
                                $router->group(['prefix' => 'database-backups'], function ($router) {
                                    $router->get('settings', 'DatabaseBackupController@getSettings');
                                    $router->post('settings', 'DatabaseBackupController@saveSettings');
                                    $router->delete('settings', 'DatabaseBackupController@resetSettings');
                                    $router->get('runs', 'DatabaseBackupController@runs');
                                    $router->post('run', 'DatabaseBackupController@run');
                                });
                                $router->group(['prefix' => 'updates'], function ($router) {
                                    $router->get('status', 'UpdateController@status');
                                    $router->post('check', 'UpdateController@check');
                                });
                                $router->group(['prefix' => 'rate-limits'], function ($router) {
                                    $router->get('settings', 'RateLimitController@getSettings');
                                    $router->post('settings', 'RateLimitController@saveSettings');
                                    $router->delete('settings', 'RateLimitController@resetSettings');
                                    $router->get('consumers', 'RateLimitController@consumers');
                                    $router->post('consumers/{signature}/reset', 'RateLimitController@resetConsumer');
                                });
                                $router->group(['prefix' => 'sms-guard'], function ($router) {
                                    $router->get('settings', 'SmsGuardController@getSettings');
                                    $router->post('settings', 'SmsGuardController@saveSettings');
                                    $router->delete('settings', 'SmsGuardController@resetSettings');
                                    $router->get('usage', 'SmsGuardController@usage');
                                    $router->get('ledger', 'SmsGuardController@ledger');
                                    $router->get('pauses', 'SmsGuardController@pauses');
                                    $router->post('pauses', 'SmsGuardController@pause');
                                    $router->delete('pauses/{scope}', 'SmsGuardController@unpause')->where('scope', '.*');
                                });
                                $router->fleetbaseRoutes('schedule-monitor', null, [], function ($router, $controller) {
                                    $router->get('tasks', $controller('tasks'));
                                    $router->get('{id}/logs', $controller('logs'));
                                }
                                );
                                $router->fleetbaseRoutes('two-fa', null, [], function ($router, $controller) {
                                    $router->post('config', $controller('saveSystemConfig'));
                                    $router->get('config', $controller('getSystemConfig'));
                                    $router->get('enforce', $controller('shouldEnforce'));
                                }
                                );
                                $router->fleetbaseRoutes('activities');
                                $router->fleetbaseRoutes('api-events');
                                $router->fleetbaseRoutes('api-request-logs');
                                $router->fleetbaseRoutes(
                                    'webhook-endpoints',
                                    function ($router, $controller) {
                                        $router->patch('enable/{id}', $controller('enable'));
                                        $router->patch('disable/{id}', $controller('disable'));
                                        $router->get('{id}/secret', $controller('revealSecret'));
                                        $router->post('{id}/rotate-secret', $controller('rotateSecret'));
                                        $router->get('events', $controller('events'));
                                        $router->get('versions', $controller('versions'));
                                    }
                                );
                                $router->fleetbaseRoutes(
                                    'webhook-request-logs',
                                    function ($router, $controller) {
                                        $router->post('{id}/resend', $controller('resend'));
                                    }
                                );
                                $router->fleetbaseRoutes('companies', null, [], function ($router, $controller) {
                                    $router->get('two-fa', $controller('getTwoFactorSettings'));
                                    $router->post('two-fa', $controller('saveTwoFactorSettings'));
                                    $router->get('auth-settings', $controller('getAuthSettings'));
                                    $router->post('auth-settings', $controller('saveAuthSettings'));
                                    $router->post('transfer-ownership', $controller('transferOwnership'));
                                    $router->post('leave', $controller('leaveOrganization'));
                                    $router->match(['get', 'post'], 'export', $controller('export'));
                                    $router->get('{id}/extensions', $controller('extensions'));
                                    $router->get('{id}/usage', $controller('usage'));
                                    $router->patch('{id}/status', $controller('setAdminStatus'));
                                    $router->patch('{id}/onboarding', $controller('setAdminOnboarding'));
                                    $router->post('{id}/transfer-ownership', $controller('transferOwnershipAdmin'));
                                    $router->patch('{id}/users/{user}/activate', $controller('activateAdminUser'));
                                    $router->patch('{id}/users/{user}/deactivate', $controller('deactivateAdminUser'));
                                    $router->patch('{id}/users/{user}/verify', $controller('verifyAdminUser'));
                                    $router->delete('{id}/users/{user}', $controller('removeAdminUser'));
                                    $router->get('{id}/users', $controller('users'));
                                });
                                $router->fleetbaseRoutes('users', null, [], function ($router, $controller) {
                                    $router->get('me', $controller('current'));
                                    $router->match(['get', 'post'], 'export', $controller('export'));
                                    $router->patch('deactivate/{id}', $controller('deactivate'));
                                    $router->patch('activate/{id}', $controller('activate'));
                                    $router->patch('verify/{id}', $controller('verify'));
                                    $router->post('{id}/send-verification', $controller('sendVerification'));
                                    $router->delete('remove-from-company/{id}', $controller('removeFromCompany'));
                                    $router->post('change-email', $controller('changeCurrentUserEmail'));
                                    $router->post('{id}/change-email', $controller('changeEmail'));
                                    $router->post('invite-user', $controller('inviteUser'));
                                    $router->post('resend-invite', $controller('resendInvitation'));
                                    $router->post('set-password', $controller('setCurrentUserPassword'));
                                    $router->post('validate-password', $controller('validatePassword'))->middleware(Illuminate\Routing\Middleware\ThrottleRequests::class . ':10,1');
                                    $router->post('change-password', $controller('changeUserPassword'))->middleware(Illuminate\Routing\Middleware\ThrottleRequests::class . ':10,1');
                                    $router->get('password-policy', $controller('getPasswordPolicy'));
                                    $router->post('two-fa', $controller('saveTwoFactorSettings'));
                                    $router->get('two-fa', $controller('getTwoFactorSettings'));
                                    $router->get('two-fa/authenticator', $controller('getAuthenticatorApp'));
                                    $router->post('two-fa/authenticator/setup', $controller('setupAuthenticatorApp'))->middleware(Illuminate\Routing\Middleware\ThrottleRequests::class . ':10,1');
                                    $router->post('two-fa/authenticator/confirm', $controller('confirmAuthenticatorApp'))->middleware(Illuminate\Routing\Middleware\ThrottleRequests::class . ':10,1');
                                    $router->post('two-fa/authenticator/disable', $controller('disableAuthenticatorApp'))->middleware(Illuminate\Routing\Middleware\ThrottleRequests::class . ':10,1');
                                    $router->post('two-fa/recovery-codes', $controller('regenerateRecoveryCodes'))->middleware(Illuminate\Routing\Middleware\ThrottleRequests::class . ':10,1');
                                    $router->post('locale', $controller('setUserLocale'));
                                    $router->get('locale', $controller('getUserLocale'));
                                }
                                );
                                $router->fleetbaseRoutes('user-devices');
                                $router->fleetbaseRoutes('groups');
                                $router->fleetbaseRoutes('roles');
                                $router->fleetbaseRoutes('policies');
                                $router->fleetbaseRoutes('permissions');
                                $router->fleetbaseRoutes('extensions');
                                $router->fleetbaseRoutes('categories');
                                $router->fleetbaseRoutes('comments');
                                $router->fleetbaseRoutes('custom-fields');
                                $router->fleetbaseRoutes('custom-field-values');
                                $router->fleetbaseRoutes('chat-channels', function ($router, $controller) {
                                    $router->get('available-participants', $controller('getAvailableParticipants'));
                                    $router->get('unread-count/{channelId}', $controller('getUnreadCountForChannel'));
                                    $router->get('unread-count', $controller('getUnreadCount'));
                                });
                                $router->fleetbaseRoutes('chat-participants');
                                $router->fleetbaseRoutes('chat-messages');
                                $router->fleetbaseRoutes('chat-attachments');
                                $router->fleetbaseRoutes('chat-receipts');
                                $router->fleetbaseRoutes(
                                    'files',
                                    function ($router, $controller) {
                                        $router->get('download/{id?}', $controller('download'));
                                        $router->post('upload', $controller('upload'));
                                        $router->post('uploadBase64', $controller('upload-base64'));
                                    }
                                );
                                $router->fleetbaseRoutes('transactions');
                                $router->fleetbaseRoutes('notifications', function ($router, $controller) {
                                    $router->get('registry', $controller('registry'));
                                    $router->get('notifiables', $controller('notifiables'));
                                    $router->get('get-settings', $controller('getSettings'));
                                    $router->put('mark-as-read', $controller('markAsRead'));
                                    $router->put('mark-all-read', $controller('markAllAsRead'));
                                    $router->post('save-settings', $controller('saveSettings'));
                                });
                                $router->fleetbaseRoutes('dashboards', function ($router, $controller) {
                                    $router->post('switch', $controller('switchDashboard'));
                                    $router->post('reset-default', $controller('resetDefaultDashboard'));
                                });
                                $router->fleetbaseRoutes('dashboard-widgets');
                                $router->fleetbaseRoutes('reports', function ($router, $controller) {
                                    $router->get('tables', $controller('getTables'));
                                    $router->get('tables/{table}/schema', $controller('getTableSchema'));
                                    $router->get('tables/{table}/columns', $controller('getTableColumns'));
                                    $router->get('tables/{table}/relationships', $controller('getTableRelationships'));
                                    $router->post('validate-query', $controller('validateQuery'));
                                    $router->post('validate-computed-column', $controller('validateComputedColumn'));
                                    $router->post('execute-query', $controller('executeQuery'));
                                    $router->post('analyze-query', $controller('analyzeQuery'));
                                    $router->post('export-query', $controller('exportQuery'));
                                    $router->get('query-recommendations', $controller('getQueryRecommendations'));
                                    $router->get('export-formats', $controller('getExportFormats'));
                                    $router->post('{id}/execute', $controller('execute'));
                                    $router->post('{id}/export', $controller('export'));
                                });
                                $router->fleetbaseRoutes('schedules');
                                $router->fleetbaseRoutes('schedule-items');
                                $router->fleetbaseRoutes('schedule-templates', function ($router, $controller) {
                                    $router->post('{id}/apply', $controller('apply'));
                                    $router->post('{id}/materialize', $controller('materialize'));
                                });
                                $router->fleetbaseRoutes('schedule-exceptions', function ($router, $controller) {
                                    $router->post('{id}/approve', $controller('approve'));
                                    $router->post('{id}/reject', $controller('reject'));
                                    $router->get('for-subject', $controller('forSubject'));
                                });
                                $router->fleetbaseRoutes('schedule-availabilities');
                                $router->fleetbaseRoutes('schedule-constraints');
                                $router->fleetbaseRoutes('templates', function ($router, $controller) {
                                    $router->get('context-schemas', $controller('contextSchemas'));
                                    $router->post('preview', $controller('previewUnsaved'));
                                    $router->post('{id}/preview', $controller('preview'));
                                    $router->post('{id}/render', $controller('render'));
                                });
                                $router->fleetbaseRoutes('template-queries');
                            }
                        );
                    }
                );
            }
        );
    }
);

require __DIR__ . '/Carriers/routes.php';
