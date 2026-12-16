<?php

namespace Fleetbase\Traits;

/**
 * Keeps the `_key` column out of a model's JSON form.
 *
 * `_key` records which API key created a record, so a rolled key can be carried over to it.
 * It holds the key itself, which is the credential an API request signs with, so it must never
 * reach a response: anyone who could read the record (a log listing, a group, an invite) would
 * otherwise get the organization's live key.
 */
trait HidesApiKey
{
    public function initializeHidesApiKey(): void
    {
        $this->makeHidden('_key');
    }
}
