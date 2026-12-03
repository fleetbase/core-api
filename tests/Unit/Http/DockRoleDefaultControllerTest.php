<?php

use Fleetbase\Http\Controllers\Internal\v1\DockRoleDefaultController;
use Fleetbase\Models\DockRoleDefault;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store as SessionStore;
use Illuminate\Support\Facades\Facade;

/**
 * A console user whose permissions are a plain list, so the permission check runs without
 * the role and policy tables.
 */
class DockRoleDefaultTestUser extends Fleetbase\Models\User
{
    public array $granted = [];

    public function doesntHavePermissions(Illuminate\Support\Collection|array $permissions): bool
    {
        return collect($permissions)->pluck('name')->intersect($this->granted)->isEmpty();
    }
}

/**
 * An in-memory database with roles (one Fleetbase manages, one in each of two organizations),
 * the IAM permissions and the dock defaults table, made by its migration.
 */
function dock_defaults_database(): Capsule
{
    EloquentModel::clearBootedModels();

    $connection = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
    $container  = bind_test_container([
        'database.default'                   => 'mysql',
        'database.connections.mysql'         => $connection,
        'fleetbase.connection.db'            => 'mysql',
        'auth.defaults.guard'                => 'sanctum',
        'permission.models.permission'       => Fleetbase\Models\Permission::class,
        'permission.models.role'             => Fleetbase\Models\Role::class,
        'permission.table_names.permissions' => 'permissions',
        'permission.table_names.roles'       => 'roles',
    ]);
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

    $schema = $capsule->getConnection('mysql')->getSchemaBuilder();
    $schema->create('roles', function ($table) {
        $table->string('id')->primary();
        $table->string('company_uuid')->nullable();
        $table->string('name');
        $table->string('guard_name')->default('sanctum');
        $table->timestamps();
        $table->softDeletes();
    });
    $schema->create('permissions', function ($table) {
        $table->string('id')->primary();
        $table->string('name');
        $table->string('guard_name')->default('sanctum');
        $table->timestamps();
    });

    $db = $capsule->getConnection('mysql');
    $db->table('roles')->insert([
        ['id' => 'role-managed', 'company_uuid' => null, 'name' => 'Administrator'],
        ['id' => 'role-dispatcher', 'company_uuid' => 'company-a', 'name' => 'Dispatcher'],
        ['id' => 'role-other', 'company_uuid' => 'company-b', 'name' => 'Driver lead'],
    ]);
    $db->table('roles')->insert(['id' => 'role-deleted', 'company_uuid' => 'company-a', 'name' => 'Gone', 'deleted_at' => '2026-12-01 00:00:00']);
    $db->table('permissions')->insert([
        ['id' => 'p1', 'name' => 'iam update role'],
        ['id' => 'p2', 'name' => 'iam * role'],
        ['id' => 'p3', 'name' => 'iam *'],
        ['id' => 'p4', 'name' => 'iam list role'],
    ]);

    (require __DIR__ . '/../../../migrations/2026_12_03_000002_create_dock_role_defaults_table.php')->up();

    return $capsule;
}

/**
 * A console request in this organization from a user who is a platform admin, holds these
 * permissions, or (null) is not signed in.
 */
function dock_defaults_request(?string $company = 'company-a', bool|array|null $user = true, array $input = [], string $method = 'GET'): Request
{
    $request = Request::create('/int/v1/dock-defaults', $method, $input);
    $request->setLaravelSession(new SessionStore('dock-defaults-test', new ArraySessionHandler(120)));
    if ($company) {
        $request->session()->put('company', $company);
    }

    if ($user !== null) {
        $model          = new DockRoleDefaultTestUser();
        $model->uuid    = 'user-a';
        $model->type    = $user === true ? 'admin' : 'user';
        $model->granted = is_array($user) ? $user : [];
        $request->session()->put('user', 'user-a');
        $request->setUserResolver(fn () => $model);
    }

    return $request;
}

function dock_defaults_body(JsonResponse $response): array
{
    return $response->getData(true);
}

afterEach(function () {
    EloquentModel::unsetConnectionResolver();
    EloquentModel::clearBootedModels();
    Facade::clearResolvedInstances();
});

it('answers 401 without a signed-in user and organization', function () {
    dock_defaults_database();
    $controller = new DockRoleDefaultController();

    foreach ([dock_defaults_request(null), dock_defaults_request('company-a', null), Request::create('/int/v1/dock-defaults')] as $request) {
        expect($controller->index($request)->getStatusCode())->toBe(401)
            ->and($controller->show('role-dispatcher', $request)->getStatusCode())->toBe(401)
            ->and($controller->update('role-dispatcher', $request)->getStatusCode())->toBe(401)
            ->and($controller->destroy('role-dispatcher', $request)->getStatusCode())->toBe(401);
    }
});

