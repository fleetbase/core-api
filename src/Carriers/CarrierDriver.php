<?php

namespace Fleetbase\Carriers;

use Illuminate\Support\Carbon;

/**
 * A carrier, as Fleetbase uses one. An extension implements this (most easily by extending {@see BaseCarrier}, which
 * refuses everything it was not taught) and registers it in its service provider:
 *
 *     if (class_exists(\Fleetbase\Carriers\Carriers::class)) {
 *         \Fleetbase\Carriers\Carriers::register(new AcmePost());
 *     }
 *
 * Fleetbase names no carrier and ships with none. The whole contract, with an example, is in `docs/carriers.md`.
 *
 * Rules for every method:
 * - It is called with the {@see Account} to use and builds its client from that. It keeps no state between calls.
 * - It only talks to the carrier. It never reads or writes Fleetbase's records; Fleetbase stores what comes back.
 * - It throws a {@see CarrierException} with words for the person when the carrier refuses or cannot be reached.
 * - It gives the carrier's answer within `$account->timeout` seconds. Fleetbase asks carriers one after another.
 * - Money is an integer in minor units with its currency; weights are kilograms; sizes are centimetres.
 * - A method is only called when the profile lists its capability.
 */
interface CarrierDriver
{
    /** Who the carrier is and what it can do. Called often: build it without calling anybody. */
    public function profile(): CarrierProfile;

    /**
     * Checks that the account's keys work, with the cheapest call the carrier has. Returns a line to show
     * ("Account 12345 · Acme GmbH") or null; throws {@see CarrierException::credentials()} when they do not.
     */
    public function test(Account $account): ?string;

    /**
     * Called after an account was saved and tested, and again when it changes: the place to tell the carrier the
     * account's webhook address (`$account->webhookUrl`). Throwing here marks the account as failing, with the
     * message. For "connected, but" (the keys work and the carrier could not reach this server, so it will be asked
     * instead of telling) throw {@see CarrierException::notice()}: the account stays connected and shows the note.
     */
    public function connected(Account $account): void;

    /** Called after an account was removed or turned off: the place to take the webhook back. Must not throw. */
    public function disconnected(Account $account): void;

    /**
     * Credentials for this carrier that the organization already keeps elsewhere (see {@see SharedCredentials}).
     *
     * @return SharedCredentials[]
     */
    public function sharedCredentials(string $companyUuid): array;

    /**
     * Capability::RATES. Every way this account could take the request. An empty array means "nothing for this
     * route"; throw when the carrier says why not.
     *
     * @return Rate[]
     */
    public function rates(Account $account, ShipmentRequest $request): array;

    /**
     * Capability::BOOK. Takes the shipment at the rate somebody chose. Without Capability::RATES the rate is one
     * Fleetbase made from the account's default service, with an amount of 0.
     *
     * A second call with the same `$request->reference` must not make a second booking: pass the reference to the
     * carrier as its idempotency key, or look the first booking up.
     */
    public function book(Account $account, ShipmentRequest $request, Rate $rate): Booking;

    /**
     * The booking the carrier keeps under a reference of Fleetbase's, or null when it keeps none or cannot be asked.
     *
     * Fleetbase asks this before it books again a shipment whose first `book()` was never answered (the carrier timed
     * out, and may have taken it all the same). A carrier that can be asked by the sender's own reference answers
     * the booking here, and nothing is booked twice. The default answers null: then `book()` is called again with
     * the same `$request->reference`, and telling the two apart is the driver's own business.
     */
    public function find(Account $account, string $reference): ?Booking;

    /** Capability::CANCEL. Calls the booking off, or voids its labels. Throws when the carrier will not any more. */
    public function cancel(Account $account, Booking $booking): void;

    /** Capability::TRACK. Where the booking is now, with every event the carrier has. */
    public function track(Account $account, Booking $booking): Tracking;

    /**
     * Capability::WEBHOOKS. The carrier called this account's address. Check the signature first and throw
     * {@see CarrierException::signature()} when it is not the carrier's; Fleetbase answers 401 and changes nothing.
     */
    public function webhook(Account $account, WebhookRequest $request): WebhookResult;

    /** Capability::RETURNS. A label for goods coming back: `$request->from` is the customer, `$request->isReturn` is true. */
    public function returnLabel(Account $account, ShipmentRequest $request, ?string $service = null): Booking;

    /**
     * Capability::PICKUP. Asks the carrier to collect the parcels of these bookings at `$from`. Each booking comes
     * with its `request` (the parcels with their weights and sizes, the addresses), as it would be asked today.
     *
     * @param Booking[] $bookings
     */
    public function schedulePickup(Account $account, Address $from, array $bookings, Carbon $readyFrom, Carbon $readyUntil, ?string $note = null): Pickup;

    /**
     * Capability::PICKUP_CANCEL. Takes a collection back. Fleetbase calls it when the booking the collection was for is
     * voided, and when somebody cancels the collection alone. `$booking` is the booking it was asked for.
     */
    public function cancelPickup(Account $account, Pickup $pickup, Booking $booking): void;

    /** Capability::ADDRESS. */
    public function validateAddress(Account $account, Address $address): AddressCheck;

    /** A page a customer can follow a tracking number on, when the booking did not come with one. */
    public function trackingUrl(string $trackingNumber, ?Account $account = null): ?string;
}
