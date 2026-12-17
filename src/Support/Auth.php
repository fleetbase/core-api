<?php

namespace Fleetbase\Support;

use Fleetbase\Attributes\SkipAuthorizationCheck;
use Fleetbase\Models\ApiCredential;
use Fleetbase\Models\Company;
use Fleetbase\Models\CompanyUser;
use Fleetbase\Models\Permission;
use Fleetbase\Models\Policy;
use Fleetbase\Models\Role;
use Fleetbase\Models\Setting;
use Fleetbase\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth as Authentication;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

class Auth extends Authentication
{
    /**
     * Create company and user.
     *
     * @param array $owner   The owner to be created
     * @param array $company The company to be created
     *
     * @return \Fleetbase\Models\User;
     */
    public static function register($owner, $company)
    {
        // email is always lowercase
        if (isset($owner['email'])) {
            $owner['email'] = strtolower($owner['email']);
        }

        if (isset($company['email'])) {
            $company['email'] = strtolower($company['email']);
        }

        $owner   = User::create($owner);
        $company = Company::create($company)
            ->setOwner($owner)
            ->saveInstance();

        $owner->assignCompany($company, 'Administrator');

        return $owner;
    }

    /**
     * Returns an error response when the user may not sign in to the console,
     * or null when access is allowed. Driver, contact and customer accounts are
     * managed through their profile and sign in through their own apps.
     */
    public static function denyConsoleLogin(?User $user): ?\Illuminate\Http\JsonResponse
    {
        if (AdminUsers::isSuspended($user)) {
            return response()->error('This account has been suspended.', 403, ['code' => 'account_suspended']);
        }

        if (!$user instanceof User || $user->canAccessConsole()) {
            return null;
        }

        if ($user->isType('customer')) {
            return response()->error('Customer accounts must sign in through the customer portal.', 403, ['code' => 'customer_login_not_allowed']);
        }

        return response()->error('This account cannot sign in to the console.', 403, ['code' => 'console_access_not_allowed']);
    }

    /**
     * Returns an error response when the user may not hold a console session,
     * or null when allowed. Customers keep sessions for the customer portal.
     */
    public static function denyConsoleSession(?User $user): ?\Illuminate\Http\JsonResponse
    {
        if (!$user instanceof User || $user->canHoldConsoleSession()) {
            return null;
        }

        return response()->error('This account cannot sign in to the console.', 403, ['code' => 'console_access_not_allowed', 'restore' => false]);
    }

    /**
     * Whether the actor may grant the role to another user. The Administrator
     * role gives full access to the organization, so only admins and users
     * holding it may grant it.
     */
    public static function canGrantRole(Role $role, ?User $actor): bool
    {
        if ($role->name !== 'Administrator') {
            return true;
        }

        return $actor instanceof User && ($actor->isAdmin() || $actor->hasRole('Administrator'));
    }

    /**
     * Why the actor may not give this role to a user, or null when they may.
     *
     * A role gives everything in it, so it follows the same rule as granting permissions and
     * policies one by one ({@see grantRefusal()}): administrators may give any role, anyone else
     * only a role whose permissions they all hold themselves. The Administrator role is kept to
     * administrators ({@see canGrantRole()}). Without this, a member allowed to add users could
     * give someone (or a second account of their own) a role such as "IAM Administrator" and
     * reach what they were never given.
     */
    public static function roleGrantRefusal(Role $role, ?User $actor): ?string
    {
        if (!static::canGrantRole($role, $actor)) {
            return 'Only administrators can grant the Administrator role.';
        }

        if ($actor instanceof User && ($actor->isAdmin() || $actor->hasRole('Administrator'))) {
            return null;
        }

        $held     = $actor instanceof User ? static::heldPermissionNames($actor) : collect();
        $included = collect($role->permissions);
        foreach (collect($role->policies) as $policy) {
            $included = $included->merge(collect($policy->permissions));
        }

        foreach ($included as $permission) {
            if (!static::holdsPermission($held, $permission)) {
                return "You can't give the role \"{$role->name}\" because it includes the permission \"{$permission->name}\", which you don't have yourself. Choose a role with less access, or ask an administrator to assign it.";
            }
        }

        return null;
    }

