<?php

namespace Fleetbase\Http\Controllers\Internal\v1;

use Fleetbase\Http\Controllers\Controller;
use Fleetbase\Models\UserWorkspace;
use Fleetbase\Models\UserWorkspaceTab;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * The console's workspace tabs (canvas shell, phase 4). Every call works on the signed-in
 * user's workspaces in the signed-in organization only; `{id}` is a workspace's uuid or
 * public id, and anyone else's is not found.
 *
 *   GET    workspaces                {workspaces: [...]}, creating the default workspace on first use
 *   GET    workspaces/{id}           {workspace}
 *   POST   workspaces                {name, sort?, meta?, is_default?, is_active?, tabs?}
 *   PATCH  workspaces/{id}           {name?, sort?, meta?, is_default?}
 *   DELETE workspaces/{id}           {status, workspaces}; the last workspace cannot be deleted
 *   PUT    workspaces/{id}/tabs      {tabs: [...]}, the whole ordered list (at most 12)
 *   PATCH  workspaces/{id}/activate  {tab?}: make it the active workspace (and that tab its active tab)
 *
 * Errors are `{errors: [...]}` with 401 (no session), 404 (not yours) or 422 (invalid).
 */
class WorkspaceController extends Controller
{
    /**
     * Tabs one workspace holds; the taskbar has room for this many.
     */
    public const MAX_TABS = 12;

    /**
     * Workspaces one user keeps in one organization.
     */
    public const MAX_WORKSPACES = 24;

    /**
     * Largest tab, JSON-encoded, in bytes (most of it is the parked panel stack).
     */
    public const MAX_TAB_BYTES = 65536;

    public const DEFAULT_NAME = 'Workspace';

    public function index(Request $request): JsonResponse
    {
        if (!$owner = $this->owner($request)) {
            return $this->unauthenticated();
        }

        $workspaces = $this->normalize(...$owner);

        return response()->json(['workspaces' => $this->present($workspaces)]);
    }

    public function show(string $id, Request $request): JsonResponse
    {
        if (!$owner = $this->owner($request)) {
            return $this->unauthenticated();
        }

        $workspace = $this->find($id, ...$owner);
        if (!$workspace) {
            return $this->notFound();
        }

        return response()->json(['workspace' => $workspace->toClientArray()]);
    }

    public function store(Request $request): JsonResponse
    {
        if (!$owner = $this->owner($request)) {
            return $this->unauthenticated();
        }

        [$userUuid, $companyUuid] = $owner;

        $errors = $this->invalid($request->all(), [
            'name'       => 'required|string|max:64',
            'sort'       => 'sometimes|integer|min:0|max:65535',
            'meta'       => 'sometimes|nullable|array',
            'is_default' => 'sometimes|boolean',
            'is_active'  => 'sometimes|boolean',
            ...$this->tabRules('sometimes'),
        ]);
        if ($errors) {
            return $errors;
        }

        $existing = UserWorkspace::ownedBy($userUuid, $companyUuid)->get();
        if ($existing->count() >= static::MAX_WORKSPACES) {
            return response()->error('You can keep at most ' . static::MAX_WORKSPACES . ' workspaces.', 422);
        }

        $workspace = (new UserWorkspace())->getConnection()->transaction(function () use ($request, $userUuid, $companyUuid, $existing) {
            // The first workspace is the default and the active one, whatever was asked.
            $isDefault = $existing->isEmpty() || $request->boolean('is_default');
            $isActive  = $existing->isEmpty() || $request->boolean('is_active');

            if ($isDefault) {
                UserWorkspace::ownedBy($userUuid, $companyUuid)->update(['is_default' => false]);
            }
            if ($isActive) {
                UserWorkspace::ownedBy($userUuid, $companyUuid)->update(['is_active' => false]);
            }

            $workspace = UserWorkspace::create([
                'company_uuid'   => $companyUuid,
                'user_uuid'      => $userUuid,
                'name'           => trim($request->input('name')),
                'sort'           => $request->has('sort') ? (int) $request->input('sort') : (int) $existing->max('sort') + ($existing->isEmpty() ? 0 : 1),
                'meta'           => $request->input('meta'),
                'is_default'     => $isDefault,
                'is_active'      => $isActive,
                'last_active_at' => $isActive ? Carbon::now() : null,
            ]);

            if ($request->has('tabs')) {
                $this->syncTabs($workspace, $request->input('tabs', []));
            }

            return $workspace;
        });

        return response()->json(['workspace' => $workspace->refresh()->toClientArray()], 201);
    }

