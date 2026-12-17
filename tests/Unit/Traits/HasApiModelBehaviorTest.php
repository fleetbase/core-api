<?php

use Fleetbase\Exceptions\FleetbaseRequestValidationException;
use Fleetbase\Http\Filter\Filter;
use Fleetbase\Models\Model;
use Fleetbase\Traits\HasApiControllerBehavior;
use Fleetbase\Traits\HasApiModelBehavior;
use Fleetbase\Traits\HasApiModelCache;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;

class HasApiModelBehaviorCacheFake
{
    public array $store = [];

    public function tags(array|string $tags): self
    {
        return $this;
    }

    public function lock(string $name, int $seconds): object
    {
        return new class {
            public function block(int $seconds, callable $callback): mixed
            {
                return $callback();
            }
        };
    }

    public function remember(string $key, mixed $ttl, callable $callback): mixed
    {
        if (!array_key_exists($key, $this->store)) {
            $this->store[$key] = $callback();
        }

        return $this->store[$key];
    }

    public function flush(): bool
    {
        $this->store = [];

        return true;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->store[$key] ?? $default;
    }

    public function many(array $keys): array
    {
        return array_combine($keys, array_map(fn ($key) => $this->store[$key] ?? null, $keys));
    }

    public function put(string $key, mixed $value, mixed $ttl = null): bool
    {
        $this->store[$key] = $value;

        return true;
    }

    public function forget(string $key): bool
    {
        unset($this->store[$key]);

        return true;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->store);
    }

    public function increment(string $key): int
    {
        $this->store[$key] = ($this->store[$key] ?? 0) + 1;

        return $this->store[$key];
    }

    public function forever(string $key, mixed $value): bool
    {
        $this->store[$key] = $value;

        return true;
    }
}

class HasApiModelBehaviorResponseCacheFake
{
    public function clear(): bool
    {
        return true;
    }
}

class HasApiModelBehaviorControllerFake extends Controller
{
    public function index(): void
    {
    }
}

class HasApiModelBehaviorRouteFake
{
    public array $action = [
        'namespace' => '',
    ];

    public object $controller;

    public function __construct(private string $uri = 'api/v1/records')
    {
        $this->controller = new HasApiModelBehaviorControllerFake();
    }

    public function getAction(?string $key = null): string|array|null
    {
        $action = [
            'controller' => HasApiModelBehaviorControllerFake::class . '@index',
        ];

        return $key ? ($action[$key] ?? null) : $action;
    }

    public function getActionMethod(): string
    {
        return 'index';
    }

    public function uri(): string
    {
        return ltrim($this->uri, '/');
    }
}

class HasApiModelBehaviorRecord extends Model
{
    use HasApiModelBehavior;

    protected $table = 'api_model_behavior_records';

    protected $guarded = [];

    protected $fillable = [
        'uuid',
        'public_id',
        'company_uuid',
        'user_uuid',
        'created_by_uuid',
        'updated_by_uuid',
        'name',
        'status',
        'amount',
        'slug',
    ];

    protected $searchableColumns = [
        'uuid',
        'public_id',
        'company_uuid',
        'name',
        'status',
        'amount',
        'created_at',
        'updated_at',
    ];

    public function childItems(): HasMany
    {
        return $this->hasMany(HasApiModelBehaviorChild::class, 'record_uuid', 'uuid');
    }
}

class HasApiModelBehaviorPayloadRecord extends HasApiModelBehaviorRecord
{
    protected $payloadKey = 'apiModelBehaviorRecord';
}

class HasApiModelBehaviorNamedRecord extends HasApiModelBehaviorRecord
{
    protected $pluralName = 'contract records';

    protected $singularName = 'contract record';
}

class HasApiModelBehaviorSessionAgnosticRecord extends HasApiModelBehaviorRecord
{
    protected $sessionAgnosticColumns = ['company_uuid'];
}

class HasApiModelBehaviorDefaultSearchRecord extends HasApiModelBehaviorRecord
{
    protected $searchableColumns = [];
}

class HasApiModelBehaviorOptionRecord extends HasApiModelBehaviorRecord
{
    protected $option_key = 'uuid';

    protected $option_label = 'name';
}

class HasApiModelBehaviorInternalIdRecord extends HasApiModelBehaviorRecord
{
    protected $fillable = [
        'uuid',
        'public_id',
        'internal_id',
        'company_uuid',
        'name',
    ];
}

class HasApiModelBehaviorFilterParamRecord extends HasApiModelBehaviorRecord
{
    protected $filterParams = ['virtual_filter'];
}

class HasApiModelBehaviorFilteredRecord extends HasApiModelBehaviorRecord
{
    public function getFilter(): string
    {
        return HasApiModelBehaviorTestFilter::class;
    }
}

class HasApiModelBehaviorTestFilter extends Filter
{
    public function status(?string $status): void
    {
        if ($status) {
            $this->builder->where('status', $status);
        }
    }
}

/** A filter that owns tenant scoping and widens it to shared records with no company, like RoleFilter. */
class HasApiModelBehaviorTenantFilter extends Filter
{
    public function queryForInternal(): void
    {
        $this->builder->where(function ($query) {
            $query->where('company_uuid', $this->session->get('company'))->orWhereNull('company_uuid');
        });
    }
}

class HasApiModelBehaviorTenantFilteredRecord extends HasApiModelBehaviorRecord
{
    public function getFilter(): string
    {
        return HasApiModelBehaviorTenantFilter::class;
    }
}

/**
 * A filter that owns tenant scoping on public routes and spans companies there, like a
 * Storefront network listing the products of member stores from several organizations.
 */
class HasApiModelBehaviorPublicScopedFilter extends Filter
{
    public function queryForPublic(): void
    {
        $this->builder->whereIn('uuid', ['record-1', 'record-3']);
    }
}

class HasApiModelBehaviorPublicScopedRecord extends HasApiModelBehaviorRecord
{
    public function getFilter(): string
    {
        return HasApiModelBehaviorPublicScopedFilter::class;
    }
}

/** A filter with a parameter method that adds a top-level orWhere and no tenant method. */
class HasApiModelBehaviorOrWhereFilter extends Filter
{
    public function either(?string $status): void
    {
        $this->builder->where('amount', '>', 0)->orWhere('status', $status);
    }
}

class HasApiModelBehaviorOrWhereFilteredRecord extends HasApiModelBehaviorRecord
{
    public function getFilter(): string
    {
        return HasApiModelBehaviorOrWhereFilter::class;
    }
}

/** A controller whose before hooks change the input by reference, as fleetops' ContactController does. */
class HasApiModelBehaviorHookController
{
    use HasApiControllerBehavior;

    public array $seen = [];

    public function onBeforeCreate(Request $request, array &$input): void
    {
        unset($input['user_uuid']);
        $input['status'] = 'set-by-create-hook';
    }

    public function onBeforeUpdate(Request $request, $record, array &$input): void
    {
        unset($input['user_uuid']);
        $input['status'] = 'set-by-update-hook';
    }

    public function onAfterUpdate(Request $request, $record, array $input): void
    {
        $this->seen = $input;
    }

    public function callback(string $name): ?Closure
    {
        return $this->getControllerCallback($name);
    }
}

class HasApiModelBehaviorAppendedRecord extends HasApiModelBehaviorRecord
{
    protected $appends = ['computed_label'];

    public function getComputedLabelAttribute(): string
    {
        return 'computed';
    }
}

class HasApiModelBehaviorCachedRecord extends HasApiModelBehaviorRecord
{
    use HasApiModelCache;

    public function shouldUseCacheForTest(): bool
    {
        return $this->shouldUseCache();
    }
}

class HasApiModelBehaviorSoftDeletingCachedRecord extends HasApiModelBehaviorRecord
{
    use HasApiModelCache;
    use SoftDeletes;
}