    /**
     * Why the actor may not grant these permissions and policies (to a user, a role or a
     * policy), or null when they may.
     *
     * Administrators may grant anything. Anyone else may grant only what they hold
     * themselves: a permission they have, directly or through a role or policy, or one a
     * wildcard they have covers (`<service> *`, `<service> * <resource>`). A policy counts as
     * every permission in it. Without this, a member allowed to edit users, roles or policies
     * could give themselves any permission, up to the AdministratorAccess policy that
     * {@see canGrantRole()} keeps them from reaching through the Administrator role.
     *
     * Pass only what is being added: keeping what the subject already has is not a grant.
     *
     * @param iterable<Permission> $permissions
     * @param iterable<Policy>     $policies
     */
    public static function grantRefusal(?User $actor, iterable $permissions, iterable $policies = []): ?string
    {
        $permissions = collect($permissions);
        $policies    = collect($policies);

        if ($permissions->isEmpty() && $policies->isEmpty()) {
            return null;
        }

        if ($actor instanceof User && ($actor->isAdmin() || $actor->hasRole('Administrator'))) {
            return null;
        }

        $held = $actor instanceof User ? static::heldPermissionNames($actor) : collect();

        foreach ($permissions as $permission) {
            if (!static::holdsPermission($held, $permission)) {
                return "You can't give the permission \"{$permission->name}\" because you don't have it yourself. Ask an administrator to grant it.";
            }
        }

        foreach ($policies as $policy) {
            foreach ($policy->permissions as $permission) {
                if (!static::holdsPermission($held, $permission)) {
                    return "You can't give the policy \"{$policy->name}\" because it includes the permission \"{$permission->name}\", which you don't have yourself. Ask an administrator to grant it.";
                }
            }
        }

        return null;
    }

    /**
     * The names of every permission the user holds in the current organization: direct, and
     * through their roles, their policies and their roles' policies.
     */
    protected static function heldPermissionNames(User $user): Collection
    {
        $user->loadAuthorizationRelationship();
        $companyUser = $user->companyUser;

        if (!$companyUser instanceof CompanyUser) {
            return collect();
        }

        return $companyUser->getAllPermissions()->pluck('name')->filter()->unique()->values();
    }

    /**
     * Whether the held permission names include the permission or a wildcard that covers it,
     * matched the way {@see resolvePermissionsFromRequest()} matches a request.
     */
    protected static function holdsPermission(Collection $held, Permission $permission): bool
    {
        $parts   = explode(' ', (string) $permission->name);
        $covered = [(string) $permission->name];

        if (count($parts) >= 2) {
            $covered[] = $parts[0] . ' *';
        }

        if (count($parts) >= 3) {
            $covered[] = $parts[0] . ' * ' . $parts[2];
        }

        return $held->intersect($covered)->isNotEmpty();
    }

    /**
     * Get the organization's authentication settings, with defaults applied.
     */
    public static function getCompanyAuthSettings(?string $companyUuid): array
    {
        $settings = Setting::lookupForCompany($companyUuid, 'auth', []);

        return [
            'allow_users_change_password' => Utils::castBoolean(data_get($settings, 'allow_users_change_password', true)),
        ];
    }

    /**
     * Whether the user may change their own password. Admins and users holding the
     * Administrator role always can. Everyone else can when the organization allows
     * users to change their own password, or when they hold the
     * `iam change-password` permission.
     */
    public static function canChangeOwnPassword(User $user): bool
    {
        if ($user->isAdmin() || $user->hasRole('Administrator')) {
            return true;
        }

        $settings = static::getCompanyAuthSettings(session('company', $user->company_uuid));
        if ($settings['allow_users_change_password']) {
            return true;
        }

        $permissions = Permission::findByNames(['iam change-password', 'iam *']);

        return $permissions->isNotEmpty() && $user->companyUser && $user->hasPermissions($permissions);
    }

    /**
     * Allow the user to set their first password without the current password, for
     * example right after accepting an invite. The allowance expires after the given
     * number of hours and is used up once the password is set.
     */
    public static function markPasswordSetupPending(User $user, int $expiresInHours = 24): void
    {
        Setting::configure('user.' . $user->uuid . '.password_setup_pending', [
            'expires_at' => now()->addHours($expiresInHours)->toIso8601String(),
        ]);
    }

    /**
     * Whether the user may still set their first password.
     */
    public static function isPasswordSetupPending(User $user): bool
    {
        $expiresAt = data_get(Setting::lookup('user.' . $user->uuid . '.password_setup_pending'), 'expires_at');

        return $expiresAt && now()->lt(Carbon::parse($expiresAt));
    }

