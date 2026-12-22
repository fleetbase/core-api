<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\DockRoleDefault;
use Fleetbase\Models\Permission;
use Fleetbase\Models\Role;
use Fleetbase\Support\Auth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * The console dock's defaults per role (canvas shell, decision 8), for the signed-in
 * organization. Anyone signed in reads them, since everyone's dock starts from their role's
 * defaults; only administrators, or users who may update roles (`iam update role`), change them.
 * `{role}` is a role id: one of the organization's roles, or a role Fleetbase manages.
 *
 *   GET    dock-defaults         {dock_role_defaults: {[role id]: {order, locked, updated_at}}}
 *   GET    dock-defaults/{role}  {dock_role_default: {role_id, order, locked, updated_at}}
 *   PUT    dock-defaults/{role}  {order: [...ids], locked?: [...ids]}: replaces that role's defaults only
 *   DELETE dock-defaults/{role}  {status}: the role goes back to the built-in order
 *
 * Errors are `{errors: [...]}` with 401 (no session), 403 (may not change), 404 (unknown role)
 * or 422 (invalid).
 */
class DockRoleDefaultController extends Controller
{
    public const PERMISSION = 'iam update role';

    /**
     * Item ids one list holds.
     */
    public const MAX_ITEMS = 100;

    public function index(Request $request): JsonResponse
    {
        if (!$company = $this->company($request)) {
            return $this->unauthenticated();
        }

        $defaults = DockRoleDefault::where('company_uuid', $company)->orderBy('id')->get()
            ->mapWithKeys(fn (DockRoleDefault $entry) => [$entry->role_uuid => $entry->toDockArray()])
            ->all();

        // An object even when empty: the client reads it as a map of role ids.
        return response()->json(['dock_role_defaults' => (object) $defaults]);
    }

    public function show(string $role, Request $request): JsonResponse
    {
        if (!$company = $this->company($request)) {
            return $this->unauthenticated();
        }

        if (!$this->roleExists($role, $company)) {
            return $this->unknownRole();
        }

        $entry = DockRoleDefault::where('company_uuid', $company)->where('role_uuid', $role)->first();

        return response()->json(['dock_role_default' => $this->present($role, $entry)]);
    }

    public function update(string $role, Request $request): JsonResponse
    {
        if (!$company = $this->company($request)) {
            return $this->unauthenticated();
        }

        if (!$this->canManage($request)) {
            return $this->forbidden();
        }

        if (!$this->roleExists($role, $company)) {
            return $this->unknownRole();
        }

        $validator = Validator::make($request->all(), [
            'order'    => 'present|array|max:' . static::MAX_ITEMS,
            'order.*'  => 'string|max:128',
            'locked'   => 'sometimes|nullable|array|max:' . static::MAX_ITEMS,
            'locked.*' => 'string|max:128',
        ]);
        if ($validator->fails()) {
            return response()->error($validator->errors()->all(), 422);
        }

        $entry = DockRoleDefault::updateOrCreate(
            ['company_uuid' => $company, 'role_uuid' => $role],
            [
                'order'           => array_values(array_unique($request->input('order', []))),
                'locked'          => array_values(array_unique($request->input('locked') ?? [])),
                'updated_by_uuid' => $request->session()->get('user'),
            ]
        );

        return response()->json(['dock_role_default' => $this->present($role, $entry)]);
    }

    public function destroy(string $role, Request $request): JsonResponse
    {
        if (!$company = $this->company($request)) {
            return $this->unauthenticated();
        }

        if (!$this->canManage($request)) {
            return $this->forbidden();
        }

        DockRoleDefault::where('company_uuid', $company)->where('role_uuid', $role)->delete();

        return response()->json(['status' => 'ok']);
    }

    /**
     * @return array<string, mixed>
     */
    protected function present(string $role, ?DockRoleDefault $entry): array
    {
        return ['role_id' => $role, ...($entry?->toDockArray() ?? ['order' => [], 'locked' => [], 'updated_at' => null])];
    }

    /**
     * Administrators always may; anyone else needs `iam update role`, or a wildcard over it,
     * the way AuthorizationGuard reads them.
     */
    protected function canManage(Request $request): bool
    {
        $user = Auth::getUserFromSession($request);
        if (!$user) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        $permissions = Permission::findByNames([static::PERMISSION, 'iam * role', 'iam *']);

        return $permissions->isNotEmpty() && !$user->doesntHavePermissions($permissions);
    }

    /**
     * One of the organization's roles, or one Fleetbase manages for every organization.
     */
    protected function roleExists(string $role, string $company): bool
    {
        return Role::where('id', $role)
            ->where(fn ($query) => $query->whereNull('company_uuid')->orWhere('company_uuid', $company))
            ->exists();
    }

    protected function company(Request $request): ?string
    {
        $company = $request->hasSession() ? $request->session()->get('company') : null;

        return is_string($company) && $company !== '' && $this->signedIn($request) ? $company : null;
    }

    protected function signedIn(Request $request): bool
    {
        $user = $request->session()->get('user');

        return is_string($user) && $user !== '';
    }

    protected function unauthenticated(): JsonResponse
    {
        return response()->error('Sign in to use dock defaults.', 401);
    }

    protected function forbidden(): JsonResponse
    {
        return response()->error('You do not have permission to change role dock defaults.', 403);
    }

    protected function unknownRole(): JsonResponse
    {
        return response()->error('Role not found.', 404);
    }
}
