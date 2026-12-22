<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Console\Commands\PurgeArchivedOrganizations;
use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\AdminAuditLog;
use Fleetbase\Models\Company;
use Fleetbase\Support\AdminAudit;
use Fleetbase\Support\AdminNotices;
use Fleetbase\Support\AdminOrganizations;
use Fleetbase\Support\AdminRetention;
use Fleetbase\Support\TwoFactorAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;

/**
 * Admin → Organizations (int/v1/admin/organizations). System admins only; the destructive
 * routes also need a 2FA re-confirm (`admin.confirmed`). Every write is recorded in the admin
 * audit log and the entry returned as `audit_log`.
 */
class AdminOrganizationController extends Controller
{
    public const DEFAULT_LIMIT = 25;

    public const MAX_LIMIT = 100;

    public function index(Request $request): JsonResponse
    {
        $view  = (string) $request->input('view', 'all');
        $view  = in_array($view, AdminOrganizations::VIEWS, true) ? $view : 'all';
        $limit = min(static::MAX_LIMIT, max(1, (int) $request->input('limit', static::DEFAULT_LIMIT)));
        $page  = max(1, (int) $request->input('page', 1));
        $query = AdminOrganizations::query($view, $request->input('query'));
        $total = (clone $query)->count();

        $companies = AdminOrganizations::page($query, $page, $limit, (string) $request->input('sort', '-created_at'));

        return response()->json([
            'organizations' => $companies->map(fn (Company $company) => AdminOrganizations::present($company))->values()->all(),
            'meta'          => [
                'total'        => $total,
                'current_page' => $page,
                'last_page'    => max(1, (int) ceil($total / $limit)),
                'per_page'     => $limit,
                'view'         => $view,
            ],
            'counts' => AdminOrganizations::counts(),
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $company = AdminOrganizations::find($id);
        if (!$company) {
            return $this->notFound();
        }

        return response()->json(['organization' => AdminOrganizations::presentDetail($company)]);
    }

    public function impact(Request $request, string $id): JsonResponse
    {
        $company = AdminOrganizations::find($id);
        if (!$company) {
            return $this->notFound();
        }

        $action = $request->input('action') === 'archive' ? 'archive' : 'suspend';

        return response()->json(['impact' => AdminOrganizations::impact($company, $action)]);
    }

    public function suspend(Request $request, string $id): JsonResponse
    {
        $company = AdminOrganizations::find($id);
        if (!$company) {
            return $this->notFound();
        }

        $input = $request->validate([
            'reason'           => ['required', 'string', 'max:2000'],
            'note'             => ['nullable', 'string', 'max:5000'],
            'sign_out_members' => ['sometimes', 'boolean'],
            'email_owner'      => ['sometimes', 'boolean'],
        ]);

        $status = AdminOrganizations::statusOf($company);
        if (in_array($status, ['suspended', 'archived'], true)) {
            return response()->error('This organization is already ' . $status . '.', 422);
        }

        $before = $this->statusSnapshot($company);
        $company->forceFill(['status' => 'suspended', 'status_reason' => $input['reason'], 'suspended_at' => Carbon::now()])->save();
        AdminOrganizations::forgetRestricted($company->uuid);

        $revoked = $request->boolean('sign_out_members') ? AdminOrganizations::signOutMembers($company) : 0;
        $emailed = $request->boolean('email_owner') && AdminNotices::send(
            $company->owner()->first(),
            'organization_suspended',
            'Your organization ' . $company->name . ' has been suspended',
            [
                'Your organization ' . $company->name . ' has been suspended by the platform administrator.',
                'Reason: ' . $input['reason'],
                'While it is suspended its API keys and webhooks are paused. Contact the platform administrator to restore access.',
            ]
        );

        $log = AdminAudit::record('organization.suspended', [
            'subject' => $company,
            'reason'  => $input['reason'],
            'note'    => $input['note'] ?? null,
            'before'  => $before,
            'after'   => $this->statusSnapshot($company),
            'meta'    => ['sign_out_members' => $request->boolean('sign_out_members'), 'sessions_ended' => $revoked, 'email_owner' => $request->boolean('email_owner'), 'owner_emailed' => $emailed],
        ]);

        return $this->organizationResponse($company, $log);
    }

    public function unsuspend(Request $request, string $id): JsonResponse
    {
        $company = AdminOrganizations::find($id);
        if (!$company) {
            return $this->notFound();
        }

        $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);

        if (AdminOrganizations::statusOf($company) !== 'suspended') {
            return response()->error('This organization is not suspended.', 422);
        }

        $before = $this->statusSnapshot($company);
        $company->forceFill(['status' => null, 'status_reason' => null, 'suspended_at' => null])->save();
        AdminOrganizations::forgetRestricted($company->uuid);

        $log = AdminAudit::record('organization.unsuspended', [
            'subject' => $company,
            'reason'  => $request->input('reason'),
            'before'  => $before,
            'after'   => $this->statusSnapshot($company),
        ]);

        return $this->organizationResponse($company, $log);
    }

    public function archive(Request $request, string $id): JsonResponse
    {
        $company = AdminOrganizations::find($id);
        if (!$company) {
            return $this->notFound();
        }

        $input = $request->validate([
            'reason'      => ['required', 'string', 'max:2000'],
            'note'        => ['nullable', 'string', 'max:5000'],
            'email_owner' => ['sometimes', 'boolean'],
        ]);

        if (AdminOrganizations::statusOf($company) === 'archived') {
            return response()->error('This organization is already archived.', 422);
        }

        $now        = Carbon::now();
        $days       = AdminRetention::days('archived_organizations');
        $emailOwner = $request->boolean('email_owner');
        $before     = $this->statusSnapshot($company);

        $company->setOption(PurgeArchivedOrganizations::EMAIL_OWNER_OPTION, $emailOwner);
        $company->setOption(PurgeArchivedOrganizations::WARNED_OPTION, null);
        $company->forceFill([
            'status'        => 'archived',
            'status_reason' => $input['reason'],
            'archived_at'   => $now,
            'purge_at'      => $now->copy()->addDays($days),
        ])->save();
        AdminOrganizations::forgetRestricted($company->uuid);

        // An archived organization is closed: its members are signed out like a suspension's.
        $revoked = AdminOrganizations::signOutMembers($company);
        $emailed = $emailOwner && AdminNotices::send(
            $company->owner()->first(),
            'organization_archived',
            'Your organization ' . $company->name . ' has been archived',
            [
                'Your organization ' . $company->name . ' has been archived by the platform administrator.',
                'Reason: ' . $input['reason'],
                'Its data will be permanently deleted on ' . $company->purge_at->toFormattedDateString() . '. Contact the platform administrator before then if it should be restored.',
            ]
        );

        $log = AdminAudit::record('organization.archived', [
            'subject' => $company,
            'reason'  => $input['reason'],
            'note'    => $input['note'] ?? null,
            'before'  => $before,
            'after'   => $this->statusSnapshot($company),
            'meta'    => ['retention_days' => $days, 'sessions_ended' => $revoked, 'email_owner' => $emailOwner, 'owner_emailed' => $emailed],
        ]);

        return $this->organizationResponse($company, $log);
    }

    public function restore(Request $request, string $id): JsonResponse
    {
        $company = AdminOrganizations::find($id);
        if (!$company) {
            return $this->notFound();
        }

        $request->validate(['reason' => ['nullable', 'string', 'max:2000']]);

        if (AdminOrganizations::statusOf($company) !== 'archived') {
            return response()->error('This organization is not archived.', 422);
        }

        $before = $this->statusSnapshot($company);
        $company->setOption(PurgeArchivedOrganizations::EMAIL_OWNER_OPTION, null);
        $company->setOption(PurgeArchivedOrganizations::WARNED_OPTION, null);
        $company->forceFill(['status' => null, 'status_reason' => null, 'archived_at' => null, 'purge_at' => null, 'suspended_at' => null])->save();
        AdminOrganizations::forgetRestricted($company->uuid);

        $log = AdminAudit::record('organization.restored', [
            'subject' => $company,
            'reason'  => $request->input('reason'),
            'before'  => $before,
            'after'   => $this->statusSnapshot($company),
        ]);

        return $this->organizationResponse($company, $log);
    }

    public function cancelDeletion(Request $request, string $id): JsonResponse
    {
        $company = AdminOrganizations::find($id);
        if (!$company) {
            return $this->notFound();
        }

        $input = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        $scheduled = $company->getOption('scheduled_deletion_at');
        if (blank($scheduled)) {
            return response()->error('No deletion is scheduled for this organization.', 422);
        }

        // The options the inactivity and onboarding reminders (internals) schedule and track deletion with.
        $before = Arr::only($company->getAllOptions(), ['scheduled_deletion_at', 'warning_email_count', 'last_warning_sent_at', 'inactivity_warned_at']);
        foreach (array_keys($before) as $key) {
            $company->setOption($key, null);
        }
        $company->save();

        $log = AdminAudit::record('organization.deletion_cancelled', [
            'subject' => $company,
            'reason'  => $input['reason'],
            'before'  => $before,
            'after'   => array_fill_keys(array_keys($before), null),
        ]);

        return $this->organizationResponse($company, $log);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        $company = AdminOrganizations::find($id);
        if (!$company) {
            return $this->notFound();
        }

        $input = $request->validate([
            'name'            => ['sometimes', 'required', 'string', 'max:191'],
            'email'           => ['sometimes', 'nullable', 'email', 'max:191'],
            'phone'           => ['sometimes', 'nullable', 'string', 'max:191'],
            'country'         => ['sometimes', 'nullable', 'string', 'max:2'],
            'currency'        => ['sometimes', 'nullable', 'string', 'max:3'],
            'timezone'        => ['sometimes', 'nullable', 'timezone'],
            'two_fa_enforced' => ['sometimes', 'boolean'],
            'reason'          => ['nullable', 'string', 'max:2000'],
        ]);

        $before = $this->editableSnapshot($company);

        $attributes = Arr::only($input, ['name', 'phone', 'country', 'currency', 'timezone']);
        if (isset($attributes['country'])) {
            $attributes['country'] = strtoupper($attributes['country']);
        }
        if (isset($attributes['currency'])) {
            $attributes['currency'] = strtoupper($attributes['currency']);
        }
        $company->fill($attributes);
        if (array_key_exists('email', $input)) {
            $company->setMeta('email', $input['email']);
        }
        $company->save();

        if (array_key_exists('two_fa_enforced', $input)) {
            $current = \Fleetbase\Models\Setting::lookupForCompany($company->uuid, '2fa', []);
            TwoFactorAuth::saveTwoFaSettingsForCompany($company, array_merge(is_array($current) ? $current : [], ['enforced' => (bool) $input['two_fa_enforced']]));
        }

        [$changedBefore, $changedAfter] = AdminAudit::changes($before, $this->editableSnapshot($company));

        $log = AdminAudit::record('organization.updated', [
            'subject' => $company,
            'reason'  => $input['reason'] ?? null,
            'before'  => $changedBefore,
            'after'   => $changedAfter,
        ]);

        return $this->organizationResponse($company, $log, true);
    }

    public function limits(Request $request, string $id): JsonResponse
    {
        $company = AdminOrganizations::find($id);
        if (!$company) {
            return $this->notFound();
        }

        return response()->json(['limits' => AdminOrganizations::limits($company)]);
    }

    public function updateLimits(Request $request, string $id): JsonResponse
    {
        $company = AdminOrganizations::find($id);
        if (!$company) {
            return $this->notFound();
        }

        $rules = [
            'limits'      => ['required', 'array'],
            'reason'      => ['required', 'string', 'max:2000'],
            'email_owner' => ['sometimes', 'boolean'],
        ];
        foreach (AdminOrganizations::LIMIT_KEYS as $key) {
            $rules['limits.' . $key] = ['sometimes', 'nullable', 'integer', $key === 'api_requests_per_minute' ? 'min:1' : 'min:0'];
        }
        $input = $request->validate($rules);

        $changes = Arr::only((array) $request->input('limits', []), AdminOrganizations::LIMIT_KEYS);
        if (empty($changes)) {
            return response()->error('Give at least one of: ' . implode(', ', AdminOrganizations::LIMIT_KEYS) . '.', 422);
        }

        [$before, $after] = AdminOrganizations::updateLimits($company, array_map(fn ($value) => $value === null ? null : (int) $value, $changes));

        $emailed = $request->boolean('email_owner') && AdminNotices::send(
            $company->owner()->first(),
            'organization_limits_updated',
            'The limits of ' . $company->name . ' have changed',
            array_merge(
                ['The platform administrator changed the limits of your organization ' . $company->name . ':'],
                array_map(fn ($key) => str_replace('_', ' ', $key) . ': ' . ($after[$key]['limit'] ?? 'no limit'), array_keys($after))
            )
        );

        $log = AdminAudit::record('organization.limits_updated', [
            'subject' => $company,
            'reason'  => $input['reason'],
            'before'  => $before,
            'after'   => $after,
            'meta'    => ['email_owner' => $request->boolean('email_owner'), 'owner_emailed' => $emailed],
        ]);

        return response()->json([
            'limits'    => AdminOrganizations::limits($company),
            'audit_log' => $this->auditPayload($log),
        ]);
    }

    protected function statusSnapshot(Company $company): array
    {
        return [
            'status'        => AdminOrganizations::statusOf($company),
            'status_reason' => $company->status_reason,
            'archived_at'   => AdminOrganizations::iso($company->archived_at),
            'purge_at'      => AdminOrganizations::iso($company->purge_at),
        ];
    }

    protected function editableSnapshot(Company $company): array
    {
        return [
            'name'            => $company->name,
            'email'           => $company->getMeta('email'),
            'phone'           => $company->phone,
            'country'         => $company->country,
            'currency'        => $company->currency,
            'timezone'        => $company->timezone,
            'two_fa_enforced' => AdminOrganizations::twoFaEnforced($company),
        ];
    }

    protected function organizationResponse(Company $company, ?AdminAuditLog $log, bool $detail = false): JsonResponse
    {
        $company->refresh();

        return response()->json([
            'organization' => $detail ? AdminOrganizations::presentDetail($company) : AdminOrganizations::present($company),
            'audit_log'    => $this->auditPayload($log),
        ]);
    }

    protected function auditPayload(?AdminAuditLog $log): ?array
    {
        return $log ? AdminAuditLog::toAuditArrays([$log])[0] : null;
    }

    protected function notFound(): JsonResponse
    {
        return response()->error('Organization not found.', 404);
    }
}
