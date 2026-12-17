<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\AdminAuditLog;
use Fleetbase\Support\AdminAudit;
use Fleetbase\Support\AdminRetention;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET/PUT int/v1/admin/retention.
 */
class AdminRetentionController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json(['rows' => AdminRetention::rows()]);
    }

    public function update(Request $request): JsonResponse
    {
        $days = $request->input('days');
        if (!is_array($days) || $days === []) {
            return response()->error('Send the days to keep each record as { "days": { "<key>": n } }.', 422);
        }

        if ($errors = AdminRetention::validate($days)) {
            return response()->error($errors, 422);
        }

        $change = AdminRetention::update($days);

        [$before, $after] = AdminAudit::changes($change['before'], $change['after']);
        $log              = AdminAudit::record('retention.updated', [
            'subject_type' => 'setting',
            'subject_uuid' => 'retention',
            'subject_name' => 'Data retention',
            'reason'       => $request->input('reason'),
            'before'       => $before,
            'after'        => $after,
        ]);

        return response()->json([
            'rows'      => AdminRetention::rows(),
            'audit_log' => $log ? AdminAuditLog::toAuditArrays([$log])[0] : null,
        ]);
    }
}
