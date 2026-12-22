<?php

use Fleetbase\Http\Controllers\Internal\v1\WorkspaceController;
use Fleetbase\Models\UserWorkspace;
use Fleetbase\Models\UserWorkspaceTab;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store as SessionStore;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Str;

/**
 * An in-memory database with the workspace tables, made by their migration.
 */
function workspace_database(): Capsule
{
    EloquentModel::clearBootedModels();

    $connection = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
    $container  = bind_test_container([
        'database.default'           => 'mysql',
        'database.connections.mysql' => $connection,
        'fleetbase.connection.db'    => 'mysql',
    ]);
    $container->instance('cache', new Illuminate\Cache\Repository(new Illuminate\Cache\ArrayStore()));
    $container->instance('responsecache', new class {
        public function clear(): void
        {
        }
    });
    $container->instance('validator', new Illuminate\Validation\Factory(new Illuminate\Translation\Translator(new Illuminate\Translation\ArrayLoader(), 'en'), $container));
    Facade::clearResolvedInstances();

    $capsule = new Capsule($container);
    $capsule->addConnection($connection, 'mysql');
    $capsule->setEventDispatcher(new Dispatcher($container));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    $capsule->getDatabaseManager()->setDefaultConnection('mysql');
    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->getConnection('mysql')->getSchemaBuilder());
    Facade::clearResolvedInstance('db');
    Facade::clearResolvedInstance('db.schema');

    (require __DIR__ . '/../../../migrations/2026_12_03_000001_create_user_workspaces_tables.php')->up();
    (require __DIR__ . '/../../../migrations/2026_12_05_000001_add_split_to_user_workspace_tabs.php')->up();
    (require __DIR__ . '/../../../migrations/2026_12_06_000001_add_window_to_user_workspace_tabs.php')->up();

    return $capsule;
}

/**
 * A console request from this user in this organization.
 */
function workspace_request(?string $user = 'user-a', ?string $company = 'company-a', array $input = [], string $method = 'GET'): Request
{
    $request = Request::create('/int/v1/workspaces', $method, $input);
    $request->setLaravelSession(new SessionStore('workspace-test', new ArraySessionHandler(120)));
    if ($user) {
        $request->session()->put('user', $user);
    }
    if ($company) {
        $request->session()->put('company', $company);
    }

    return $request;
}

function workspace_body(JsonResponse $response): array
{
    return $response->getData(true);
}

/**
 * The default workspace of user-a in company-a.
 */
function workspace_default(WorkspaceController $controller, string $user = 'user-a', string $company = 'company-a'): array
{
    return workspace_body($controller->index(workspace_request($user, $company)))['workspaces'][0];
}

function workspace_tabs(int $count, string $prefix = 'tab'): array
{
    return array_map(fn (int $i) => ['url' => "/fleet-ops/orders/{$prefix}-{$i}", 'title' => "{$prefix} {$i}"], range(1, $count));
}

afterEach(function () {
    EloquentModel::unsetConnectionResolver();
    EloquentModel::clearBootedModels();
    Facade::clearResolvedInstances();
});

describe('signing in', function () {
    it('answers 401 to every endpoint without a signed-in user and organization', function () {
        workspace_database();
        $controller = new WorkspaceController();

        foreach ([[null, 'company-a'], ['user-a', null], [null, null]] as [$user, $company]) {
            $request = workspace_request($user, $company);

            expect($controller->index($request)->getStatusCode())->toBe(401)
                ->and($controller->show('x', $request)->getStatusCode())->toBe(401)
                ->and($controller->store($request)->getStatusCode())->toBe(401)
                ->and($controller->update('x', $request)->getStatusCode())->toBe(401)
                ->and($controller->destroy('x', $request)->getStatusCode())->toBe(401)
                ->and($controller->replaceTabs('x', $request)->getStatusCode())->toBe(401)
                ->and($controller->activate('x', $request)->getStatusCode())->toBe(401);
        }

        $bare = Request::create('/int/v1/workspaces');
        expect($controller->index($bare)->getStatusCode())->toBe(401)
            ->and(workspace_body($controller->index($bare)))->toBe(['errors' => ['Sign in to use workspaces.']])
            ->and(UserWorkspace::count())->toBe(0);
    });
});