    public function update(string $id, Request $request): JsonResponse
    {
        if (!$owner = $this->owner($request)) {
            return $this->unauthenticated();
        }

        $workspace = $this->find($id, ...$owner);
        if (!$workspace) {
            return $this->notFound();
        }

        $errors = $this->invalid($request->all(), [
            'name'       => 'sometimes|required|string|max:64',
            'sort'       => 'sometimes|integer|min:0|max:65535',
            'meta'       => 'sometimes|nullable|array',
            'is_default' => 'sometimes|boolean',
        ]);
        if ($errors) {
            return $errors;
        }

        if ($request->has('is_default') && !$request->boolean('is_default') && $workspace->is_default) {
            return response()->error('Make another workspace the default instead.', 422);
        }

        $workspace->getConnection()->transaction(function () use ($request, $workspace, $owner) {
            if ($request->boolean('is_default') && !$workspace->is_default) {
                UserWorkspace::ownedBy(...$owner)->update(['is_default' => false]);
                $workspace->is_default = true;
            }

            if ($request->has('name')) {
                $workspace->name = trim($request->input('name'));
            }
            if ($request->has('sort')) {
                $workspace->sort = (int) $request->input('sort');
            }
            if ($request->has('meta')) {
                $workspace->meta = $request->input('meta');
            }

            $workspace->save();
        });

        return response()->json(['workspace' => $workspace->refresh()->toClientArray()]);
    }

    public function destroy(string $id, Request $request): JsonResponse
    {
        if (!$owner = $this->owner($request)) {
            return $this->unauthenticated();
        }

        $workspace = $this->find($id, ...$owner);
        if (!$workspace) {
            return $this->notFound();
        }

        if (UserWorkspace::ownedBy(...$owner)->count() <= 1) {
            return response()->error('You cannot delete your only workspace.', 422);
        }

        $workspace->getConnection()->transaction(function () use ($workspace) {
            UserWorkspaceTab::where('workspace_uuid', $workspace->uuid)->delete();
            $workspace->forceFill(['is_default' => false, 'is_active' => false])->save();
            $workspace->delete();
        });

        // The next workspace in line becomes the default and, if needed, the active one.
        $workspaces = $this->normalize(...$owner);

        return response()->json(['status' => 'ok', 'workspaces' => $this->present($workspaces)]);
    }

    public function replaceTabs(string $id, Request $request): JsonResponse
    {
        if (!$owner = $this->owner($request)) {
            return $this->unauthenticated();
        }

        $workspace = $this->find($id, ...$owner);
        if (!$workspace) {
            return $this->notFound();
        }

        $errors = $this->invalid($request->all(), $this->tabRules('present'));
        if ($errors) {
            return $errors;
        }

        $workspace->getConnection()->transaction(fn () => $this->syncTabs($workspace, $request->input('tabs', [])));

        return response()->json(['workspace' => $workspace->refresh()->toClientArray()]);
    }

