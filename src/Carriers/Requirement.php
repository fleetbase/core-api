<?php

namespace Fleetbase\Carriers;

/**
 * What a carrier has to know before it can quote or book. A driver lists these in its profile; Fleetbase checks them
 * first and refuses in words that say what is missing and where to add it, so the carrier is never asked in vain.
 */
final class Requirement
{
    /** Every parcel has a weight. */
    public const PARCEL_WEIGHT = 'parcel.weight';
    /** Every parcel has a length, a width and a height. */
    public const PARCEL_DIMENSIONS = 'parcel.dimensions';
    public const FROM_POSTCODE     = 'from.postcode';
    public const FROM_CITY         = 'from.city';
    public const FROM_PHONE        = 'from.phone';
    /** The warehouse's address is on the map. A courier that sends a driver needs both points. */
    public const FROM_POINT  = 'from.point';
    public const TO_CITY     = 'to.city';
    public const TO_POSTCODE = 'to.postcode';
    public const TO_PHONE    = 'to.phone';
    public const TO_EMAIL    = 'to.email';
    public const TO_POINT    = 'to.point';

    public const ALL = [self::PARCEL_WEIGHT, self::PARCEL_DIMENSIONS, self::FROM_POSTCODE, self::FROM_CITY, self::FROM_PHONE, self::FROM_POINT, self::TO_CITY, self::TO_POSTCODE, self::TO_PHONE, self::TO_EMAIL, self::TO_POINT];
}
