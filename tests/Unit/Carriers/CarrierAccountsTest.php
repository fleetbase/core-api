<?php

namespace Fleetbase\Carriers {
    // the host app's helpers; core-api's test harness has neither
    if (!function_exists('Fleetbase\\Carriers\\report')) {
        function report(\Throwable $failed): void
        {
            $GLOBALS['carrier_test_reported'][] = $failed;
        }
    }

    if (!function_exists('Fleetbase\\Carriers\\rescue')) {
        function rescue(callable $callback, mixed $rescue = null, bool|callable $report = true): mixed
        {
            try {
                return $callback();
            } catch (\Throwable $failed) {
                if (value($report, $failed)) {
                    report($failed);
                }

                return value($rescue, $failed);
            }
        }
    }
}

namespace {
    use Fleetbase\Carriers\Account;
    use Fleetbase\Carriers\Accounts;
    use Fleetbase\Carriers\BaseCarrier;
    use Fleetbase\Carriers\Capability;
    use Fleetbase\Carriers\CarrierException;
    use Fleetbase\Carriers\CarrierProfile;
    use Fleetbase\Carriers\Carriers;
    use Fleetbase\Carriers\Field;
    use Fleetbase\Carriers\SharedCredentials;
    use Fleetbase\Carriers\Tracking;
    use Fleetbase\Carriers\TrackingStatus;
    use Fleetbase\Carriers\WebhookRequest;
    use Fleetbase\Carriers\WebhookResult;
    use Fleetbase\Carriers\Webhooks;
    use Fleetbase\Http\Controllers\CarrierWebhookController;
    use Fleetbase\Models\CarrierAccount;
    use Illuminate\Database\Capsule\Manager as Capsule;
    use Illuminate\Database\Eloquent\Model as EloquentModel;
    use Illuminate\Database\Eloquent\ModelNotFoundException;
    use Illuminate\Events\Dispatcher;
    use Illuminate\Http\JsonResponse;
    use Illuminate\Http\Request;
    use Illuminate\Routing\Router;
    use Illuminate\Support\Facades\Crypt;
    use Illuminate\Support\Facades\Facade;

    /** A carrier whose every answer a test chooses. */
    class CarrierAccountsTestDriver extends BaseCarrier
    {
        /** @var array<int, array{0: string, 1: mixed}> */
        public array $calls = [];

        /** @var SharedCredentials[]|Closure */
        public array|Closure $shared = [];

        public ?Closure $onTest         = null;
        public ?Closure $onConnected    = null;
        public ?Closure $onDisconnected = null;
        public ?Closure $onWebhook      = null;

        public function __construct(public CarrierProfile $carrierProfile)
        {
        }

        public function profile(): CarrierProfile
        {
            return $this->carrierProfile;
        }

        public function test(Account $account): ?string
        {
            $this->calls[] = ['test', $account];

            return $this->onTest ? ($this->onTest)($account) : 'Account 12345 · Acme GmbH';
        }

        public function connected(Account $account): void
        {
            $this->calls[] = ['connected', $account];
            $this->onConnected && ($this->onConnected)($account);
        }

        public function disconnected(Account $account): void
        {
            $this->calls[] = ['disconnected', $account];
            $this->onDisconnected && ($this->onDisconnected)($account);
        }

        public function sharedCredentials(string $companyUuid): array
        {
            $this->calls[] = ['shared', $companyUuid];

            return $this->shared instanceof Closure ? ($this->shared)($companyUuid) : $this->shared;
        }

        public function webhook(Account $account, WebhookRequest $request): WebhookResult
        {
            $this->calls[] = ['webhook', $account, $request];

            return ($this->onWebhook)($account, $request);
        }

        /** @return string[] */
        public function called(): array
        {
            return array_column($this->calls, 0);
        }
    }

    function carrier_accounts_database(): Capsule
    {
        EloquentModel::clearBootedModels();

        $connection = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
        $container  = bind_test_container([
            'database.default'             => 'mysql',
            'database.connections.mysql'   => $connection,
            'fleetbase.connection.db'      => 'mysql',
            'fleetbase.api.routing.prefix' => '/int/v1/',
        ]);

        $capsule = new Capsule($container);
        $capsule->addConnection($connection, 'mysql');
        $capsule->setEventDispatcher(new Dispatcher($container));
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $capsule->getDatabaseManager()->setDefaultConnection('mysql');
        $container->instance('db', $capsule->getDatabaseManager());
        $container->instance('db.schema', $capsule->getConnection('mysql')->getSchemaBuilder());

        $container->instance('cache', new class {
            public function tags(array|string $names): self
            {
                return $this;
            }

            public function flush(): bool
            {
                return true;
            }
        });
        $container->instance('responsecache', new class {
            public function clear(): void
            {
            }
        });
        Facade::clearResolvedInstances();

        // as migrations/2026_12_21_000001_create_carrier_accounts_table.php makes it
        $capsule->getConnection('mysql')->getSchemaBuilder()->create('carrier_accounts', function ($table) {
            $table->increments('id');
            $table->string('uuid', 191)->nullable()->unique();
            $table->string('public_id', 191)->nullable()->unique();
            $table->string('company_uuid', 191)->nullable()->index();
            $table->string('carrier', 191)->nullable()->index();
            $table->string('name', 191)->nullable();
            $table->text('credentials')->nullable();
            $table->string('credentials_source', 191)->nullable();
            $table->json('options')->nullable();
            $table->json('modules')->nullable();
            $table->boolean('is_sandbox')->default(false);
            $table->boolean('is_enabled')->default(false);
            $table->string('status', 191)->nullable();
            $table->text('status_message')->nullable();
            $table->timestamp('tested_at')->nullable();
            $table->string('created_by_uuid', 191)->nullable();
            $table->json('meta')->nullable();
            $table->softDeletes();
            $table->timestamps();
        });

        return $capsule;
    }

