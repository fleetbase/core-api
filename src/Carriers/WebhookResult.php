<?php

namespace Fleetbase\Carriers;

/** What a webhook was about, and what to answer the carrier. */
final class WebhookResult
{
    /**
     * @param Tracking[]        $updates each with the `reference` or the `trackingNumber` of the booking it is about
     * @param array|string|null $body    what the carrier wants to read back; null: `{"status":"ok"}`
     */
    public function __construct(public readonly array $updates = [], public readonly int $status = 200, public readonly array|string|null $body = null)
    {
    }

    /** @param Tracking[] $updates */
    public static function updates(array $updates): self
    {
        return new self($updates);
    }

    /** For a carrier that checks the address first (a challenge to echo), or a ping there is nothing to do with. */
    public static function answer(array|string|null $body = null, int $status = 200): self
    {
        return new self([], $status, $body);
    }
}
