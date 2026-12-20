<?php

namespace Fleetbase\Carriers;

/** Where parcels are collected or delivered. The warehouse's address, or the order's ship-to. */
final class Address
{
    /**
     * @param ?string $country  ISO 3166-1 alpha-2, upper case
     * @param ?string $timezone of the place, when Fleetbase knows it (a warehouse)
     */
    public function __construct(
        public readonly ?string $name = null,
        public readonly ?string $company = null,
        public readonly ?string $line1 = null,
        public readonly ?string $line2 = null,
        public readonly ?string $city = null,
        public readonly ?string $state = null,
        public readonly ?string $postcode = null,
        public readonly ?string $country = null,
        public readonly ?string $phone = null,
        public readonly ?string $email = null,
        public readonly ?float $lat = null,
        public readonly ?float $lng = null,
        public readonly ?string $timezone = null,
    ) {
    }

    public function hasPoint(): bool
    {
        return $this->lat !== null && $this->lng !== null && (abs($this->lat) > 0.000001 || abs($this->lng) > 0.000001);
    }

    /** On one line, for a message. */
    public function line(): string
    {
        return implode(', ', array_filter([$this->line1, $this->line2, $this->city, $this->state, $this->postcode, $this->country]));
    }

    public function toArray(): array
    {
        return get_object_vars($this);
    }

    public static function fromArray(array $from): self
    {
        $text = fn (string $key) => isset($from[$key]) && trim((string) $from[$key]) !== '' ? trim((string) $from[$key]) : null;
        $real = fn (string $key) => is_numeric($from[$key] ?? null) ? (float) $from[$key] : null;

        return new self($text('name'), $text('company'), $text('line1'), $text('line2'), $text('city'), $text('state'), $text('postcode'), $text('country') ? strtoupper($text('country')) : null, $text('phone'), $text('email'), $real('lat'), $real('lng'), $text('timezone'));
    }
}
