<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\AdminAuditLog;
use Fleetbase\Models\CompanyUser;
use Fleetbase\Models\User;
use Fleetbase\Models\VerificationCode;
use Fleetbase\Notifications\UserContactVerificationRequested;
use Fleetbase\Notifications\UserForgotPassword;
use Fleetbase\Services\SmsService;
use Fleetbase\Support\AdminAudit;
use Fleetbase\Support\AdminConfirmation;
use Fleetbase\Support\AdminNotices;
use Fleetbase\Support\AdminOrganizations;
use Fleetbase\Support\AdminUsers;
use Fleetbase\Support\Auth;
use Fleetbase\Support\TokenRevocation;
use Fleetbase\Support\TwoFactorAuth;
use Fleetbase\Support\Utils;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Admin → Users (int/v1/admin/users). System admins only; the destructive routes also need a
 * 2FA re-confirm (`admin.confirmed`). Every write is recorded in the admin audit log and the
 * entry returned as `audit_log`.
 */
class AdminUserController extends Controller
{
    public const DEFAULT_LIMIT = 25;

    public const MAX_LIMIT = 100;

    public function index(Request $request): JsonResponse
    {
        $view  = (string) $request->input('view', 'all');
        $view  = in_array($view, AdminUsers::VIEWS, true) ? $view : 'all';
        $limit = min(static::MAX_LIMIT, max(1, (int) $request->input('limit', static::DEFAULT_LIMIT)));
        $page  = max(1, (int) $request->input('page', 1));
        $query = AdminUsers::query($view, $request->input('query'), $request->input('company'), $request->input('role'), $request->input('two_factor'));
        $total = (clone $query)->count();

        $sort      = (string) $request->input('sort', '-created_at');
        $direction = str_starts_with($sort, '-') ? 'desc' : 'asc';
        $column    = in_array(ltrim($sort, '-'), ['name', 'email', 'created_at', 'last_login'], true) ? ltrim($sort, '-') : 'created_at';
        $users     = $query->with('company')->orderBy('users.' . $column, $direction)->forPage($page, $limit)->get();

        return response()->json([
            'users' => AdminUsers::presentMany($users),
            'meta'  => [
                'total'        => $total,
                'current_page' => $page,
                'last_page'    => max(1, (int) ceil($total / $limit)),
                'per_page'     => $limit,
                'view'         => $view,
            ],
            'counts' => AdminUsers::counts(),
        ]);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $user = AdminUsers::find($id);
        if (!$user) {
            return $this->notFound();
        }

        return response()->json(['user' => AdminUsers::presentDetail($user)]);
    }

    public function sessions(Request $request, string $id): JsonResponse
    {
        $user = AdminUsers::find($id);
        if (!$user) {
            return $this->notFound();
        }

        return response()->json(['sessions' => AdminUsers::sessions($user, $this->currentTokenId($request, $user))]);
    }