it('reads an empty map before anything is set, as an object', function () {
    dock_defaults_database();
    $controller = new DockRoleDefaultController();

    $index = $controller->index(dock_defaults_request(user: []));
    $show  = $controller->show('role-dispatcher', dock_defaults_request(user: []));

    expect($index->getContent())->toBe('{"dock_role_defaults":{}}')
        ->and(dock_defaults_body($show)['dock_role_default'])->toBe(['role_id' => 'role-dispatcher', 'order' => [], 'locked' => [], 'updated_at' => null]);
});

it('lets an admin set one role\'s order and locked items, which everyone in the organization reads', function () {
    dock_defaults_database();
    $controller = new DockRoleDefaultController();

    $response = $controller->update('role-dispatcher', dock_defaults_request(input: [
        'order'  => ['fleet-ops', 'iam', 'fleet-ops', 'developers'],
        'locked' => ['fleet-ops'],
    ], method: 'PUT'));
    $saved = dock_defaults_body($response)['dock_role_default'];

    expect($response->getStatusCode())->toBe(200)
        ->and($saved)->toMatchArray(['role_id' => 'role-dispatcher', 'order' => ['fleet-ops', 'iam', 'developers'], 'locked' => ['fleet-ops']])
        ->and($saved['updated_at'])->not->toBeNull()
        ->and(DockRoleDefault::first()->updated_by_uuid)->toBe('user-a');

    // A member without any IAM permission reads them.
    $map = dock_defaults_body($controller->index(dock_defaults_request(user: [])))['dock_role_defaults'];
    expect(array_keys($map))->toBe(['role-dispatcher'])
        ->and($map['role-dispatcher'])->toMatchArray(['order' => ['fleet-ops', 'iam', 'developers'], 'locked' => ['fleet-ops']])
        ->and(dock_defaults_body($controller->show('role-dispatcher', dock_defaults_request(user: [])))['dock_role_default']['locked'])->toBe(['fleet-ops']);
});

it('changes one role at a time and leaves the others alone', function () {
    dock_defaults_database();
    $controller = new DockRoleDefaultController();

    $controller->update('role-dispatcher', dock_defaults_request(input: ['order' => ['iam'], 'locked' => ['iam']], method: 'PUT'));
    $controller->update('role-managed', dock_defaults_request(input: ['order' => ['fleet-ops']], method: 'PUT'));
    $controller->update('role-managed', dock_defaults_request(input: ['order' => ['storefront', 'fleet-ops'], 'locked' => null], method: 'PUT'));

    $map = dock_defaults_body($controller->index(dock_defaults_request()))['dock_role_defaults'];

    expect(array_keys($map))->toBe(['role-dispatcher', 'role-managed'])
        ->and($map['role-dispatcher'])->toMatchArray(['order' => ['iam'], 'locked' => ['iam']])
        ->and($map['role-managed'])->toMatchArray(['order' => ['storefront', 'fleet-ops'], 'locked' => []])
        ->and(DockRoleDefault::count())->toBe(2);
});

it('keeps each organization\'s defaults to itself, even for a role Fleetbase manages', function () {
    dock_defaults_database();
    $controller = new DockRoleDefaultController();

    $controller->update('role-managed', dock_defaults_request('company-a', input: ['order' => ['a']], method: 'PUT'));
    $controller->update('role-managed', dock_defaults_request('company-b', input: ['order' => ['b']], method: 'PUT'));
    $controller->update('role-dispatcher', dock_defaults_request('company-a', input: ['order' => ['a']], method: 'PUT'));

    $a = dock_defaults_body($controller->index(dock_defaults_request('company-a')))['dock_role_defaults'];
    $b = dock_defaults_body($controller->index(dock_defaults_request('company-b')))['dock_role_defaults'];

    expect(array_keys($a))->toBe(['role-managed', 'role-dispatcher'])
        ->and($a['role-managed']['order'])->toBe(['a'])
        ->and(array_keys($b))->toBe(['role-managed'])
        ->and($b['role-managed']['order'])->toBe(['b']);

    // Deleting in one organization leaves the other's.
    $controller->destroy('role-managed', dock_defaults_request('company-b', method: 'DELETE'));
    expect(DockRoleDefault::where('role_uuid', 'role-managed')->pluck('company_uuid')->all())->toBe(['company-a']);
});

it('only finds the organization\'s own roles and the ones Fleetbase manages', function () {
    dock_defaults_database();
    $controller = new DockRoleDefaultController();

    foreach (['role-other', 'role-deleted', 'nothing'] as $role) {
        $put  = $controller->update($role, dock_defaults_request(input: ['order' => ['iam']], method: 'PUT'));
        $show = $controller->show($role, dock_defaults_request());

        expect($put->getStatusCode())->toBe(404)
            ->and(dock_defaults_body($put)['errors'])->toBe(['Role not found.'])
            ->and($show->getStatusCode())->toBe(404);
    }

    expect(DockRoleDefault::count())->toBe(0)
        ->and($controller->update('role-other', dock_defaults_request('company-b', input: ['order' => ['iam']], method: 'PUT'))->getStatusCode())->toBe(200);
});

