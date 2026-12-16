<?php

use Fleetbase\Http\Middleware\GatePersonalAccessToken;
use Fleetbase\Support\Auth;
use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Facade;
use Laravel\Sanctum\PersonalAccessToken;

function gate_personal_access_token_database(): Capsule
{
    EloquentModel::clearBootedModels();
    EloquentModel::unsetEventDispatcher();
    $connection = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
    $container  = bind_test_container([
        'database.default'           => 'mysql',
        'database.connections.mysql' => $connection,
        'fleetbase.connection.db'    => 'mysql',
        'api.cache.enabled'          => false,
    ]);

    $capsule = new Capsule($container);
    $capsule->addConnection($connection, 'mysql');
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    EloquentModel::unsetEventDispatcher();
    $capsule->getDatabaseManager()->setDefaultConnection('mysql');
    $container->instance('db', $capsule->getDatabaseManager());
    Facade::clearResolvedInstances();

    $schema = $capsule->getConnection('mysql')->getSchemaBuilder();
    // A comment loads its author with it
    $schema->create('users', function ($table) {
        $table->increments('id');
        $table->string('uuid')->unique();
        $table->timestamps();
        $table->softDeletes();
    });
    foreach (['comments' => 'author_uuid', 'files' => 'uploader_uuid'] as $table => $owner) {
        $schema->create($table, function ($table) use ($owner) {
            $table->increments('id');
            $table->string('uuid')->unique();
            $table->string('public_id')->nullable();
            $table->string('company_uuid')->nullable();
            $table->string($owner)->nullable();
            // A comment loads its replies with it
            $table->string('parent_comment_uuid')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
    }

    $db = $capsule->getConnection('mysql');
    $db->table('comments')->insert([
        ['uuid' => 'comment-own', 'public_id' => 'comment_own', 'company_uuid' => 'company-1', 'author_uuid' => 'driver-user'],
        ['uuid' => 'comment-other', 'public_id' => 'comment_other', 'company_uuid' => 'company-1', 'author_uuid' => 'dispatcher-user'],
        ['uuid' => 'comment-elsewhere', 'public_id' => 'comment_elsewhere', 'company_uuid' => 'company-2', 'author_uuid' => 'someone-else'],
    ]);
    $db->table('files')->insert([
        ['uuid' => 'file-own', 'public_id' => 'file_own', 'company_uuid' => 'company-1', 'uploader_uuid' => 'driver-user'],
        ['uuid' => 'file-other', 'public_id' => 'file_other', 'company_uuid' => 'company-1', 'uploader_uuid' => 'dispatcher-user'],
    ]);

    session(['company' => 'company-1', 'user' => 'driver-user']);

    return $capsule;
}

/** A person signing in on the public API: a driver unless told otherwise. */
function gate_personal_access_token_person(string $type = 'driver', bool $administrator = false): Fleetbase\Models\User
{
    $user = new class extends Fleetbase\Models\User {
        public bool $administrator = false;

        public function hasRole($roles, ?string $guard = null): bool
        {
            return $this->administrator && $roles === 'Administrator';
        }
    };
    $user->setRawAttributes(['uuid' => 'driver-user', 'type' => $type]);
    $user->administrator = $administrator;

    return $user;
}

/** A public API request routed to a core v1 controller, signed with a person's token (a driver's by default) unless told otherwise. */
function gate_personal_access_token_request(?string $action, array $parameters = [], bool|Fleetbase\Models\User $personal = true, string $method = 'GET'): Request
{
    $request = Request::create('/v1/test', $method);
    if ($action !== null) {
        $route             = new Route([$method], 'v1/test/{id?}', str_contains($action, '@') ? ['uses' => $action, 'controller' => $action] : fn () => null);
        $route->parameters = $parameters;
        $request->setRouteResolver(fn () => $route);
    }
    if ($personal) {
        $token = new PersonalAccessToken();
        $token->setRelation('tokenable', $personal instanceof Fleetbase\Models\User ? $personal : gate_personal_access_token_person());
        Auth::markPersonalAccessToken($request, $token);
    }

    return $request;
}

function gate_personal_access_token_handle(Request $request): JsonResponse
{
    return (new GatePersonalAccessToken())->handle($request, fn () => new JsonResponse(['passed' => true]));
}

function gate_personal_access_token_gates(?array $gates = null): array
{
    $property = new ReflectionProperty(GatePersonalAccessToken::class, 'gates');
    $property->setAccessible(true);
    $current = $property->getValue();
    if ($gates !== null) {
        $property->setValue(null, $gates);
    }

    return $current;
}

beforeEach(function () {
    $this->gatesBefore = gate_personal_access_token_gates([]);
});

afterEach(function () {
    gate_personal_access_token_gates($this->gatesBefore);
    session()->flush();
    EloquentModel::clearBootedModels();
    Facade::clearResolvedInstances();
});

test('the token gate leaves organisation key requests alone and knows a personal token by the request', function () {
    gate_personal_access_token_database();
    $v1 = 'Fleetbase\\Http\\Controllers\\Api\\v1\\';

    $keyRequest      = gate_personal_access_token_request($v1 . 'WebhookEndpointController@query', [], false);
    $personalRequest = gate_personal_access_token_request($v1 . 'WebhookEndpointController@query');

    expect(Auth::isPersonalAccessTokenRequest($keyRequest))->toBeFalse()
        ->and(Auth::isPersonalAccessTokenRequest($personalRequest))->toBeTrue()
        ->and(Auth::personalAccessToken($personalRequest))->toBeInstanceOf(PersonalAccessToken::class)
        ->and(gate_personal_access_token_handle($keyRequest)->getData(true))->toBe(['passed' => true]);

    // Without an argument the current request is read
    Container::getInstance()->instance('request', $personalRequest);
    expect(Auth::isPersonalAccessTokenRequest())->toBeTrue();

    // Clearing the mark makes it an ordinary request again
    Auth::markPersonalAccessToken($personalRequest, null);
    expect(Auth::isPersonalAccessTokenRequest($personalRequest))->toBeFalse();
});

test('the token gate asks the extensions\' gates first and the last registration under a name wins', function () {
    gate_personal_access_token_database();
    $seen = [];

    GatePersonalAccessToken::register('fleetops', fn () => GatePersonalAccessToken::refuse('first version'));
    GatePersonalAccessToken::register('fleetops', function (Request $request) use (&$seen) {
        $seen[] = GatePersonalAccessToken::actionOf($request);

        return str_ends_with((string) GatePersonalAccessToken::actionOf($request), '@refuse') ? GatePersonalAccessToken::refuse('Drivers cannot do that.') : null;
    });

    $refused = gate_personal_access_token_handle(gate_personal_access_token_request('Fleetbase\\FleetOps\\Http\\Controllers\\Api\\v1\\OrderController@refuse'));
    $passed  = gate_personal_access_token_handle(gate_personal_access_token_request('\\Fleetbase\\FleetOps\\Http\\Controllers\\Api\\v1\\OrderController@find'));

    expect($refused->getStatusCode())->toBe(403)
        ->and($refused->getData(true))->toBe(['error' => 'Drivers cannot do that.'])
        // Another package's routes are not core's to judge
        ->and($passed->getData(true))->toBe(['passed' => true])
        ->and($seen)->toBe([
            'Fleetbase\\FleetOps\\Http\\Controllers\\Api\\v1\\OrderController@refuse',
            'Fleetbase\\FleetOps\\Http\\Controllers\\Api\\v1\\OrderController@find',
        ]);
});

test('the token gate passes requests it cannot place on a core route', function () {
    gate_personal_access_token_database();

    $noRoute = gate_personal_access_token_request(null);
    $closure = gate_personal_access_token_request('closure');

    expect(GatePersonalAccessToken::actionOf($noRoute))->toBeNull()
        ->and(GatePersonalAccessToken::actionOf($closure))->toBeNull()
        ->and(gate_personal_access_token_handle($noRoute)->getData(true))->toBe(['passed' => true])
        ->and(gate_personal_access_token_handle($closure)->getData(true))->toBe(['passed' => true])
        ->and(gate_personal_access_token_handle(gate_personal_access_token_request('Fleetbase\\Http\\Controllers\\Api\\v1\\OrganizationController@current'))->getData(true))->toBe(['passed' => true]);
});

test('the token gate keeps webhook endpoints to the organisation key and lists of comments and files closed', function () {
    gate_personal_access_token_database();
    $v1 = 'Fleetbase\\Http\\Controllers\\Api\\v1\\';

    $webhooks = gate_personal_access_token_handle(gate_personal_access_token_request($v1 . 'WebhookEndpointController@create', [], true, 'POST'));
    $comments = gate_personal_access_token_handle(gate_personal_access_token_request($v1 . 'CommentController@query'));
    $files    = gate_personal_access_token_handle(gate_personal_access_token_request($v1 . 'FileController@query'));

    expect($webhooks->getStatusCode())->toBe(403)
        ->and($webhooks->getData(true)['error'])->toBe('Webhook endpoints are managed with the organization\'s API key, not a personal sign-in.')
        ->and($comments->getStatusCode())->toBe(403)
        ->and($comments->getData(true)['error'])->toBe('Comments are read through what they are on (for example an order\'s comments), not listed.')
        ->and($files->getStatusCode())->toBe(403)
        ->and($files->getData(true)['error'])->toBe('Files are not listed for a personal sign-in.');
});

test('the token gate lets a person open change and delete only their own comments', function () {
    gate_personal_access_token_database();
    $comment = fn (string $method, string $id) => gate_personal_access_token_handle(gate_personal_access_token_request('Fleetbase\\Http\\Controllers\\Api\\v1\\CommentController@' . $method, ['id' => $id]));

    expect($comment('find', 'comment_own')->getData(true))->toBe(['passed' => true])
        ->and($comment('update', 'comment-own')->getData(true))->toBe(['passed' => true])
        ->and($comment('find', 'comment_other')->getData(true))->toBe(['error' => 'Only the person who wrote this comment can open it here.'])
        ->and($comment('delete', 'comment-other')->getData(true))->toBe(['error' => 'Only the person who wrote this comment can change or delete it.'])
        // Not in this organisation, or not there at all: the controller answers 404
        ->and($comment('find', 'comment_elsewhere')->getData(true))->toBe(['passed' => true])
        ->and($comment('find', '')->getData(true))->toBe(['passed' => true])
        // Creating is left to the controller
        ->and($comment('create', '')->getData(true))->toBe(['passed' => true]);
});

test('the token gate lets a person open download change and delete only files they uploaded', function () {
    gate_personal_access_token_database();
    $file = fn (string $method, string $id) => gate_personal_access_token_handle(gate_personal_access_token_request('Fleetbase\\Http\\Controllers\\Api\\v1\\FileController@' . $method, ['id' => $id]));

    expect($file('download', 'file_own')->getData(true))->toBe(['passed' => true])
        ->and($file('find', 'file_other')->getData(true))->toBe(['error' => 'Only the person who uploaded this file can open it here.'])
        ->and($file('download', 'file-other')->getData(true))->toBe(['error' => 'Only the person who uploaded this file can open it here.'])
        ->and($file('update', 'file_other')->getData(true))->toBe(['error' => 'Only the person who uploaded this file can change or delete it.'])
        ->and($file('delete', 'file_missing')->getData(true))->toBe(['passed' => true])
        ->and($file('create', '')->getData(true))->toBe(['passed' => true]);
});

test('the token gate keeps the organization key\'s reach to drivers and full administrators', function () {
    gate_personal_access_token_database();
    $order  = 'Fleetbase\\FleetOps\\Http\\Controllers\\Api\\v1\\OrderController@delete';
    $asUser = fn (Fleetbase\Models\User $user, string $action) => gate_personal_access_token_handle(gate_personal_access_token_request($action, ['id' => 'order_1'], $user, 'DELETE'));

    $limitedMember = $asUser(gate_personal_access_token_person('user'), $order);
    $customer      = $asUser(gate_personal_access_token_person('customer'), $order);

    // The report: a console member with a limited role, using their own sign-in token on the
    // public API, and a customer's token the same way. Both would get the organization key's reach.
    expect($limitedMember->getStatusCode())->toBe(403)
        ->and($limitedMember->getData(true)['error'])->toContain('needs the organization\'s API key')
        ->and($customer->getStatusCode())->toBe(403)
        // Drivers are scoped by FleetOps; administrators can do all of it in the console anyway
        ->and($asUser(gate_personal_access_token_person('driver'), $order)->getData(true))->toBe(['passed' => true])
        ->and($asUser(gate_personal_access_token_person('admin'), $order)->getData(true))->toBe(['passed' => true])
        ->and($asUser(gate_personal_access_token_person('user', true), $order)->getData(true))->toBe(['passed' => true])
        // A customer can't hold the Administrator role
        ->and($asUser(gate_personal_access_token_person('customer', true), $order)->getStatusCode())->toBe(403);
});

test('the token gate keeps the organization key\'s reach from a member whose roles cannot be looked up', function () {
    gate_personal_access_token_database();
    $member = new class extends Fleetbase\Models\User {
        public function hasRole($roles, ?string $guard = null): bool
        {
            throw new RuntimeException('roles unavailable');
        }
    };
    $member->setRawAttributes(['uuid' => 'driver-user', 'type' => 'user']);

    $response = gate_personal_access_token_handle(gate_personal_access_token_request('Fleetbase\\FleetOps\\Http\\Controllers\\Api\\v1\\OrderController@delete', ['id' => 'order_1'], $member, 'DELETE'));

    expect($response->getStatusCode())->toBe(403)
        ->and($response->getData(true)['error'])->toContain('needs the organization\'s API key');
});

test('the token gate leaves anyone\'s own token the routes that act as that person', function () {
    gate_personal_access_token_database();
    $member = fn (string $action, array $parameters = []) => gate_personal_access_token_handle(gate_personal_access_token_request($action, $parameters, gate_personal_access_token_person('user')));
    $v1     = 'Fleetbase\\Http\\Controllers\\Api\\v1\\';

    expect($member($v1 . 'OrganizationController@getCurrent')->getData(true))->toBe(['passed' => true])
        ->and($member($v1 . 'ChatChannelController@query')->getData(true))->toBe(['passed' => true])
        ->and($member($v1 . 'FileController@find', ['id' => 'file_own'])->getData(true))->toBe(['passed' => true])
        ->and($member('Fleetbase\\Http\\Controllers\\SocketAuthController@apiToken')->getData(true))->toBe(['passed' => true])
        // Still only their own files, and still no webhook endpoints
        ->and($member($v1 . 'FileController@find', ['id' => 'file_other'])->getStatusCode())->toBe(403)
        ->and($member($v1 . 'WebhookEndpointController@query')->getStatusCode())->toBe(403)
        // A request the gate can't place on a route is refused rather than let through
        ->and($member('closure')->getStatusCode())->toBe(403);
});
