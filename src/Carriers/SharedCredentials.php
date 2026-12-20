<?php

namespace Fleetbase\Carriers;

/**
 * Credentials for this carrier that the organization keeps somewhere else already: in another product the same
 * extension serves. An account in Fleetbase can use them in place of its own, so there is one set to keep and to change.
 * They are read every time they are used and are never copied into Fleetbase.
 */
final class SharedCredentials
{
    /**
     * @param string               $id          the same for good: the other record's public id
     * @param string               $label       what the form shows: where they are kept and under what name
     * @param array<string, mixed> $credentials by the keys of the profile's own fields
     */
    public function __construct(public readonly string $id, public readonly string $label, public readonly array $credentials, public readonly bool $isSandbox = false)
    {
    }
}
