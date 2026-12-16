<?php

namespace Fleetbase\Webhook;

/**
 * Picks the database connection that webhook request logs are written to.
 *
 * A webhook request log references the api event and the webhook endpoint it belongs to through
 * foreign keys, so it has to be written to the same database those rows were read from and
 * written to. The listener that dispatches the webhook records that connection in the call's meta
 * under `db_connection`; the log writers read it back from there.
 */
class WebhookLogConnection
{
    /**
     * The meta key holding the connection the api event and endpoint were read from.
     */
    public const META_KEY = 'db_connection';

    /**
     * The connection used for live (non sandbox) data when nothing else is known.
     */
    public const LIVE = 'mysql';

    /**
     * The connection used for sandbox (test mode) data.
     */
    public const SANDBOX = 'sandbox';

    /**
     * Resolve the connection a webhook request log must be written to from the call's meta.
     *
     * Calls queued before `db_connection` was recorded fall back to the `is_sandbox` flag.
     */
    public static function fromMeta(?array $meta): string
    {
        $connection = $meta[static::META_KEY] ?? null;

        if (is_string($connection) && $connection !== '') {
            return $connection;
        }

        return !empty($meta['is_sandbox']) ? static::SANDBOX : static::LIVE;
    }
}
