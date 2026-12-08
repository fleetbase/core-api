<?php

use Fleetbase\Services\UserDeletionService;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Connection;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;

class UserDeletionServiceFixture extends UserDeletionService
{
    public array $references = [];

    public array $dependents = [];

    public array $tables = [];

    protected function databaseName(): string
    {
        return 'fleetbase_test';
    }

    protected function discoverUserReferences(string $database): array
    {
        return $this->references;
    }

    protected function discoverReferencesTo(string $schema, string $table): array
    {
        return $this->dependents[$table] ?? [];
    }

    protected function tableExists(string $schema, string $table): bool
    {
        return in_array($table, $this->tables, true);
    }

    protected function qualifiedTable(string $schema, string $table): string
    {
        return $table;
    }
}

class UserDeletionMetadataConnection extends Connection
{
    public array $selectResults = [];

    public mixed $selectOneResult = null;

    public function select($query, $bindings = [], $useReadPdo = true)
    {
        return array_shift($this->selectResults) ?? [];
    }

    public function selectOne($query, $bindings = [], $useReadPdo = true)
    {
        return $this->selectOneResult;
    }
}

class UserDeletionMetadataService extends UserDeletionService
{
    public function references(string $database): array
    {
        return $this->discoverUserReferences($database);
    }

    public function referencesTo(string $schema, string $table): array
    {
        return $this->discoverReferencesTo($schema, $table);
    }

    public function exists(string $schema, string $table): bool
    {
        return $this->tableExists($schema, $table);
    }

    public function qualify(string $schema, string $table): string
    {
        return $this->qualifiedTable($schema, $table);
    }

    public function currentDatabase(): string
    {
        return $this->databaseName();
    }
}

