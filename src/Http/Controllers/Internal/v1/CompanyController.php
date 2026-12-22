<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Attributes\SkipAuthorizationCheck;
use Fleetbase\Events\UserRemovedFromCompany;
use Fleetbase\Exceptions\FleetbaseRequestValidationException;
use Fleetbase\Exports\CompanyExport;
use Fleetbase\Http\Controllers\FleetbaseController;
use Fleetbase\Http\Requests\AdminRequest;
use Fleetbase\Http\Requests\ExportRequest;
use Fleetbase\Http\Resources\Organization;
use Fleetbase\Http\Resources\User as UserResource;
use Fleetbase\Models\Company;
use Fleetbase\Models\CompanyUser;
use Fleetbase\Models\ExtensionInstall;
use Fleetbase\Models\Invite;
use Fleetbase\Models\Setting;
use Fleetbase\Models\User;
use Fleetbase\Support\AdminAudit;
use Fleetbase\Support\Auth;
use Fleetbase\Support\OrganizationAdminSummary;
use Fleetbase\Support\TwoFactorAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

class CompanyController extends FleetbaseController
{
    /**
     * The resource to query.
     *
     * @var string
     */
    public $resource = 'company';

    /**
     * Company attributes only platform administrators may change through updateRecord().
     */
    private const PLATFORM_MANAGED_FIELDS = ['owner_uuid', 'stripe_customer_id', 'stripe_connect_id', 'plan', 'status', 'trial_ends_at', 'type'];

    public function __construct()
    {
        parent::__construct();

        // Organization settings and the organization's 2FA policy: owner, Administrator role or system admin.
        $this->middleware(function ($request, $next) {
            $company = Company::where('uuid', session('company'))->first();
            if (!$company || !$this->currentUserManagesOrganization($company)) {
                return response()->error('Only the organization owner or an Administrator can change organization settings.', 401);
            }

            return $next($request);
        })->only(['updateRecord', 'saveTwoFactorSettings']);
    }

    /**
     * Find an organization visible to the current session company.
     *
     * @return \Illuminate\Http\Response|array
     */
    public function findRecord(Request $request, $id)
    {
        $company = $this->resolveVisibleCompanyForUsers($id, $request);

        if (!$company) {
            return response()->error('Organization not found.', 404);
        }

        return [$this->resourceSingularlName => new $this->resource($company)];
    }

    /**
     * Update only the current session organization through generic REST.
     *
     * @return \Illuminate\Http\Response|array
     */
    public function updateRecord(Request $request, string $id)
    {
        $company = $this->resolveVisibleCompany($id);

        if (!$company) {
            return response()->error('Organization not found.', 404);
        }

        try {
            $input = $this->model->getApiPayloadFromRequest($request);

            // Ownership moves through transferOwnership(); billing and lifecycle fields are platform-managed.
            if (!$request->user()?->isAdmin()) {
                $input = Arr::except($input, self::PLATFORM_MANAGED_FIELDS);
            }
            $input = $this->model->fillSessionAttributes($input, [], ['updated_by_uuid']);

            if ($this->model->isColumn('slug')) {
                unset($input['slug']);
            }

            foreach (array_keys($input) as $key) {
                if ($this->model->isInvalidUpdateParam($key)) {
                    throw new \Exception('Invalid param "' . $key . '" in update request!');
                }
            }

            $company->update(Arr::except($input, ['uuid', 'public_id', 'deleted_at', 'updated_at', 'created_at']));

            return [$this->resourceSingularlName => new $this->resource($company->refresh())];
        } catch (\Illuminate\Database\QueryException $e) {
            return response()->error($e->getMessage());
        } catch (FleetbaseRequestValidationException $e) {
            return response()->error($e->getErrors());
        } catch (\Exception $e) {
            return response()->error($e->getMessage());
        }
    }

