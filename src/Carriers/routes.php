<?php

use Fleetbase\Http\Controllers\CarrierWebhookController;
use Illuminate\Support\Facades\Route;

/*
 * Where a carrier tells Fleetbase what happened to a booking. Nobody is signed in: the account is in the address
 * and its driver checks the carrier's signature (see Fleetbase\Carriers\Webhooks).
 */
Route::prefix(config('fleetbase.api.routing.prefix', '/'))->group(function ($router) {
    $router->match(['get', 'post', 'put', 'patch'], 'carriers/{carrier}/webhook/{account}', [CarrierWebhookController::class, 'handle']);
});