class HasApiModelBehaviorDisabledCachedRecord extends HasApiModelBehaviorCachedRecord
{
    public bool $disableApiCache = true;
}

class HasApiModelBehaviorProbeRecord extends HasApiModelBehaviorRecord
{
    public function applyOptimizedFiltersForTest(Request $request, $builder)
    {
        return $this->applyOptimizedFilters($request, $builder);
    }
}

class HasApiModelBehaviorCustomCreationRecord extends HasApiModelBehaviorRecord
{
    protected $creationMethod = 'createFromContract';

    public function createFromContract(array $input): HasApiModelBehaviorRecord
    {
        $input['status'] = 'custom-created';

        return static::create($input);
    }
}

class HasApiModelBehaviorFailingUpdateRecord extends HasApiModelBehaviorRecord
{
    public function update(array $attributes = [], array $options = [])
    {
        throw new RuntimeException('database update exploded');
    }
}

class HasApiModelBehaviorRefusingUpdateRecord extends HasApiModelBehaviorRecord
{
    protected static function booted(): void
    {
        static::updating(function () {
            throw new FleetbaseRequestValidationException(['Record is locked and cannot be updated.']);
        });
    }
}

class HasApiModelBehaviorFailingBulkDeleteRecord extends HasApiModelBehaviorRecord
{
    public function where($column, $operator = null, $value = null, $boolean = 'and')
    {
        return new class {
            public function where($column, $operator = null, $value = null, $boolean = 'and'): self
            {
                return $this;
            }

            public function count(): int
            {
                return 1;
            }

            public function delete(): void
            {
                throw new RuntimeException('bulk delete exploded');
            }
        };
    }
}

class HasApiModelBehaviorSnakeRelationRecord extends Model
{
    use HasApiModelBehavior;

    protected $table = 'api_model_behavior_records';

    protected $guarded = [];

    protected $fillable = [
        'uuid',
        'public_id',
        'company_uuid',
        'name',
    ];

    public function child_items(): HasMany
    {
        return $this->hasMany(HasApiModelBehaviorChild::class, 'record_uuid', 'uuid');
    }
}

class HasApiModelBehaviorChild extends Model
{
    protected $table = 'api_model_behavior_children';

    protected $guarded = [];

    public $timestamps = false;
}

class HasApiModelBehaviorHiddenRecord extends HasApiModelBehaviorRecord
{
    protected $hidden = ['amount'];
}

/**
 * Mirrors fleetops' Order::dispatch(): a public method with no required arguments
 * that writes a row and would fire events. A request naming it must never run it.
 */
class HasApiModelBehaviorSideEffectRecord extends HasApiModelBehaviorRecord
{
    public static int $dispatched = 0;

    public function dispatch(bool $save = true)
    {
        static::$dispatched++;

        $this->forceFill(['uuid' => 'junk-' . static::$dispatched, 'name' => 'Junk dispatch'])->saveQuietly();

        return $this;
    }
}

function has_api_model_behavior_database(): Capsule
{
    EloquentModel::clearBootedModels();
    EloquentModel::unsetConnectionResolver();

    $connection = [
        'driver'   => 'sqlite',
        'database' => ':memory:',
        'prefix'   => '',
    ];

    $container = bind_test_container([
        'api.cache.enabled'          => false,
        'database.default'           => 'mysql',
        'database.connections.mysql' => $connection,
        'fleetbase.connection.db'    => 'mysql',
    ]);
    $container->instance('cache', new HasApiModelBehaviorCacheFake());
    $container->instance('responsecache', new HasApiModelBehaviorResponseCacheFake());
    Cache::swap($container->make('cache'));

    $capsule = new Capsule($container);
    $capsule->addConnection($connection, 'mysql');
    $capsule->setEventDispatcher(new Dispatcher($container));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();
    $capsule->getDatabaseManager()->setDefaultConnection('mysql');
    $container->instance('db', $capsule->getDatabaseManager());
    $container->instance('db.schema', $capsule->getConnection('mysql')->getSchemaBuilder());
    Facade::clearResolvedInstance('db');
    Facade::clearResolvedInstance('schema');

    $schema = $capsule->getConnection('mysql')->getSchemaBuilder();
    $schema->create('api_model_behavior_records', function ($table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable()->index();
        $table->string('internal_id')->nullable()->index();
        $table->string('company_uuid')->nullable()->index();
        $table->string('user_uuid')->nullable();
        $table->string('created_by_uuid')->nullable();
        $table->string('updated_by_uuid')->nullable();
        $table->string('name')->nullable();
        $table->string('status')->nullable();
        $table->integer('amount')->default(0);
        $table->string('slug')->nullable();
        $table->softDeletes();
        $table->timestamps();
    });
    $schema->create('api_model_behavior_children', function ($table) {
        $table->increments('id');
        $table->string('record_uuid')->nullable()->index();
        $table->string('name')->nullable();
        $table->timestamp('deleted_at')->nullable();
    });
    $schema->create('users', function ($table) {
        $table->string('uuid')->primary();
        $table->string('company_uuid')->nullable();
        $table->string('name')->nullable();
        $table->string('type')->nullable();
        $table->timestamp('deleted_at')->nullable();
    });
    $schema->create('directives', function ($table) {
        $table->increments('id');
        $table->string('uuid')->nullable();
        $table->string('permission_uuid')->nullable();
        $table->string('subject_uuid')->nullable();
        $table->string('subject_type')->nullable();
        $table->timestamp('deleted_at')->nullable();
    });

    return $capsule;
}

function has_api_model_behavior_request(array $input = [], string $uri = '/api/v1/records', string $method = 'GET'): Request
{
    if (!Request::hasMacro('or')) {
        Request::macro('or', function (array $params = [], mixed $default = null): mixed {
            foreach ($params as $param) {
                if ($this->has($param)) {
                    return $this->input($param);
                }
            }

            return $default;
        });
    }

    if (!Request::hasMacro('inputArray')) {
        Request::macro('inputArray', function (string $key, array $default = []): array {
            $value = $this->input($key, $default);

            if (is_string($value) && str_contains($value, ',')) {
                return explode(',', $value);
            }

            return (array) $value;
        });
    }

    Request::macro('getController', function (): object {
        return new class {
        };
    });

    if (!Request::hasMacro('getFilters')) {
        Request::macro('getFilters', function (?array $additionalFilters = []): array {
            $filters = [
                'within',
                'with',
                'without',
                'without_relations',
                'coords',
                'boundary',
                'page',
                'offset',
                'limit',
                'per_page',
                'query',
                'searchQuery',
                'columns',
                'distinct',
                'sort',
                'before',
                'after',
                'on',
                'global',
            ];

            return $this->except(array_merge($filters, $additionalFilters ?? []));
        });
    }

    $request = Request::create($uri, $method, $input);
    $request->setRouteResolver(fn () => new HasApiModelBehaviorRouteFake($uri));
    app()->instance('request', $request);

    return $request;
}