    /**
     * Disable generic organization deletion.
     *
     * @return \Illuminate\Http\Response
     */
    public function deleteRecord($id, Request $request)
    {
        if (!$this->resolveVisibleCompany($id)) {
            return response()->error('Organization not found.', 404);
        }

        return response()->error('Generic organization deletion is not supported.', 403);
    }

    /**
     * Find company by public_id or invitation code.
     *
     * @return \Illuminate\Http\Response
     */
    public function findCompany(string $id)
    {
        $id         = trim($id);
        $isPublicId = Str::startsWith($id, ['company_']);

        if ($isPublicId) {
            $company = Company::where('public_id', $id)->first();
        } else {
            $invite = Invite::where(['uri' => $id, 'reason' => 'join_company'])->with(['subject'])->first();

            if ($invite) {
                $company = $invite->subject;
            }
        }

        return new Organization($company);
    }

    /**
     * Get the current organization's two factor authentication settings.
     *
     * @return \Illuminate\Http\Response
     */
    public function getTwoFactorSettings()
    {
        $company = Auth::getCompany();

        if (!$company) {
            return response()->error('No company session found', 401);
        }

        $twoFaSettings = TwoFactorAuth::getTwoFaSettingsForCompany($company);

        return response()->json($twoFaSettings->value);
    }

    /**
     * Save the two factor authentication settings for the current company.
     *
     * @param Request $request the HTTP request
     *
     * @return \Illuminate\Http\Response
     */
    public function saveTwoFactorSettings(Request $request)
    {
        $twoFaSettings = $request->inputArray('twoFaSettings');
        $company       = Auth::getCompany();

        if (!$company) {
            return response()->error('No company session found', 401);
        }

        if (isset($twoFaSettings['enabled']) && $twoFaSettings['enabled'] === false) {
            $twoFaSettings['enforced'] = false;
        }
        TwoFactorAuth::saveTwoFaSettingsForCompany($company, $twoFaSettings);

        return response()->json(['message' => 'Two-Factor Authentication saved successfully']);
    }

    /**
     * Get the current organization's authentication settings.
     *
     * @return \Illuminate\Http\Response
     */
    #[SkipAuthorizationCheck]
    public function getAuthSettings()
    {
        $company = Auth::getCompany();

        if (!$company) {
            return response()->error('No company session found', 401);
        }

        return response()->json(Auth::getCompanyAuthSettings($company->uuid));
    }

    /**
     * Save the current organization's authentication settings. Only admins and users
     * holding the Administrator role may change them.
     *
     * @return \Illuminate\Http\Response
     */
    #[SkipAuthorizationCheck]
    public function saveAuthSettings(Request $request)
    {
        $user    = $request->user();
        $company = Auth::getCompany();

        if (!$company) {
            return response()->error('No company session found', 401);
        }

        if (!$user || !($user->isAdmin() || $user->hasRole('Administrator'))) {
            return response()->error('Only administrators can change authentication settings.', 403);
        }

        if (!$request->has('allow_users_change_password')) {
            return response()->error('No authentication settings provided.', 422);
        }

        $settings = array_merge(Auth::getCompanyAuthSettings($company->uuid), [
            'allow_users_change_password' => $request->boolean('allow_users_change_password'),
        ]);

        Setting::configure('company.' . $company->uuid . '.auth', $settings);

        activity('auth')
            ->causedBy($user)
            ->performedOn($company)
            ->withProperties($settings)
            ->event('auth_settings_updated')
            ->log('Authentication settings updated');

        return response()->json($settings);
    }

