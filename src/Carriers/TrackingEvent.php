<?php

namespace Fleetbase\Carriers;

use Illuminate\Support\Carbon;

/** One thing a carrier says happened to a booking. */
final class TrackingEvent
{
    /**
     * @param string  $status         of {@see TrackingStatus}
     * @param string  $description    in the carrier's words: "Arrived at sort facility"
     * @param ?string $code           the carrier's own code for it
     * @param ?string $location       "Leipzig, DE"
     * @param ?string $trackingNumber the parcel it is about, when not all of them
     * @param ?string $id             the carrier's id of the event. Without one Fleetbase tells events apart by time, code and words.
     */
    public function __construct(
        public readonly string $status,
        public readonly string $description,
        public readonly Carbon $occurredAt,
        public readonly ?string $code = null,
        public readonly ?string $location = null,
        public readonly ?string $trackingNumber = null,
        public readonly ?string $id = null,
    ) {
        if (!TrackingStatus::isKnown($status)) {
            throw new \InvalidArgumentException("\"{$status}\" is not a tracking status.");
        }
    }
}