it('refuses changes from users who may not update roles', function () {
    dock_defaults_database();
    $controller = new DockRoleDefaultController();
    $controller->update('role-dispatcher', dock_defaults_request(input: ['order' => ['iam']], method: 'PUT'));

    foreach ([[], ['iam list role'], ['fleet-ops *']] as $granted) {
        $put    = $controller->update('role-dispatcher', dock_defaults_request(user: $granted, input: ['order' => ['storefront']], method: 'PUT'));
        $delete = $controller->destroy('role-dispatcher', dock_defaults_request(user: $granted, method: 'DELETE'));

        expect($put->getStatusCode())->toBe(403)
            ->and(dock_defaults_body($put)['errors'])->toBe(['You do not have permission to change role dock defaults.'])
            ->and($delete->getStatusCode())->toBe(403);
    }

    expect(DockRoleDefault::first()->order)->toBe(['iam']);
});

it('refuses a session whose user cannot be found', function () {
    dock_defaults_database();
    $request = dock_defaults_request(input: ['order' => ['iam']], method: 'PUT');
    $request->setUserResolver(fn () => null);

    expect((new DockRoleDefaultController())->update('role-dispatcher', $request)->getStatusCode())->toBe(403)
        ->and(DockRoleDefault::count())->toBe(0);
});

it('lets users who may update roles change them, through the permission or a wildcard', function () {
    dock_defaults_database();
    $controller = new DockRoleDefaultController();

    foreach ([['iam update role'], ['iam * role'], ['iam *']] as $i => $granted) {
        $response = $controller->update('role-dispatcher', dock_defaults_request(user: $granted, input: ['order' => ["item-{$i}"]], method: 'PUT'));

        expect($response->getStatusCode())->toBe(200)
            ->and(dock_defaults_body($response)['dock_role_default']['order'])->toBe(["item-{$i}"]);
    }

    expect($controller->destroy('role-dispatcher', dock_defaults_request(user: ['iam update role'], method: 'DELETE'))->getStatusCode())->toBe(200)
        ->and(DockRoleDefault::count())->toBe(0);
});

it('refuses everyone but admins when the permission is not installed', function () {
    $capsule = dock_defaults_database();
    $capsule->getConnection('mysql')->table('permissions')->delete();
    $controller = new DockRoleDefaultController();

    expect($controller->update('role-dispatcher', dock_defaults_request(user: ['iam update role'], input: ['order' => []], method: 'PUT'))->getStatusCode())->toBe(403)
        ->and($controller->update('role-dispatcher', dock_defaults_request(input: ['order' => []], method: 'PUT'))->getStatusCode())->toBe(200);
});

it('validates the order and locked lists', function () {
    dock_defaults_database();
    $controller = new DockRoleDefaultController();
    $put        = fn (array $input) => $controller->update('role-dispatcher', dock_defaults_request(input: $input, method: 'PUT'));

    $missing  = $put(['locked' => ['iam']]);
    $notList  = $put(['order' => 'iam']);
    $notIds   = $put(['order' => [['id' => 'iam']], 'locked' => [7]]);
    $tooMany  = $put(['order' => array_map(fn ($i) => "item-{$i}", range(1, DockRoleDefaultController::MAX_ITEMS + 1))]);
    $tooLong  = $put(['order' => [str_repeat('x', 129)]]);

    expect($missing->getStatusCode())->toBe(422)
        ->and(dock_defaults_body($missing)['errors'])->toBe(['validation.present'])
        ->and($notList->getStatusCode())->toBe(422)
        ->and($notIds->getStatusCode())->toBe(422)
        ->and(dock_defaults_body($notIds)['errors'])->toHaveCount(2)
        ->and($tooMany->getStatusCode())->toBe(422)
        ->and($tooLong->getStatusCode())->toBe(422)
        ->and(DockRoleDefault::count())->toBe(0);

    // An empty order clears the role's order, and is saved.
    expect($put(['order' => []])->getStatusCode())->toBe(200)
        ->and(DockRoleDefault::first()->order)->toBe([]);
});

test('the dock defaults migration runs twice harmlessly and rolls back', function () {
    $capsule   = dock_defaults_database();
    $migration = require __DIR__ . '/../../../migrations/2026_12_03_000002_create_dock_role_defaults_table.php';
    $schema    = $capsule->getConnection('mysql')->getSchemaBuilder();

    $migration->up();
    expect($schema->hasColumns('dock_role_defaults', ['uuid', 'company_uuid', 'role_uuid', 'order', 'locked', 'updated_by_uuid']))->toBeTrue();

    $migration->down();
    expect($schema->hasTable('dock_role_defaults'))->toBeFalse();
});
