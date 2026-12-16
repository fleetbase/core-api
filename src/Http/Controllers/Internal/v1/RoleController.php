<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Exceptions\FleetbaseRequestValidationException;
use Fleetbase\Http\Controllers\FleetbaseController;
use Fleetbase\Models\Permission;
use Fleetbase\Models\Policy;
use Fleetbase\Support\Auth;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class RoleController extends FleetbaseController
{
    /**
     * The resource to query.
     *
     * @var string
     */
    public $resource = 'role';

    /**
     * The service which this controller belongs to.
     *
     * @var string
     */
    public $service = 'iam';

    /**
     * Creates a record by an identifier with request payload.
     *
     * @return \Illuminate\Http\Response
     */
    public function createRecord(Request $request)
    {
        // Disable ability to create any Administrator role
        $roleName = strtolower($request->input('role.name', ''));
        if ($roleName === 'administrator' || Str::startsWith($roleName, 'admin')) {
            return response()->error('Creating a role with name "Administrator" or a role name that starts with "Admin" is prohibited, as the name is system reserved.');
        }

        // The caller may only put permissions and policies they hold themselves into a role
        if ($denied = $this->denyGrantEscalation($request)) {
            return $denied;
        }

        try {
            $record = $this->model->createRecordFromRequest($request, null, function ($request, &$role) {
                // Sync Permissions
                if ($request->isArray('role.permissions')) {
                    $permissions = Permission::whereIn('id', $request->inputArray('role.permissions'))->get();
                    $role->syncPermissions($permissions);
                }

                // Sync Policies
                if ($request->isArray('role.policies')) {
                    $policies = $this->getAssignablePolicies($request->inputArray('role.policies'));
                    $role->syncPolicies($policies);
                }
            });

            return ['role' => new $this->resource($record)];
        } catch (FleetbaseRequestValidationException $e) {
            return response()->error($e->getErrors());
        } catch (\Illuminate\Database\QueryException $e) {
            return response()->error($e->getMessage());
        } catch (\Exception $e) {
            return response()->error($e->getMessage());
        }
    }

    /**
     * Updates a record by an identifier with request payload.
     *
     * @return \Illuminate\Http\Response
     */
    public function updateRecord(Request $request, string $id)
    {
        try {
            $record = $this->model->updateRecordFromRequest($request, $id, function ($request, &$role) {
                // Checked before anything on the role changes; a refusal is returned as is
                if ($denied = $this->denyGrantEscalation($request, $role)) {
                    return $denied;
                }

                // Sync Permissions
                if ($request->isArray('role.permissions')) {
                    $permissions = Permission::whereIn('id', $request->inputArray('role.permissions'))->get();
                    $role->syncPermissions($permissions);
                }

                // Sync Policies
                if ($request->isArray('role.policies')) {
                    $policies = $this->getAssignablePolicies($request->inputArray('role.policies'));
                    $role->syncPolicies($policies);
                }
            });

            if ($record instanceof \Illuminate\Http\JsonResponse) {
                return $record;
            }

            return ['role' => new $this->resource($record)];
        } catch (FleetbaseRequestValidationException $e) {
            return response()->error($e->getErrors());
        } catch (\Illuminate\Database\QueryException $e) {
            return response()->error($e->getMessage());
        } catch (\Exception $e) {
            return response()->error($e->getMessage());
        }
    }

    /**
     * Refuse a request that puts permissions or policies the caller does not hold into a
     * role ({@see Auth::grantRefusal()}). Only what is being added counts.
     */
    protected function denyGrantEscalation(Request $request, $role = null): ?\Illuminate\Http\JsonResponse
    {
        $permissions = $request->isArray('role.permissions') ? Permission::whereIn('id', $request->inputArray('role.permissions'))->get() : collect();
        $policies    = $request->isArray('role.policies') ? $this->getAssignablePolicies($request->inputArray('role.policies')) : collect();

        if ($role) {
            $permissions = $permissions->whereNotIn('id', collect($role->permissions)->pluck('id'));
            $policies    = $policies->whereNotIn('id', collect($role->policies)->pluck('id'));
        }

        $refusal = Auth::grantRefusal(Auth::getUserFromSession($request), $permissions, $policies);

        return $refusal ? response()->error($refusal, 403) : null;
    }

    /**
     * Resolve policies that can be assigned by the active company.
     */
    protected function getAssignablePolicies(array $ids)
    {
        return Policy::whereIn('id', $ids)
            ->where(function (Builder $query) {
                $query->where('company_uuid', session('company'))
                    ->orWhereNull('company_uuid');
            })
            ->get();
    }
}
