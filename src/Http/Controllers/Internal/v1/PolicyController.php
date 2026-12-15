<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Exceptions\FleetbaseRequestValidationException;
use Fleetbase\Http\Controllers\FleetbaseController;
use Fleetbase\Models\Permission;
use Fleetbase\Models\Policy;
use Fleetbase\Support\Auth;
use Illuminate\Http\Request;

class PolicyController extends FleetbaseController
{
    /**
     * The resource to query.
     *
     * @var string
     */
    public $resource = 'policy';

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
        // The caller may only put permissions they hold themselves into a policy
        if ($denied = $this->denyGrantEscalation($request)) {
            return $denied;
        }

        try {
            $record = $this->model->createRecordFromRequest($request, null, function ($request, &$policy) {
                if ($request->isArray('policy.permissions')) {
                    $permissions = Permission::whereIn('id', $request->inputArray('policy.permissions'))->get();
                    $policy->syncPermissions($permissions);
                }
            });

            return ['policy' => new $this->resource($record)];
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
            $record = $this->model->updateRecordFromRequest($request, $id, function ($request, &$policy) {
                // Checked before anything on the policy changes; a refusal is returned as is
                if ($denied = $this->denyGrantEscalation($request, $policy)) {
                    return $denied;
                }

                if ($request->isArray('policy.permissions')) {
                    $permissions = Permission::whereIn('id', $request->inputArray('policy.permissions'))->get();
                    $policy->syncPermissions($permissions);
                }
            });

            if ($record instanceof \Illuminate\Http\JsonResponse) {
                return $record;
            }

            return ['policy' => new $this->resource($record)];
        } catch (FleetbaseRequestValidationException $e) {
            return response()->error($e->getErrors());
        } catch (\Illuminate\Database\QueryException $e) {
            return response()->error($e->getMessage());
        } catch (\Exception $e) {
            return response()->error($e->getMessage());
        }
    }

    /**
     * Refuse a request that puts permissions the caller does not hold into a policy
     * ({@see Auth::grantRefusal()}). Only what is being added counts.
     */
    protected function denyGrantEscalation(Request $request, $policy = null): ?\Illuminate\Http\JsonResponse
    {
        if (!$request->isArray('policy.permissions')) {
            return null;
        }

        $permissions = Permission::whereIn('id', $request->inputArray('policy.permissions'))->get();
        if ($policy) {
            $permissions = $permissions->whereNotIn('id', collect($policy->permissions)->pluck('id'));
        }

        $refusal = Auth::grantRefusal(Auth::getUserFromSession($request), $permissions);

        return $refusal ? response()->error($refusal, 403) : null;
    }

    /**
     * Deletes a policy record.
     *
     * @return \Illuminate\Http\Response
     */
    public function deleteRecord($id, Request $request)
    {
        $id     = $request->segment(4);
        $policy = Policy::where('id', $id)
            ->where('company_uuid', session('company'))
            ->first();

        if (!$policy) {
            return response()->error('Unable to find policy for deletion.');
        }

        $policy->delete();

        return response()->json(['status' => 'OK', 'message' => 'Policy deleted.']);
    }
}
