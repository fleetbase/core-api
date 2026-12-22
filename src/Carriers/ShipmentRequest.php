<?php

namespace Fleetbase\Carriers;

use Illuminate\Support\Carbon;

/**
 * What is to be carried: from where, to whom, in which parcels. The same request goes to `rates()` and, with the
 * rate somebody chose, to `book()`.
 */
final class ShipmentRequest
{
    public const INCOTERMS      = ['DAP', 'DDP', 'EXW', 'FCA', 'CPT', 'CIP', 'DPU'];
    public const EXPORT_REASONS = ['sale', 'gift', 'sample', 'return', 'repair', 'personal', 'other'];

    /**
     * @param string               $reference    the same for every attempt at the same booking: give it to the carrier as its idempotency key, so a booking tried twice is made once
     * @param string               $number       what people call it: the sales order's number, or the return's. It is the order's, not the shipment's: an order that ships in two parts has two bookings with one number. Tell bookings apart by `reference`.
     * @param Parcel[]             $parcels
     * @param string               $currency     of the parcels' values and of `insured`
     * @param ?int                 $insured      what it is insured for, in minor units, when somebody asked
     * @param ?string              $service      the service somebody asked for (a return label, an account's default); null: any
     * @param ?string              $labelFormat  `pdf`, `zpl` or `png`, as the account is set
     * @param ?Carbon              $readyFrom    a courier may come from then
     * @param ?Carbon              $readyUntil   and until then
     * @param ?string              $proof        `photo`, `signature` or null: what the customer has to give on delivery
     * @param bool                 $isReturn     the goods come back: `from` is the customer
     * @param ?string              $incoterm     who pays duties and taxes, when it crosses a border: one of {@see self::INCOTERMS} (`DAP`: the receiver, `DDP`: the sender). Null inside one country.
     * @param ?string              $exportReason why it leaves the country: one of {@see self::EXPORT_REASONS}. Null inside one country.
     * @param Address[]            $stops        every drop-off in the order they are made, for a job with more than one (Capability::MULTI_STOP): the last is `to`. Empty: `to` is the only one.
     * @param array<string, mixed> $options      whatever the carrier's own part of a screen added (see docs/carriers.md, "Options of your own")
     */
    public function __construct(
        public readonly string $reference,
        public readonly string $number,
        public readonly Address $from,
        public readonly Address $to,
        public readonly array $parcels,
        public readonly string $currency,
        public readonly ?Carbon $shipOn = null,
        public readonly ?int $insured = null,
        public readonly ?string $service = null,
        public readonly ?string $labelFormat = null,
        public readonly ?string $labelSize = null,
        public readonly ?Carbon $readyFrom = null,
        public readonly ?Carbon $readyUntil = null,
        public readonly ?string $proof = null,
        public readonly ?string $note = null,
        public readonly bool $isReturn = false,
        public readonly array $options = [],
        public readonly ?string $incoterm = null,
        public readonly ?string $exportReason = null,
        public readonly array $stops = [],
    ) {
    }

    /** @return Address[] every drop-off in order; one when the request names no stops */
    public function dropoffs(): array
    {
        return $this->stops ? array_values($this->stops) : [$this->to];
    }

    public function isInternational(): bool
    {
        return $this->from->country && $this->to->country && strtoupper($this->from->country) !== strtoupper($this->to->country);
    }

    /** Kilograms, or null when a parcel has no weight. */
    public function weight(): ?float
    {
        $weights = array_map(fn (Parcel $parcel) => $parcel->weight, $this->parcels);

        return in_array(null, $weights, true) ? null : round(array_sum($weights), 3);
    }

    /** Minor units. */
    public function value(): int
    {
        return (int) array_sum(array_map(fn (Parcel $parcel) => (int) $parcel->value, $this->parcels));
    }
}