function user_deletion_fixture(): array
{
    $container  = bind_test_container();
    $connection = [
        'driver'                  => 'sqlite',
        'database'                => ':memory:',
        'prefix'                  => '',
        'foreign_key_constraints' => true,
    ];
    $capsule = new Capsule($container);
    $capsule->addConnection($connection);
    $capsule->setEventDispatcher(new Dispatcher($container));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    $container->instance('db', $capsule->getDatabaseManager());
    Facade::clearResolvedInstances();

    $schema = $capsule->getConnection()->getSchemaBuilder();
    $schema->create('users', function ($table) {
        $table->increments('id');
        $table->string('uuid')->unique();
        $table->string('email')->nullable();
        $table->string('name')->nullable();
    });
    foreach (['contacts', 'drivers'] as $tableName) {
        $schema->create($tableName, function ($table) {
            $table->increments('id');
            $table->string('uuid')->unique();
            $table->string('user_uuid')->nullable();
        });
    }
    $schema->create('orders', function ($table) {
        $table->increments('id');
        $table->string('uuid')->unique();
        $table->string('customer_uuid')->nullable();
        $table->string('customer_type')->nullable();
        $table->string('driver_assigned_uuid')->nullable();
    });
    $schema->create('company_users', function ($table) {
        $table->increments('id');
        $table->string('uuid')->unique();
        $table->string('user_uuid')->nullable();
    });
    $schema->create('api_credentials', function ($table) {
        $table->increments('id');
        $table->string('user_uuid')->nullable();
    });
    foreach (['model_has_roles', 'model_has_permissions', 'model_has_policies'] as $tableName) {
        $schema->create($tableName, function ($table) {
            $table->increments('id');
            $table->string('model_uuid');
        });
    }
    foreach (['invites', 'companies', 'order_configs', 'networks'] as $tableName) {
        $schema->create($tableName, function ($table) use ($tableName) {
            $table->increments('id');
            $column = match ($tableName) {
                'companies'     => 'owner_uuid',
                'order_configs' => 'author_uuid',
                default         => 'created_by_uuid',
            };
            $table->string($column)->nullable();
        });
    }
    $schema->create('required_audits', function ($table) {
        $table->increments('id');
        $table->string('actor_uuid');
    });
    $schema->create('cascade_logs', function ($table) {
        $table->increments('id');
        $table->string('actor_uuid');
    });

    $db = $capsule->getConnection();
    $db->table('users')->insert([
        ['uuid' => '11111111-1111-4111-8111-111111111111', 'email' => 'shiv@fleetbase.io', 'name' => 'Shiv One'],
        ['uuid' => '22222222-2222-4222-8222-222222222222', 'email' => 'other@fleetbase.io', 'name' => 'Other'],
    ]);
    $db->table('contacts')->insert(['uuid' => 'contact-1', 'user_uuid' => '11111111-1111-4111-8111-111111111111']);
    $db->table('drivers')->insert(['uuid' => 'driver-1', 'user_uuid' => '11111111-1111-4111-8111-111111111111']);
    $db->table('orders')->insert(['uuid' => 'order-1', 'customer_uuid' => 'contact-1', 'customer_type' => 'Fleetbase\\FleetOps\\Models\\Contact', 'driver_assigned_uuid' => 'driver-1']);
    $db->table('company_users')->insert(['uuid' => 'company-user-1', 'user_uuid' => '11111111-1111-4111-8111-111111111111']);
    $db->table('api_credentials')->insert(['user_uuid' => '11111111-1111-4111-8111-111111111111']);
    $db->table('model_has_roles')->insert(['model_uuid' => 'company-user-1']);
    $db->table('model_has_permissions')->insert(['model_uuid' => '11111111-1111-4111-8111-111111111111']);
    $db->table('model_has_policies')->insert(['model_uuid' => 'unrelated-model']);
    $db->table('invites')->insert(['created_by_uuid' => '11111111-1111-4111-8111-111111111111']);
    $db->table('networks')->insert(['created_by_uuid' => '11111111-1111-4111-8111-111111111111']);
    $db->table('companies')->insert(['owner_uuid' => '11111111-1111-4111-8111-111111111111']);
    $db->table('order_configs')->insert(['author_uuid' => '11111111-1111-4111-8111-111111111111']);

    $service             = new UserDeletionServiceFixture($db);
    $service->tables     = ['company_users', 'contacts', 'drivers', 'orders', 'model_has_roles', 'model_has_permissions', 'model_has_policies'];
    $service->references = [
        ['schema' => 'fleetbase_test', 'table' => 'company_users', 'column' => 'user_uuid', 'nullable' => true, 'delete_rule' => 'NO ACTION'],
        ['schema' => 'fleetbase_test', 'table' => 'api_credentials', 'column' => 'user_uuid', 'nullable' => true, 'delete_rule' => 'CASCADE'],
        ['schema' => 'fleetbase_test', 'table' => 'contacts', 'column' => 'user_uuid', 'nullable' => true, 'delete_rule' => 'CASCADE'],
        ['schema' => 'fleetbase_test', 'table' => 'drivers', 'column' => 'user_uuid', 'nullable' => true, 'delete_rule' => 'CASCADE'],
        ['schema' => 'fleetbase_test', 'table' => 'invites', 'column' => 'created_by_uuid', 'nullable' => true, 'delete_rule' => 'NO ACTION'],
        ['schema' => 'fleetbase_test_storefront', 'table' => 'networks', 'column' => 'created_by_uuid', 'nullable' => true, 'delete_rule' => 'NO ACTION'],
        ['schema' => 'fleetbase_test', 'table' => 'companies', 'column' => 'owner_uuid', 'nullable' => true, 'delete_rule' => 'CASCADE'],
        ['schema' => 'fleetbase_test', 'table' => 'order_configs', 'column' => 'author_uuid', 'nullable' => true, 'delete_rule' => 'CASCADE'],
        ['schema' => 'fleetbase_test', 'table' => 'cascade_logs', 'column' => 'actor_uuid', 'nullable' => false, 'delete_rule' => 'CASCADE'],
    ];

    return [$service, $db];
}

function user_deletion_dependent(string $table, string $column, bool $nullable, string $rule): array
{
    return [
        'schema'            => 'fleetbase_test',
        'table'             => $table,
        'column'            => $column,
        'referenced_column' => 'uuid',
        'nullable'          => $nullable,
        'delete_rule'       => $rule,
    ];
}

/**
 * The base fixture plus rows that point at the rows a deletion removes, with
 * real foreign keys so an unresolved reference fails the delete as MySQL would.
 */
