<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Exceptions\AdminConfirmationException;
use Fleetbase\Exceptions\SmsBlockedException;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\User;
use Fleetbase\Support\AdminConfirmation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Re-confirm with the admin's own 2FA before a destructive action.
 *
 * POST int/v1/admin/confirm/challenge → { method, destination }
 * POST int/v1/admin/confirm { code }  → { confirm_token, expires_at }
 */
class AdminConfirmController extends Controller
{
    public function challenge(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user instanceof User) {
            return response()->error('No user session found.', 401);
        }

        try {
            return response()->json(AdminConfirmation::challenge($user));
        } catch (AdminConfirmationException $e) {
            return response()->error($e->getMessage(), $e->status(), ['code' => $e->reason]);
        } catch (SmsBlockedException $e) {
            return response()->error('The code could not be texted right now. Try again shortly.', 429, ['code' => 'sms_blocked']);
        } catch (\Throwable $e) {
            return response()->error('The confirmation code could not be sent.', 500);
        }
    }

    public function confirm(Request $request): JsonResponse
    {
        $user = $request->user();
        if (!$user instanceof User) {
            return response()->error('No user session found.', 401);
        }

        try {
            return response()->json(AdminConfirmation::confirm($user, $request->input('code')));
        } catch (AdminConfirmationException $e) {
            return response()->error($e->getMessage(), $e->status(), ['code' => $e->reason]);
        }
    }
}
