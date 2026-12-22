<?php

namespace Fleetbase\Carriers;

/** Where a booking is, in Fleetbase's words. A driver turns the carrier's own states into these. */
final class TrackingStatus
{
    /** Booked: the label is made and nobody has the parcels yet, or a courier is still looking for a driver. */
    public const PENDING = 'pending';
    /** The carrier has it. A shipment whose stock leaves at collection posts on the first of these. */
    public const IN_TRANSIT       = 'in_transit';
    public const OUT_FOR_DELIVERY = 'out_for_delivery';
    /** It is there. Fleetbase marks the shipment delivered, as somebody would by hand. */
    public const DELIVERED = 'delivered';
    /** Something is wrong and somebody should look: held at customs, nobody home, damaged, lost. */
    public const EXCEPTION = 'exception';
    /** On its way back to the warehouse, or back. */
    public const RETURNED = 'returned';
    /** The carrier called it off: no driver was found, the label ran out. */
    public const CANCELLED = 'cancelled';

    public const ALL = [self::PENDING, self::IN_TRANSIT, self::OUT_FOR_DELIVERY, self::DELIVERED, self::EXCEPTION, self::RETURNED, self::CANCELLED];

    /** Nothing more comes after these, so Fleetbase stops asking. */
    public const FINAL = [self::DELIVERED, self::RETURNED, self::CANCELLED];

    public static function isFinal(?string $status): bool
    {
        return in_array($status, self::FINAL, true);
    }

    public static function isKnown(?string $status): bool
    {
        return in_array($status, self::ALL, true);
    }
}
