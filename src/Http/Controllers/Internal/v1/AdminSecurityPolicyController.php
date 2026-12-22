<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\AdminAuditLog;
use Fleetbase\Support\AdminAudit;
use Fleetbase\Support\AdminSecurityPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET/PUT int/v1/admin/security-policy.
 */
class AdminSecurityPolicyController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        return response()->json(['policy' => AdminSecurityPolicy::get()]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate(AdminSecurityPolicy::rules());
        $change    = AdminSecurityPolicy::update($validated);

        [$before, $after] = AdminAudit::changes($change['before'], $change['after']);
        $log              = AdminAudit::record('security.policy_updated', [
            'subject_type' => 'setting',
            'subject_uuid' => 'security_policy',
            'subject_name' => 'Security policy',
            'reason'       => $request->input('reason'),
            'before'       => $before,
            'after'        => $after,
        ]);

        return response()->json([
            'policy'    => AdminSecurityPolicy::get(),
            'audit_log' => $log ? AdminAuditLog::toAuditArrays([$log])[0] : null,
        ]);
    }
}