    /**
     * Get all users for a company.
     *
     * @param string $id The company id
     *
     * @return \Illuminate\Http\Response
     */
    public function users(string $id, Request $request)
    {
        $company = $this->resolveVisibleCompanyForUsers($id, $request);

        if (!$company) {
            return response()->json(['error' => 'Organization not found.'], 404);
        }

        $searchQuery = $request->searchQuery();
        $limit       = $request->input(['limit', 'nestedLimit'], 20);
        $paginate    = $request->boolean('paginate');
        $exclude     = $request->inputArray('exclude');

        // Start user query
        $usersQuery = CompanyUser::where('company_uuid', $company->uuid)
        ->whereHas('user')
        ->whereNotIn('user_uuid', $exclude)
        ->with(['user']);

        // Search query
        if ($searchQuery) {
            $usersQuery->whereHas('user', function ($query) use ($searchQuery) {
                $query->search($searchQuery);
            });
        }

        // Sort query
        $usersQuery->applySortFromRequest($request);

        // paginate results
        if ($paginate) {
            $users = $usersQuery->fastPaginate($limit);

            // fix results
            $transformedItems = $users->getCollection()->map(function ($companyUser) {
                return $companyUser->user;
            });

            // replace in pagination
            $users->setCollection($transformedItems);

            if ($request->user()?->isAdmin()) {
                OrganizationAdminSummary::attachAuthentication($transformedItems);
            }

            return response()->json([
                'users' => UserResource::collection($users->getCollection()),
                'meta'  => [
                    'current_page' => $users->currentPage(),
                    'from'         => $users->firstItem(),
                    'last_page'    => $users->lastPage(),
                    'path'         => $users->path(),
                    'per_page'     => $users->perPage(),
                    'to'           => $users->lastItem(),
                    'total'        => $users->total(),
                ],
            ]);
        }

        // get users
        $users = $usersQuery->get();

        // fix results
        $users = $users->map(function ($companyUser) {
            $companyUser->loadMissing('user');

            return $companyUser->user;
        });

        if ($request->user()?->isAdmin()) {
            OrganizationAdminSummary::attachAuthentication($users);
        }

        return UserResource::collection($users);
    }

    public function usage(string $id, AdminRequest $request): JsonResponse
    {
        $company = $this->resolveAdminCompany($id);
        if (!$company) {
            return response()->json(['error' => 'Organization not found.'], 404);
        }

        return response()->json(['usage' => OrganizationAdminSummary::usage($company)]);
    }

    private function resolveVisibleCompanyForUsers(string $id, Request $request): ?Company
    {
        $user = $request->user();

        if ($user && $user->isAdmin()) {
            return Company::where('uuid', $id)->orWhere('public_id', $id)->first();
        }

        $sessionCompany = session('company');

        if (!$sessionCompany) {
            return null;
        }

        return Company::where('uuid', $sessionCompany)
            ->where(function ($query) use ($id) {
                $query->where('uuid', $id)->orWhere('public_id', $id);
            })
            ->first();
    }

    /**
     * Whether the session user may manage the organization: platform admins, the owner,
     * and members holding the Administrator role in it.
     */
    private function currentUserManagesOrganization(Company $company): bool
    {
        $user = Auth::getUserFromSession();
        if (!$user) {
            return false;
        }

        if ($user->isAdmin() || $company->owner_uuid === $user->uuid) {
            return true;
        }

        $companyUser = CompanyUser::where('company_uuid', $company->uuid)->where('user_uuid', $user->uuid)->first();

        return $companyUser !== null && $companyUser->roles()->where('name', 'Administrator')->exists();
    }

    private function resolveVisibleCompany(string $id): ?Company
    {
        $sessionCompany = session('company');

        if (!$sessionCompany) {
            return null;
        }

        return Company::where('uuid', $sessionCompany)
            ->where(function ($query) use ($id) {
                $query->where('uuid', $id)->orWhere('public_id', $id);
            })
            ->first();
    }

    public function extensions(string $id, AdminRequest $request): JsonResponse
    {
        $company = $this->resolveAdminCompany($id);

        if (!$company) {
            return response()->json(['error' => 'Organization not found.'], 404);
        }

        $extensions = ExtensionInstall::where('company_uuid', $company->uuid)
            ->with('extension')
            ->latest('created_at')
            ->get()
            ->filter(fn ($install) => $install->extension !== null)
            ->map(function ($install) {
                $extension = $install->extension;

                return [
                    'id'           => $install->uuid,
                    'uuid'         => $install->uuid,
                    'extension_id' => $extension->extension_id,
                    'name'         => $extension->display_name ?: $extension->name,
                    'description'  => $extension->description,
                    'icon'         => $extension->fa_icon ?: 'puzzle-piece',
                    'slug'         => $extension->slug,
                    'key'          => $extension->key,
                    'version'      => $extension->version,
                    'status'       => $extension->status ?: 'installed',
                    'installed_at' => $install->created_at,
                ];
            })
            ->values();

        return response()->json(['extensions' => $extensions]);
    }

