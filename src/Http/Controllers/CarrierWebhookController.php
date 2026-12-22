<?php

namespace Fleetbase\Http\Controllers;

use Fleetbase\Carriers\WebhookRequest;
use Fleetbase\Carriers\Webhooks;
use Illuminate\Http\Request;

class CarrierWebhookController extends Controller
{
    /** ANY carriers/{carrier}/webhook/{account}: without a signature the account's driver accepts, nothing is changed. */
    public function handle(Request $request, string $carrier, string $account)
    {
        $headers         = collect($request->headers->all())->mapWithKeys(fn ($values, $name) => [strtolower($name) => implode(', ', (array) $values)])->all();
        [$status, $body] = Webhooks::handle($carrier, $account, new WebhookRequest($request->method(), $headers, (string) $request->getContent(), $request->query(), $request->ip()));

        return is_array($body) ? response()->json($body, $status) : response((string) $body, $status);
    }
}
