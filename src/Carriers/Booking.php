<?php

namespace Fleetbase\Carriers;

use Illuminate\Support\Carbon;

/**
 * What a carrier answered when it took a shipment. Fleetbase keeps it on the shipment, and gives it back to
 * `track()`, `cancel()` and `schedulePickup()` as it was.
 */
final class Booking
{
    /**
     * @param string                                                                                           $reference      the carrier's own id of the booking: what it is cancelled and tracked by
     * @param ?string                                                                                          $trackingNumber of the whole shipment; parcels may have their own on their labels
     * @param ?string                                                                                          $trackingUrl    a page the customer can follow it on
     * @param Label[]                                                                                          $labels         one per parcel for a parcel carrier; none for a courier
     * @param ?int                                                                                             $amount         what it really cost, in minor units, when that differs from the rate
     * @param ?Carbon                                                                                          $arrivesAt      when the carrier says it is there
     * @param string                                                                                           $status         of {@see TrackingStatus}
     * @param ?array{name?: ?string, phone?: ?string, vehicle?: ?string, plate?: ?string, photo_url?: ?string} $driver         a courier's driver, once there is one
     * @param array<string, mixed>                                                                             $meta           whatever the driver needs later. It stays on the server.
     * @param array<string, string>                                                                            $parcels        a tracking number per parcel, by the parcel's `reference` (`['CTN-1' => '…']`), for a carrier whose label is one file for all of them
     * @param ?ShipmentRequest                                                                                 $request        not for a driver to give: Fleetbase fills it when it hands a booking to `schedulePickup()` and `cancelPickup()`
     */
    public function __construct(
        public readonly string $reference,
        public readonly ?string $trackingNumber = null,
        public readonly ?string $trackingUrl = null,
        public readonly array $labels = [],
        public readonly ?int $amount = null,
        public readonly ?string $currency = null,
        public readonly ?string $service = null,
        public readonly ?Carbon $arrivesAt = null,
        public readonly string $status = TrackingStatus::PENDING,
        public readonly ?array $driver = null,
        public readonly array $meta = [],
        public readonly array $parcels = [],
        public readonly ?ShipmentRequest $request = null,
    ) {
    }

    /** Every tracking number of the booking: its own, then its parcels'. */
    public function trackingNumbers(): array
    {
        return array_values(array_unique(array_filter([$this->trackingNumber, ...array_values($this->parcels), ...array_map(fn (Label $label) => $label->trackingNumber, $this->labels)])));
    }
}