    public function setAdminStatus(string $id, AdminRequest $request): JsonResponse
    {
        $company = $this->resolveAdminCompany($id);
        $status  = $request->input('status');

        if (!$company) {
            return response()->json(['error' => 'Organization not found.'], 404);
        }

        if (!in_array($status, ['active', 'inactive', 'suspended'], true)) {
            return response()->json(['error' => 'Invalid organization status.'], 422);
        }

        $oldStatus       = $company->status;
        $company->status = $status === 'active' ? null : $status;
        $company->save();

        $this->logAdminCompanyActivity($request, $company, 'Organization status changed', [
            'old'        => ['status' => $oldStatus],
            'attributes' => ['status' => $company->status ?: 'active'],
        ], 'updated');
        AdminAudit::record('organization.status_changed', [
            'subject' => $company,
            'reason'  => $request->input('reason'),
            'before'  => ['status' => $oldStatus ?: 'active'],
            'after'   => ['status' => $company->status ?: 'active'],
        ]);

        return response()->json(['company' => new Organization($company->refresh())]);
    }

    public function setAdminOnboarding(string $id, AdminRequest $request): JsonResponse
    {
        $company = $this->resolveAdminCompany($id);

        if (!$company) {
            return response()->json(['error' => 'Organization not found.'], 404);
        }

        $completed = $request->boolean('completed');
        $oldValue  = $company->onboarding_completed_at;

        $company->onboarding_completed_at      = $completed ? now() : null;
        $company->onboarding_completed_by_uuid = $completed ? $request->user()->uuid : null;
        $company->save();

        $this->logAdminCompanyActivity($request, $company, $completed ? 'Organization onboarding marked complete' : 'Organization onboarding marked incomplete', [
            'old'        => ['onboarding_completed_at' => $oldValue],
            'attributes' => ['onboarding_completed_at' => $company->onboarding_completed_at],
        ], 'updated');

        return response()->json(['company' => new Organization($company->refresh())]);
    }

    public function transferOwnershipAdmin(string $id, AdminRequest $request): JsonResponse
    {
        $company    = $this->resolveAdminCompany($id);
        $newOwnerId = $request->input('newOwner');

        if (!$company) {
            return response()->json(['error' => 'Organization not found.'], 404);
        }

        $newOwner = $company->getCompanyUser($newOwnerId);

        if (!$newOwner) {
            return response()->json(['error' => 'The new owner is not a member of this organization.'], 422);
        }

        $oldOwnerUuid = $company->owner_uuid;
        $company->assignOwner($newOwner);

        $this->logAdminCompanyActivity($request, $company, 'Organization ownership transferred', [
            'old'        => ['owner_uuid' => $oldOwnerUuid],
            'attributes' => ['owner_uuid' => $newOwner->uuid],
        ], 'updated');
        AdminAudit::record('organization.owner_transferred', [
            'subject' => $company,
            'reason'  => $request->input('reason'),
            'before'  => ['owner_uuid' => $oldOwnerUuid, 'owner_name' => $oldOwnerUuid ? User::where('uuid', $oldOwnerUuid)->value('name') : null],
            'after'   => ['owner_uuid' => $newOwner->uuid, 'owner_name' => $newOwner->name],
        ]);

        return response()->json([
            'status'   => 'ok',
            'newOwner' => new UserResource($newOwner),
            'company'  => new Organization($company->refresh()),
        ]);
    }

    public function activateAdminUser(string $id, string $userId, AdminRequest $request): JsonResponse
    {
        return $this->setAdminCompanyUserStatus($id, $userId, $request, 'active');
    }