    function carrier_accounts_reset(): void
    {
        Closure::bind(static function (): void {
            static::$drivers   = [];
            static::$listeners = [];
        }, null, Carriers::class)();
        Accounts::flush();
        $GLOBALS['carrier_test_reported'] = [];
    }

    /** Acme Post: a parcel carrier with a full connection form, a test system and webhooks. */
    function carrier_accounts_acme(): CarrierAccountsTestDriver
    {
        $driver = new CarrierAccountsTestDriver(new CarrierProfile(
            'acme-post',
            'Acme Post',
            CarrierProfile::PARCEL,
            [Capability::BOOK, Capability::RATES, Capability::WEBHOOKS],
            [
                Field::text('account', 'Account number')->required(),
                Field::secret('secret', 'API secret')->required(),
                Field::select('region', 'Region', ['eu' => 'Europe', 'ap' => 'Asia Pacific'])->default('eu'),
                Field::toggle('insure', 'Insure every parcel'),
                Field::number('limit', 'Limit'),
            ],
            [['code' => 'EXP', 'name' => 'Express'], ['code' => 'STD', 'name' => 'Standard']],
            labelFormats: ['pdf', 'zpl'],
            labelSizes: ['4x6', ['code' => 'A6', 'name' => 'A6']],
            hasSandbox: true,
            logo: 'https://logo.test/acme.png',
        ));
        Carriers::register($driver);

        return $driver;
    }

    /** Plain Courier: nothing to fill in, no webhooks, no test system, and no time of its own. */
    function carrier_accounts_plain(): CarrierAccountsTestDriver
    {
        $driver = new CarrierAccountsTestDriver(new CarrierProfile('plain', 'Plain Courier', CarrierProfile::COURIER, [Capability::BOOK], timeout: 0));
        Carriers::register($driver);

        return $driver;
    }

    function carrier_accounts_row(array $attributes = [], array $secrets = []): CarrierAccount
    {
        $account = (new CarrierAccount())->forceFill($attributes + ['company_uuid' => 'company-1', 'carrier' => 'acme-post', 'name' => 'Acme', 'is_enabled' => true]);
        if ($secrets) {
            $account->keep($secrets);
        }
        $account->save();

        return $account->refresh();
    }

    beforeEach(function () {
        carrier_accounts_reset();
        $this->capsule = carrier_accounts_database();
        session(['company' => 'company-1', 'user' => 'user-1']);
    });

    afterEach(function () {
        carrier_accounts_reset();
        EloquentModel::clearBootedModels();
        Facade::clearResolvedInstances();
    });

    /* ── The model ─────────────────────────────────────────────────── */

    test('an account keeps its connection form encrypted, and unreadable keys are the same as none', function () {
        $account = new CarrierAccount();
        expect($account->secrets())->toBe([]);

        $account->keep(['key' => 'abc', 'insure' => true]);
        expect($account->credentials)->toStartWith('encrypted:')
            ->and($account->credentials)->not->toContain('abc')
            ->and($account->secrets())->toBe(['key' => 'abc', 'insure' => true]);

        $account->credentials = 'written with another app key';
        expect($account->secrets())->toBe([]);

        $account->credentials = Crypt::encryptString('"only a string"');
        expect($account->secrets())->toBe([]);
    });

    test('a module keeps its own settings on an account, and a null takes a key away', function () {
        $account = new CarrierAccount(['is_enabled' => true]);

        expect($account->settings('pallet'))->toBe([])
            ->and($account->isOnFor('pallet'))->toBeTrue();

        $account->configure('pallet', ['is_on' => false, 'is_default' => true]);
        $account->configure('fleet-ops', ['is_default' => true]);
        $account->configure('pallet', ['is_default' => null, 'warehouses' => ['w1']]);

        expect($account->settings('pallet'))->toBe(['is_on' => false, 'warehouses' => ['w1']])
            ->and($account->setting('pallet', 'warehouses'))->toBe(['w1'])
            ->and($account->setting('pallet', 'is_default', 'no'))->toBe('no')
            ->and($account->isOnFor('pallet'))->toBeFalse()
            ->and($account->isOnFor('fleet-ops'))->toBeTrue();

        $account->is_enabled = false;
        expect($account->isOnFor('fleet-ops'))->toBeFalse();
    });

    /* ── Whether the tables are there ──────────────────────────────── */

