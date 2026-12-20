<?php

namespace Fleetbase\Carriers;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * A carrier that can do nothing yet. Extend it, give it a profile, and write the methods of the capabilities the
 * profile lists; the rest refuse in words.
 */
abstract class BaseCarrier implements CarrierDriver
{
    abstract public function profile(): CarrierProfile;

    public function test(Account $account): ?string
    {
        return null;
    }

    public function connected(Account $account): void
    {
    }

    public function disconnected(Account $account): void
    {
    }

    public function sharedCredentials(string $companyUuid): array
    {
        return [];
    }

    public function rates(Account $account, ShipmentRequest $request): array
    {
        throw CarrierException::unsupported('give rates');
    }

    public function book(Account $account, ShipmentRequest $request, Rate $rate): Booking
    {
        throw CarrierException::unsupported('take bookings from here');
    }

    public function find(Account $account, string $reference): ?Booking
    {
        return null;
    }

    public function cancelPickup(Account $account, Pickup $pickup, Booking $booking): void
    {
        throw CarrierException::unsupported('cancel a collection from here');
    }

    public function cancel(Account $account, Booking $booking): void
    {
        throw CarrierException::unsupported('cancel a booking from here');
    }

    public function track(Account $account, Booking $booking): Tracking
    {
        throw CarrierException::unsupported('answer where a booking is');
    }

    public function webhook(Account $account, WebhookRequest $request): WebhookResult
    {
        throw CarrierException::unsupported('send updates');
    }

    public function returnLabel(Account $account, ShipmentRequest $request, ?string $service = null): Booking
    {
        throw CarrierException::unsupported('make return labels');
    }

    public function schedulePickup(Account $account, Address $from, array $bookings, Carbon $readyFrom, Carbon $readyUntil, ?string $note = null): Pickup
    {
        throw CarrierException::unsupported('collect on request');
    }

    public function validateAddress(Account $account, Address $address): AddressCheck
    {
        throw CarrierException::unsupported('check addresses');
    }

    public function trackingUrl(string $trackingNumber, ?Account $account = null): ?string
    {
        return null;
    }

    /** A client that gives up when the account's time is over, so one slow carrier does not hold the others. */
    protected function http(Account $account): PendingRequest
    {
        return Http::timeout($account->timeout)->connectTimeout(min(5, $account->timeout))->acceptJson();
    }

    /** Whole and half-up, from an amount as most carriers write one: 12.4 in a currency with two decimals is 1240. */
    protected function minor(float|int|string $amount, string $currency): int
    {
        return (int) round((float) $amount * (10 ** self::decimals($currency)));
    }

    /** From minor units to the amount as most carriers want it written. */
    protected function major(int $amount, string $currency): float
    {
        return round($amount / (10 ** self::decimals($currency)), self::decimals($currency));
    }

    public static function decimals(string $currency): int
    {
        return match (strtoupper($currency)) {
            'BIF', 'CLP', 'DJF', 'GNF', 'ISK', 'JPY', 'KMF', 'KRW', 'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF' => 0,
            'BHD', 'IQD', 'JOD', 'KWD', 'LYD', 'OMR', 'TND' => 3,
            default => 2,
        };
    }
}