function user_deletion_dependents_fixture(): array
{
    [$service, $db] = user_deletion_fixture();
    $uuid           = '11111111-1111-4111-8111-111111111111';
    $other          = '22222222-2222-4222-8222-222222222222';
    $schema         = $db->getSchemaBuilder();

    foreach (['chat_participants', 'dashboards'] as $tableName) {
        $schema->create($tableName, function ($table) {
            $table->increments('id');
            $table->string('uuid')->unique();
            $table->string('user_uuid')->nullable();
        });
    }
    $schema->create('chat_receipts', function ($table) {
        $table->increments('id');
        $table->string('participant_uuid')->nullable();
        $table->foreign('participant_uuid')->references('uuid')->on('chat_participants');
    });
    $schema->create('chat_messages', function ($table) {
        $table->increments('id');
        $table->string('content');
        $table->string('sender_uuid')->nullable();
        $table->foreign('sender_uuid')->references('uuid')->on('chat_participants');
    });
    $schema->create('dashboard_widgets', function ($table) {
        $table->increments('id');
        $table->string('uuid')->unique();
        $table->string('dashboard_uuid');
        $table->foreign('dashboard_uuid')->references('uuid')->on('dashboards')->onDelete('cascade');
    });
    $schema->create('widget_notes', function ($table) {
        $table->increments('id');
        $table->string('widget_uuid')->nullable();
        $table->foreign('widget_uuid')->references('uuid')->on('dashboard_widgets');
    });
    $schema->create('entities', function ($table) {
        $table->increments('id');
        $table->string('driver_assigned_uuid')->nullable();
    });
    $schema->create('participant_ledgers', function ($table) {
        $table->increments('id');
        $table->string('participant_uuid');
    });
    $schema->create('folders', function ($table) {
        $table->increments('id');
        $table->string('uuid')->unique();
        $table->string('user_uuid')->nullable();
        $table->string('parent_uuid')->nullable();
    });

    $db->table('chat_participants')->insert([
        ['uuid' => 'participant-1', 'user_uuid' => $uuid],
        ['uuid' => 'participant-2', 'user_uuid' => $other],
    ]);
    $db->table('chat_receipts')->insert([['participant_uuid' => 'participant-1'], ['participant_uuid' => 'participant-2']]);
    $db->table('chat_messages')->insert([
        ['content' => 'from the deleted user', 'sender_uuid' => 'participant-1'],
        ['content' => 'from someone else', 'sender_uuid' => 'participant-2'],
    ]);
    $db->table('dashboards')->insert(['uuid' => 'dashboard-1', 'user_uuid' => $uuid]);
    $db->table('dashboard_widgets')->insert(['uuid' => 'widget-1', 'dashboard_uuid' => 'dashboard-1']);
    $db->table('widget_notes')->insert(['widget_uuid' => 'widget-1']);
    $db->table('entities')->insert(['driver_assigned_uuid' => 'driver-1']);

    $service->tables[]   = 'entities';
    $service->references = array_merge($service->references, [
        ['schema' => 'fleetbase_test', 'table' => 'chat_participants', 'column' => 'user_uuid', 'nullable' => true, 'delete_rule' => 'NO ACTION'],
        ['schema' => 'fleetbase_test', 'table' => 'dashboards', 'column' => 'user_uuid', 'nullable' => true, 'delete_rule' => 'NO ACTION'],
    ]);

    $service->dependents = [
        'chat_participants' => [
            user_deletion_dependent('chat_receipts', 'participant_uuid', true, 'NO ACTION'),
            user_deletion_dependent('chat_messages', 'sender_uuid', true, 'NO ACTION'),
        ],
        'dashboards'        => [user_deletion_dependent('dashboard_widgets', 'dashboard_uuid', false, 'CASCADE')],
        'dashboard_widgets' => [user_deletion_dependent('widget_notes', 'widget_uuid', true, 'NO ACTION')],
        'drivers'           => [
            user_deletion_dependent('orders', 'driver_assigned_uuid', true, 'CASCADE'),
            user_deletion_dependent('entities', 'driver_assigned_uuid', true, 'CASCADE'),
        ],
    ];

    return [$service, $db];
}

afterEach(function () {
    Facade::clearResolvedInstances();
});

it('finds users by email or UUID and returns an empty plan for no UUIDs', function () {
    [$service] = user_deletion_fixture();

    expect($service->findUsers('shiv@fleetbase.io')->pluck('uuid')->all())->toBe(['11111111-1111-4111-8111-111111111111'])
        ->and($service->findUsers(null, ['22222222-2222-4222-8222-222222222222'])->pluck('email')->all())->toBe(['other@fleetbase.io'])
        ->and($service->plan([]))->toBe([
            'userUuids' => [],
            'actions'   => [],
            'blockers'  => [],
        ]);
});