describe('the default workspace', function () {
    it('is created on the first call, once, as the default and active workspace', function () {
        workspace_database();
        $controller = new WorkspaceController();

        $first  = workspace_body($controller->index(workspace_request()))['workspaces'];
        $second = workspace_body($controller->index(workspace_request()))['workspaces'];

        expect($first)->toHaveCount(1)
            ->and($first[0])->toMatchArray(['name' => 'Workspace', 'is_default' => true, 'is_active' => true, 'sort' => 0, 'tabs' => [], 'meta' => []])
            ->and($first[0]['id'])->toBe($first[0]['uuid'])
            ->and($first[0]['public_id'])->toStartWith('workspace_')
            ->and($first[0]['last_active_at'])->not->toBeNull()
            ->and($second)->toHaveCount(1)
            ->and($second[0]['id'])->toBe($first[0]['id'])
            ->and(UserWorkspace::count())->toBe(1);
    });

    it('is one per user per organization', function () {
        workspace_database();
        $controller = new WorkspaceController();

        $a  = workspace_default($controller, 'user-a', 'company-a');
        $b  = workspace_default($controller, 'user-b', 'company-a');
        $a2 = workspace_default($controller, 'user-a', 'company-b');

        expect(collect([$a['id'], $b['id'], $a2['id']])->unique())->toHaveCount(3)
            ->and(UserWorkspace::where('user_uuid', 'user-a')->pluck('company_uuid')->sort()->values()->all())->toBe(['company-a', 'company-b']);
    });

    it('is repaired when no workspace is the default or the active one', function () {
        workspace_database();
        $controller = new WorkspaceController();
        workspace_default($controller);
        $controller->store(workspace_request(input: ['name' => 'Morning dispatch'], method: 'POST'));
        UserWorkspace::query()->update(['is_default' => false, 'is_active' => false]);

        $workspaces = workspace_body($controller->index(workspace_request()))['workspaces'];

        expect(array_column($workspaces, 'is_default'))->toBe([true, false])
            ->and(array_column($workspaces, 'is_active'))->toBe([true, false]);

        // Two marked as default and active: the first in order wins, the other is cleared.
        UserWorkspace::query()->update(['is_default' => true]);
        UserWorkspace::where('name', 'Morning dispatch')->update(['is_active' => true]);
        $workspaces = workspace_body($controller->index(workspace_request()))['workspaces'];

        expect(array_column($workspaces, 'is_default'))->toBe([true, false])
            ->and(array_column($workspaces, 'is_active'))->toBe([true, false]);
    });
});

describe('isolation', function () {
    it('never shows or changes another user\'s workspace, or one in another organization', function () {
        workspace_database();
        $controller = new WorkspaceController();
        $mine       = workspace_default($controller, 'user-a', 'company-a');
        $controller->replaceTabs($mine['id'], workspace_request(input: ['tabs' => workspace_tabs(2)], method: 'PUT'));

        $strangers = [
            ['user-b', 'company-a'], // a colleague
            ['user-a', 'company-b'], // the same user, signed in to another organization
            ['user-c', 'company-b'], // someone else entirely
        ];

        foreach ($strangers as [$user, $company]) {
            foreach ([$mine['id'], $mine['public_id']] as $id) {
                expect($controller->show($id, workspace_request($user, $company))->getStatusCode())->toBe(404)
                    ->and($controller->update($id, workspace_request($user, $company, ['name' => 'Taken'], 'PATCH'))->getStatusCode())->toBe(404)
                    ->and($controller->replaceTabs($id, workspace_request($user, $company, ['tabs' => []], 'PUT'))->getStatusCode())->toBe(404)
                    ->and($controller->activate($id, workspace_request($user, $company, [], 'PATCH'))->getStatusCode())->toBe(404)
                    ->and($controller->destroy($id, workspace_request($user, $company, [], 'DELETE'))->getStatusCode())->toBe(404);
            }

            $theirs = workspace_body($controller->index(workspace_request($user, $company)))['workspaces'];
            expect(array_column($theirs, 'id'))->not->toContain($mine['id']);
        }

        $after = workspace_body($controller->show($mine['id'], workspace_request()))['workspace'];
        expect($after['name'])->toBe('Workspace')
            ->and($after['tabs'])->toHaveCount(2)
            ->and(workspace_body($controller->show('nothing', workspace_request()))['errors'])->toBe(['Workspace not found.']);
    });

    it('keeps the same tab id in two workspaces as two separate tabs', function () {
        workspace_database();
        $controller = new WorkspaceController();
        $theirs     = workspace_default($controller, 'user-b');
        $controller->replaceTabs($theirs['id'], workspace_request('user-b', 'company-a', ['tabs' => [['id' => 'tab-1', 'url' => '/theirs']]], 'PUT'));

        $mine  = workspace_default($controller);
        $saved = workspace_body($controller->replaceTabs($mine['id'], workspace_request(input: ['tabs' => [['id' => 'tab-1', 'url' => '/mine']]], method: 'PUT')))['workspace']['tabs'];
        workspace_body($controller->replaceTabs($mine['id'], workspace_request(input: ['tabs' => []], method: 'PUT')));

        expect($saved[0]['id'])->toBe('tab-1')
            ->and($saved[0]['workspace_id'])->toBe($mine['id'])
            ->and(UserWorkspaceTab::where('client_id', 'tab-1')->pluck('url')->all())->toBe(['/theirs'])
            ->and(UserWorkspaceTab::where('client_id', 'tab-1')->value('workspace_uuid'))->toBe($theirs['id']);
    });

    it('activates and moves the default within the user\'s own workspaces only', function () {
        workspace_database();
        $controller = new WorkspaceController();
        $theirs     = workspace_default($controller, 'user-b');
        workspace_default($controller);
        $second = workspace_body($controller->store(workspace_request(input: ['name' => 'Second'], method: 'POST')))['workspace'];

        $controller->activate($second['id'], workspace_request(method: 'PATCH'));
        $controller->update($second['id'], workspace_request(input: ['is_default' => true], method: 'PATCH'));

        expect(workspace_body($controller->show($theirs['id'], workspace_request('user-b')))['workspace'])
            ->toMatchArray(['is_default' => true, 'is_active' => true]);
    });
});

