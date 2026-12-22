<?php

namespace Fleetbase\Carriers;

use Illuminate\Support\Carbon;

/**
 * Where a booking is now, and what happened to it. `track()` answers one; a webhook answers one for each booking
 * it is about, and there it has to say which: by `reference` (the booking's) or by `trackingNumber`.
 *
 * Times keep their zone: give a Carbon with the carrier's offset and Fleetbase stores the same moment. A status is
 * only taken when its newest event is not older than the one the shipment's status came from, so calls that
 * arrive out of order do no harm.
 */
final class Tracking
{
    /**
     * @param string                                                                                           $status       of {@see TrackingStatus}: where it is now
     * @param TrackingEvent[]                                                                                  $events       every event the carrier gave, in any order; Fleetbase keeps the new ones
     * @param ?Carbon                                                                                          $arrivesAt    when the carrier now says it is there
     * @param ?array{name?: ?string, phone?: ?string, vehicle?: ?string, plate?: ?string, photo_url?: ?string} $driver
     * @param ?array{signed_by?: ?string, photo_url?: ?string, signature_url?: ?string, note?: ?string}        $proof        of delivery
     * @param ?int                                                                                             $amount       what it costs now, in minor units, when the carrier changed the price
     * @param ?string                                                                                          $newReference the carrier replaced the booking by another one (a courier that re-assigns an order under a new id): from now on this is its reference. It also brings back a booking the carrier itself cancelled a moment before, when the cancel was the first half of the replacement.
     * @param ?array{lat: float, lng: float, heading?: ?float, at?: ?Carbon}                                   $position     where the carrier's driver or vehicle is now (Capability::LIVE_POSITION)
     * @param Label[]                                                                                          $documents    papers the carrier has now and had not at booking: a signed proof of delivery ({@see Label::PROOF}), a waybill copy. Fleetbase keeps each once.
     */
    public function __construct(
        public readonly string $status,
        public readonly array $events = [],
        public readonly ?Carbon $arrivesAt = null,
        public readonly ?array $driver = null,
        public readonly ?array $proof = null,
        public readonly ?string $trackingUrl = null,
        public readonly ?string $reference = null,
        public readonly ?string $trackingNumber = null,
        public readonly ?int $amount = null,
        public readonly ?string $currency = null,
        public readonly ?string $newReference = null,
        public readonly array $documents = [],
        public readonly ?array $position = null,
    ) {
        if (!TrackingStatus::isKnown($status)) {
            throw new \InvalidArgumentException("\"{$status}\" is not a tracking status.");
        }
    }
}