it('plans cross-schema deletion nulling and cascade impact without duplicates', function () {
    [$service, $db]        = user_deletion_fixture();
    $uuid                  = '11111111-1111-4111-8111-111111111111';
    $service->references[] = $service->references[0];

    $plan       = $service->plan([$uuid, $uuid, null]);
    $actionKeys = collect($plan['actions'])->map(fn ($action) => $action['table'] . '.' . $action['column'] . ':' . $action['action'])->all();

    expect($plan['contactUuids'])->toBe(['contact-1'])
        ->and($plan['companyUserUuids'])->toBe(['company-user-1'])
        ->and($plan['driverUuids'])->toBe(['driver-1'])
        ->and($plan['blockers'])->toBe([])
        ->and($actionKeys)->toContain('orders.customer_uuid:null')
        ->and($actionKeys)->toContain('orders.driver_assigned_uuid:null')
        ->and($actionKeys)->toContain('networks.created_by_uuid:null')
        ->and($actionKeys)->toContain('companies.owner_uuid:null')
        ->and($actionKeys)->toContain('order_configs.author_uuid:null')
        ->and($actionKeys)->toContain('api_credentials.user_uuid:delete')
        ->and($actionKeys)->toContain('model_has_roles.model_uuid:delete')
        ->and($actionKeys)->toContain('cascade_logs.actor_uuid:cascade')
        ->and(collect($actionKeys)->filter(fn ($key) => $key === 'company_users.user_uuid:delete')->count())->toBe(1)
        ->and($db->table('users')->count())->toBe(2);
});

it('blocks restrictive non-nullable references and rolls back execution', function () {
    [$service, $db]        = user_deletion_fixture();
    $uuid                  = '11111111-1111-4111-8111-111111111111';
    $service->references[] = ['schema' => 'fleetbase_test', 'table' => 'required_audits', 'column' => 'actor_uuid', 'nullable' => false, 'delete_rule' => 'RESTRICT'];
    $db->table('required_audits')->insert(['actor_uuid' => $uuid]);

    expect(fn () => $service->execute([$uuid]))
        ->toThrow(RuntimeException::class, 'fleetbase_test.required_audits.actor_uuid')
        ->and($db->table('users')->where('uuid', $uuid)->exists())->toBeTrue()
        ->and($db->table('contacts')->where('user_uuid', $uuid)->exists())->toBeTrue();
});

it('executes the complete cleanup while preserving business records', function () {
    [$service, $db] = user_deletion_fixture();
    $uuid           = '11111111-1111-4111-8111-111111111111';

    $result = $service->execute([$uuid]);
    $order  = $db->table('orders')->where('uuid', 'order-1')->first();

    expect($result['users_deleted'])->toBe(1)
        ->and(collect($result['actions'])->where('action', 'cascade')->first()['affected'])->toBe(0)
        ->and($db->table('users')->where('uuid', $uuid)->exists())->toBeFalse()
        ->and($db->table('users')->where('email', 'other@fleetbase.io')->exists())->toBeTrue()
        ->and($db->table('contacts')->count())->toBe(0)
        ->and($db->table('drivers')->count())->toBe(0)
        ->and($db->table('company_users')->count())->toBe(0)
        ->and($db->table('api_credentials')->count())->toBe(0)
        ->and($db->table('model_has_roles')->count())->toBe(0)
        ->and($db->table('model_has_permissions')->count())->toBe(0)
        ->and($db->table('model_has_policies')->where('model_uuid', 'unrelated-model')->exists())->toBeTrue()
        ->and($order->customer_uuid)->toBeNull()
        ->and($order->customer_type)->toBeNull()
        ->and($order->driver_assigned_uuid)->toBeNull()
        ->and($db->table('invites')->value('created_by_uuid'))->toBeNull()
        ->and($db->table('networks')->value('created_by_uuid'))->toBeNull()
        ->and($db->table('companies')->value('owner_uuid'))->toBeNull()
        ->and($db->table('order_configs')->value('author_uuid'))->toBeNull();
});