    public function revokeSessions(Request $request, string $id): JsonResponse
    {
        $user = AdminUsers::find($id);
        if (!$user) {
            return $this->notFound();
        }

        $input = $request->validate([
            'ids'    => ['sometimes', 'array'],
            'ids.*'  => ['string'],
            'all'    => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        $all = $request->boolean('all');
        $ids = array_values((array) ($input['ids'] ?? []));
        if (!$all && empty($ids)) {
            return response()->error('Choose the sessions to end, or all of them.', 422);
        }

        $before  = count(AdminUsers::sessions($user));
        $revoked = AdminUsers::revokeSessions($user, $ids, $all);

        $log = AdminAudit::record('user.sessions_revoked', [
            'subject' => $user,
            'company' => $user->company_uuid,
            'reason'  => $input['reason'],
            'before'  => ['sessions' => $before],
            'after'   => ['sessions' => count(AdminUsers::sessions($user))],
            'meta'    => ['all' => $all, 'ids' => $ids, 'sessions_ended' => $revoked['tokens'], 'devices_signed_out' => $revoked['devices']],
        ]);

        return response()->json([
            'revoked'   => $revoked,
            'sessions'  => AdminUsers::sessions($user),
            'audit_log' => $this->auditPayload($log),
        ]);
    }

    public function suspend(Request $request, string $id): JsonResponse
    {
        $user = AdminUsers::find($id);
        if (!$user) {
            return $this->notFound();
        }

        $input = $request->validate([
            'scope'      => ['required', 'in:account,membership'],
            'company'    => ['required_if:scope,membership', 'nullable', 'string'],
            'reason'     => ['required', 'string', 'max:2000'],
            'note'       => ['nullable', 'string', 'max:5000'],
            'sign_out'   => ['sometimes', 'boolean'],
            'email_user' => ['sometimes', 'boolean'],
        ]);

        if ($user->uuid === $request->user()?->uuid) {
            return response()->error('You cannot suspend your own account.', 422);
        }

        if ($input['scope'] === 'account') {
            if ($user->isAdmin()) {
                return response()->error('Revoke system admin before suspending this account.', 422);
            }
            if (AdminUsers::isSuspended($user)) {
                return response()->error('This account is already suspended.', 422);
            }

            $before = ['status' => AdminUsers::statusOf($user)];
            $user->forceFill(['status' => AdminUsers::SUSPENDED])->save();
            $company = $user->company_uuid;
            $after   = ['status' => AdminUsers::statusOf($user)];
        } else {
            [$membership, $company, $error] = $this->membership($user, $input['company'] ?? null);
            if ($error) {
                return $error;
            }
            if ($membership->status === 'inactive') {
                return response()->error('This membership is already suspended.', 422);
            }

            $before             = ['membership_status' => $membership->status ?: 'active'];
            $membership->status = 'inactive';
            $membership->save();
            $after = ['membership_status' => 'inactive'];
        }

        $signOut = $request->has('sign_out') ? $request->boolean('sign_out') : true;
        $revoked = $signOut ? AdminUsers::revokeSessions($user, [], true, TokenRevocation::ACCOUNT_SUSPENDED) : ['tokens' => 0, 'devices' => 0];

        $emailed = $request->boolean('email_user') && AdminNotices::send(
            $user,
            'user_suspended',
            $input['scope'] === 'account' ? 'Your account has been suspended' : 'Your access to an organization has been suspended',
            [
                $input['scope'] === 'account'
                    ? 'Your ' . config('app.name') . ' account has been suspended by the platform administrator.'
                    : 'Your access to ' . (AdminOrganizations::find($company)?->name ?? 'an organization') . ' has been suspended by the platform administrator.',
                'Reason: ' . $input['reason'],
            ]
        );

        $log = AdminAudit::record('user.suspended', [
            'subject' => $user,
            'company' => $company,
            'reason'  => $input['reason'],
            'note'    => $input['note'] ?? null,
            'before'  => $before,
            'after'   => $after,
            'meta'    => ['scope' => $input['scope'], 'sign_out' => $signOut, 'sessions_ended' => $revoked['tokens'], 'email_user' => $request->boolean('email_user'), 'user_emailed' => $emailed],
        ]);

        return $this->userResponse($user, $log);
    }

    public function unsuspend(Request $request, string $id): JsonResponse
    {
        $user = AdminUsers::find($id);
        if (!$user) {
            return $this->notFound();
        }

        $input = $request->validate([
            'scope'   => ['sometimes', 'in:account,membership'],
            'company' => ['required_if:scope,membership', 'nullable', 'string'],
            'reason'  => ['nullable', 'string', 'max:2000'],
        ]);

        $scope = $input['scope'] ?? 'account';
        if ($scope === 'account') {
            if (!AdminUsers::isSuspended($user)) {
                return response()->error('This account is not suspended.', 422);
            }

            $before = ['status' => 'suspended'];
            $user->forceFill(['status' => 'active'])->save();
            $company = $user->company_uuid;
            $after   = ['status' => AdminUsers::statusOf($user)];
        } else {
            [$membership, $company, $error] = $this->membership($user, $input['company'] ?? null);
            if ($error) {
                return $error;
            }
            if ($membership->status !== 'inactive') {
                return response()->error('This membership is not suspended.', 422);
            }

            $before             = ['membership_status' => 'inactive'];
            $membership->status = 'active';
            $membership->save();
            $after = ['membership_status' => 'active'];
        }

        $log = AdminAudit::record('user.unsuspended', [
            'subject' => $user,
            'company' => $company,
            'reason'  => $input['reason'] ?? null,
            'before'  => $before,
            'after'   => $after,
            'meta'    => ['scope' => $scope],
        ]);

        return $this->userResponse($user, $log);
    }

    public function resetTwoFa(Request $request, string $id): JsonResponse
    {
        $user = AdminUsers::find($id);
        if (!$user) {
            return $this->notFound();
        }

        $input = $request->validate([
            'reason'         => ['required', 'string', 'max:2000'],
            'identity_check' => ['required', 'string', 'max:2000'],
            'email_user'     => ['sometimes', 'boolean'],
            'end_sessions'   => ['sometimes', 'boolean'],
        ]);

        $before  = TwoFactorAuth::resetForUser($user);
        $revoked = $request->boolean('end_sessions') ? AdminUsers::revokeSessions($user, [], true) : ['tokens' => 0, 'devices' => 0];

        $emailed = $request->boolean('email_user') && AdminNotices::send(
            $user,
            'user_two_fa_reset',
            'Your two-factor authentication was reset',
            [
                'The platform administrator turned off two-factor authentication on your account after checking your identity.',
                'Sign in with your password and set up two-factor authentication again.',
                'If you did not ask for this, contact your administrator.',
            ]
        );

        $log = AdminAudit::record('user.two_fa_reset', [
            'subject' => $user,
            'company' => $user->company_uuid,
            'reason'  => $input['reason'],
            'before'  => $before,
            'after'   => ['enabled' => false, 'method' => null, 'authenticator' => false],
            'meta'    => ['identity_check' => $input['identity_check'], 'end_sessions' => $request->boolean('end_sessions'), 'sessions_ended' => $revoked['tokens'], 'email_user' => $request->boolean('email_user'), 'user_emailed' => $emailed],
        ]);

        return $this->userResponse($user, $log);
    }

    public function grantAdmin(Request $request, string $id): JsonResponse
    {
        $user = AdminUsers::find($id);
        if (!$user) {
            return $this->notFound();
        }

        $input = $request->validate([
            'reason'        => ['required', 'string', 'max:2000'],
            'expires_at'    => ['nullable', 'date'],
            'notify_admins' => ['sometimes', 'boolean'],
        ]);

        if ($user->isAdmin()) {
            return response()->error('This user is already a system admin.', 422);
        }
        if ($user->isManagedAccount()) {
            return response()->error('Driver, contact and customer accounts cannot be made system admins.', 422);
        }
        if (AdminUsers::isSuspended($user)) {
            return response()->error('Unsuspend this account first.', 422);
        }

        $expiresAt = filled($input['expires_at'] ?? null) ? Carbon::parse($input['expires_at']) : null;
        if ($expiresAt && $expiresAt->isPast()) {
            return response()->error('The expiry must be in the future.', 422);
        }

        $actor            = $request->user();
        [$before, $after] = AdminUsers::grantAdmin($user, $actor, $expiresAt);

        $notified = 0;
        if ($request->boolean('notify_admins')) {
            foreach (User::query()->where('type', 'admin')->where('uuid', '!=', $user->uuid)->get() as $admin) {
                $notified += AdminNotices::send(
                    $admin,
                    'admin_granted',
                    $user->name . ' is now a system admin',
                    [
                        ($actor?->name ?? 'A system admin') . ' made ' . $user->name . ' (' . $user->email . ') a system admin.',
                        'Reason: ' . $input['reason'],
                        $expiresAt ? 'The access ends on ' . $expiresAt->toDayDateTimeString() . ' (UTC).' : 'The access has no end date.',
                    ]
                ) ? 1 : 0;
            }
        }

        $log = AdminAudit::record('user.admin_granted', [
            'subject' => $user,
            'reason'  => $input['reason'],
            'before'  => $before,
            'after'   => $after,
            'meta'    => ['notify_admins' => $request->boolean('notify_admins'), 'admins_notified' => $notified],
        ]);

        return $this->userResponse($user, $log, true);
    }

    public function revokeAdmin(Request $request, string $id): JsonResponse
    {
        $user = AdminUsers::find($id);
        if (!$user) {
            return $this->notFound();
        }

        $input = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        if (!$user->isAdmin()) {
            return response()->error('This user is not a system admin.', 422);
        }
        if ($user->uuid === $request->user()?->uuid) {
            return response()->error('You cannot revoke your own system admin access.', 422);
        }
        if (AdminUsers::adminCount() <= 1) {
            return response()->error('This is the last system admin.', 422);
        }

        [$before, $after] = AdminUsers::revokeAdmin($user);

        $log = AdminAudit::record('user.admin_revoked', [
            'subject' => $user,
            'reason'  => $input['reason'],
            'before'  => $before,
            'after'   => $after,
        ]);

        return $this->userResponse($user, $log, true);
    }

    public function resetPassword(Request $request, string $id): JsonResponse
    {
        $user = AdminUsers::find($id);
        if (!$user) {
            return $this->notFound();
        }

        $input = $request->validate([
            'mode'     => ['required', 'in:link,one_time'],
            'sign_out' => ['sometimes', 'boolean'],
            'reason'   => ['nullable', 'string', 'max:2000'],
        ]);

        if ($user->uuid === $request->user()?->uuid) {
            return response()->error('Change your own password from your account settings.', 422);
        }

        $revoked = $request->boolean('sign_out') ? TokenRevocation::revokeAll($user, TokenRevocation::PASSWORD_CHANGED) : 0;
        $payload = [];

        if ($input['mode'] === 'link') {
            if (blank($user->email)) {
                return response()->error('This user has no email address to send a link to.', 422);
            }

            VerificationCode::where('subject_uuid', $user->uuid)->where('for', 'password_reset')->where('status', 'active')->delete();
            $code = VerificationCode::issue($user, 'password_reset', [
                'expireAfter' => Carbon::now()->addMinutes(60),
                'meta'        => ['email' => $user->email, 'source' => 'admin_request', 'requested_by_uuid' => $request->user()?->uuid],
            ]);

            try {
                $user->notify(new UserForgotPassword($code));
            } catch (\Throwable $e) {
                $code->delete();

                return response()->error('Unable to send the password reset link: ' . $e->getMessage());
            }

            $payload['sent_to'] = AdminConfirmation::maskEmail($user->email);
        } else {
            $password = static::oneTimePassword();
            $user->changePassword($password);
            $user->setMeta(AdminUsers::META_PASSWORD_CHANGE_REQUIRED, true);
            $user->save();
            // Lets the user choose a new password at sign-in without typing this one again.
            Auth::markPasswordSetupPending($user, 72);

            $payload['one_time_password'] = $password;
        }

        $log = AdminAudit::record('user.password_reset', [
            'subject' => $user,
            'company' => $user->company_uuid,
            'reason'  => $input['reason'] ?? null,
            'after'   => ['mode' => $input['mode'], 'change_required_at_sign_in' => $input['mode'] === 'one_time'],
            'meta'    => ['sign_out' => $request->boolean('sign_out'), 'sessions_ended' => $revoked, 'sent_to' => $payload['sent_to'] ?? null],
        ]);

        return response()->json(array_merge($payload, ['audit_log' => $this->auditPayload($log)]));
    }

    public function verify(Request $request, string $id): JsonResponse
    {
        $user = AdminUsers::find($id);
        if (!$user) {
            return $this->notFound();
        }

        $input = $request->validate([
            'channel'  => ['required', 'in:email,phone'],
            'mode'     => ['required', 'in:send,mark'],
            'evidence' => ['nullable', 'string', 'max:2000'],
            'activate' => ['sometimes', 'boolean'],
        ]);

        $channel = $input['channel'];
        $value   = $channel === 'phone' ? $user->phone : $user->email;
        $label   = $channel === 'phone' ? 'phone number' : 'email address';
        if (blank($value)) {
            return response()->error('This user has no ' . $label . ' to verify.', 422);
        }
        if (filled($channel === 'phone' ? $user->phone_verified_at : $user->email_verified_at)) {
            return response()->error('This user\'s ' . $label . ' is already verified.', 422);
        }

        $before = ['email_verified_at' => AdminOrganizations::iso($user->email_verified_at), 'phone_verified_at' => AdminOrganizations::iso($user->phone_verified_at), 'status' => AdminUsers::statusOf($user)];

        if ($input['mode'] === 'send') {
            if ($error = $this->sendVerification($user, $channel, $value, $request)) {
                return $error;
            }
            $action = 'user.verification_sent';
        } else {
            $user->manualVerify($channel);
            if ($request->boolean('activate') && AdminUsers::statusOf($user) === 'not_activated') {
                $user->activate();
            }
            $action = 'user.verified';
        }

        $user->refresh();
        $log = AdminAudit::record($action, [
            'subject' => $user,
            'company' => $user->company_uuid,
            'reason'  => $input['evidence'] ?? null,
            'before'  => $before,
            'after'   => ['email_verified_at' => AdminOrganizations::iso($user->email_verified_at), 'phone_verified_at' => AdminOrganizations::iso($user->phone_verified_at), 'status' => AdminUsers::statusOf($user)],
            'meta'    => ['channel' => $channel, 'mode' => $input['mode'], 'evidence' => $input['evidence'] ?? null, 'activate' => $request->boolean('activate')],
        ]);

        return $this->userResponse($user, $log);
    }

    public function activity(Request $request, string $id): JsonResponse
    {
        $user = AdminUsers::find($id);
        if (!$user) {
            return $this->notFound();
        }

        $limit = min(static::MAX_LIMIT, max(1, (int) $request->input('limit', static::DEFAULT_LIMIT)));
        $page  = max(1, (int) $request->input('page', 1));

        return response()->json(AdminUsers::activity($user, (string) $request->input('type', 'all'), $page, $limit));
    }

    public function addOrganization(Request $request, string $id): JsonResponse
    {
        $user = AdminUsers::find($id);
        if (!$user) {
            return $this->notFound();
        }

        $input = $request->validate([
            'company' => ['required', 'string'],
            'role'    => ['nullable', 'string', 'max:191'],
            'reason'  => ['nullable', 'string', 'max:2000'],
        ]);

        $company = AdminOrganizations::find($input['company']);
        if (!$company) {
            return response()->error('Organization not found.', 404);
        }

        if (CompanyUser::where(['company_uuid' => $company->uuid, 'user_uuid' => $user->uuid])->exists()) {
            return response()->error('This user is already a member of ' . $company->name . '.', 422);
        }

        try {
            $company->addUser($user, $input['role'] ?? null, 'active');
        } catch (\Throwable $e) {
            CompanyUser::where(['company_uuid' => $company->uuid, 'user_uuid' => $user->uuid])->delete();

            return response()->error('Could not add the membership: ' . $e->getMessage(), 422);
        }

        if (blank($user->company_uuid)) {
            $user->forceFill(['company_uuid' => $company->uuid])->save();
        }

        $log = AdminAudit::record('membership.added', [
            'subject' => $user,
            'company' => $company,
            'reason'  => $input['reason'] ?? null,
            'after'   => ['company_uuid' => $company->uuid, 'company_name' => $company->name, 'role' => $input['role'] ?? null],
        ]);

        return response()->json([
            'memberships' => AdminUsers::memberships($user),
            'user'        => AdminUsers::present($user->refresh()),
            'audit_log'   => $this->auditPayload($log),
        ]);
    }

    /**
     * Send the user a link that verifies their email address or phone number (as the IAM
     * "Send verification" does). Returns an error response, or null when sent.
     */
    protected function sendVerification(User $user, string $channel, string $value, Request $request): ?JsonResponse
    {
        $for = $channel === 'phone' ? 'phone_verification' : 'email_verification';

        VerificationCode::where('subject_uuid', $user->uuid)->where('for', $for)->where('status', 'active')->where('meta->source', 'admin_request')->delete();

        $code = VerificationCode::create([
            'subject_uuid' => $user->uuid,
            'subject_type' => Utils::getModelClassName($user),
            'for'          => $for,
            'expires_at'   => Carbon::now()->addHours(48),
            'meta'         => ['source' => 'admin_request', 'channel' => $channel, 'value' => $value, 'requested_by_uuid' => $request->user()?->uuid],
            'status'       => 'active',
        ]);

        try {
            if ($channel === 'phone') {
                $result = app(SmsService::class)->send($value, 'Verify your ' . config('app.name') . ' phone number: ' . UserContactVerificationRequested::urlFor($code), ['purpose' => 'admin_user_verification']);
                if (is_array($result) && array_key_exists('success', $result) && !$result['success']) {
                    throw new \RuntimeException((string) ($result['error'] ?? $result['message'] ?? 'The SMS provider refused the message.'));
                }
            } else {
                $user->notify(new UserContactVerificationRequested($code));
            }
        } catch (\Throwable $e) {
            $code->delete();

            return response()->error('Unable to send the verification request: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * @return array{0: ?CompanyUser, 1: ?string, 2: ?JsonResponse}
     */
    protected function membership(User $user, ?string $companyId): array
    {
        $company = AdminOrganizations::find($companyId);
        if (!$company) {
            return [null, null, response()->error('Organization not found.', 404)];
        }

        $membership = CompanyUser::where(['company_uuid' => $company->uuid, 'user_uuid' => $user->uuid])->first();
        if (!$membership) {
            return [null, $company->uuid, response()->error('This user is not a member of ' . $company->name . '.', 422)];
        }

        return [$membership, $company->uuid, null];
    }

    protected function currentTokenId(Request $request, User $user): ?int
    {
        if ($request->user()?->uuid !== $user->uuid) {
            return null;
        }

        $token = method_exists($request->user(), 'currentAccessToken') ? $request->user()->currentAccessToken() : null;

        return $token instanceof PersonalAccessToken ? (int) $token->getKey() : null;
    }

    /**
     * A password that is shown once: 16 characters with upper and lower case letters and digits.
     */
    public static function oneTimePassword(): string
    {
        $password = Str::password(16, true, true, false);

        return preg_match('/[A-Z]/', $password) && preg_match('/[a-z]/', $password) && preg_match('/\d/', $password)
            ? $password
            : static::oneTimePassword();
    }

    protected function userResponse(User $user, ?AdminAuditLog $log, bool $detail = false): JsonResponse
    {
        $user->refresh();

        return response()->json([
            'user'      => $detail ? AdminUsers::presentDetail($user) : AdminUsers::present($user),
            'audit_log' => $this->auditPayload($log),
        ]);
    }

    protected function auditPayload(?AdminAuditLog $log): ?array
    {
        return $log ? AdminAuditLog::toAuditArrays([$log])[0] : null;
    }

    protected function notFound(): JsonResponse
    {
        return response()->error('User not found.', 404);
    }
}