    test('the accounts are ready once the table is there, and an error asking is not remembered', function () {
        expect(Accounts::ready())->toBeTrue();

        $this->capsule->getConnection('mysql')->getSchemaBuilder()->drop('carrier_accounts');
        // remembered until flushed
        expect(Accounts::ready())->toBeTrue();
        Accounts::flush();
        expect(Accounts::ready())->toBeFalse()
            ->and(Accounts::all()->all())->toBe([])
            ->and(Accounts::page()['is_ready'])->toBeFalse();

        expect(fn () => Accounts::save(['carrier' => 'acme-post']))->toThrow(RuntimeException::class, 'The carrier tables are not there yet. An administrator has to run the migrations first.');

        Accounts::flush();
        $container = Illuminate\Container\Container::getInstance();
        $schema    = $container->make('db.schema');
        $container->forgetInstance('db.schema');
        Facade::clearResolvedInstances();
        expect(Accounts::ready())->toBeFalse();

        // the failure was not kept: with the schema back, it is asked again
        $container->instance('db.schema', $schema);
        $schema->create('carrier_accounts', fn ($table) => $table->increments('id'));
        expect(Accounts::ready())->toBeTrue();
    });

    /* ── Reading ───────────────────────────────────────────────────── */

    test('only the organization’s accounts are listed, by name, and found by uuid or public id', function () {
        carrier_accounts_acme();
        $zulu  = carrier_accounts_row(['name' => 'Zulu']);
        $alpha = carrier_accounts_row(['name' => 'Alpha']);
        $other = carrier_accounts_row(['name' => 'Beta', 'company_uuid' => 'company-2']);

        expect(Accounts::all()->pluck('name')->all())->toBe(['Alpha', 'Zulu'])
            ->and(Accounts::find($alpha->uuid)->uuid)->toBe($alpha->uuid)
            ->and(Accounts::find($zulu->public_id)->uuid)->toBe($zulu->uuid)
            ->and($zulu->public_id)->toStartWith('carrier_account_');

        expect(fn () => Accounts::find($other->public_id))->toThrow(ModelNotFoundException::class);
    });

    test('an account is shaped for the browser without its secrets', function () {
        carrier_accounts_acme();
        $account = carrier_accounts_row(['status' => '', 'options' => ['label_format' => 'zpl'], 'modules' => ['pallet' => ['is_default' => true]], 'meta' => ['note' => 'Webhooks are polled.']], ['account' => '123', 'secret' => 's3cret', 'limit' => 5]);
        Accounts::mark($account, 'connected', 'Account 123');

        $shape = Accounts::shape($account->refresh());

        expect($shape)->toMatchArray([
            'id'                 => $account->public_id,
            'uuid'               => $account->uuid,
            'carrier'            => 'acme-post',
            'carrier_name'       => 'Acme Post',
            'kind'               => 'parcel',
            'logo'               => 'https://logo.test/acme.png',
            'name'               => 'Acme',
            'is_enabled'         => true,
            'is_sandbox'         => false,
            'status'             => 'connected',
            'status_message'     => 'Account 123',
            'note'               => 'Webhooks are polled.',
            'credentials_source' => null,
            'is_missing'         => false,
            'webhook_url'        => "http://fleetbase.test/int/v1/carriers/acme-post/webhook/{$account->public_id}",
        ])->and($shape['tested_at'])->toBe($account->tested_at->toIso8601String())
            ->and((array) $shape['values'])->toBe(['account' => '123', 'region' => 'eu', 'insure' => null, 'limit' => 5])
            ->and((array) $shape['secrets'])->toBe(['secret' => true])
            ->and((array) $shape['options'])->toBe(['label_format' => 'zpl'])
            ->and((array) $shape['modules'])->toBe(['pallet' => ['is_default' => true]])
            ->and(json_encode($shape))->not->toContain('s3cret');

        $blank = Accounts::shape(carrier_accounts_row(['name' => 'Blank', 'status' => null], ['secret' => '']));
        expect((array) $blank['secrets'])->toBe(['secret' => false])
            ->and($blank['status'])->toBe('untested')
            ->and($blank['tested_at'])->toBeNull();
    });

    test('an account whose carrier’s extension is gone is shown from what it kept, and cannot be used', function () {
        $account = carrier_accounts_row(['carrier' => 'gone-post', 'name' => '', 'meta' => ['carrier_name' => 'Gone Post', 'kind' => 'courier']]);

        $shape = Accounts::shape($account);
        expect($shape['is_missing'])->toBeTrue()
            ->and($shape['carrier_name'])->toBe('Gone Post')
            ->and($shape['kind'])->toBe('courier')
            ->and($shape['logo'])->toBeNull()
            ->and($shape['webhook_url'])->toBeNull()
            ->and((array) $shape['values'])->toBe([]);

        expect(Accounts::shape(carrier_accounts_row(['carrier' => 'gone-post', 'name' => 'Bare']))['carrier_name'])->toBe('gone-post');

        expect(fn () => Accounts::driver($account))->toThrow(RuntimeException::class, 'This account is for a carrier whose extension is not installed any more.');
        $account->name = 'Old Gone';
        expect(fn () => Accounts::driver($account))->toThrow(RuntimeException::class, 'Old Gone is for a carrier whose extension is not installed any more.');
        expect(fn () => Accounts::save([], $account->public_id))->toThrow(RuntimeException::class, 'The extension that brought this carrier is not installed any more. The account can only be removed.');
    });