it('handles installations without Fleet-Ops tables', function () {
    [$service]       = user_deletion_fixture();
    $service->tables = [];

    $plan = $service->plan(['11111111-1111-4111-8111-111111111111']);

    expect($plan['contactUuids'])->toBe([])
        ->and($plan['companyUserUuids'])->toBe([])
        ->and($plan['driverUuids'])->toBe([])
        ->and(collect($plan['actions'])->where('table', 'orders')->count())->toBe(0);
});

it('sorts database cascades after explicit deletion actions', function () {
    [$service]           = user_deletion_fixture();
    $service->tables     = [];
    $service->references = [
        ['schema' => 'fleetbase_test', 'table' => 'cascade_logs', 'column' => 'actor_uuid', 'nullable' => false, 'delete_rule' => 'CASCADE'],
        ['schema' => 'fleetbase_test', 'table' => 'company_users', 'column' => 'user_uuid', 'nullable' => true, 'delete_rule' => 'NO ACTION'],
    ];

    $plan = $service->plan(['11111111-1111-4111-8111-111111111111']);

    expect(array_column($plan['actions'], 'action'))->toBe(['delete', 'cascade']);
});

it('discovers MySQL cross-schema references and validates identifiers', function () {
    $pdo                       = new PDO('sqlite::memory:');
    $connection                = new UserDeletionMetadataConnection($pdo, 'fleetbase_production');
    $connection->selectResults = [
        [
            (object) ['table_schema' => 'fleetbase_production_storefront', 'table_name' => 'networks', 'column_name' => 'created_by_uuid', 'is_nullable' => 'YES', 'delete_rule' => 'NO ACTION'],
            (object) ['table_schema' => 'fleetbase_production', 'table_name' => 'company_users', 'column_name' => 'user_uuid', 'is_nullable' => 'YES', 'delete_rule' => 'CASCADE'],
        ],
        [
            (object) ['table_schema' => 'fleetbase_production', 'table_name' => 'company_users', 'column_name' => 'user_uuid', 'is_nullable' => 'YES'],
        ],
    ];
    $connection->selectOneResult = (object) ['exists' => 1];
    $service                     = new UserDeletionMetadataService($connection);

    expect($service->references('fleetbase_production'))->toBe([
        ['schema' => 'fleetbase_production_storefront', 'table' => 'networks', 'column' => 'created_by_uuid', 'nullable' => true, 'delete_rule' => 'NO ACTION'],
        ['schema' => 'fleetbase_production', 'table' => 'company_users', 'column' => 'user_uuid', 'nullable' => true, 'delete_rule' => 'NO ACTION'],
    ])->and($service->exists('fleetbase_production', 'users'))->toBeTrue()
        ->and($service->qualify('fleetbase_production', 'users'))->toBe('fleetbase_production.users')
        ->and($service->currentDatabase())->toBe('fleetbase_production')
        ->and(fn () => $service->qualify('fleetbase-production', 'users'))->toThrow(RuntimeException::class, 'Unsafe database identifier');
});

it('resolves rows that reference the rows a deletion removes', function () {
    [$service, $db] = user_deletion_dependents_fixture();
    $uuid           = '11111111-1111-4111-8111-111111111111';

    $result     = $service->execute([$uuid]);
    $actionKeys = collect($result['actions'])->map(fn ($action) => $action['table'] . '.' . $action['column'] . ':' . $action['action'])->values();

    expect($result['users_deleted'])->toBe(1)
        ->and($result['blockers'])->toBe([])
        // a read receipt goes with its participant; a message stays without a sender
        ->and($db->table('chat_participants')->pluck('uuid')->all())->toBe(['participant-2'])
        ->and($db->table('chat_receipts')->pluck('participant_uuid')->all())->toBe(['participant-2'])
        ->and($db->table('chat_messages')->count())->toBe(2)
        ->and($db->table('chat_messages')->where('content', 'from the deleted user')->value('sender_uuid'))->toBeNull()
        ->and($db->table('chat_messages')->where('content', 'from someone else')->value('sender_uuid'))->toBe('participant-2')
        // a cascade is reported, and what points at the cascaded rows is cleared first
        ->and($db->table('dashboards')->count())->toBe(0)
        ->and($db->table('dashboard_widgets')->count())->toBe(0)
        ->and($db->table('widget_notes')->value('widget_uuid'))->toBeNull()
        ->and($actionKeys)->toContain('dashboard_widgets.dashboard_uuid:cascade')
        ->and($actionKeys)->toContain('widget_notes.widget_uuid:null')
        // a column the plan already preserves is not reported as a cascade
        ->and($db->table('entities')->count())->toBe(1)
        ->and($db->table('entities')->value('driver_assigned_uuid'))->toBeNull()
        ->and($actionKeys)->toContain('entities.driver_assigned_uuid:null')
        ->and($actionKeys)->not->toContain('entities.driver_assigned_uuid:cascade')
        ->and($actionKeys)->not->toContain('orders.driver_assigned_uuid:cascade')
        // children are deleted before their parents
        ->and($actionKeys->search('chat_receipts.participant_uuid:delete'))->toBeLessThan($actionKeys->search('chat_participants.user_uuid:delete'));
});

