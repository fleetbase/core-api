<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Support\AdminCapabilities;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET int/v1/admin/capabilities: what the system admin console can do on this install.
 */
class AdminCapabilityController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(['capabilities' => (object) AdminCapabilities::all()]);
    }
}