    test('the settings page lists the installed carriers with their accounts and shared credentials', function () {
        $acme          = carrier_accounts_acme();
        $plain         = carrier_accounts_plain();
        $acme->shared  = [new SharedCredentials('cred_1', 'Pallet · Main', ['secret' => 'x'], true)];
        $plain->shared = fn () => throw new RuntimeException('The other product is down.');
        carrier_accounts_row(['name' => 'Acme one']);
        carrier_accounts_row(['name' => 'Acme two']);

        $page = Accounts::page();

        expect($page['is_ready'])->toBeTrue()
            ->and(array_column($page['carriers'], 'key'))->toBe(['acme-post', 'plain'])
            ->and($page['carriers'][0]['accounts'])->toBe(2)
            ->and($page['carriers'][0]['shared'])->toBe([['id' => 'cred_1', 'label' => 'Pallet · Main', 'is_sandbox' => true]])
            ->and($page['carriers'][0]['fields'])->toHaveCount(5)
            ->and($page['carriers'][1]['accounts'])->toBe(0)
            ->and($page['carriers'][1]['shared'])->toBe([])
            ->and(array_column($page['accounts'], 'name'))->toBe(['Acme one', 'Acme two'])
            ->and($GLOBALS['carrier_test_reported'][0]->getMessage())->toBe('The other product is down.')
            ->and($acme->calls[0])->toBe(['shared', 'company-1']);
    });

    /* ── For a driver ──────────────────────────────────────────────── */

    test('a driver gets the account with its keys in the clear and the form’s defaults filled in', function () {
        carrier_accounts_acme();
        carrier_accounts_plain();
        $account = carrier_accounts_row(['is_sandbox' => true, 'options' => ['default_service' => 'EXP']], ['account' => '123', 'secret' => 's3cret']);

        $context = Accounts::context($account);
        expect($context)->toBeInstanceOf(Account::class)
            ->and($context->id)->toBe($account->public_id)
            ->and($context->carrier)->toBe('acme-post')
            ->and($context->companyUuid)->toBe('company-1')
            ->and($context->name)->toBe('Acme')
            ->and($context->credentials)->toBe(['account' => '123', 'secret' => 's3cret', 'region' => 'eu', 'insure' => null, 'limit' => null])
            ->and($context->isSandbox)->toBeTrue()
            ->and($context->options)->toBe(['default_service' => 'EXP'])
            ->and($context->webhookUrl)->toBe("http://fleetbase.test/int/v1/carriers/acme-post/webhook/{$account->public_id}")
            ->and($context->timeout)->toBe(15);

        // a carrier without webhooks gets no address, and at least a second to answer
        $plain = Accounts::context(carrier_accounts_row(['carrier' => 'plain', 'name' => 'Plain']));
        expect($plain->webhookUrl)->toBeNull()
            ->and($plain->timeout)->toBe(1)
            ->and($plain->credentials)->toBe([]);
    });

    test('an account that uses shared credentials gets them, and their test mode, every time; gone, it is refused', function () {
        $acme         = carrier_accounts_acme();
        $acme->shared = [new SharedCredentials('cred_1', 'Pallet · Main', ['account' => 'shared-1', 'secret' => 'shared-secret'], true)];
        $account      = carrier_accounts_row(['name' => 'Shared', 'credentials_source' => 'cred_1', 'is_sandbox' => false], ['account' => 'own', 'region' => 'ap']);

        $context = Accounts::context($account);
        expect($context->credentials)->toMatchArray(['account' => 'shared-1', 'secret' => 'shared-secret', 'region' => 'ap'])
            ->and($context->isSandbox)->toBeTrue()
            ->and(Accounts::account('acme-post', $account->public_id)?->credential('secret'))->toBe('shared-secret');

        $acme->shared = [];
        expect(fn () => Accounts::context($account))->toThrow(CarrierException::class, 'Shared uses credentials that are kept elsewhere, and they are gone. Connect it again in the carrier settings.')
            // the extension's own address gets nothing, and nothing is reported
            ->and(Accounts::account('acme-post', $account->public_id))->toBeNull()
            ->and($GLOBALS['carrier_test_reported'])->toBe([]);
    });

    test('a carrier’s own webhook address gets only an enabled account of an installed carrier', function () {
        carrier_accounts_acme();
        $on  = carrier_accounts_row(['name' => 'On'], ['account' => '1', 'secret' => 's']);
        $off = carrier_accounts_row(['name' => 'Off', 'is_enabled' => false]);
        $odd = carrier_accounts_row(['name' => 'Odd', 'carrier' => 'gone-post']);

        expect(Accounts::account('acme-post', $on->public_id)?->name)->toBe('On')
            ->and(Accounts::account('acme-post', $off->public_id))->toBeNull()
            ->and(Accounts::account('acme-post', 'carrier_account_nobody'))->toBeNull()
            ->and(Accounts::account('gone-post', $odd->public_id))->toBeNull()
            // the id is the carrier's own: another carrier's key does not find it
            ->and(Accounts::account('plain', $on->public_id))->toBeNull();

        $this->capsule->getConnection('mysql')->getSchemaBuilder()->drop('carrier_accounts');
        Accounts::flush();
        expect(Accounts::account('acme-post', $on->public_id))->toBeNull();
    });