    /**
     * Use up the user's allowance to set their first password.
     */
    public static function clearPasswordSetupPending(User $user): void
    {
        Setting::where('key', 'user.' . $user->uuid . '.password_setup_pending')->delete();

        // A one-time password a system admin issued has now been replaced.
        if ($user->getMeta(AdminUsers::META_PASSWORD_CHANGE_REQUIRED)) {
            $meta = $user->getAllMeta();
            unset($meta[AdminUsers::META_PASSWORD_CHANGE_REQUIRED]);
            $user->forceFill(['meta' => $meta])->saveQuietly();
        }
    }

    /**
     * Record a sign-in in the activity log (`auth` / `signed_in`), for Admin → Users → Activity.
     * Never fails the sign-in.
     */
    public static function logSignIn(User $user, ?Request $request = null, string $method = 'password'): void
    {
        try {
            activity('auth')
                ->causedBy($user)
                ->performedOn($user)
                ->withProperties(['method' => $method, 'ip' => $request?->ip(), 'user_agent' => $request ? Str::limit((string) $request->userAgent(), 255, '') : null])
                ->event('signed_in')
                ->log('Signed in');
        } catch (\Throwable $e) {
            // the activity log is optional here
        }
    }

    /**
     * Set session variables for user.
     *
     * @param User|ApiCredential|null $user
     */
    public static function setSession($user = null, $login = false): bool
    {
        if ($user === null) {
            return false;
        }

        if ($user instanceof ApiCredential) {
            $apiCredential = $user;

            // An API credential carries no identity of its own — it acts as the user that
            // created it. When that user no longer resolves (hard or soft deleted) there is
            // no identity to run as, so authentication must fail closed.
            //
            // This previously fell through and returned true with `is_admin` simply never
            // set. Authorization degraded safely, but authentication did not: the key kept
            // working on every read endpoint and every ungated write, so off-boarding a
            // person did not revoke the keys they had created.
            $user = User::find($apiCredential->user_uuid);
            if (!$user instanceof User) {
                return false;
            }

            session([
                'company'  => $apiCredential->company_uuid,
                'user'     => $apiCredential->user_uuid,
                'is_admin' => $user->isAdmin(),
            ]);

            // track last usage of api credential
            $apiCredential->trackLastUsed();

            return true;
        }

        session(['company' => $user->company_uuid, 'user' => $user->uuid, 'is_admin' => $user->isAdmin(), 'is_customer' => $user->isType('customer'), 'is_driver' => $user->isType('driver')]);
        if ($login) {
            Authentication::login($user);
        }

        return true;
    }

    /**
     * Set session variables for api credentials being used.
     *
     * @return bool
     */
    public static function setApiKey(ApiCredential|PersonalAccessToken $apiCredential)
    {
        // If sanctum token indicate in session
        if ($apiCredential instanceof PersonalAccessToken) {
            session([
                'is_sanctum_token' => true,
                'api_credential'   => $apiCredential->id,
                'api_key'          => $apiCredential->token,
                'api_key_version'  => (string) $apiCredential->created_at,
                'api_secret'       => $apiCredential->token,
                'api_environment'  => 'live',
                'api_test_mode'    => false,
            ]);

            return true;
        }

        session([
            'api_credential'  => $apiCredential->uuid,
            'api_key'         => $apiCredential->key,
            'api_key_version' => (string) $apiCredential->created_at,
            'api_secret'      => $apiCredential->secret,
            'api_environment' => $apiCredential->test_mode ? 'test' : 'live',
            'api_test_mode'   => $apiCredential->test_mode,
        ]);

        return true;
    }

    /** Where the personal access token a public API request was signed with is kept on the request. */
    public const PERSONAL_ACCESS_TOKEN_ATTRIBUTE = 'fleetbase.personal_access_token';