describe('creating, changing and deleting workspaces', function () {
    it('creates a workspace after the others, with its tabs', function () {
        workspace_database();
        $controller = new WorkspaceController();
        workspace_default($controller);

        $response = $controller->store(workspace_request(input: [
            'name' => '  Morning dispatch ',
            'meta' => ['icon' => 'sun'],
            'tabs' => workspace_tabs(3),
        ], method: 'POST'));
        $created = workspace_body($response)['workspace'];

        expect($response->getStatusCode())->toBe(201)
            ->and($created)->toMatchArray(['name' => 'Morning dispatch', 'sort' => 1, 'is_default' => false, 'is_active' => false, 'meta' => ['icon' => 'sun']])
            ->and(array_column($created['tabs'], 'title'))->toBe(['tab 1', 'tab 2', 'tab 3']);
    });

    it('makes the first workspace the default and active one, and moves both when asked', function () {
        workspace_database();
        $controller = new WorkspaceController();

        $first  = workspace_body($controller->store(workspace_request(input: ['name' => 'First', 'is_default' => false], method: 'POST')))['workspace'];
        $second = workspace_body($controller->store(workspace_request(input: ['name' => 'Second', 'sort' => 7, 'is_default' => true, 'is_active' => true], method: 'POST')))['workspace'];
        $all    = workspace_body($controller->index(workspace_request()))['workspaces'];

        expect($first)->toMatchArray(['is_default' => true, 'is_active' => true, 'sort' => 0])
            ->and($second)->toMatchArray(['is_default' => true, 'is_active' => true, 'sort' => 7])
            ->and(array_column($all, 'name'))->toBe(['First', 'Second'])
            ->and(array_column($all, 'is_default'))->toBe([false, true])
            ->and(array_column($all, 'is_active'))->toBe([false, true]);
    });

    it('validates a new workspace', function () {
        workspace_database();
        $controller = new WorkspaceController();

        $missing = $controller->store(workspace_request(input: [], method: 'POST'));
        $long    = $controller->store(workspace_request(input: ['name' => str_repeat('x', 65)], method: 'POST'));
        $tabs    = $controller->store(workspace_request(input: ['name' => 'Too many', 'tabs' => workspace_tabs(13)], method: 'POST'));

        expect($missing->getStatusCode())->toBe(422)
            ->and(workspace_body($missing)['errors'])->toBe(['validation.required'])
            ->and($long->getStatusCode())->toBe(422)
            ->and($tabs->getStatusCode())->toBe(422)
            ->and(workspace_body($tabs)['errors'])->toBe(['A workspace holds at most 12 tabs.'])
            ->and(UserWorkspace::count())->toBe(0);
    });

    it('caps the number of workspaces', function () {
        workspace_database();
        $controller = new WorkspaceController();

        foreach (range(1, WorkspaceController::MAX_WORKSPACES) as $i) {
            expect($controller->store(workspace_request(input: ['name' => "W{$i}"], method: 'POST'))->getStatusCode())->toBe(201);
        }

        $over = $controller->store(workspace_request(input: ['name' => 'One more'], method: 'POST'));

        expect($over->getStatusCode())->toBe(422)
            ->and(workspace_body($over)['errors'])->toBe(['You can keep at most 24 workspaces.'])
            ->and($controller->store(workspace_request('user-b', input: ['name' => 'Theirs'], method: 'POST'))->getStatusCode())->toBe(201);
    });

    it('renames, reorders and moves the default, by uuid or public id', function () {
        workspace_database();
        $controller = new WorkspaceController();
        $default    = workspace_default($controller);
        $other      = workspace_body($controller->store(workspace_request(input: ['name' => 'Other'], method: 'POST')))['workspace'];

        $renamed = workspace_body($controller->update($other['public_id'], workspace_request(input: ['name' => 'Evening', 'sort' => 0, 'meta' => ['pin' => true]], method: 'PATCH')))['workspace'];
        $moved   = workspace_body($controller->update($other['id'], workspace_request(input: ['is_default' => true], method: 'PATCH')))['workspace'];
        $keep    = $controller->update($other['id'], workspace_request(input: ['is_default' => false], method: 'PATCH'));
        $quiet   = $controller->update($default['id'], workspace_request(input: ['is_default' => false], method: 'PATCH'));
        $invalid = $controller->update($default['id'], workspace_request(input: ['name' => ''], method: 'PATCH'));

        expect($renamed)->toMatchArray(['name' => 'Evening', 'sort' => 0, 'meta' => ['pin' => true], 'is_default' => false])
            ->and($moved['is_default'])->toBeTrue()
            ->and(workspace_body($controller->show($default['id'], workspace_request()))['workspace']['is_default'])->toBeFalse()
            ->and($keep->getStatusCode())->toBe(422)
            ->and(workspace_body($keep)['errors'])->toBe(['Make another workspace the default instead.'])
            ->and($quiet->getStatusCode())->toBe(200)
            ->and($invalid->getStatusCode())->toBe(422)
            ->and(UserWorkspace::where('is_default', true)->count())->toBe(1);
    });

    it('deletes a workspace and its tabs, and hands default and active to the next one', function () {
        workspace_database();
        $controller = new WorkspaceController();
        $default    = workspace_default($controller);
        $controller->replaceTabs($default['id'], workspace_request(input: ['tabs' => workspace_tabs(2)], method: 'PUT'));
        $next = workspace_body($controller->store(workspace_request(input: ['name' => 'Next'], method: 'POST')))['workspace'];

        $response = $controller->destroy($default['id'], workspace_request(method: 'DELETE'));
        $body     = workspace_body($response);

        expect($response->getStatusCode())->toBe(200)
            ->and($body['status'])->toBe('ok')
            ->and(array_column($body['workspaces'], 'id'))->toBe([$next['id']])
            ->and($body['workspaces'][0])->toMatchArray(['is_default' => true, 'is_active' => true])
            ->and(UserWorkspaceTab::where('workspace_uuid', $default['id'])->count())->toBe(0)
            ->and(UserWorkspace::withTrashed()->where('uuid', $default['id'])->first()->trashed())->toBeTrue();

        $last = $controller->destroy($next['id'], workspace_request(method: 'DELETE'));
        expect($last->getStatusCode())->toBe(422)
            ->and(workspace_body($last)['errors'])->toBe(['You cannot delete your only workspace.'])
            ->and(UserWorkspace::count())->toBe(1);
    });
});