function has_api_model_behavior_seed_records(Capsule $capsule): void
{
    $capsule->getConnection('mysql')->table('api_model_behavior_records')->insert([
        [
            'uuid'            => 'record-1',
            'public_id'       => 'record_alpha',
            'internal_id'     => 'internal_alpha',
            'company_uuid'    => 'company-a',
            'user_uuid'       => 'user-a',
            'created_by_uuid' => 'creator-a',
            'updated_by_uuid' => null,
            'name'            => 'Alpha Dispatch',
            'status'          => 'active',
            'amount'          => 15,
            'slug'            => 'alpha',
            'deleted_at'      => null,
            'created_at'      => '2026-07-18 10:00:00',
            'updated_at'      => '2026-07-18 10:00:00',
        ],
        [
            'uuid'            => 'record-2',
            'public_id'       => 'record_beta',
            'internal_id'     => 'internal_beta',
            'company_uuid'    => 'company-a',
            'user_uuid'       => 'user-b',
            'created_by_uuid' => 'creator-a',
            'updated_by_uuid' => null,
            'name'            => 'Beta Dispatch',
            'status'          => 'inactive',
            'amount'          => 25,
            'slug'            => 'beta',
            'deleted_at'      => null,
            'created_at'      => '2026-07-18 11:00:00',
            'updated_at'      => '2026-07-18 11:00:00',
        ],
        [
            'uuid'            => 'record-3',
            'public_id'       => 'record_gamma',
            'internal_id'     => 'internal_gamma',
            'company_uuid'    => 'company-b',
            'user_uuid'       => 'user-c',
            'created_by_uuid' => 'creator-b',
            'updated_by_uuid' => null,
            'name'            => 'Gamma Dispatch',
            'status'          => 'active',
            'amount'          => 35,
            'slug'            => 'gamma',
            'deleted_at'      => null,
            'created_at'      => '2026-07-18 12:00:00',
            'updated_at'      => '2026-07-18 12:00:00',
        ],
    ]);

    $capsule->getConnection('mysql')->table('api_model_behavior_children')->insert([
        ['record_uuid' => 'record-1', 'name' => 'Alpha child one', 'deleted_at' => null],
        ['record_uuid' => 'record-1', 'name' => 'Alpha child two', 'deleted_at' => null],
        ['record_uuid' => 'record-2', 'name' => 'Beta child', 'deleted_at' => null],
    ]);
}

afterEach(function () {
    session()->flush();
    EloquentModel::unsetConnectionResolver();
    EloquentModel::clearBootedModels();
    Facade::clearResolvedInstances();
});

test('api model behavior exposes naming searchability and payload contracts', function () {
    has_api_model_behavior_database();
    session(['user' => 'session-user', 'company' => 'session-company']);

    $record          = new HasApiModelBehaviorRecord();
    $payloadRecord   = new HasApiModelBehaviorPayloadRecord();
    $namedRecord     = new HasApiModelBehaviorNamedRecord();
    $agnosticRecord  = new HasApiModelBehaviorSessionAgnosticRecord();
    $payloadRequest  = has_api_model_behavior_request([
        'apiModelBehaviorRecord' => [
            'name'            => 'Payload name',
            'company_uuid'    => 'attacker-company',
            'created_by_uuid' => 'attacker-user',
            'updated_by_uuid' => 'attacker-user',
            'uploader_uuid'   => 'attacker-user',
        ],
    ], method: 'POST');
    $fallbackRequest = has_api_model_behavior_request([
        'name'         => 'Fallback name',
        'company_uuid' => 'attacker-company',
    ], method: 'POST');

    expect($record->getQualifiedPublicId())->toBe('public_id')
        ->and($record->getPluralName())->toBe('api_model_behavior_records')
        ->and($record->getSingularName())->toBe('api_model_behavior_record')
        ->and($payloadRecord->getPluralName())->toBe('apiModelBehaviorRecords')
        ->and($payloadRecord->getSingularName())->toBe('apiModelBehaviorRecord')
        ->and($namedRecord->getPluralName())->toBe('contract records')
        ->and($namedRecord->getSingularName())->toBe('contract record')
        ->and($record->searcheableFields())->toContain('status', 'amount', 'updated_at')
        ->and($payloadRecord->getApiPayloadFromRequest($payloadRequest))->toBe(['name' => 'Payload name'])
        ->and($record->getApiPayloadFromRequest($fallbackRequest))->toBe(['name' => 'Fallback name'])
        ->and($record->fillSessionAttributes(['name' => 'Session fill']))->toMatchArray([
            'company_uuid'    => 'session-company',
            'user_uuid'       => 'session-user',
            'created_by_uuid' => 'session-user',
            'updated_by_uuid' => 'session-user',
        ])
        ->and($record->fillSessionAttributes(['user_uuid' => 'explicit-user'], ['company_uuid']))->not->toHaveKey('company_uuid')
        ->and($record->fillSessionAttributes([], [], ['updated_by_uuid']))->toBe(['updated_by_uuid' => 'session-user'])
        ->and($agnosticRecord->fillSessionAttributes([]))->not->toHaveKey('company_uuid');
});

test('api model behavior applies optimized filters sorting pagination and relation mutations', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);

    $request = has_api_model_behavior_request([
        'company_uuid' => 'company-a',
        'status'       => 'active',
        'amount_gte'   => '10',
        'amount_lte'   => '20',
        'name_like'    => 'Alpha',
        'ignored'      => 'should-not-filter',
        'sort'         => '-amount',
        'limit'        => 200,
        'page'         => 1,
        'with'         => 'child_items',
        'with_count'   => 'child_items',
        'without'      => ['slug'],
    ]);

    $results = (new HasApiModelBehaviorRecord())->queryFromRequest($request);
    $record  = $results->first();

    expect($results)->toHaveCount(1)
        ->and($record->uuid)->toBe('record-1')
        ->and($record->relationLoaded('childItems'))->toBeTrue()
        ->and($record->child_items_count)->toBe(2)
        ->and($record->getHidden())->toContain('slug')
        ->and($record->childItems)->toHaveCount(2);
});

test('api model behavior query helpers support callbacks cache bypass and internal pagination', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);

    EloquentBuilder::macro('fastPaginate', function (int $perPage = 15, array $columns = ['*']) {
        $total = $this->count();
        $items = $this->limit($perPage)->get($columns)->all();

        return new class($items, $total) {
            public function __construct(private array $items, private int $total)
            {
            }

            public function items(): array
            {
                return $this->items;
            }

            public function total(): int
            {
                return $this->total;
            }
        };
    });

    $callbackRequest = has_api_model_behavior_request([
        'limit' => -1,
        'page'  => 2,
    ]);
    $callbackResults = HasApiModelBehaviorRecord::queryWithRequest($callbackRequest, function ($builder, Request $request) {
        $builder->where('company_uuid', 'company-a')
            ->where('amount', '>', 20);

        expect($request->integer('page'))->toBe(2);
    }, withoutCache: true);

    $withoutCacheResults = HasApiModelBehaviorRecord::withoutCache()->queryFromRequest(has_api_model_behavior_request([
        'company_uuid' => 'company-a',
        'limit'        => 1,
        'offset'       => 1,
    ]));

    $internal = (new HasApiModelBehaviorRecord())->queryFromRequest(has_api_model_behavior_request([
        'company_uuid' => 'company-a',
        'limit'        => 1,
    ], '/int/v1/records'));

    expect($callbackResults->pluck('uuid')->all())->toBe(['record-2'])
        ->and($withoutCacheResults->pluck('uuid')->all())->toBe(['record-2'])
        ->and($internal->items())->toHaveCount(1)
        ->and($internal->total())->toBe(2);
});