    /**
     * Record whether a public API request is signed with a person's own token (a driver's
     * or customer's Sanctum token) rather than an organization's API key, or clear it.
     *
     * Kept on the request, which lives exactly as long as the request does, and mirrored in
     * the session as `is_sanctum_token` for code that reads the session. The session flag
     * alone was not reliable: when the person's organization has an API credential the
     * session takes that credential, and `is_sanctum_token` was never set.
     */
    public static function markPersonalAccessToken(?Request $request, ?PersonalAccessToken $token): void
    {
        if ($request instanceof Request) {
            if ($token) {
                $request->attributes->set(static::PERSONAL_ACCESS_TOKEN_ATTRIBUTE, $token);
            } else {
                $request->attributes->remove(static::PERSONAL_ACCESS_TOKEN_ATTRIBUTE);
            }
        }

        try {
            if ($token) {
                session(['is_sanctum_token' => true, 'personal_access_token' => $token->getKey()]);
            } else {
                session()->forget(['is_sanctum_token', 'personal_access_token']);
            }
        } catch (\Throwable $e) {
            // No session on this request; the request attribute is what is read.
        }
    }

    /**
     * The personal access token this public API request is signed with, or null when it is
     * signed with an organization's API key (or not authenticated on the public API at all).
     */
    public static function personalAccessToken(?Request $request = null): ?PersonalAccessToken
    {
        $request = $request ?? request();
        $token   = $request instanceof Request ? $request->attributes->get(static::PERSONAL_ACCESS_TOKEN_ATTRIBUTE) : null;

        return $token instanceof PersonalAccessToken ? $token : null;
    }

    /** Whether this public API request is signed with a person's own token rather than an organization's API key. */
    public static function isPersonalAccessTokenRequest(?Request $request = null): bool
    {
        return static::personalAccessToken($request) !== null;
    }

    /**
     * Get the current api key.
     */
    public static function getApiKey(): ?ApiCredential
    {
        if (!session('api_credential')) {
            return null;
        }

        return ApiCredential::where('uuid', session('api_credential'))->first();
    }

    /**
     * Checks the request header for sandbox headers if to set and switch to the sandbox database,
     * or uses the `ApiCredential` provided to set sandbox session.
     *
     * @param Request       $request
     * @param ApiCredential $apiCredential
     *
     * @return bool
     */
    public static function setSandboxSession($request, $apiCredential = null)
    {
        $isSandbox       = $request->header('Access-Console-Sandbox') ?? Utils::get($apiCredential, 'test_mode', false);
        $apiCredentialId = $request->header('Access-Console-Sandbox-Key') ?? Utils::get($apiCredential, 'uuid', false);
        $sandboxSession  = [];

        // if is sandbox environment switch to the sandbox database
        if ($isSandbox) {
            config([
                // Switch the default Laravel connection so models without an
                // explicit $connection declaration use the sandbox database.
                'database.default'      => 'sandbox',
                // Also update the Fleetbase-specific connection key so that
                // the base Model constructor (which reads this config value)
                // resolves to the sandbox connection rather than production.
                'fleetbase.connection.db' => 'sandbox',
            ]);
            $sandboxSession['is_sandbox'] = (bool) $isSandbox;

            if ($apiCredentialId) {
                $sandboxSession['sandbox_api_credential'] = $apiCredentialId;
            }
        }

        session($sandboxSession);

        return true;
    }

    /**
     * Retrieves a company entity based on session or request parameters.
     *
     * This method first attempts to fetch the company information from the session. If it is not available,
     * it looks for the company identifier either as 'company' or 'company_uuid' in the request parameters.
     * The function supports dynamic selection of fields specified by the $select parameter, which can be
     * a string or an array of field names.
     *
     * @param string|array $select the fields to select from the company model, defaults to all (*)
     *
     * @return Company|null returns the Company object if found, or null if no company is identified
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException throws exception if no model is found
     */
    public static function getCompany(string|array $select = '*'): ?Company
    {
        $company = null;

        if (session()->has('company')) {
            $company = Company::select($select)->where('uuid', session('company'))->first();
        }

        if (!$company) {
            $companyId = request()->input('company') ?? request()->input('company_uuid');
            if ($companyId) {
                $company = Company::select($select)->where(function ($query) use ($companyId) {
                    $query->where('uuid', $companyId);
                    $query->orWhere('public_id', $companyId);
                })->first();
            }
        }

        return $company;
    }