describe('syncing tabs', function () {
    it('replaces the tab list in the order given, and keeps a tab\'s id across syncs', function () {
        workspace_database();
        $controller = new WorkspaceController();
        $workspace  = workspace_default($controller);
        $clientId   = (string) Str::uuid();

        $first = workspace_body($controller->replaceTabs($workspace['id'], workspace_request(input: ['tabs' => [
            ['id' => $clientId, 'url' => '/fleet-ops/orders', 'route' => 'console.fleet-ops.operations.orders.index', 'query' => ['status' => 'active'], 'title' => 'Orders', 'module' => 'fleet-ops', 'color' => 'blue', 'pinned' => true, 'scroll' => ['main' => 120]],
            ['url' => '/fleet-ops/orders/order_1', 'route' => 'console.fleet-ops.operations.orders.index.details', 'models' => ['order_1'], 'parked' => [['component' => 'order-panel', 'model' => 'order_1', 'tab' => 'details']], 'last_active_at' => '2026-12-03T09:00:00Z'],
            ['url' => '/iam/users', 'title' => 'Users'],
        ]], method: 'PUT')))['workspace']['tabs'];

        expect(array_column($first, 'url'))->toBe(['/fleet-ops/orders', '/fleet-ops/orders/order_1', '/iam/users'])
            ->and(array_column($first, 'sort'))->toBe([0, 1, 2])
            ->and($first[0])->toMatchArray([
                'id'           => $clientId,
                'workspace_id' => $workspace['id'],
                'query'        => ['status' => 'active'],
                'title'        => 'Orders',
                'module'       => 'fleet-ops',
                'color'        => 'blue',
                'pinned'       => true,
                'scroll'       => ['main' => 120],
                'models'       => [],
                'parked'       => [],
            ])
            ->and($first[1]['models'])->toBe(['order_1'])
            ->and($first[1]['parked'])->toBe([['component' => 'order-panel', 'model' => 'order_1', 'tab' => 'details']])
            ->and($first[1]['last_active_at'])->toStartWith('2026-12-03T09:00:00')
            ->and($first[2])->toMatchArray(['pinned' => false, 'route' => null, 'query' => []])
            ->and(Str::isUuid($first[1]['id']))->toBeTrue();

        // Reorder, drop one and add one: kept tabs keep their ids and rows.
        $second = workspace_body($controller->replaceTabs($workspace['id'], workspace_request(input: ['tabs' => [
            ['id' => $first[2]['id'], 'url' => '/iam/users', 'title' => 'People'],
            ['url' => '/developers/api-keys'],
            ['id'  => $first[0]['id'], 'url' => '/fleet-ops/orders', 'pinned' => true],
        ]], method: 'PUT')))['workspace']['tabs'];

        expect(array_column($second, 'url'))->toBe(['/iam/users', '/developers/api-keys', '/fleet-ops/orders'])
            ->and(array_column($second, 'sort'))->toBe([0, 1, 2])
            ->and($second[0]['id'])->toBe($first[2]['id'])
            ->and($second[0]['title'])->toBe('People')
            ->and($second[2]['id'])->toBe($clientId)
            ->and($second[2]['created_at'])->toBe($first[0]['created_at'])
            ->and(UserWorkspaceTab::where('client_id', $first[1]['id'])->exists())->toBeFalse()
            ->and(UserWorkspaceTab::count())->toBe(3);

        expect(UserWorkspaceTab::where('client_id', $clientId)->first()->workspace->uuid)->toBe($workspace['id']);

        $cleared = workspace_body($controller->replaceTabs($workspace['id'], workspace_request(input: ['tabs' => []], method: 'PUT')))['workspace'];
        expect($cleared['tabs'])->toBe([])
            ->and(UserWorkspaceTab::count())->toBe(0);
    });

    it('keeps a tab\'s split view, and refuses a split without a URL', function () {
        workspace_database();
        $controller = new WorkspaceController();
        $workspace  = workspace_default($controller);
        $split      = ['url' => '/fleet-ops/scheduler', 'title' => 'Scheduler', 'ratio' => 0.6, 'focus' => 'main'];

        $tabs = workspace_body($controller->replaceTabs($workspace['id'], workspace_request(input: ['tabs' => [
            ['url' => '/fleet-ops', 'title' => 'Orders · Map', 'split' => $split],
            ['url' => '/iam/users'],
        ]], method: 'PUT')))['workspace']['tabs'];

        expect($tabs[0]['split'])->toBe($split)
            ->and($tabs[1]['split'])->toBeNull();

        $bad = $controller->replaceTabs($workspace['id'], workspace_request(input: ['tabs' => [
            ['url' => '/fleet-ops', 'split' => ['title' => 'No URL']],
        ]], method: 'PUT'));
        expect($bad->getStatusCode())->toBe(422);
    });

    it('keeps a tab\'s window: its snap zone and whether it is minimized', function () {
        workspace_database();
        $controller = new WorkspaceController();
        $workspace  = workspace_default($controller);
        $window     = ['zone' => 'right', 'minimized' => true];

        $tabs = workspace_body($controller->replaceTabs($workspace['id'], workspace_request(input: ['tabs' => [
            ['url' => '/fleet-ops/management/drivers', 'window' => $window],
            ['url' => '/iam/users'],
        ]], method: 'PUT')))['workspace']['tabs'];

        expect($tabs[0]['window'])->toBe($window)
            ->and($tabs[1]['window'])->toBeNull();

        $bad = $controller->replaceTabs($workspace['id'], workspace_request(input: ['tabs' => [
            ['url' => '/fleet-ops', 'window' => ['minimized' => 'sometimes']],
        ]], method: 'PUT'));
        expect($bad->getStatusCode())->toBe(422);
    });

    it('keeps a tab\'s activity time unless the sync sets it', function () {
        workspace_database();
        $controller = new WorkspaceController();
        $workspace  = workspace_default($controller);
        $tab        = workspace_body($controller->replaceTabs($workspace['id'], workspace_request(input: ['tabs' => [['url' => '/a', 'last_active_at' => '2026-12-01T08:00:00Z']]], method: 'PUT')))['workspace']['tabs'][0];

        $kept    = workspace_body($controller->replaceTabs($workspace['id'], workspace_request(input: ['tabs' => [['id' => $tab['id'], 'url' => '/a']]], method: 'PUT')))['workspace']['tabs'][0];
        $cleared = workspace_body($controller->replaceTabs($workspace['id'], workspace_request(input: ['tabs' => [['id' => $tab['id'], 'url' => '/a', 'last_active_at' => null]]], method: 'PUT')))['workspace']['tabs'][0];

        expect($kept['last_active_at'])->toStartWith('2026-12-01T08:00:00')
            ->and($cleared['last_active_at'])->toBeNull();
    });

    it('stores the console\'s tab ids as sent, and gives a tab without one its uuid', function () {
        workspace_database();
        $controller = new WorkspaceController();
        $workspace  = workspace_default($controller);

        $tabs = workspace_body($controller->replaceTabs($workspace['id'], workspace_request(input: ['tabs' => [
            ['id' => 'Tab-ABC', 'url' => '/a'],
            ['id'  => 'local-1', 'url' => '/b', 'badge' => 3, 'status' => ['tone' => 'warn', 'text' => 'Late']],
            ['url' => '/c'],
            ['id'  => '', 'url' => '/d'],
        ]], method: 'PUT')))['workspace']['tabs'];

        expect(array_slice(array_column($tabs, 'id'), 0, 2))->toBe(['Tab-ABC', 'local-1'])
            ->and($tabs[2]['id'])->toBe($tabs[2]['uuid'])
            ->and(Str::isUuid($tabs[2]['id']))->toBeTrue()
            ->and($tabs[3]['id'])->toBe($tabs[3]['uuid'])
            ->and($tabs[0]['uuid'])->not->toBe('Tab-ABC')
            ->and($tabs[1])->toMatchArray(['badge' => 3, 'status' => ['tone' => 'warn', 'text' => 'Late']])
            ->and($tabs[0])->toMatchArray(['badge' => null, 'status' => null]);

        // A server-given id is kept on the next sync like any other.
        $again = workspace_body($controller->replaceTabs($workspace['id'], workspace_request(input: ['tabs' => [
            ['id' => $tabs[2]['id'], 'url' => '/c', 'badge' => 'new'],
        ]], method: 'PUT')))['workspace']['tabs'];

        expect($again[0])->toMatchArray(['id' => $tabs[2]['id'], 'uuid' => $tabs[2]['uuid'], 'badge' => 'new'])
            ->and(UserWorkspaceTab::count())->toBe(1);
    });

    it('refuses the same tab id twice in one list', function () {
        workspace_database();
        $controller = new WorkspaceController();
        $workspace  = workspace_default($controller);

        $response = $controller->replaceTabs($workspace['id'], workspace_request(input: ['tabs' => [['id' => 'a', 'url' => '/a'], ['id' => 'a', 'url' => '/b']]], method: 'PUT'));

        expect($response->getStatusCode())->toBe(422)
            ->and(UserWorkspaceTab::count())->toBe(0);
    });

    it('records the active tab with the list, and clears it when the tab goes', function () {
        workspace_database();
        $controller = new WorkspaceController();
        $workspace  = workspace_default($controller);
        $put        = fn (array $input) => $controller->replaceTabs($workspace['id'], workspace_request(input: $input, method: 'PUT'));

        $set = workspace_body($put(['tabs' => [['id' => 'a', 'url' => '/a'], ['id' => 'b', 'url' => '/b']], 'active_tab_id' => 'b']))['workspace'];
        expect($set['active_tab_id'])->toBe('b');

        // Not mentioned: kept while the tab stays.
        expect(workspace_body($put(['tabs' => [['id' => 'b', 'url' => '/b'], ['id' => 'c', 'url' => '/c']]]))['workspace']['active_tab_id'])->toBe('b')
            // Not mentioned and the tab is gone: cleared.
            ->and(workspace_body($put(['tabs' => [['id' => 'c', 'url' => '/c']]]))['workspace']['active_tab_id'])->toBeNull()
            // Explicitly cleared.
            ->and(workspace_body($put(['tabs' => [['id' => 'c', 'url' => '/c']], 'active_tab_id' => 'c']))['workspace']['active_tab_id'])->toBe('c')
            ->and(workspace_body($put(['tabs' => [['id' => 'c', 'url' => '/c']], 'active_tab_id' => null]))['workspace']['active_tab_id'])->toBeNull();

        $missing = $put(['tabs' => [['id' => 'c', 'url' => '/c']], 'active_tab_id' => 'zzz']);
        expect($missing->getStatusCode())->toBe(422)
            ->and(workspace_body($missing)['errors'])->toBe(['The active tab is not in this tab list.']);

        // A new workspace can come with its active tab.
        $created = workspace_body($controller->store(workspace_request(input: ['name' => 'New', 'tabs' => [['id' => 'x', 'url' => '/x']], 'active_tab_id' => 'x'], method: 'POST')))['workspace'];
        expect($created['active_tab_id'])->toBe('x');
    });

    it('caps a workspace at 12 tabs and leaves it unchanged when over', function () {
        workspace_database();
        $controller = new WorkspaceController();
        $workspace  = workspace_default($controller);

        $twelve   = $controller->replaceTabs($workspace['id'], workspace_request(input: ['tabs' => workspace_tabs(12)], method: 'PUT'));
        $thirteen = $controller->replaceTabs($workspace['id'], workspace_request(input: ['tabs' => workspace_tabs(13, 'new')], method: 'PUT'));

        expect($twelve->getStatusCode())->toBe(200)
            ->and(workspace_body($twelve)['workspace']['tabs'])->toHaveCount(12)
            ->and($thirteen->getStatusCode())->toBe(422)
            ->and(workspace_body($thirteen)['errors'])->toBe(['A workspace holds at most 12 tabs.'])
            ->and(UserWorkspaceTab::count())->toBe(12)
            ->and(UserWorkspaceTab::where('url', 'like', '%new-%')->count())->toBe(0);
    });

    it('validates the tab list', function () {
        workspace_database();
        $controller = new WorkspaceController();
        $workspace  = workspace_default($controller);
        $put        = fn (array $input) => $controller->replaceTabs($workspace['id'], workspace_request(input: $input, method: 'PUT'));

        $missing  = $put([]);
        $noUrl    = $put(['tabs' => [['title' => 'Nowhere']]]);
        $notList  = $put(['tabs' => 'orders']);
        $badTypes = $put(['tabs' => [['url' => '/a', 'pinned' => 'often', 'query' => 'status=active', 'last_active_at' => 'yesterday-ish']]]);
        $huge     = $put(['tabs' => [['url' => '/a', 'parked' => [str_repeat('x', WorkspaceController::MAX_TAB_BYTES)]]]]);

        expect($missing->getStatusCode())->toBe(422)
            ->and(workspace_body($missing)['errors'])->toBe(['validation.present'])
            ->and($noUrl->getStatusCode())->toBe(422)
            ->and(workspace_body($noUrl)['errors'])->toBe(['validation.required'])
            ->and($notList->getStatusCode())->toBe(422)
            ->and($badTypes->getStatusCode())->toBe(422)
            ->and(workspace_body($badTypes)['errors'])->toHaveCount(3)
            ->and($huge->getStatusCode())->toBe(422)
            ->and(workspace_body($huge)['errors'])->toBe(['A tab can hold at most 64 KB of state.'])
            ->and(UserWorkspaceTab::count())->toBe(0);
    });
});