    public function deactivateAdminUser(string $id, string $userId, AdminRequest $request): JsonResponse
    {
        return $this->setAdminCompanyUserStatus($id, $userId, $request, 'inactive');
    }

    public function verifyAdminUser(string $id, string $userId, AdminRequest $request): JsonResponse
    {
        [$company, $user, $companyUser, $error] = $this->resolveAdminCompanyUser($id, $userId);

        if ($error) {
            return $error;
        }

        $user->manualVerify();

        $this->logAdminCompanyActivity($request, $company, 'Organization user verified', [
            'attributes' => ['user_uuid' => $user->uuid, 'email_verified_at' => $user->email_verified_at],
        ], 'updated', $user);

        return response()->json([
            'message' => 'User verified',
            'user'    => new UserResource($user->refresh()),
        ]);
    }

    public function removeAdminUser(string $id, string $userId, AdminRequest $request): JsonResponse
    {
        [$company, $user, $companyUser, $error] = $this->resolveAdminCompanyUser($id, $userId);

        if ($error) {
            return $error;
        }

        if ($company->owner_uuid === $user->uuid) {
            return response()->json(['error' => 'Transfer ownership before removing the organization owner.'], 422);
        }

        $companyUser->delete();

        $nextCompany = $user->companies()->where('companies.uuid', '!=', $company->uuid)->first();

        if ($nextCompany && $user->company_uuid === $company->uuid) {
            $user->update(['company_uuid' => $nextCompany->uuid]);
        }

        event(new UserRemovedFromCompany($user, $company));

        $this->logAdminCompanyActivity($request, $company, 'Organization user removed', [
            'attributes' => ['user_uuid' => $user->uuid, 'email' => $user->email],
        ], 'deleted', $user);

        return response()->json(['message' => 'User removed']);
    }

    /**
     * Export the users to excel or csv.
     *
     * @return \Illuminate\Http\Response
     */
    public function export(ExportRequest $request)
    {
        $format       = $request->input('format', 'xlsx');
        $selections   = $request->inputArray('selections');
        $fileName     = trim(Str::slug('company-' . date('Y-m-d-H:i')) . '.' . $format);

        return Excel::download(new CompanyExport($selections), $fileName);
    }

    private function setAdminCompanyUserStatus(string $id, string $userId, AdminRequest $request, string $status): JsonResponse
    {
        [$company, $user, $companyUser, $error] = $this->resolveAdminCompanyUser($id, $userId);

        if ($error) {
            return $error;
        }

        if ($status === 'inactive' && $company->owner_uuid === $user->uuid) {
            return response()->json(['error' => 'Transfer ownership before deactivating the organization owner.'], 422);
        }

        $oldStatus           = $companyUser->status;
        $companyUser->status = $status;
        $companyUser->save();

        if ($status === 'active') {
            $user->activate();
        }

        $this->logAdminCompanyActivity($request, $company, $status === 'active' ? 'Organization user activated' : 'Organization user deactivated', [
            'old'        => ['status' => $oldStatus],
            'attributes' => ['status' => $status, 'user_uuid' => $user->uuid],
        ], 'updated', $user);

        return response()->json([
            'message' => $status === 'active' ? 'User activated' : 'User deactivated',
            'status'  => $status,
            'user'    => new UserResource($user->refresh()),
        ]);
    }

    private function resolveAdminCompany(string $id): ?Company
    {
        return Company::where('uuid', $id)->orWhere('public_id', $id)->first();
    }

    private function resolveAdminCompanyUser(string $companyId, string $userId): array
    {
        $company = $this->resolveAdminCompany($companyId);

        if (!$company) {
            return [null, null, null, response()->json(['error' => 'Organization not found.'], 404)];
        }

        $user = User::where('uuid', $userId)->orWhere('public_id', $userId)->first();

        if (!$user) {
            return [$company, null, null, response()->json(['error' => 'User not found.'], 404)];
        }

        $companyUser = CompanyUser::where(['company_uuid' => $company->uuid, 'user_uuid' => $user->uuid])->first();

        if (!$companyUser) {
            return [$company, $user, null, response()->json(['error' => 'User is not a member of this organization.'], 404)];
        }

        return [$company, $user, $companyUser, null];
    }