    /**
     * Fetches a company entity based on the provided HTTP request.
     *
     * This method looks for a company identifier in the request using 'company' or 'company_uuid' keys.
     * It then retrieves a company from the database where the company's UUID or public ID matches the given identifier.
     * The method assumes the request object has a method `or` that fetches the values for specified keys.
     *
     * @param Request $request the HTTP request object containing potential company identifiers
     *
     * @return Company returns the Company object if found based on the identifiers
     *
     * @throws \Illuminate\Database\Eloquent\ModelNotFoundException throws exception if no model is found
     */
    public static function getCompanyFromRequest(Request $request): Company
    {
        $company   = null;
        $companyId = $request->or(['company', 'company_uuid']);
        if ($companyId) {
            $company = Company::where(function ($query) use ($companyId) {
                $query->where('uuid', $companyId);
                $query->orWhere('public_id', $companyId);
            })->first();
        }

        return $company;
    }

    /**
     * Retrieve the currently authenticated user by checking multiple sources.
     *
     * This method extends the base Laravel Auth functionality to ensure robust user retrieval.
     * It attempts to fetch the user in the following order:
     * 1. Directly from the extended Auth class's user retrieval method.
     * 2. From the session, if the user's UUID is stored there.
     * 3. Returns null if no user can be authenticated through previous methods.
     *
     * @return User|null returns an instance of the User model if authenticated, or null if no user is authenticated
     */
    public static function getUserFromSession(?Request $request = null): ?User
    {
        // If request passed try to resolve directly from the request
        if ($request) {
            $user = $request->user();
            if ($user instanceof User) {
                return $user;
            }
        }

        // Attempt to retrieve the user using the extended Auth class method
        $user = auth()->user();
        if ($user instanceof User) {
            return $user;
        }

        // Check if the UUID is stored in the session and fetch the user from the database
        if (session()->has('user')) {
            return User::where('uuid', session('user'))->first();
        }

        // Return null if no user could be authenticated
        return null;
    }

    /**
     * Verifies a password against a hash.
     */
    public static function checkPassword(string $password, string $hashedPassword): bool
    {
        return Hash::check($password, $hashedPassword);
    }

    /**
     * Checks if password is invalid.
     */
    public static function isInvalidPassword(string $password, string $hashedPassword): bool
    {
        return !static::checkPassword($password, $hashedPassword);
    }

    /**
     * Retrieves the associated company session for the given user.
     *
     * This method attempts to fetch a company based on the UUID stored in the user's company_uuid property.
     * If no company is found or the UUID is invalid, it falls back to the user's first associated company.
     *
     * @param User $user the user for whom to retrieve the company session
     *
     * @return Company|null the Company object if found, or null if not
     */
    public static function getCompanySessionForUser(User $user): ?Company
    {
        if (Str::isUuid($user->company_uuid)) {
            $company = Company::where('uuid', $user->company_uuid)->first();
            if ($company) {
                return $company;
            }
        }

        // fallback to get user's first company
        $userCompany = CompanyUser::where('user_uuid', $user->uuid)->first();
        if ($userCompany) {
            $company = Company::where('uuid', $userCompany->company_uuid)->first();
            if ($company) {
                return $company;
            }
        }

        return null;
    }

    /**
     * Resolves the required permissions from the given request.
     *
     * This method resolves the controller, action, and resource from the request,
     * and then constructs the permission names based on the service, action, and
     * resource. It then uses the Permission model to find the permissions that
     * match the constructed names.
     *
     * @param Request $request The HTTP request
     *
     * @return Collection A collection of permission models
     */
    public static function resolvePermissionsFromRequest(Request $request): Collection
    {
        // The guard and the query pipeline (directives) both ask; resolve once per request.
        // Request attributes live and die with the request, so nothing crosses requests
        // on an Octane worker.
        $memoKey = 'fleetbase.required_permissions';
        if ($request->attributes->has($memoKey)) {
            return $request->attributes->get($memoKey);
        }

        $permissions = static::resolvePermissionsFromRequestUncached($request);
        $request->attributes->set($memoKey, $permissions);

        return $permissions;
    }

    /**
     * Resolve the permissions a request requires, without the per-request memo.
     */
    protected static function resolvePermissionsFromRequestUncached(Request $request): Collection
    {
        // If method has skip authorization check
        if (ControllerResolver::methodHasAttribute($request, SkipAuthorizationCheck::class)) {
            return collect();
        }

        $controller       = $request->getController();
        if (!method_exists($controller, 'getResourceSingularName')) {
            return collect();
        }

        $service    = $controller->getService();
        $resource   = static::getPermissionResourceFromController($controller);
        $action     = ActionMapper::resolve($request, $resource);

        // If the resource is not guarded at all
        if (!static::isResourceGuarded($resource)) {
            return collect();
        }

        $permissionName                = implode(' ', [$service, $action, $resource]);
        $permissionWildcardName        = implode(' ', [$service, '*', $resource]);
        $permissionWildcardServiceName = implode(' ', [$service, '*']);

        return Permission::findByNames([$permissionName, $permissionWildcardName, $permissionWildcardServiceName]);
    }

