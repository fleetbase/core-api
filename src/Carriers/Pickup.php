<?php

namespace Fleetbase\Carriers;

use Illuminate\Support\Carbon;

/** A collection at the warehouse that the carrier agreed to. */
final class Pickup
{
    /** @param string $reference the carrier's own id of the collection */
    public function __construct(public readonly string $reference, public readonly ?Carbon $from = null, public readonly ?Carbon $until = null, public readonly ?string $note = null)
    {
    }
}