test('api model behavior scopes reads updates and bulk deletion to the session company', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);
    session(['user' => 'session-user', 'company' => 'company-a']);

    $model           = new HasApiModelBehaviorRecord();
    $request         = has_api_model_behavior_request();
    $foundByUuid     = $model->getById('record-1', null, $request);
    $blockedByUuid   = $model->getById('record-3', null, $request);
    $foundByPublic   = $model->getById('record_beta', null, $request);
    $callbackSeen    = false;
    $foundByCallback = $model->getById('record_alpha', function ($builder, Request $callbackRequest) use (&$callbackSeen) {
        $callbackSeen = $callbackRequest->is('api/v1/records');
        $builder->where('status', 'active');
    }, $request);
    $update        = $model->updateRecordFromRequest(has_api_model_behavior_request([
        'name'         => 'Updated Alpha',
        'slug'         => 'malicious-slug',
        'company_uuid' => 'company-b',
        'updated_at'   => '2020-01-01 00:00:00',
    ], method: 'PATCH'), 'record_alpha', options: ['return_object' => true]);
    $deleteCount   = $model->bulkRemove(['record-2', 'record-3']);
    $missingUpdate = null;

    try {
        $model->updateRecordFromRequest(has_api_model_behavior_request(['name' => 'Hidden'], method: 'PATCH'), 'record_gamma');
    } catch (Exception $exception) {
        $missingUpdate = $exception;
    }

    expect($foundByUuid?->uuid)->toBe('record-1')
        ->and($blockedByUuid)->toBeNull()
        ->and($foundByPublic?->uuid)->toBe('record-2')
        ->and($callbackSeen)->toBeTrue()
        ->and($foundByCallback?->uuid)->toBe('record-1')
        ->and($update->name)->toBe('Updated Alpha')
        ->and($update->slug)->toBe('alpha')
        ->and($update->company_uuid)->toBe('company-a')
        ->and($update->updated_by_uuid)->toBe('session-user')
        ->and($deleteCount)->toBe(1)
        ->and($capsule->getConnection('mysql')->table('api_model_behavior_records')->where('uuid', 'record-2')->whereNotNull('deleted_at')->exists())->toBeTrue()
        ->and($capsule->getConnection('mysql')->table('api_model_behavior_records')->where('uuid', 'record-3')->whereNull('deleted_at')->exists())->toBeTrue()
        ->and($missingUpdate)->toBeInstanceOf(Exception::class)
        ->and($missingUpdate->getMessage())->toBe('API Model Behavior Records not found');
});

test('api model behavior create and update callbacks can return response contracts', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);
    session(['user' => 'session-user', 'company' => 'company-a']);

    $model = new HasApiModelBehaviorRecord();

    $beforeCreate = $model->createRecordFromRequest(
        has_api_model_behavior_request(['name' => 'Blocked create'], method: 'POST'),
        fn () => response()->json(['blocked' => 'before-create'], 409)
    );
    $afterCreate = $model->createRecordFromRequest(
        has_api_model_behavior_request([
            'uuid'      => 'record-after-create',
            'public_id' => 'record_after_create',
            'name'      => 'After create',
        ], method: 'POST'),
        null,
        fn () => response()->json(['blocked' => 'after-create'], 202)
    );
    $customCreated = (new HasApiModelBehaviorCustomCreationRecord())->createRecordFromRequest(
        has_api_model_behavior_request([
            'uuid'      => 'record-custom',
            'public_id' => 'record_custom',
            'name'      => 'Custom create',
        ], method: 'POST'),
        options: ['return_object' => true]
    );
    $beforeUpdate = $model->updateRecordFromRequest(
        has_api_model_behavior_request(['name' => 'Blocked update'], method: 'PATCH'),
        'record_alpha',
        fn () => response()->json(['blocked' => 'before-update'], 409)
    );
    $afterUpdate = $model->updateRecordFromRequest(
        has_api_model_behavior_request(['name' => 'After update'], method: 'PATCH'),
        'record_alpha',
        null,
        fn () => response()->json(['blocked' => 'after-update'], 202)
    );

    expect($beforeCreate)->toBeInstanceOf(JsonResponse::class)
        ->and($beforeCreate->getStatusCode())->toBe(409)
        ->and($beforeCreate->getData(true))->toBe(['blocked' => 'before-create'])
        ->and($afterCreate)->toBeInstanceOf(JsonResponse::class)
        ->and($afterCreate->getStatusCode())->toBe(202)
        ->and($afterCreate->getData(true))->toBe(['blocked' => 'after-create'])
        ->and($customCreated->uuid)->toBe('record-custom')
        ->and($customCreated->status)->toBe('custom-created')
        ->and($customCreated->company_uuid)->toBe('company-a')
        ->and($beforeUpdate)->toBeInstanceOf(JsonResponse::class)
        ->and($beforeUpdate->getStatusCode())->toBe(409)
        ->and($beforeUpdate->getData(true))->toBe(['blocked' => 'before-update'])
        ->and($afterUpdate)->toBeInstanceOf(JsonResponse::class)
        ->and($afterUpdate->getStatusCode())->toBe(202)
        ->and($afterUpdate->getData(true))->toBe(['blocked' => 'after-update'])
        ->and($capsule->getConnection('mysql')->table('api_model_behavior_records')->where('uuid', 'record-1')->value('name'))->toBe('After update');
});

test('api model behavior validates update parameters and find record scoping contracts', function () {
    has_api_model_behavior_database();
    HasApiModelBehaviorRecord::create([
        'uuid'         => 'record-1',
        'public_id'    => 'record_alpha',
        'company_uuid' => 'company-a',
        'name'         => 'Alpha Dispatch',
        'status'       => 'active',
    ]);
    HasApiModelBehaviorRecord::create([
        'uuid'         => 'record-2',
        'public_id'    => 'record_beta',
        'company_uuid' => 'company-b',
        'name'         => 'Beta Dispatch',
        'status'       => 'active',
    ]);
    session(['company' => 'company-a']);

    $model         = new HasApiModelBehaviorRecord();
    $found         = HasApiModelBehaviorRecord::findRecordOrFail('record_alpha');
    $safeMissing   = null;
    $invalidUpdate = null;

    try {
        HasApiModelBehaviorRecord::findRecordOrFail('record_beta');
    } catch (Illuminate\Database\Eloquent\ModelNotFoundException $exception) {
        $safeMissing = $exception;
    }

    try {
        $model->updateRecordFromRequest(has_api_model_behavior_request(['unexpected' => 'blocked'], method: 'PATCH'), 'record_alpha');
    } catch (Exception $exception) {
        $invalidUpdate = $exception;
    }

    expect($model->isColumn('company_uuid'))->toBeTrue()
        ->and($model->isColumn('missing_column'))->toBeFalse()
        // isColumn takes a bare column name; a table-qualified name never matches.
        ->and($model->isColumn($model->qualifyColumn('company_uuid')))->toBeFalse()
        ->and($model->shouldQualifyColumn('uuid'))->toBeTrue()
        ->and($model->shouldQualifyColumn('name'))->toBeFalse()
        ->and($model->isInvalidUpdateParam('name'))->toBeFalse()
        ->and($model->isInvalidUpdateParam('uuid'))->toBeFalse()
        ->and($model->isInvalidUpdateParam('unexpected'))->toBeTrue()
        ->and($model->getApiHumanReadableName())->toBe('API Model Behavior Records')
        ->and($found->uuid)->toBe('record-1')
        ->and($safeMissing)->toBeInstanceOf(Illuminate\Database\Eloquent\ModelNotFoundException::class)
        ->and($safeMissing->getModel())->toBe(HasApiModelBehaviorRecord::class)
        ->and($invalidUpdate)->toBeInstanceOf(Exception::class)
        ->and($invalidUpdate->getMessage())->toBe('Invalid param "unexpected" in update request!');
});

test('api model behavior reports update persistence failures and propagates delete failures', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);
    session(['company' => 'company-a']);

    config(['app.debug' => true]);
    $debugFailure = null;
    try {
        (new HasApiModelBehaviorFailingUpdateRecord())->updateRecordFromRequest(
            has_api_model_behavior_request(['name' => 'Failed update'], method: 'PATCH'),
            'record_alpha'
        );
    } catch (Exception $exception) {
        $debugFailure = $exception;
    }

    config(['app.debug' => false]);
    $productionFailure = null;
    try {
        (new HasApiModelBehaviorFailingUpdateRecord())->updateRecordFromRequest(
            has_api_model_behavior_request(['name' => 'Failed update'], method: 'PATCH'),
            'record_alpha'
        );
    } catch (Exception $exception) {
        $productionFailure = $exception;
    }

    $capsule->getConnection('mysql')->getSchemaBuilder()->drop('api_model_behavior_records');

    $bulkDeleteFailure = null;
    try {
        (new HasApiModelBehaviorFailingBulkDeleteRecord())->bulkRemove(['record_alpha']);
    } catch (Exception $exception) {
        $bulkDeleteFailure = $exception;
    }

    expect($debugFailure)->toBeInstanceOf(Exception::class)
        ->and($debugFailure->getMessage())->toBe('database update exploded')
        ->and($productionFailure)->toBeInstanceOf(Exception::class)
        ->and($productionFailure->getMessage())->toBe('Failed to update API Model Behavior Records')
        ->and($bulkDeleteFailure)->toBeInstanceOf(Exception::class)
        ->and($bulkDeleteFailure->getMessage())->toBe('bulk delete exploded')
        ->and(fn () => (new HasApiModelBehaviorRecord())->remove('record_alpha'))->toThrow(Exception::class);
});