    public function activate(string $id, Request $request): JsonResponse
    {
        if (!$owner = $this->owner($request)) {
            return $this->unauthenticated();
        }

        $workspace = $this->find($id, ...$owner);
        if (!$workspace) {
            return $this->notFound();
        }

        $errors = $this->invalid($request->all(), ['tab' => 'sometimes|nullable|string|max:64']);
        if ($errors) {
            return $errors;
        }

        $tab = null;
        if ($request->filled('tab')) {
            $tab = UserWorkspaceTab::where('workspace_uuid', $workspace->uuid)->where('uuid', strtolower($request->input('tab')))->first();
            if (!$tab) {
                return response()->error('That tab is not in this workspace.', 422);
            }
        }

        $workspace->getConnection()->transaction(function () use ($workspace, $owner, $tab) {
            $now = Carbon::now();

            UserWorkspace::ownedBy(...$owner)->where('uuid', '!=', $workspace->uuid)->update(['is_active' => false]);
            $workspace->forceFill(['is_active' => true, 'last_active_at' => $now])->save();
            $tab?->forceFill(['last_active_at' => $now])->save();
        });

        return response()->json(['workspace' => $workspace->refresh()->toClientArray()]);
    }

    /**
     * Replace a workspace's tabs with this ordered list. A tab whose `id` is already one of
     * this workspace's tabs keeps its row; any other tab gets a new row, under the client's
     * `id` when that is a uuid no other tab uses. Tabs left out are deleted.
     */
    /**
     * @param array<int, array<string, mixed>> $tabs
     */
    protected function syncTabs(UserWorkspace $workspace, array $tabs): UserWorkspace
    {
        $existing = UserWorkspaceTab::where('workspace_uuid', $workspace->uuid)->get()->keyBy('uuid');
        $proposed = collect($tabs)->pluck('id')->filter(fn ($id) => is_string($id) && Str::isUuid($id))->map(fn ($id) => strtolower($id));
        $taken    = UserWorkspaceTab::whereIn('uuid', $proposed->all())->where('workspace_uuid', '!=', $workspace->uuid)->pluck('uuid')->all();
        $kept     = [];

        foreach (array_values($tabs) as $index => $input) {
            $id         = is_string($input['id'] ?? null) && Str::isUuid($input['id']) ? strtolower($input['id']) : null;
            $attributes = [
                'url'    => $input['url'],
                'route'  => $input['route'] ?? null,
                'models' => isset($input['models']) ? array_values($input['models']) : null,
                'query'  => $input['query'] ?? null,
                'title'  => $input['title'] ?? null,
                'module' => $input['module'] ?? null,
                'color'  => $input['color'] ?? null,
                'pinned' => (bool) ($input['pinned'] ?? false),
                'parked' => $input['parked'] ?? null,
                'scroll' => $input['scroll'] ?? null,
                'sort'   => $index,
            ];
            if (array_key_exists('last_active_at', $input)) {
                $attributes['last_active_at'] = $input['last_active_at'] ? Carbon::parse($input['last_active_at']) : null;
            }

            if ($id && $existing->has($id) && !isset($kept[$id])) {
                $existing->get($id)->fill($attributes)->save();
                $kept[$id] = true;
                continue;
            }

            $usable = $id && !isset($kept[$id]) && !$existing->has($id) && !in_array($id, $taken, true);
            $tab    = UserWorkspaceTab::create([
                ...$attributes,
                'uuid'           => $usable ? $id : null,
                'workspace_uuid' => $workspace->uuid,
            ]);
            $kept[$tab->uuid] = true;
        }

        UserWorkspaceTab::where('workspace_uuid', $workspace->uuid)->whereNotIn('uuid', array_keys($kept) ?: [''])->delete();
        $workspace->touch();

        return $workspace;
    }

