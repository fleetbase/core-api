<?php

namespace Fleetbase\Carriers;

/** One carton. Weights are kilograms, sizes centimetres, money minor units: convert in the driver if the carrier wants otherwise. */
final class Parcel
{
    /**
     * @param string       $reference what the warehouse calls it (`CTN-1`); labels and tracking numbers come back under it
     * @param ?float       $weight    gross, in kilograms
     * @param ?int         $value     of what is in it, in minor units of the request's currency
     * @param ParcelItem[] $items
     */
    public function __construct(
        public readonly string $reference,
        public readonly ?float $weight = null,
        public readonly ?float $length = null,
        public readonly ?float $width = null,
        public readonly ?float $height = null,
        public readonly ?int $value = null,
        public readonly ?string $description = null,
        public readonly array $items = [],
    ) {
    }

    public function hasDimensions(): bool
    {
        return $this->length > 0 && $this->width > 0 && $this->height > 0;
    }

    /** Cubic metres, or null without all three sizes. */
    public function volume(): ?float
    {
        return $this->hasDimensions() ? round($this->length * $this->width * $this->height / 1000000, 4) : null;
    }
}