    private function logAdminCompanyActivity(AdminRequest $request, Company $company, string $description, array $properties = [], string $event = 'updated', ?User $subject = null): void
    {
        $activity = activity('admin')
            ->causedBy($request->user())
            ->performedOn($subject ?? $company)
            ->withProperties($properties)
            ->event($event)
            ->log($description);

        $activity->company_id = $company->uuid;
        $activity->save();
    }

    /**
     * Transfer ownership of company to another member, and make them the Administrator.
     *
     * @return \Illuminate\Http\Response
     */
    public function transferOwnership(Request $request)
    {
        $companyId      = $request->input('company');
        $newOwnerId     = $request->input('newOwner');
        $leave          = $request->boolean('leave');
        $sessionCompany = session('company');
        $currentUser    = $request->user();

        if (!$currentUser || !$sessionCompany || ($companyId && $companyId !== $sessionCompany)) {
            return response()->error('No organization found to transfer ownership for.');
        }

        // Get and validate organization
        $company = Company::where('uuid', $sessionCompany)->first();
        if (!$company) {
            return response()->error('No organization found to transfer ownership for.');
        }

        if (!$company->isOwner($currentUser)) {
            return response()->error('Only the organization owner can transfer ownership.', 403);
        }

        // Get and validate the new owner
        $newOwner = $company->getCompanyUser($newOwnerId);
        if (!$newOwner) {
            return response()->error('The new owner provided could not be found for transfer of ownership.');
        }

        if ($leave && $newOwner->uuid === $currentUser->uuid) {
            return response()->error('Select a different organization member before leaving.', 422);
        }

        // Change the company owner
        $company->assignOwner($newOwner);

        // If the current user has opted to leave, remove them from the organization
        if ($leave) {
            $currentCompanyUser = $company->getCompanyUserPivot($currentUser);
            if ($currentCompanyUser) {
                $currentCompanyUser->delete();
            }
            // Switch organization
            $nextOrganization = $currentUser->companies()->where('companies.uuid', '!=', $company->uuid)->first();
            if ($nextOrganization) {
                $currentUser->setCompany($nextOrganization);
            }
        }

        return response()->json([
            'status'          => 'ok',
            'newOwner'        => $newOwner,
            'currentUserLeft' => $leave,
        ]);
    }

    /**
     * Remove the current user, or user selected via request param from an organization.
     *
     * @return \Illuminate\Http\Response
     */
    public function leaveOrganization(Request $request)
    {
        $companyId        = $request->input('company');
        $sessionCompany   = session('company');
        $currentUser      = $request->user() ?? Auth::getUserFromSession($request);

        // If not current user - error
        if (!$currentUser || !$sessionCompany || ($companyId && $companyId !== $sessionCompany)) {
            return response()->error('Unable to leave organization.');
        }

        // Get and validate organization
        $company = Company::where('uuid', $sessionCompany)->first();
        if (!$company) {
            return response()->error('No organization found for user to leave.');
        }

        if ($company->isOwner($currentUser)) {
            return response()->error('Transfer ownership before leaving the organization.', 403);
        }

        $currentCompanyUser = $company->getCompanyUserPivot($currentUser);
        if (!$currentCompanyUser) {
            return response()->error('User selected to leave organization is not a member of this organization.');
        }

        // Remove user from organization
        $currentCompanyUser->delete();

        // Switch organization
        $nextOrganization = $currentUser->companies()->where('companies.uuid', '!=', $company->uuid)->first();
        if ($nextOrganization) {
            $currentUser->setCompany($nextOrganization);
        }

        return response()->json([
            'status' => 'ok',
        ]);
    }
}