    test('a module may book with the accounts that are on for it and whose carrier can do what it asks', function () {
        carrier_accounts_acme();
        carrier_accounts_plain();
        carrier_accounts_row(['name' => 'A acme']);
        carrier_accounts_row(['name' => 'B plain', 'carrier' => 'plain']);
        carrier_accounts_row(['name' => 'C off for pallet', 'modules' => ['pallet' => ['is_on' => false]]]);
        carrier_accounts_row(['name' => 'D disabled', 'is_enabled' => false]);
        carrier_accounts_row(['name' => 'E gone', 'carrier' => 'gone-post']);

        expect(Accounts::usable('pallet')->pluck('name')->all())->toBe(['A acme', 'B plain'])
            ->and(Accounts::usable('pallet', Capability::RATES)->pluck('name')->all())->toBe(['A acme'])
            ->and(Accounts::usable('fleet-ops')->pluck('name')->all())->toBe(['A acme', 'B plain', 'C off for pallet'])
            ->and(Accounts::usable('pallet')->keys()->all())->toBe([0, 1]);
    });

    /* ── Writing ───────────────────────────────────────────────────── */

    test('connecting an account keeps its form, tests it, and tells the carrier', function () {
        $acme = carrier_accounts_acme();

        $saved = Accounts::save([
            'carrier'    => 'acme-post',
            'name'       => '  Acme main ',
            'values'     => ['account' => ' 123 ', 'secret' => 's3cret', 'region' => 'ap', 'insure' => 1, 'limit' => '25.5', 'stray' => 'dropped'],
            'is_sandbox' => true,
            'options'    => ['default_service' => 'EXP', 'label_format' => 'gif', 'label_size' => 'A6'],
            'modules'    => ['pallet' => ['is_default' => true], 'fleet-ops' => 'not settings', 0 => ['is_on' => false]],
        ]);

        expect($saved->exists)->toBeTrue()
            ->and($saved->name)->toBe('Acme main')
            ->and($saved->company_uuid)->toBe('company-1')
            ->and($saved->created_by_uuid)->toBe('user-1')
            ->and($saved->is_enabled)->toBeTrue()
            ->and($saved->is_sandbox)->toBeTrue()
            ->and($saved->secrets())->toBe(['account' => '123', 'secret' => 's3cret', 'region' => 'ap', 'insure' => true, 'limit' => 25.5])
            ->and($saved->options)->toBe(['default_service' => 'EXP', 'label_size' => 'A6'])
            ->and($saved->modules)->toBe(['pallet' => ['is_default' => true]])
            ->and($saved->meta)->toBe(['carrier_name' => 'Acme Post', 'kind' => 'parcel'])
            ->and($saved->status)->toBe('connected')
            ->and($saved->status_message)->toBe('Account 12345 · Acme GmbH')
            ->and($saved->tested_at)->not->toBeNull()
            ->and($acme->called())->toBe(['test', 'connected'])
            ->and($acme->calls[1][1]->webhookUrl)->toBe("http://fleetbase.test/int/v1/carriers/acme-post/webhook/{$saved->public_id}");
    });

    test('an account without a name is called after its carrier, numbered when there are others', function () {
        carrier_accounts_acme();
        carrier_accounts_plain();
        $values = ['account' => '1', 'secret' => 's'];

        $first  = Accounts::save(['carrier' => 'acme-post', 'values' => $values]);
        $second = Accounts::save(['carrier' => 'acme-post', 'name' => '   ', 'values' => $values]);
        $plain  = Accounts::save(['carrier' => 'plain', 'is_sandbox' => true]);

        expect($first->name)->toBe('Acme Post')
            ->and($second->name)->toBe('Acme Post 2')
            ->and($plain->name)->toBe('Plain Courier')
            // the carrier has no test system: the account cannot be in test mode
            ->and($plain->is_sandbox)->toBeFalse();
    });

    test('a name is short and the organization’s own', function () {
        carrier_accounts_acme();
        carrier_accounts_row(['name' => 'Main']);
        carrier_accounts_row(['name' => 'Elsewhere', 'company_uuid' => 'company-2']);
        $values = ['account' => '1', 'secret' => 's'];

        expect(fn () => Accounts::save(['carrier' => 'acme-post', 'name' => str_repeat('x', 81), 'values' => $values]))->toThrow(RuntimeException::class, 'Keep the account’s name under 80 characters.');
        expect(fn () => Accounts::save(['carrier' => 'acme-post', 'name' => 'MAIN', 'values' => $values]))->toThrow(RuntimeException::class, 'There is an account called MAIN already. Give this one another name.');
        expect(fn () => Accounts::save(['carrier' => 'nobody', 'values' => $values]))->toThrow(RuntimeException::class, 'Choose a carrier that is installed.');

        expect(Accounts::save(['carrier' => 'acme-post', 'name' => 'Elsewhere', 'values' => $values])->name)->toBe('Elsewhere');
    });

