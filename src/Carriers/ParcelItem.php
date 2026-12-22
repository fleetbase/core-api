<?php

namespace Fleetbase\Carriers;

/** One product in a parcel, for a customs declaration. */
final class ParcelItem
{
    /**
     * @param ?int    $unitValue   in minor units of the request's currency
     * @param ?float  $weight      of one unit, in kilograms
     * @param ?string $origin      country it was made in, ISO 3166-1 alpha-2
     * @param ?string $description what the goods are, for customs ("Men's cotton T-shirt"), when the product has one; else use `name`
     */
    public function __construct(
        public readonly string $name,
        public readonly int $quantity,
        public readonly ?string $sku = null,
        public readonly ?int $unitValue = null,
        public readonly ?float $weight = null,
        public readonly ?string $hsCode = null,
        public readonly ?string $origin = null,
        public readonly ?string $description = null,
    ) {
    }
}