describe('activating a workspace', function () {
    it('makes it the only active workspace, and records its active tab', function () {
        workspace_database();
        $controller = new WorkspaceController();
        $default    = workspace_default($controller);
        $other      = workspace_body($controller->store(workspace_request(input: ['name' => 'Other', 'tabs' => workspace_tabs(2)], method: 'POST')))['workspace'];

        $active = workspace_body($controller->activate($other['public_id'], workspace_request(input: ['tab' => $other['tabs'][1]['id']], method: 'PATCH')))['workspace'];
        $all    = workspace_body($controller->index(workspace_request()))['workspaces'];

        expect($active['is_active'])->toBeTrue()
            ->and($active['last_active_at'])->not->toBeNull()
            ->and($active['tabs'][1]['last_active_at'])->not->toBeNull()
            ->and($active['tabs'][0]['last_active_at'])->toBeNull()
            ->and($active['active_tab_id'])->toBe($other['tabs'][1]['id'])
            ->and(array_column($all, 'is_active'))->toBe([false, true]);

        // `active_tab_id` works as the key too.
        $alias = workspace_body($controller->activate($other['id'], workspace_request(input: ['active_tab_id' => $other['tabs'][0]['id']], method: 'PATCH')))['workspace'];
        expect($alias['active_tab_id'])->toBe($other['tabs'][0]['id']);

        // Without a tab, only the workspace changes.
        $back = workspace_body($controller->activate($default['id'], workspace_request(method: 'PATCH')))['workspace'];
        expect($back['is_active'])->toBeTrue()
            ->and($back['active_tab_id'])->toBeNull()
            ->and(UserWorkspace::where('is_active', true)->pluck('uuid')->all())->toBe([$default['id']]);
    });

    it('refuses a tab from another workspace', function () {
        workspace_database();
        $controller = new WorkspaceController();
        $default    = workspace_default($controller);
        $other      = workspace_body($controller->store(workspace_request(input: ['name' => 'Other', 'tabs' => workspace_tabs(1)], method: 'POST')))['workspace'];

        $response = $controller->activate($default['id'], workspace_request(input: ['tab' => $other['tabs'][0]['id']], method: 'PATCH'));
        $invalid  = $controller->activate($default['id'], workspace_request(input: ['tab' => ['x']], method: 'PATCH'));

        expect($response->getStatusCode())->toBe(422)
            ->and(workspace_body($response)['errors'])->toBe(['That tab is not in this workspace.'])
            ->and($invalid->getStatusCode())->toBe(422)
            ->and(UserWorkspace::where('uuid', $default['id'])->value('is_active'))->toBeTruthy();
    });
});

