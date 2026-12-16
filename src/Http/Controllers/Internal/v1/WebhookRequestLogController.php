<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Attributes\SkipAuthorizationCheck;
use Fleetbase\Http\Controllers\FleetbaseController;
use Fleetbase\Models\ApiCredential;
use Fleetbase\Models\WebhookEndpoint;
use Fleetbase\Models\WebhookRequestLog;
use Fleetbase\Support\Auth;
use Fleetbase\Webhook\WebhookCall;
use Fleetbase\Webhook\WebhookLogConnection;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;

class WebhookRequestLogController extends FleetbaseController
{
    /**
     * Seconds a delivery is locked after it was resent, so a double click or a retry loop sends it once.
     */
    public const RESEND_THROTTLE_SECONDS = 30;

    /**
     * The resource to query.
     *
     * @var string
     */
    public $resource = 'webhook_request_log';

    /**
     * The service which this controller belongs to.
     *
     * @var string
     */
    public $service = 'developers';

    /**
     * The IAM schema resource this controller's permissions use.
     */
    public string $permissionResource = 'log';

    /**
     * Send a failed delivery again: the same event and payload, to the endpoint's current URL and signed
     * with its current secret, through the queued webhook call. The new attempt is logged as any delivery
     * is, with `resent_from` in its meta naming the delivery it repeats.
     *
     * POST int/v1/webhook-request-logs/{id}/resend
     *
     * The guard would ask for "developers create log"; resending is managing the endpoint, so it asks for
     * "developers update webhook" itself.
     */
    #[SkipAuthorizationCheck]
    public function resend(string $id)
    {
        if ($this->cannotResend()) {
            return response()->error('You are not allowed to resend webhook deliveries.', 403);
        }

        $company = session('company');
        $log     = $company ? WebhookRequestLog::where('company_uuid', $company)->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))->first() : null;
        if (!$log) {
            return response()->error('Webhook delivery not found.', 404);
        }

        // The endpoint must still exist, belong to the company and serve the environment the console is in
        $isSandbox = (bool) session('is_sandbox', false);
        $webhook   = WebhookEndpoint::where('uuid', $log->webhook_uuid)->where('company_uuid', $company)->first();
        if (!$webhook || $webhook->mode !== ($isSandbox ? 'test' : 'live')) {
            return response()->error('Webhook delivery not found.', 404);
        }

        if (static::wasDelivered($log)) {
            return response()->error('Only failed deliveries can be resent.', 422);
        }

        $apiEvent = $log->apiEvent;
        if (!$apiEvent) {
            return response()->error('The event this delivery sent no longer exists.', 422);
        }

        if (!cache()->add(static::throttleKey($log), true, static::RESEND_THROTTLE_SECONDS)) {
            return response()->error('This delivery was just resent. Try again in a moment.', 429);
        }

        $payload = $apiEvent->data;

        try {
            WebhookCall::create()
                ->meta([
                    'is_sandbox'                   => $isSandbox,
                    WebhookLogConnection::META_KEY => $isSandbox ? WebhookLogConnection::SANDBOX : $this->liveConnection(),
                    'api_key'                      => data_get($log->meta, 'api_key'),
                    'api_credential_uuid'          => $log->api_credential_uuid,
                    'access_token_id'              => $log->access_token_id,
                    'company_uuid'                 => $webhook->company_uuid,
                    'api_event_uuid'               => $apiEvent->uuid,
                    'webhook_uuid'                 => $webhook->uuid,
                    'sent_at'                      => Carbon::now(),
                    'resent_from'                  => $log->uuid,
                ])
                ->url($webhook->url)
                ->payload(is_array($payload) ? $payload : [])
                ->useSecret($this->legacySecret($log))
                ->useEndpointSecret($this->endpointSecret($webhook))
                ->dispatch();
        } catch (\Throwable $exception) {
            cache()->forget(static::throttleKey($log));
            logger()->error('Webhook resend failed to queue: ' . $exception->getMessage(), ['webhook_request_log_uuid' => $log->uuid]);

            return response()->error('The delivery could not be queued. Try again.', 500);
        }

        return response()->json([
            'status'      => 'queued',
            'resent_from' => $log->uuid,
            'webhook'     => $webhook->uuid,
        ], 202);
    }

    /**
     * Whether the endpoint answered the delivery with a 2xx status.
     */
    public static function wasDelivered(WebhookRequestLog $log): bool
    {
        $code = (int) $log->status_code;

        return $code >= 200 && $code < 300;
    }

    public static function throttleKey(WebhookRequestLog $log): string
    {
        return 'webhook-request-log:resend:' . $log->uuid;
    }

    /**
     * Platform admins may always resend; everyone else needs the permission that manages endpoints.
     */
    protected function cannotResend(): bool
    {
        return Auth::cannotUnlessAdmin('developers update webhook');
    }

    /**
     * The secret the legacy `Signature` header was signed with: the API key's, the personal access token's,
     * or `internal` for deliveries raised in the console.
     */
    protected function legacySecret(WebhookRequestLog $log): string
    {
        if ($log->api_credential_uuid) {
            $secret = ApiCredential::where('uuid', $log->api_credential_uuid)->value('secret');
            if (is_string($secret) && $secret !== '') {
                return $secret;
            }
        }

        if ($log->access_token_id && class_exists(PersonalAccessToken::class)) {
            $token = PersonalAccessToken::where('id', $log->access_token_id)->value('token');
            if (is_string($token) && $token !== '') {
                return $token;
            }
        }

        return 'internal';
    }

    /**
     * The endpoint's own signing secret, or null when it cannot be loaded (the delivery then carries only
     * the legacy signature, as the lifecycle listener does).
     */
    protected function endpointSecret(WebhookEndpoint $webhook): ?string
    {
        try {
            return $webhook->signingSecret();
        } catch (\Throwable $exception) {
            logger()->warning('Webhook endpoint signing secret unavailable: ' . $exception->getMessage(), ['webhook_uuid' => $webhook->uuid]);

            return null;
        }
    }

    protected function liveConnection(): string
    {
        $current = config('fleetbase.connection.db');

        return is_string($current) && $current !== '' && $current !== WebhookLogConnection::SANDBOX ? $current : WebhookLogConnection::LIVE;
    }
}