    /**
     * The user's workspaces, made whole: a default workspace when there are none, exactly one
     * default and exactly one active.
     */
    protected function normalize(string $userUuid, string $companyUuid): Collection
    {
        $workspaces = UserWorkspace::ownedBy($userUuid, $companyUuid)->inSwitcherOrder()->with('tabs')->get();

        if ($workspaces->isEmpty()) {
            UserWorkspace::create([
                'company_uuid'   => $companyUuid,
                'user_uuid'      => $userUuid,
                'name'           => static::DEFAULT_NAME,
                'is_default'     => true,
                'is_active'      => true,
                'sort'           => 0,
                'last_active_at' => Carbon::now(),
            ]);

            return UserWorkspace::ownedBy($userUuid, $companyUuid)->inSwitcherOrder()->with('tabs')->get();
        }

        $default = $workspaces->firstWhere('is_default', true) ?? $workspaces->first();
        $active  = $workspaces->firstWhere('is_active', true) ?? $default;

        foreach ($workspaces as $workspace) {
            $workspace->is_default = $workspace->is($default);
            $workspace->is_active  = $workspace->is($active);
            if ($workspace->isDirty()) {
                $workspace->save();
            }
        }

        return $workspaces;
    }

    /**
     * @param Collection<int, UserWorkspace> $workspaces
     *
     * @return array<int, array<string, mixed>>
     */
    protected function present(Collection $workspaces): array
    {
        return $workspaces->map(fn (UserWorkspace $workspace) => $workspace->toClientArray())->values()->all();
    }

    /**
     * The validation rules for a `tabs` list.
     *
     * @return array<string, mixed>
     */
    protected function tabRules(string $presence): array
    {
        return [
            'tabs'                  => $presence . '|array|max:' . static::MAX_TABS,
            'tabs.*'                => ['array', function (string $attribute, mixed $value, \Closure $fail) {
                if (strlen((string) json_encode($value)) > static::MAX_TAB_BYTES) {
                    $fail('A tab can hold at most ' . (static::MAX_TAB_BYTES / 1024) . ' KB of state.');
                }
            }],
            'tabs.*.id'             => 'sometimes|nullable|string|max:64',
            'tabs.*.url'            => 'required|string|max:2048',
            'tabs.*.route'          => 'sometimes|nullable|string|max:255',
            'tabs.*.models'         => 'sometimes|nullable|array|max:16',
            'tabs.*.query'          => 'sometimes|nullable|array|max:64',
            'tabs.*.title'          => 'sometimes|nullable|string|max:255',
            'tabs.*.module'         => 'sometimes|nullable|string|max:64',
            'tabs.*.color'          => 'sometimes|nullable|string|max:32',
            'tabs.*.pinned'         => 'sometimes|boolean',
            'tabs.*.parked'         => 'sometimes|nullable|array',
            'tabs.*.scroll'         => 'sometimes|nullable|array',
            'tabs.*.last_active_at' => 'sometimes|nullable|date',
        ];
    }

    /**
     * Null when valid, else the 422 response.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed> $rules
     */
    protected function invalid(array $input, array $rules): ?JsonResponse
    {
        $validator = Validator::make($input, $rules, [
            'tabs.max' => 'A workspace holds at most ' . static::MAX_TABS . ' tabs.',
        ]);

        return $validator->fails() ? response()->error($validator->errors()->all(), 422) : null;
    }

    /**
     * The signed-in user and organization, or null.
     *
     * @return array{0: string, 1: string}|null
     */
    protected function owner(Request $request): ?array
    {
        $session = $request->hasSession() ? $request->session() : null;
        $user    = $session?->get('user');
        $company = $session?->get('company');

        return is_string($user) && $user !== '' && is_string($company) && $company !== '' ? [$user, $company] : null;
    }

    protected function find(string $id, string $userUuid, string $companyUuid): ?UserWorkspace
    {
        return UserWorkspace::ownedBy($userUuid, $companyUuid)
            ->where(fn ($query) => $query->where('uuid', $id)->orWhere('public_id', $id))
            ->with('tabs')
            ->first();
    }

    protected function unauthenticated(): JsonResponse
    {
        return response()->error('Sign in to use workspaces.', 401);
    }

    protected function notFound(): JsonResponse
    {
        return response()->error('Workspace not found.', 404);
    }
}