test('the migration can be rolled back', function () {
    $capsule   = workspace_database();
    $migration = require __DIR__ . '/../../../migrations/2026_12_03_000001_create_user_workspaces_tables.php';
    $schema    = $capsule->getConnection('mysql')->getSchemaBuilder();

    // Running it again over existing tables is harmless.
    $migration->up();
    expect($schema->hasColumns('user_workspaces', ['uuid', 'public_id', 'company_uuid', 'user_uuid', 'name', 'is_default', 'is_active', 'active_tab_id', 'sort', 'meta', 'last_active_at', 'deleted_at']))->toBeTrue()
        ->and($schema->hasColumns('user_workspace_tabs', ['uuid', 'workspace_uuid', 'client_id', 'url', 'route', 'models', 'query', 'title', 'module', 'color', 'badge', 'status', 'pinned', 'parked', 'scroll', 'sort', 'last_active_at']))->toBeTrue();

    $migration->down();
    expect($schema->hasTable('user_workspaces'))->toBeFalse()
        ->and($schema->hasTable('user_workspace_tabs'))->toBeFalse();
});

test('the window migration adds and drops its column, and runs twice harmlessly', function () {
    $capsule   = workspace_database();
    $migration = require __DIR__ . '/../../../migrations/2026_12_06_000001_add_window_to_user_workspace_tabs.php';
    $schema    = $capsule->getConnection('mysql')->getSchemaBuilder();

    $migration->up();
    expect($schema->hasColumn('user_workspace_tabs', 'window'))->toBeTrue();

    $migration->down();
    expect($schema->hasColumn('user_workspace_tabs', 'window'))->toBeFalse();
    $migration->down();

    $schema->drop('user_workspace_tabs');
    $migration->up();
    $migration->down();
    expect($schema->hasTable('user_workspace_tabs'))->toBeFalse('without the table it does nothing');
});

test('the split migration adds and drops its column, and runs twice harmlessly', function () {
    $capsule   = workspace_database();
    $migration = require __DIR__ . '/../../../migrations/2026_12_05_000001_add_split_to_user_workspace_tabs.php';
    $schema    = $capsule->getConnection('mysql')->getSchemaBuilder();

    $migration->up();
    expect($schema->hasColumn('user_workspace_tabs', 'split'))->toBeTrue();

    $migration->down();
    expect($schema->hasColumn('user_workspace_tabs', 'split'))->toBeFalse();
    $migration->down();

    $schema->drop('user_workspace_tabs');
    $migration->up();
    $migration->down();
    expect($schema->hasTable('user_workspace_tabs'))->toBeFalse('without the table it does nothing');
});