    /**
     * Retrieves a collection of directives associated with the permissions extracted from the given request.
     *
     * This method first resolves the user from the session and then extracts the permissions from the request.
     * It then queries the `Directive` model to retrieve all directives that correspond to those permissions,
     * loading the related `subject` (either a `Policy` or `Role`). After retrieving the directives, it filters
     * them based on whether the user has the associated policy or role assigned. The resulting collection
     * contains only the directives applicable to the current user.
     *
     * @param Request $request the HTTP request instance from which to resolve permissions
     *
     * @return Collection a collection of `Directive` models that are associated with the resolved permissions and applicable to the current user
     */
    public static function getDirectivesFromRequest(Request $request): Collection
    {
        $user = static::getUserFromSession();

        // Asked by the list cache and again by the query it may run; resolve once per
        // request and user (request attributes never outlive the request)
        $memoKey = 'fleetbase.directives.' . ($user?->uuid ?? 'guest');
        if ($request->attributes->has($memoKey)) {
            return $request->attributes->get($memoKey);
        }

        $permissions = static::resolvePermissionsFromRequest($request);
        if ($permissions->isEmpty()) {
            $request->attributes->set($memoKey, collect());

            return collect();
        }

        $directives = PermissionIndex::directivesFor($permissions->pluck('id')->all())
            ->filter(
                function ($directive) use ($user) {
                    if ($directive->subject instanceof Policy) {
                        return $user->hasPolicyAssigned($directive->subject);
                    }

                    if ($directive->subject instanceof Role) {
                        return $user->hasRole($directive->subject);
                    }

                    return false;
                }
            );

        $request->attributes->set($memoKey, $directives);

        return $directives;
    }

    /**
     * Retrieves a collection of directives associated with the specified permissions.
     *
     * This method resolves the user from the session and looks up the specified permissions by name.
     * It then queries the `Directive` model to retrieve all directives that correspond to those permissions,
     * loading the related `subject` (either a `Policy` or `Role`). After retrieving the directives, it filters
     * them based on whether the user has the associated policy or role assigned. The resulting collection
     * contains only the directives that are applicable to the current user.
     *
     * @param array $names an array of permission names to look up and retrieve directives for
     *
     * @return Collection a collection of `Directive` models that are associated with the specified permissions and applicable to the current user
     */
    public static function getDirectivesForPermissions(array $names = []): Collection
    {
        $user        = static::getUserFromSession();
        $permissions = Permission::findByNames($names);
        $directives  = PermissionIndex::directivesFor($permissions->pluck('id')->all())
            ->filter(
                function ($directive) use ($user) {
                    if ($directive->subject instanceof Policy) {
                        return $user->hasPolicyAssigned($directive->subject);
                    }

                    if ($directive->subject instanceof Role) {
                        return $user->hasRole($directive->subject);
                    }

                    return false;
                }
            );

        return $directives;
    }

    /**
     * Applies directives to a query builder instance based on the permissions extracted from the request.
     *
     * This method retrieves directives associated with the current request and applies each directive
     * to the given query builder instance. If a request is not explicitly provided, the current request
     * is used by default. The method is typically used to enforce permissions and constraints dynamically
     * on a query based on the user's context or permissions.
     *
     * @param \Illuminate\Database\Eloquent\Builder $builder the query builder instance to which the directives will be applied
     * @param Request|null                          $request An optional HTTP request instance. If not provided, the current request is used.
     *
     * @return \Illuminate\Database\Eloquent\Builder the query builder with the applied directives
     */
    public static function applyDirectivesToQuery($builder, ?Request $request = null)
    {
        $request    = $request instanceof Request ? $request : request();
        $directives = static::getDirectivesFromRequest($request);
        foreach ($directives as $directive) {
            $directive->apply($builder);
        }

        return $builder;
    }