test('api model behavior propagates observer update refusals without rewrapping them', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);
    session(['company' => 'company-a']);

    $refusals = [];
    foreach ([true, false] as $debug) {
        config(['app.debug' => $debug]);

        try {
            (new HasApiModelBehaviorRefusingUpdateRecord())->updateRecordFromRequest(
                has_api_model_behavior_request(['name' => 'Refused update'], method: 'PATCH'),
                'record_alpha'
            );
        } catch (Exception $exception) {
            $refusals[] = $exception;
        }
    }

    expect($refusals)->toHaveCount(2)
        ->and($refusals[0])->toBeInstanceOf(FleetbaseRequestValidationException::class)
        ->and($refusals[0]->getErrors())->toBe(['Record is locked and cannot be updated.'])
        ->and($refusals[1])->toBeInstanceOf(FleetbaseRequestValidationException::class)
        ->and($refusals[1]->getErrors())->toBe(['Record is locked and cannot be updated.'])
        ->and($capsule->getConnection('mysql')->table('api_model_behavior_records')->where('public_id', 'record_alpha')->value('name'))->toBe('Alpha Dispatch');
});

test('api model behavior exposes default searchable fields options and no-op query branches', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);
    $capsule->getConnection('mysql')->table('api_model_behavior_records')->insert([
        [
            'uuid'            => 'record-blank',
            'public_id'       => 'record_blank',
            'company_uuid'    => 'company-a',
            'user_uuid'       => null,
            'created_by_uuid' => null,
            'updated_by_uuid' => null,
            'name'            => null,
            'status'          => null,
            'amount'          => 0,
            'slug'            => null,
            'deleted_at'      => null,
            'created_at'      => '2026-07-18 09:00:00',
            'updated_at'      => '2026-07-18 09:00:00',
        ],
    ]);

    $defaultSearch = new HasApiModelBehaviorDefaultSearchRecord();
    $model         = new HasApiModelBehaviorRecord();

    $plainBuilder = $model->searchBuilder(has_api_model_behavior_request());
    $sameBuilder  = $model->withRelationships(has_api_model_behavior_request(), HasApiModelBehaviorRecord::query());
    $countBuilder = $model->withCounts(has_api_model_behavior_request(), HasApiModelBehaviorRecord::query());
    $sortBuilder  = $model->applySorts(has_api_model_behavior_request(['sort' => ['', 'latest', 'oldest', 'amount:desc']]), HasApiModelBehaviorRecord::query());

    expect($defaultSearch->searcheableFields())->toContain('uuid', 'public_id', 'company_uuid', 'name', 'created_at', 'updated_at')
        ->and((new HasApiModelBehaviorOptionRecord())->getOptions())->toBe([
            ['value' => 'record-1', 'label' => 'Alpha Dispatch'],
            ['value' => 'record-2', 'label' => 'Beta Dispatch'],
            ['value' => 'record-3', 'label' => 'Gamma Dispatch'],
        ])
        ->and($plainBuilder->getQuery()->orders)->toBeNull()
        ->and($sameBuilder->getEagerLoads())->toBe([])
        ->and($countBuilder->getEagerLoads())->toBe([])
        ->and(array_map(fn ($order) => [$order['column'], $order['direction']], $sortBuilder->getQuery()->orders))->toBe([
            ['api_model_behavior_records.created_at', 'desc'],
            ['api_model_behavior_records.created_at', 'asc'],
            ['api_model_behavior_records.amount', 'desc'],
        ]);
});

test('api model behavior applies explicit filter operators and relation normalization branches', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);
    $capsule->getConnection('mysql')->table('api_model_behavior_records')->where('uuid', 'record-3')->update(['status' => null]);

    $model = new HasApiModelBehaviorRecord();

    $notInactive = $model->applyFilters(
        has_api_model_behavior_request(['filters' => ['status' => '_not:inactive']]),
        HasApiModelBehaviorRecord::query()
    )->pluck('uuid')->sort()->values()->all();

    $inAmounts = $model->applyFilters(
        has_api_model_behavior_request(['filters' => ['amount' => '_in:15,35']]),
        HasApiModelBehaviorRecord::query()
    )->pluck('uuid')->sort()->values()->all();

    $notInAmounts = $model->applyFilters(
        has_api_model_behavior_request(['filters' => ['amount' => '_notIn:25,35']]),
        HasApiModelBehaviorRecord::query()
    )->pluck('uuid')->sort()->values()->all();

    $directStatus = $model->applyFilters(
        has_api_model_behavior_request(['filters' => ['status' => 'active', 'unknown' => 'ignored']]),
        HasApiModelBehaviorRecord::query()
    )->pluck('uuid')->sort()->values()->all();

    $qualifiedUuid = $model->applyFilters(
        has_api_model_behavior_request(['filters' => ['uuid' => 'record-1']]),
        HasApiModelBehaviorRecord::query()
    )->pluck('uuid')->all();

    $nullStatuses = $model->buildSearchParams(
        has_api_model_behavior_request(['status_isNull' => '1', 'name' => '', 'unknown' => 'ignored']),
        HasApiModelBehaviorRecord::query()
    )->pluck('uuid')->sort()->values()->all();

    $notNullStatuses = $model->buildSearchParams(
        has_api_model_behavior_request(['status_isNotNull' => '1']),
        HasApiModelBehaviorRecord::query()
    )->pluck('uuid')->sort()->values()->all();

    $likeNames = $model->buildSearchParams(
        has_api_model_behavior_request(['name_like' => 'Alpha']),
        HasApiModelBehaviorRecord::query()
    )->pluck('uuid')->sort()->values()->all();

    $relationshipBuilder = $model->withRelationships(
        has_api_model_behavior_request([
            'with'    => ['child_items', 'child_items.grand_children'],
            'without' => ['child_items'],
        ]),
        HasApiModelBehaviorRecord::query()
    );

    $snakeRelationBuilder = (new HasApiModelBehaviorSnakeRelationRecord())->withRelationships(
        has_api_model_behavior_request(['with' => ['child_items']]),
        HasApiModelBehaviorSnakeRelationRecord::query()
    );

    $countBuilder = $model->withCounts(
        has_api_model_behavior_request(['with_count' => 'child_items']),
        HasApiModelBehaviorRecord::query()
    );

    expect($notInactive)->toBe(['record-1'])
        ->and($inAmounts)->toBe(['record-1', 'record-3'])
        ->and($notInAmounts)->toBe(['record-1'])
        ->and($directStatus)->toBe(['record-1'])
        ->and($qualifiedUuid)->toBe(['record-1'])
        ->and($nullStatuses)->toBe(['record-3'])
        ->and($notNullStatuses)->toBe(['record-1', 'record-2'])
        ->and($likeNames)->toBe(['record-1'])
        ->and(array_keys($relationshipBuilder->getEagerLoads()))->toBe(['childItems'])
        ->and($relationshipBuilder->getQuery()->columns)->toBeNull()
        ->and(array_keys($snakeRelationBuilder->getEagerLoads()))->toBe(['child_items'])
        ->and($countBuilder->toSql())->toContain('api_model_behavior_children', 'child_items_count');
});

