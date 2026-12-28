<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Support\MailPreviews;
use Illuminate\Http\JsonResponse;

/**
 * GET int/v1/admin/mail-previews: every email this install can send, and what each looks like
 * filled with sample data. Nothing here sends an email.
 */
class AdminMailPreviewController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(['emails' => MailPreviews::all()]);
    }

    public function show(string $id): JsonResponse
    {
        if (!MailPreviews::has($id)) {
            return response()->error('There is no preview of this email.', 404);
        }

        try {
            return response()->json(['email' => MailPreviews::render($id)]);
        } catch (\Throwable $e) {
            // The same failure would stop the real email, so the admin is told what it was.
            report($e);

            return response()->error('This email could not be rendered: ' . $e->getMessage(), 422);
        }
    }
}