    test('changing an account keeps a secret left empty, and its own name is not taken', function () {
        carrier_accounts_acme();
        $account = carrier_accounts_row(['name' => 'Main'], ['account' => '1', 'secret' => 'kept', 'region' => 'ap']);

        $saved = Accounts::save(['name' => 'main', 'values' => ['secret' => '', 'account' => '2']], $account->public_id);

        expect($saved->uuid)->toBe($account->uuid)
            ->and($saved->name)->toBe('main')
            ->and($saved->secrets())->toBe(['account' => '2', 'secret' => 'kept', 'region' => 'ap', 'insure' => false, 'limit' => null]);

        // the name is kept when none is given
        expect(Accounts::save(['values' => ['limit' => 'many']], $account->uuid)->name)->toBe('main')
            ->and(Accounts::find($account->uuid)->secrets()['limit'])->toBeNull();
    });

    test('the connection form is checked before anything is kept', function () {
        carrier_accounts_acme();
        $save = fn (array $values) => fn () => Accounts::save(['carrier' => 'acme-post', 'values' => $values + ['account' => '1', 'secret' => 's']]);

        expect($save(['region' => 'mars']))->toThrow(RuntimeException::class, 'Choose Region from the list.')
            ->and($save(['account' => ['not', 'text']]))->toThrow(RuntimeException::class, 'Account number is needed to connect Acme Post.')
            ->and($save(['secret' => '']))->toThrow(RuntimeException::class, 'API secret is needed to connect Acme Post.')
            ->and($save(['account' => str_repeat('1', 4001)]))->toThrow(RuntimeException::class, 'Account number is too long.')
            ->and(CarrierAccount::count())->toBe(0);
    });

    test('an account may use credentials kept elsewhere, while they are there', function () {
        $acme         = carrier_accounts_acme();
        $acme->shared = [new SharedCredentials('cred_1', 'Pallet · Main', ['account' => 'shared', 'secret' => 'shared-secret'])];

        expect(fn () => Accounts::save(['carrier' => 'acme-post', 'credentials_source' => 'cred_gone']))->toThrow(RuntimeException::class, 'Those credentials are not there any more. Choose others, or type them in.');

        // the form's required fields are not needed: the shared ones fill them
        $acme->calls = [];
        $saved       = Accounts::save(['carrier' => 'acme-post', 'credentials_source' => ' cred_1 ']);
        expect($saved->credentials_source)->toBe('cred_1')
            ->and($saved->status)->toBe('connected')
            ->and($acme->called())->toBe(['shared', 'shared', 'test', 'shared', 'connected'])
            ->and($acme->calls[2][1]->credentials['secret'])->toBe('shared-secret');

        // left out, the source stays; emptied, the account uses its own again
        expect(Accounts::save(['name' => 'Still shared'], $saved->public_id)->credentials_source)->toBe('cred_1');
        expect(fn () => Accounts::save(['credentials_source' => ''], $saved->public_id))->toThrow(RuntimeException::class, 'Account number is needed to connect Acme Post.');
        expect(Accounts::save(['credentials_source' => '', 'values' => ['account' => '1', 'secret' => 's']], $saved->public_id)->credentials_source)->toBeNull();
    });

    test('an account turned off is not tested, and the carrier is told, whatever it throws', function () {
        $acme                 = carrier_accounts_acme();
        $acme->onDisconnected = fn () => throw new RuntimeException('Could not take the webhook back.');

        $saved = Accounts::save(['carrier' => 'acme-post', 'is_enabled' => false, 'values' => ['account' => '1', 'secret' => 's']]);

        expect($saved->is_enabled)->toBeFalse()
            ->and($saved->status)->toBe('untested')
            ->and($acme->called())->toBe(['disconnected'])
            ->and($GLOBALS['carrier_test_reported'])->toBe([]);
    });

    test('“connected, but” is kept as a note beside the account until the carrier is told without one', function () {
        $acme              = carrier_accounts_acme();
        $acme->onConnected = fn () => throw CarrierException::notice(str_repeat('n', 600));
        $values            = ['account' => '1', 'secret' => 's'];

        $saved = Accounts::save(['carrier' => 'acme-post', 'values' => $values]);
        expect($saved->status)->toBe('connected')
            ->and($saved->meta['note'])->toBe(str_repeat('n', 500))
            ->and($saved->meta['carrier_name'])->toBe('Acme Post');

        $acme->onConnected = null;
        $again             = Accounts::save([], $saved->public_id);
        expect($again->meta)->toBe(['carrier_name' => 'Acme Post', 'kind' => 'parcel'])
            ->and(Accounts::shape($again)['note'])->toBeNull();
    });

    test('a carrier that cannot be told about an account marks it as failing', function () {
        $acme              = carrier_accounts_acme();
        $acme->onConnected = fn () => throw CarrierException::refused('The webhook address is not reachable.');
        $values            = ['account' => '1', 'secret' => 's'];

        $refused = Accounts::save(['carrier' => 'acme-post', 'name' => 'Refused', 'values' => $values]);
        expect($refused->status)->toBe('failed')
            ->and($refused->status_message)->toBe('The webhook address is not reachable.')
            ->and($GLOBALS['carrier_test_reported'])->toBe([]);

        $acme->onConnected = fn () => throw new LogicException('null pointer in the SDK');
        $broken            = Accounts::save(['carrier' => 'acme-post', 'name' => 'Broken', 'values' => $values]);
        expect($broken->status)->toBe('failed')
            ->and($broken->status_message)->toBe('Acme Post could not be told about this account.')
            ->and($GLOBALS['carrier_test_reported'][0]->getMessage())->toBe('null pointer in the SDK');
    });