test('api model behavior without adds to the hidden attributes instead of replacing them', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);

    $results = (new HasApiModelBehaviorHiddenRecord())->queryFromRequest(has_api_model_behavior_request([
        'company_uuid' => 'company-a',
        'without'      => ['slug'],
    ]));

    expect($results->first()->getHidden())->toContain('amount', 'slug')
        ->and($results->first()->toArray())->not->toHaveKeys(['amount', 'slug'])
        ->and(HasApiModelBehaviorHiddenRecord::mutateModelWithRequest(has_api_model_behavior_request(['with' => 'childItems']), null))->toBeNull();
});

test('api model behavior never calls a requested method that is not a relation', function (array $input) {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);
    session(['user' => 'session-user', 'company' => 'company-a']);
    HasApiModelBehaviorSideEffectRecord::$dispatched = 0;

    $model   = new HasApiModelBehaviorSideEffectRecord();
    $errors  = [];
    $attempt = function (string $path, Closure $call) use (&$errors) {
        try {
            return $call();
        } catch (Throwable $e) {
            $errors[$path] = get_class($e);
        }
    };

    $results = $attempt('list', fn () => $model->queryFromRequest(has_api_model_behavior_request(array_merge(['company_uuid' => 'company-a'], $input))));
    $found   = $attempt('find', fn () => $model->getById('record_alpha', null, has_api_model_behavior_request($input)));
    $created = $attempt('create', fn () => $model->createRecordFromRequest(has_api_model_behavior_request(array_merge([
        'api_model_behavior_record' => ['uuid' => 'record-created', 'public_id' => 'record_created', 'name' => 'Created'],
    ], $input), method: 'POST')));

    $records = $capsule->getConnection('mysql')->table('api_model_behavior_records');

    expect(HasApiModelBehaviorSideEffectRecord::$dispatched)->toBe(0)
        ->and((clone $records)->where('name', 'like', 'Junk%')->orWhereNull('name')->count())->toBe(0)
        ->and($errors)->toBe([])
        ->and($results)->toHaveCount(2)
        ->and($found->uuid)->toBe('record-1')
        ->and($created->uuid)->toBe('record-created');
})->with([
    'with array'          => [['with' => ['dispatch']]],
    'with string'         => [['with' => 'dispatch']],
    'expand'              => [['expand' => ['dispatch']]],
    'nested'              => [['with' => ['childItems', 'child_items.dispatch']]],
    'with_count'          => [['with_count' => 'dispatch']],
    'with_count array'    => [['with_count' => ['dispatch']]],
    'count'               => [['count' => 'dispatch']],
    'base model method'   => [['with' => ['saveInstance']]],
]);

test('api model behavior covers cached queries and create update response relation loading', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);
    config(['api.cache.enabled' => true]);
    session(['user' => 'session-user', 'company' => 'company-a']);

    $cachedRequest = has_api_model_behavior_request([
        'company_uuid' => 'company-a',
        'limit'        => 1,
    ]);
    $cachedRequest->setLaravelSession(new Store('api-model-cache', new ArraySessionHandler(120)));
    $cachedRequest->session()->put('company', 'company-a');

    $cachedResults = (new HasApiModelBehaviorCachedRecord())->queryFromRequest($cachedRequest);

    $created = (new HasApiModelBehaviorRecord())->createRecordFromRequest(has_api_model_behavior_request([
        'api_model_behavior_record' => [
            'uuid'      => 'record-created',
            'public_id' => 'record_created',
            'name'      => 'Created with relations',
        ],
        'with'                      => 'child_items',
        'with_count'                => ['childItems'],
    ], method: 'POST'));

    $updated = (new HasApiModelBehaviorRecord())->updateRecordFromRequest(has_api_model_behavior_request([
        'api_model_behavior_record' => [
            'name' => 'Updated with relations',
            'slug' => 'updated-slug',
        ],
        'with'                      => 'child_items',
        'with_count'                => ['childItems'],
    ], method: 'PATCH'), 'record_alpha', options: ['allow_slug_update' => true]);

    expect($cachedResults->pluck('uuid')->all())->toBe(['record-1'])
        ->and($created->uuid)->toBe('record-created')
        ->and($created->relationLoaded('childItems'))->toBeTrue()
        ->and($created->child_items_count)->toBe(0)
        ->and($updated->name)->toBe('Updated with relations')
        ->and($updated->slug)->toBe('updated-slug')
        ->and($updated->relationLoaded('childItems'))->toBeTrue()
        ->and($updated->child_items_count)->toBe(2);
});

test('api model behavior covers search remove internal id and validation branch contracts', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);

    EloquentBuilder::macro('fastPaginate', function (int $perPage = 15, array $columns = ['*']) {
        $total = $this->count();
        $items = $this->limit($perPage)->get($columns)->all();

        return new class($items, $total) {
            public function __construct(private array $items, private int $total)
            {
            }

            public function items(): array
            {
                return $this->items;
            }

            public function total(): int
            {
                return $this->total;
            }
        };
    });

    $model          = new HasApiModelBehaviorRecord();
    $searchResponse = $model->searchRecordFromRequest(has_api_model_behavior_request([
        'company_uuid' => 'company-a',
        'limit'        => 2,
    ]));
    $deleteCount    = $model->remove('record_alpha');
    $foundInternal  = HasApiModelBehaviorInternalIdRecord::findRecordOrFail('internal_beta', [], null, function ($query) {
        $query->where('company_uuid', 'company-a');
    });
    $emptyColumnFound = HasApiModelBehaviorInternalIdRecord::findRecordOrFail('record_beta', [], [], function ($query) {
        $query->where('company_uuid', 'company-a');
    });
    $sortBuilder = $model->applySorts(
        has_api_model_behavior_request(['sort' => ['records.name', 'count(name)', 'custom alias']]),
        HasApiModelBehaviorRecord::query()
    );

    expect($searchResponse->items())->toHaveCount(2)
        ->and($searchResponse->total())->toBe(2)
        ->and($deleteCount)->toBe(1)
        ->and($capsule->getConnection('mysql')->table('api_model_behavior_records')->where('uuid', 'record-1')->whereNotNull('deleted_at')->exists())->toBeTrue()
        ->and($foundInternal->uuid)->toBe('record-2')
        ->and($emptyColumnFound->uuid)->toBe('record-2')
        ->and((new HasApiModelBehaviorFilterParamRecord())->isInvalidUpdateParam('virtual_filter'))->toBeFalse()
        ->and((new HasApiModelBehaviorAppendedRecord())->isInvalidUpdateParam('computed_label'))->toBeFalse()
        ->and(array_map(fn ($order) => [$order['column'], $order['direction']], $sortBuilder->getQuery()->orders))->toBe([
            ['records.name', 'asc'],
            ['count(name)', 'asc'],
            ['custom alias', 'asc'],
        ]);
});

