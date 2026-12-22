<?php

namespace Fleetbase\Carriers;

/**
 * What a carrier can do. A driver lists the ones it has in its profile; Fleetbase only offers what is listed, and
 * never calls a method whose capability is missing.
 */
final class Capability
{
    /** `rates()`: prices and services for a shipment before it is booked. */
    public const RATES = 'rates';
    /** `book()`: takes the shipment. Every carrier that ships has this. */
    public const BOOK = 'book';
    /** A booking comes back with a label per parcel. A courier that sends a driver has none. */
    public const LABELS = 'labels';
    /** `cancel()`: a booking can be called off, a label voided. */
    public const CANCEL = 'cancel';
    /** `track()`: the carrier can be asked where a booking is. */
    public const TRACK = 'track';
    /** `webhook()`: the carrier tells Fleetbase when something happens, at the account's own address. */
    public const WEBHOOKS = 'webhooks';
    /** `schedulePickup()`: somebody comes to the warehouse for the parcels of a booking. */
    public const PICKUP = 'pickup';
    /** `cancelPickup()`: a collection can be taken back. */
    public const PICKUP_CANCEL = 'pickup_cancel';
    /** `returnLabel()`: a label for goods that come back. */
    public const RETURNS = 'returns';
    /** `validateAddress()`. */
    public const ADDRESS = 'address_validation';
    /** `track()` and webhooks carry who signed, and a photo. */
    public const PROOF = 'proof_of_delivery';
    /** Takes parcels across a border, with what is in them. Without it Fleetbase does not offer the carrier for another country. */
    public const CUSTOMS = 'customs';
    /** Several parcels in one booking. Without it Fleetbase does not offer the carrier for more than one. */
    public const MULTI_PARCEL = 'multi_parcel';

    /** The booking may have several drop-offs: `ShipmentRequest::$stops`. Without it a module only asks for one. */
    public const MULTI_STOP = 'multi_stop';
    /** `Tracking::$position`: where the carrier's driver or vehicle is now. */
    public const LIVE_POSITION = 'live_position';

    public const ALL = [self::RATES, self::BOOK, self::LABELS, self::CANCEL, self::TRACK, self::WEBHOOKS, self::PICKUP, self::PICKUP_CANCEL, self::RETURNS, self::ADDRESS, self::PROOF, self::CUSTOMS, self::MULTI_PARCEL, self::MULTI_STOP, self::LIVE_POSITION];
}