    test('testing an account keeps the carrier’s answer on it', function () {
        $acme    = carrier_accounts_acme();
        $account = carrier_accounts_row([], ['account' => '1', 'secret' => 's']);

        expect(Accounts::test($account))->toBeTrue()
            ->and($account->refresh()->status)->toBe('connected');

        $acme->onTest = fn () => throw CarrierException::credentials();
        expect(Accounts::test($account))->toBeFalse()
            ->and($account->refresh()->status)->toBe('failed')
            ->and($account->status_message)->toBe('The carrier did not accept these keys.');

        $acme->onTest = fn () => throw new RuntimeException('cURL error 28');
        expect(Accounts::test($account))->toBeFalse()
            ->and($account->refresh()->status_message)->toBe('Acme Post could not be reached.')
            ->and($GLOBALS['carrier_test_reported'][0]->getMessage())->toBe('cURL error 28');

        // a failed test on save does not tell the carrier
        $acme->calls = [];
        Accounts::save([], $account->public_id);
        expect($acme->called())->toBe(['test']);

        $acme->onTest = fn () => null;
        Accounts::test($account);
        expect($account->refresh()->status)->toBe('connected')
            ->and($account->status_message)->toBeNull();

        Accounts::mark($account, 'failed', str_repeat('m', 700));
        expect(mb_strlen($account->refresh()->status_message))->toBe(500);
    });

    test('removing an account takes its keys at once and keeps the row for what it booked', function () {
        $acme    = carrier_accounts_acme();
        $account = carrier_accounts_row([], ['account' => '1', 'secret' => 's']);
        $gone    = carrier_accounts_row(['name' => 'Gone', 'carrier' => 'gone-post'], ['k' => 'v']);

        Accounts::remove($account->public_id);
        Accounts::remove($gone->uuid);

        expect($acme->called())->toBe(['disconnected'])
            ->and($acme->calls[0][1]->credentials['secret'])->toBe('s')
            ->and(CarrierAccount::count())->toBe(0)
            ->and(Accounts::all()->all())->toBe([]);

        $kept = CarrierAccount::withTrashed()->orderBy('name')->get();
        expect($kept->pluck('name')->all())->toBe(['Acme', 'Gone'])
            ->and($kept->pluck('credentials')->all())->toBe([null, null])
            ->and($kept->pluck('is_enabled')->all())->toBe([false, false])
            ->and($kept->every(fn ($row) => $row->trashed()))->toBeTrue();
    });

    /* ── Webhooks ──────────────────────────────────────────────────── */

    test('a webhook for no such account, a turned-off one, or a carrier without webhooks is answered 404', function () {
        carrier_accounts_acme();
        carrier_accounts_plain();
        $off   = carrier_accounts_row(['is_enabled' => false]);
        $plain = carrier_accounts_row(['carrier' => 'plain', 'name' => 'Plain']);
        $on    = carrier_accounts_row(['name' => 'On']);
        $none  = [404, ['error' => 'There is no such carrier account.']];
        $ping  = new WebhookRequest('POST', [], '{}');

        expect(Webhooks::handle('gone-post', $on->public_id, $ping))->toBe($none)
            ->and(Webhooks::handle('acme-post', 'carrier_account_nobody', $ping))->toBe($none)
            ->and(Webhooks::handle('acme-post', $off->public_id, $ping))->toBe($none)
            ->and(Webhooks::handle('plain', $plain->public_id, $ping))->toBe($none);

        $this->capsule->getConnection('mysql')->getSchemaBuilder()->drop('carrier_accounts');
        Accounts::flush();
        expect(Webhooks::handle('acme-post', $on->public_id, $ping))->toBe($none);
    });

    test('a webhook’s updates go to every module, and the carrier is told how many were taken', function () {
        $acme    = carrier_accounts_acme();
        $account = carrier_accounts_row(['company_uuid' => 'company-9'], ['secret' => 'whsec']);
        $heard   = [];

        Carriers::listen('pallet', function (string $carrier, string $companyUuid, Tracking $update) use (&$heard) {
            $heard[] = ['pallet', $carrier, $companyUuid, $update->trackingNumber];

            return $update->trackingNumber === 'TRK-1';
        });
        Carriers::listen('fleet-ops', function (string $carrier, string $companyUuid, Tracking $update) {
            throw new RuntimeException('fleet-ops is broken');
        });

        $acme->onWebhook = function (Account $account, WebhookRequest $request) {
            expect($account->credential('secret'))->toBe('whsec')
                ->and($request->json('ping'))->toBeTrue();

            return WebhookResult::updates([new Tracking(TrackingStatus::DELIVERED, trackingNumber: 'TRK-1'), new Tracking(TrackingStatus::IN_TRANSIT, trackingNumber: 'TRK-2'), 'not an update']);
        };

        expect(Webhooks::handle('acme-post', $account->public_id, new WebhookRequest('POST', [], '{"ping":true}')))->toBe([200, ['status' => 'ok', 'updated' => 1]])
            ->and($heard)->toBe([['pallet', 'acme-post', 'company-9', 'TRK-1'], ['pallet', 'acme-post', 'company-9', 'TRK-2']])
            // one module failing is reported and does not keep the update from the others
            ->and($GLOBALS['carrier_test_reported'])->toHaveCount(2)
            ->and($GLOBALS['carrier_test_reported'][0]->getMessage())->toBe('fleet-ops is broken');

        $acme->onWebhook = fn () => WebhookResult::answer('challenge-123', 202);
        expect(Webhooks::handle('acme-post', $account->public_id, new WebhookRequest('GET', [], '')))->toBe([202, 'challenge-123']);
    });

