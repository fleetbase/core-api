<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Http\Requests\AdminRequest;
use Fleetbase\Support\UpdateChecker;
use Illuminate\Http\JsonResponse;

/**
 * Tells a system administrator whether this install is behind the latest release.
 */
class UpdateController extends Controller
{
    /**
     * The update status, as last checked.
     */
    public function status(AdminRequest $request): JsonResponse
    {
        return response()->json(UpdateChecker::status());
    }

    /**
     * Read the release manifest again now and return the fresh status.
     */
    public function check(AdminRequest $request): JsonResponse
    {
        return response()->json(UpdateChecker::status(true));
    }
}
