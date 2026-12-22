<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Support\AdminHealth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET int/v1/admin/health: the state of the database, cache, queue workers, scheduler,
 * backups, storage, mail, the socket server and updates (Fleetbase\Support\AdminHealth).
 */
class AdminHealthController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(AdminHealth::report());
    }
}