    test('a webhook the driver refuses is answered 401 for a bad signature, 400 otherwise, and 500 when it breaks', function () {
        $acme    = carrier_accounts_acme();
        $account = carrier_accounts_row();
        $request = new WebhookRequest('POST', [], '{}');

        $acme->onWebhook = fn () => throw CarrierException::signature();
        expect(Webhooks::handle('acme-post', $account->public_id, $request))->toBe([401, ['error' => 'The signature does not match.']]);

        $acme->onWebhook = fn () => throw CarrierException::refused('Unknown event.');
        expect(Webhooks::handle('acme-post', $account->public_id, $request))->toBe([400, ['error' => 'Unknown event.']]);

        $acme->onWebhook = fn () => throw new TypeError('bad payload');
        expect(Webhooks::handle('acme-post', $account->public_id, $request))->toBe([500, ['error' => 'The update could not be taken.']])
            ->and($GLOBALS['carrier_test_reported'][0]->getMessage())->toBe('bad payload');
    });

    test('an update pushed by a carrier’s own address reaches no module when none listens', function () {
        expect(Webhooks::push('acme-post', 'company-1', new Tracking(TrackingStatus::PENDING)))->toBe(0);
    });

    test('the webhook route hands the carrier’s call over untouched and answers as the driver says', function () {
        $acme     = carrier_accounts_acme();
        $account  = carrier_accounts_row();
        $received = null;

        $acme->onWebhook = function (Account $account, WebhookRequest $request) use (&$received) {
            $received = $request;

            return WebhookResult::answer(['ok' => true], 201);
        };

        $http     = Request::create('/int/v1/carriers/acme-post/webhook/' . $account->public_id . '?ping=1', 'POST', [], [], [], ['HTTP_X_ACME_SIGNATURE' => 'sig', 'REMOTE_ADDR' => '10.0.0.7', 'CONTENT_TYPE' => 'application/json'], '{"event":"delivered"}');
        $response = (new CarrierWebhookController())->handle($http, 'acme-post', $account->public_id);

        expect($response)->toBeInstanceOf(JsonResponse::class)
            ->and($response->getStatusCode())->toBe(201)
            ->and($response->getData(true))->toBe(['ok' => true])
            ->and($received->method)->toBe('POST')
            ->and($received->header('X-Acme-Signature'))->toBe('sig')
            ->and($received->headers['content-type'])->toBe('application/json')
            ->and($received->body)->toBe('{"event":"delivered"}')
            ->and($received->query)->toBe(['ping' => '1'])
            ->and($received->ip)->toBe('10.0.0.7');

        $acme->onWebhook = fn () => WebhookResult::answer('echo-me');
        $text            = (new CarrierWebhookController())->handle(Request::create('/hook', 'GET'), 'acme-post', $account->public_id);
        expect($text)->not->toBeInstanceOf(JsonResponse::class)
            ->and($text->getStatusCode())->toBe(200)
            ->and($text->getContent())->toBe('echo-me');

        $missing = (new CarrierWebhookController())->handle(Request::create('/hook', 'POST'), 'acme-post', 'carrier_account_nobody');
        expect($missing->getStatusCode())->toBe(404)
            ->and($missing->getData(true))->toBe(['error' => 'There is no such carrier account.']);
    });

    test('a carrier’s calls are taken at the account’s address, by any method a carrier uses, without signing in', function () {
        $container = Illuminate\Container\Container::getInstance();
        $router    = new Router(new Dispatcher($container), $container);
        $container->instance('router', $router);
        Facade::clearResolvedInstance('router');

        require __DIR__ . '/../../../src/Carriers/routes.php';

        $routes = $router->getRoutes()->getRoutes();
        expect($routes)->toHaveCount(1)
            ->and($routes[0]->uri())->toBe('int/v1/carriers/{carrier}/webhook/{account}')
            ->and($routes[0]->methods())->toBe(['GET', 'POST', 'PUT', 'PATCH', 'HEAD'])
            ->and($routes[0]->getActionName())->toBe(CarrierWebhookController::class . '@handle')
            ->and($routes[0]->gatherMiddleware())->toBe([]);

        $matched = $router->getRoutes()->match(Request::create('/int/v1/carriers/acme-post/webhook/carrier_account_1', 'PUT'));
        expect($matched->parameters())->toBe(['carrier' => 'acme-post', 'account' => 'carrier_account_1']);
    });
}
