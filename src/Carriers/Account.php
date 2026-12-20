<?php

namespace Fleetbase\Carriers;

/**
 * One connection of an organization to a carrier, as a driver gets it: the values of the connection form, decrypted,
 * and what the organization chose for this account. A driver builds its client from this and from nothing else,
 * so the same client can be built from another product's credentials.
 */
final class Account
{
    /**
     * @param string                $id          the account's public id; it is part of its webhook address
     * @param array<string, mixed>  $credentials every field of the profile's form, by key
     * @param array<string, mixed>  $options     `default_service`, `label_format`, `label_size`
     * @param ?string               $webhookUrl  where this account's carrier may call Fleetbase
     * @param int                   $timeout     seconds a call may take; a driver passes it to its client
     */
    public function __construct(
        public readonly string $id,
        public readonly string $carrier,
        public readonly string $companyUuid,
        public readonly string $name,
        public readonly array $credentials = [],
        public readonly bool $isSandbox = false,
        public readonly array $options = [],
        public readonly ?string $webhookUrl = null,
        public readonly int $timeout = 15,
    ) {
    }

    public function credential(string $key, mixed $default = null): mixed
    {
        $value = $this->credentials[$key] ?? null;

        return $value === null || $value === '' ? $default : $value;
    }

    public function option(string $key, mixed $default = null): mixed
    {
        $value = $this->options[$key] ?? null;

        return $value === null || $value === '' ? $default : $value;
    }
}