    /**
     * Generates the required permission name based on the provided request.
     *
     * This method extracts the controller from the request, converts the associated resource name
     * to a singular, kebab-case format, and then determines the appropriate action using the
     * ActionMapper. The resulting permission name is constructed by combining the action and resource.
     *
     * @param Request $request the HTTP request object containing route and controller information
     *
     * @return string the generated permission name in the format '{action} {resource}'
     */
    public static function getRequiredPermissionNameFromRequest(Request $request): string
    {
        $controller = $request->getController();
        $resource   = static::getPermissionResourceFromController($controller);
        $action     = ActionMapper::resolve($request, $resource);

        return implode(' ', [$action, $resource]);
    }

    /**
     * Resolves the permission resource name for a resource controller.
     */
    public static function getPermissionResourceFromController($controller): string
    {
        if (method_exists($controller, 'getPermissionResourceName')) {
            return $controller->getPermissionResourceName();
        }

        return str_replace('_', '-', $controller->getResourceSingularName());
    }

    /**
     * Checks if a resource is guarded by any permissions.
     *
     * This method searches for any permissions in the database that end with the given resource name.
     * The resource is expected to be at the end of the permission name following the format
     * '{service} {ability} {resource}'. If a matching permission exists, the method returns true.
     *
     * @param string $resource the resource name to check for in the permissions
     *
     * @return bool true if the resource is guarded by any permissions, false otherwise
     */
    public static function isResourceGuarded(string $resource): bool
    {
        return PermissionIndex::isResourceGuarded($resource);
    }

    /**
     * Determines if the current user has the specified permission.
     *
     * This method checks whether the current user session has the required permission by evaluating
     * the exact permission name, a wildcard action for the specified resource, or a wildcard service
     * permission. The method returns true if the user has any of the evaluated permissions.
     *
     * @param string $permission the permission string in the format '{service} {action} {resource}'
     *
     * @return bool true if the user has the specified permission, false otherwise
     */
    public static function can(string $permission): bool
    {
        [$service, $action, $resource] = explode(' ', $permission);
        $permissionName                = implode(' ', [$service, $action, $resource]);
        $permissionWildcardName        = implode(' ', [$service, '*', $resource]);
        $permissionWildcardServiceName = implode(' ', [$service, '*']);
        $permissionRecords             = Permission::findByNames([$permissionName, $permissionWildcardName, $permissionWildcardServiceName]);
        $user                          = static::getUserFromSession();

        return $permissionRecords->contains(function ($permissionRecord) use ($user) {
            return $user->hasPermissionTo($permissionRecord);
        });
    }

    /**
     * Determines if the current user lacks the specified permission, treating platform
     * administrators (and a missing session user) the way AuthorizationGuard does.
     *
     * For explicit checks in controllers that the guard cannot resolve on its own.
     *
     * @param string $permission the permission string in the format '{service} {action} {resource}'
     */
    public static function cannotUnlessAdmin(string $permission): bool
    {
        $user = static::getUserFromSession();
        if (!$user) {
            return true;
        }

        if ($user->isAdmin()) {
            return false;
        }

        return static::cannot($permission);
    }

    /**
     * Determines if the current user lacks the specified permission.
     *
     * This method is a negation of the `can` method. It returns true if the user does not have the
     * specified permission and false if the user does have it.
     *
     * @param string $permission the permission string in the format '{service} {action} {resource}'
     *
     * @return bool true if the user does not have the specified permission, false otherwise
     */
    public static function cannot(string $permission): bool
    {
        return !static::can($permission);
    }

    /**
     * Get the timezone for the current user or their company, falling back to application default.
     *
     * Determines the timezone in the following order:
     *   1. The authenticated user's timezone (if set).
     *   2. The user's company's timezone (if set).
     *   3. The application default timezone (config('app.timezone') or 'Asia/Singapore').
     *
     * @param Request|null $request optional request instance for session lookup
     */
    public static function getUserTimezone(?Request $request = null): string
    {
        // Try user-specific timezone
        $user = static::getUserFromSession($request);
        if ($user && !empty($user->timezone)) {
            return $user->timezone;
        }

        // Try company-specific timezone
        $company = $user ? static::getCompanySessionForUser($user) : null;
        if ($company && !empty($company->timezone)) {
            return $company->timezone;
        }

        // Fallback to application default
        return config('app.timezone', 'Asia/Singapore');
    }
}