test('api model behavior covers cache gating direct counts and optimized filter edge contracts', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);
    $capsule->getConnection('mysql')->table('api_model_behavior_records')->where('uuid', 'record-3')->update(['status' => null]);
    config(['api.cache.enabled' => true]);

    $model          = new HasApiModelBehaviorRecord();
    $cachedModel    = new HasApiModelBehaviorCachedRecord();
    $disabledCached = new HasApiModelBehaviorDisabledCachedRecord();
    $probe          = new HasApiModelBehaviorProbeRecord();

    $noFilterBuilder = $probe->applyOptimizedFiltersForTest(
        has_api_model_behavior_request([]),
        HasApiModelBehaviorRecord::query()
    );
    $optimized = $probe->applyOptimizedFiltersForTest(
        has_api_model_behavior_request([
            'name'       => '',
            'status'     => '',
            'amount_gte' => '30',
            'unknown'    => 'ignored',
        ]),
        HasApiModelBehaviorRecord::query()
    )->pluck('uuid')->all();
    $directSearch = $model->buildSearchParams(
        has_api_model_behavior_request(['name' => 'Beta Dispatch']),
        HasApiModelBehaviorRecord::query()
    )->pluck('uuid')->all();
    $filteredCount           = $model->count(has_api_model_behavior_request(['status' => 'active']));
    $relationStrippedBuilder = $model->applyCustomFilters(
        has_api_model_behavior_request([
            'with'    => ['child_items'],
            'without' => ['child_items'],
        ]),
        HasApiModelBehaviorRecord::query()
    );

    expect($cachedModel->shouldUseCacheForTest())->toBeTrue()
        ->and($disabledCached->shouldUseCacheForTest())->toBeFalse()
        ->and($noFilterBuilder->toSql())->toBe(HasApiModelBehaviorRecord::query()->toSql())
        ->and($optimized)->toBe(['record-3'])
        ->and($directSearch)->toBe(['record-2'])
        ->and($filteredCount)->toBe(1)
        ->and($relationStrippedBuilder->getEagerLoads())->toBe([]);

    expect(fn () => $model->applyCustomFilters(
        has_api_model_behavior_request(['without_relations' => true]),
        HasApiModelBehaviorRecord::query()
    ))->toThrow(BadMethodCallException::class);
});

test('api model behavior invalidates tagged cache when soft deleted records are restored', function () {
    has_api_model_behavior_database();
    config(['api.cache.enabled' => true]);

    $cache  = app('cache');
    $record = HasApiModelBehaviorSoftDeletingCachedRecord::query()->create([
        'uuid'         => 'record-soft-delete-cache',
        'public_id'    => 'record_soft_delete_cache',
        'company_uuid' => 'company-1',
        'name'         => 'Soft delete cache',
    ]);

    $cache->put('api_model_behavior_records:model:record-soft-delete-cache', 'cached');

    $record->delete();
    $cache->put('api_model_behavior_records:model:record-soft-delete-cache', 'cached-again');
    $record->restore();

    expect($cache->has('api_model_behavior_records:model:record-soft-delete-cache'))->toBeFalse();
});

test('api model behavior covers custom filter precedence count and distance sort hooks', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);

    EloquentBuilder::macro('filter', function (Filter $filter) {
        return $filter->apply($this);
    });
    EloquentBuilder::macro('orderByDistance', function () {
        return $this->orderBy('amount', 'desc');
    });

    $model      = new HasApiModelBehaviorRecord();
    $filtered   = (new HasApiModelBehaviorFilteredRecord())->applyCustomFilters(
        has_api_model_behavior_request(['status' => 'inactive']),
        HasApiModelBehaviorFilteredRecord::query()
    )->pluck('uuid')->all();
    $prioritized = (new HasApiModelBehaviorFilteredRecord())->prioritizedCustomColumnFilter(
        has_api_model_behavior_request(['status' => 'active']),
        HasApiModelBehaviorFilteredRecord::query(),
        'status'
    );
    $prioritizedFilterResult = (new HasApiModelBehaviorFilteredRecord())->applyFilters(
        has_api_model_behavior_request(['filters' => ['status' => 'active']]),
        HasApiModelBehaviorFilteredRecord::query()
    )->pluck('uuid')->all();
    $countBuilder = $model->withCounts(
        has_api_model_behavior_request(['with_count' => 'childItems']),
        HasApiModelBehaviorRecord::query()
    );
    $optimizedBuilder = $model->optimizeQuery(
        HasApiModelBehaviorRecord::query()
            ->where('status', 'active')
            ->where('status', 'active')
    );
    $distanceSort = $model->applySorts(
        has_api_model_behavior_request(['sort' => ['distance']]),
        HasApiModelBehaviorRecord::query()
    )->pluck('uuid')->all();

    expect($filtered)->toBe(['record-2'])
        ->and($prioritized)->toBeTrue()
        ->and($prioritizedFilterResult)->toBe(['record-1', 'record-2', 'record-3'])
        ->and($countBuilder->toSql())->toContain('child_items_count')
        ->and(substr_count($optimizedBuilder->toSql(), '"status" = ?'))->toBe(1)
        ->and($distanceSort)->toBe(['record-3', 'record-2', 'record-1']);
});

test('api model behavior orders by sort keys registered at runtime', function () {
    has_api_model_behavior_database();
    $model = new HasApiModelBehaviorRecord();
    $calls = [];

    HasApiModelBehaviorRecord::addSortHandler('reference_number', function ($builder, string $direction, $request) use (&$calls) {
        $calls[] = [$direction, $request instanceof Request];
        $builder->orderBy('name', $direction);
    });

    $ascending  = $model->applySorts(has_api_model_behavior_request(['sort' => ['reference_number']]), HasApiModelBehaviorRecord::query());
    $descending = $model->applySorts(has_api_model_behavior_request(['sort' => ['-reference_number']]), HasApiModelBehaviorRecord::query());
    $unusual    = $model->applySorts(has_api_model_behavior_request(['sort' => ['reference_number:sideways', 'amount:desc']]), HasApiModelBehaviorRecord::query());

    expect(array_keys(HasApiModelBehaviorRecord::runtimeSortHandlers()))->toBe(['reference_number'])
        ->and(HasApiModelBehaviorRecord::sortHandlerFor('amount'))->toBeNull()
        ->and(HasApiModelBehaviorOptionRecord::runtimeSortHandlers())->toBe([], 'registration is per model class')
        ->and($calls)->toBe([['asc', true], ['desc', true], ['asc', true]])
        ->and($ascending->toSql())->toContain('order by "name" asc')->not->toContain('reference_number')
        ->and($descending->toSql())->toContain('order by "name" desc')
        ->and($unusual->toSql())->toContain('order by "name" asc')->toContain('"amount" desc');
});

function has_api_model_behavior_fast_paginate(): void
{
    EloquentBuilder::macro('fastPaginate', function (int $perPage = 15, array $columns = ['*']) {
        $total = $this->count();
        $items = $this->limit($perPage)->get($columns)->all();

        return new class($items, $total) {
            public function __construct(private array $items, private int $total)
            {
            }

            public function items(): array
            {
                return $this->items;
            }

            public function total(): int
            {
                return $this->total;
            }
        };
    });
}

function has_api_model_behavior_seed_shared_record(Capsule $capsule): void
{
    $capsule->getConnection('mysql')->table('api_model_behavior_records')->insert([
        'uuid'         => 'record-shared',
        'public_id'    => 'record_shared',
        'company_uuid' => null,
        'name'         => 'Shared',
        'status'       => 'active',
        'amount'       => 5,
        'created_at'   => '2026-07-18 13:00:00',
        'updated_at'   => '2026-07-18 13:00:00',
    ]);
}

test('list queries are scoped to the session company when the model has no filter', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);
    has_api_model_behavior_seed_shared_record($capsule);
    has_api_model_behavior_fast_paginate();
    session(['user' => 'session-user', 'company' => 'company-a']);

    $model = new HasApiModelBehaviorRecord();

    $public   = $model->queryFromRequest(has_api_model_behavior_request(['limit' => 100]));
    $internal = $model->queryFromRequest(has_api_model_behavior_request(['limit' => 100], '/int/v1/records'));
    $fastPath = $model->searchBuilder(has_api_model_behavior_request([], '/int/v1/records'))->pluck('uuid')->all();
    $search   = $model->searchRecordFromRequest(has_api_model_behavior_request([], '/int/v1/records'));
    // Asking for the other company by parameter returns nothing rather than its records.
    $probe    = $model->queryFromRequest(has_api_model_behavior_request(['company_uuid' => 'company-b'], '/int/v1/records'));

    expect($public->pluck('uuid')->sort()->values()->all())->toBe(['record-1', 'record-2'])
        ->and(collect($internal->items())->pluck('uuid')->sort()->values()->all())->toBe(['record-1', 'record-2'])
        ->and($internal->total())->toBe(2)
        ->and($fastPath)->toEqualCanonicalizing(['record-1', 'record-2'])
        ->and(collect($search->items())->pluck('uuid')->sort()->values()->all())->toBe(['record-1', 'record-2'])
        ->and($probe->items())->toBe([]);
});