it('blocks a required reference to a deleted row only when rows hold it', function () {
    [$service, $db]                           = user_deletion_dependents_fixture();
    $uuid                                     = '11111111-1111-4111-8111-111111111111';
    $required                                 = user_deletion_dependent('participant_ledgers', 'participant_uuid', false, 'RESTRICT');
    $service->dependents['chat_participants'] = [$required, $required];

    expect($service->plan([$uuid])['blockers'])->toBe([]);

    $db->table('participant_ledgers')->insert(['participant_uuid' => 'participant-1']);

    expect($service->plan([$uuid])['blockers'])->toBe(['fleetbase_test.participant_ledgers.participant_uuid'])
        ->and(fn () => $service->execute([$uuid]))->toThrow(RuntimeException::class, 'fleetbase_test.participant_ledgers.participant_uuid')
        ->and($db->table('chat_participants')->count())->toBe(2)
        ->and($db->table('users')->where('uuid', $uuid)->exists())->toBeTrue();
});

it('follows a self-referencing cascade until no new rows are reached', function () {
    [$service, $db] = user_deletion_dependents_fixture();
    $uuid           = '11111111-1111-4111-8111-111111111111';
    $db->table('folders')->insert([
        ['uuid' => 'folder-root', 'user_uuid' => $uuid, 'parent_uuid' => null],
        ['uuid' => 'folder-child', 'user_uuid' => null, 'parent_uuid' => 'folder-root'],
        ['uuid' => 'folder-grandchild', 'user_uuid' => null, 'parent_uuid' => 'folder-child'],
        ['uuid' => 'folder-unrelated', 'user_uuid' => null, 'parent_uuid' => null],
    ]);
    $service->references[]          = ['schema' => 'fleetbase_test', 'table' => 'folders', 'column' => 'user_uuid', 'nullable' => true, 'delete_rule' => 'NO ACTION'];
    $service->dependents['folders'] = [user_deletion_dependent('folders', 'parent_uuid', true, 'CASCADE')];

    $cascade = collect($service->plan([$uuid])['actions'])->firstWhere('column', 'parent_uuid');

    expect($cascade['action'])->toBe('cascade')
        ->and($cascade['match_values'])->toBe(['folder-root', 'folder-child', 'folder-grandchild'])
        ->and($cascade['count'])->toBe(2)
        ->and($cascade['depth'])->toBe(3);
});

it('discovers the foreign keys that point at a table', function () {
    $connection                = new UserDeletionMetadataConnection(new PDO('sqlite::memory:'), 'fleetbase_production');
    $connection->selectResults = [[
        (object) ['table_schema' => 'fleetbase_production', 'table_name' => 'chat_receipts', 'column_name' => 'participant_uuid', 'referenced_column' => 'uuid', 'is_nullable' => 'YES', 'delete_rule' => 'no action'],
        (object) ['table_schema' => 'fleetbase_production_storefront', 'table_name' => 'ledgers', 'column_name' => 'participant_uuid', 'referenced_column' => 'uuid', 'is_nullable' => 'NO', 'delete_rule' => 'CASCADE'],
    ]];

    expect((new UserDeletionMetadataService($connection))->referencesTo('fleetbase_production', 'chat_participants'))->toBe([
        ['schema' => 'fleetbase_production', 'table' => 'chat_receipts', 'column' => 'participant_uuid', 'referenced_column' => 'uuid', 'nullable' => true, 'delete_rule' => 'NO ACTION'],
        ['schema' => 'fleetbase_production_storefront', 'table' => 'ledgers', 'column' => 'participant_uuid', 'referenced_column' => 'uuid', 'nullable' => false, 'delete_rule' => 'CASCADE'],
    ]);
});
