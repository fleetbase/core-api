<?php

namespace Fleetbase\Carriers;

use Fleetbase\Models\CarrierAccount;

/**
 * What carriers tell Fleetbase. A carrier calls the address of one account; that account's driver checks the
 * signature and says which bookings the call is about; every module that books with carriers is then asked
 * whether a booking is its own ({@see Carriers::listen()}).
 */
class Webhooks
{
    /**
     * A carrier called an account's address.
     *
     * @return array{0: int, 1: array|string} the status to answer with, and the body
     */
    public static function handle(string $carrier, string $accountId, WebhookRequest $request): array
    {
        $driver  = Carriers::get($carrier);
        $account = Accounts::ready() ? CarrierAccount::where('carrier', $carrier)->where('public_id', $accountId)->first() : null;
        if (!$driver || !$account || !$account->is_enabled || !$driver->profile()->can(Capability::WEBHOOKS)) {
            return [404, ['error' => 'There is no such carrier account.']];
        }
        try {
            $result = $driver->webhook(Accounts::context($account), $request);
            $done   = 0;
            foreach ($result->updates as $update) {
                $done += $update instanceof Tracking && self::push($carrier, (string) $account->company_uuid, $update) > 0 ? 1 : 0;
            }

            return [$result->status, $result->body ?? ['status' => 'ok', 'updated' => $done]];
        } catch (CarrierException $refused) {
            return [$refused->kind === CarrierException::SIGNATURE ? 401 : 400, ['error' => $refused->getMessage()]];
        } catch (\Throwable $failed) {
            report($failed);

            return [500, ['error' => 'The update could not be taken.']];
        }
    }

    /**
     * Hands an update for one organization's booking to the modules. Also for a carrier's extension that takes the
     * carrier's calls at an address of its own and has checked the signature itself.
     *
     * @return int how many modules had the booking; 0 is not an error: nobody here booked it
     */
    public static function push(string $carrier, string $companyUuid, Tracking $update): int
    {
        $took = 0;
        foreach (Carriers::listeners() as $listener) {
            try {
                $took += $listener($carrier, $companyUuid, $update) ? 1 : 0;
            } catch (\Throwable $failed) {
                // one module failing must not keep the update from the others, nor make the carrier send it again
                report($failed);
            }
        }

        return $took;
    }
}