test('list queries keep their results when no session company is set', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);

    $results = (new HasApiModelBehaviorRecord())->queryFromRequest(has_api_model_behavior_request(['limit' => 100]));

    expect($results->pluck('uuid')->sort()->values()->all())->toBe(['record-1', 'record-2', 'record-3']);
});

test('cached list queries are scoped to the session company', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);
    config(['api.cache.enabled' => true]);
    session(['user' => 'session-user', 'company' => 'company-b']);

    $request = has_api_model_behavior_request(['limit' => 100]);
    $request->setLaravelSession(new Store('api-model-cache', new ArraySessionHandler(120)));
    $request->session()->put('company', 'company-b');

    $results = (new HasApiModelBehaviorCachedRecord())->queryFromRequest($request);

    expect($results->pluck('uuid')->all())->toBe(['record-3']);
});

test('a filter that scopes tenants itself decides the list scope for internal requests', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);
    has_api_model_behavior_seed_shared_record($capsule);
    has_api_model_behavior_fast_paginate();
    session(['user' => 'session-user', 'company' => 'company-a']);

    $model = new HasApiModelBehaviorTenantFilteredRecord();

    // Internal: the filter's queryForInternal() applies, shared records included.
    $internal = $model->queryFromRequest(has_api_model_behavior_request(['limit' => 100], '/int/v1/records'));
    // Public API: the filter has no queryForPublic(), so the default clause applies.
    $public   = $model->queryFromRequest(has_api_model_behavior_request(['limit' => 100], '/v1/records'));

    // An extension's public API route: the filter has no queryForPublic(), so the default clause applies.
    $extension = $model->queryFromRequest(has_api_model_behavior_request(['limit' => 100], '/api/v1/records'));
    // Neither an internal nor a public API route: no filter method runs, so the default clause applies.
    $other     = $model->queryFromRequest(has_api_model_behavior_request(['limit' => 100], '/storefront/records'));

    expect(collect($internal->items())->pluck('uuid')->sort()->values()->all())->toBe(['record-1', 'record-2', 'record-shared'])
        ->and($public->pluck('uuid')->sort()->values()->all())->toBe(['record-1', 'record-2'])
        ->and($extension->pluck('uuid')->sort()->values()->all())->toBe(['record-1', 'record-2'])
        ->and($other->pluck('uuid')->sort()->values()->all())->toBe(['record-1', 'record-2']);
});

test('an extension public route lets the filter scope the list, as core public routes do', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);
    has_api_model_behavior_fast_paginate();
    session(['user' => 'session-user', 'company' => 'company-a']);

    $model = new HasApiModelBehaviorPublicScopedRecord();
    $uuids = fn ($results) => collect(method_exists($results, 'items') ? $results->items() : $results)->pluck('uuid')->sort()->values()->all();

    // An extension's public API (storefront/v1/...) and core's (v1/...): the filter decides,
    // here including company-b's record-3.
    $extension = $model->queryFromRequest(has_api_model_behavior_request(['limit' => 100], '/storefront/v1/records'));
    $core      = $model->queryFromRequest(has_api_model_behavior_request(['limit' => 100], '/v1/records'));
    // An extension's internal route: the filter has no queryForInternal(), so the default clause applies.
    $internal  = $model->queryFromRequest(has_api_model_behavior_request(['limit' => 100], '/storefront/int/v1/records'));

    expect($uuids($extension))->toBe(['record-1', 'record-3'])
        ->and($uuids($core))->toBe(['record-1', 'record-3'])
        ->and($uuids($internal))->toBe(['record-1', 'record-2']);
});

test('only versioned routes under an extension prefix count as extension public requests', function () {
    $is = fn (string $uri) => Fleetbase\Support\Http::isExtensionPublicRequest(has_api_model_behavior_request([], $uri));

    expect($is('/storefront/v1/products'))->toBeTrue()
        ->and($is('/ledger/v1/wallet'))->toBeTrue()
        ->and($is('/v1/orders'))->toBeFalse()
        ->and($is('/int/v1/orders'))->toBeFalse()
        ->and($is('/storefront/int/v1/products'))->toBeFalse()
        ->and($is('/storefront/products'))->toBeFalse()
        // A request that has not been routed.
        ->and(Fleetbase\Support\Http::isExtensionPublicRequest(Request::create('/storefront/v1/products')))->toBeFalse();
});

test('a filter without a tenant method gets the default clause and cannot widen it with orWhere', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);
    has_api_model_behavior_fast_paginate();
    session(['user' => 'session-user', 'company' => 'company-a']);

    $plain   = (new HasApiModelBehaviorFilteredRecord())->queryFromRequest(has_api_model_behavior_request(['limit' => 100], '/int/v1/records'));
    // Ungrouped, `amount > 0 or (status = ? and company_uuid = ?)` would return company-b's record-3.
    $orWhere = (new HasApiModelBehaviorOrWhereFilteredRecord())->queryFromRequest(has_api_model_behavior_request(['either' => 'active', 'limit' => 100], '/int/v1/records'));

    // Applied straight to a builder (as for wheres added by directives, outside a scope's own grouping).
    $model   = new HasApiModelBehaviorRecord();
    $builder = $model->applyListTenantScope(
        has_api_model_behavior_request([], '/int/v1/records'),
        HasApiModelBehaviorRecord::query()->where('amount', '>', 0)->orWhere('status', 'active')
    );

    expect(collect($plain->items())->pluck('uuid')->sort()->values()->all())->toBe(['record-1', 'record-2'])
        ->and(collect($orWhere->items())->pluck('uuid')->sort()->values()->all())->toBe(['record-1', 'record-2'])
        ->and($builder->pluck('uuid')->sort()->values()->all())->toBe(['record-1', 'record-2']);
});

test('controller before hooks change the input records are created and updated from', function () {
    $capsule = has_api_model_behavior_database();
    has_api_model_behavior_seed_records($capsule);
    session(['user' => 'session-user', 'company' => 'company-a']);

    $controller = new HasApiModelBehaviorHookController();
    $model      = new HasApiModelBehaviorRecord();

    $created = $model->createRecordFromRequest(has_api_model_behavior_request([
        'uuid'      => 'record-hooked',
        'public_id' => 'record_hooked',
        'name'      => 'Hooked',
        'user_uuid' => 'other-company-user',
    ], method: 'POST'), $controller->callback('onBeforeCreate'), null, ['return_object' => true]);

    $updated = $model->updateRecordFromRequest(has_api_model_behavior_request([
        'name'      => 'Hooked update',
        'user_uuid' => 'other-company-user',
    ], method: 'PATCH'), 'record-1', $controller->callback('onBeforeUpdate'), $controller->callback('onAfterUpdate'));

    // The hook unset user_uuid; before the fix the request's value was saved.
    expect($created->user_uuid)->toBeNull()
        ->and($created->status)->toBe('set-by-create-hook')
        ->and($updated->user_uuid)->toBe('user-a')
        ->and($updated->status)->toBe('set-by-update-hook')
        ->and($updated->name)->toBe('Hooked update')
        // A by-value after hook still receives the input as the before hook left it.
        ->and($controller->seen)->not->toHaveKey('user_uuid')
        ->and($controller->seen['status'])->toBe('set-by-update-hook')
        ->and($controller->callback('missingHook'))->toBeNull();
});
