<?php

namespace Illuminate\Foundation\Bus {
    if (!trait_exists(Dispatchable::class)) {
        trait Dispatchable
        {
        }
    }
}

namespace {
    use Fleetbase\Http\Controllers\Internal\v1\AdminJobController;
    use Fleetbase\Jobs\RunScheduledTask;
    use Fleetbase\Support\AdminQueues;
    use Fleetbase\Support\QueueHeartbeat;
    use Illuminate\Cache\ArrayStore;
    use Illuminate\Cache\Repository as CacheRepository;
    use Illuminate\Console\Events\ScheduledTaskFailed;
    use Illuminate\Console\Events\ScheduledTaskFinished;
    use Illuminate\Console\Events\ScheduledTaskStarting;
    use Illuminate\Console\Scheduling\EventMutex;
    use Illuminate\Console\Scheduling\Schedule;
    use Illuminate\Console\Scheduling\SchedulingMutex;
    use Illuminate\Container\Container;
    use Illuminate\Contracts\Encryption\Encrypter;
    use Illuminate\Database\Capsule\Manager as Capsule;
    use Illuminate\Database\Eloquent\Model as EloquentModel;
    use Illuminate\Events\Dispatcher;
    use Illuminate\Http\Request;
    use Illuminate\Queue\Failed\DatabaseFailedJobProvider;
    use Illuminate\Support\Carbon;
    use Illuminate\Support\Facades\Facade;

    class AdminQueuesGapQueue
    {
        public array $pushed = [];

        /** Queues whose connection is down. */
        public array $down = [];

        public function connection($name = null): object
        {
            $manager = $this;

            return new class($manager, (string) $name) {
                public function __construct(private AdminQueuesGapQueue $manager, private string $name)
                {
                }

                public function pushRaw($payload, $queue = null, array $options = []): string
                {
                    if (in_array($queue, $this->manager->down, true)) {
                        throw new RuntimeException('Connection refused [tcp://redis:6379]');
                    }

                    $this->manager->pushed[] = ['connection' => $this->name, 'queue' => $queue, 'payload' => $payload];

                    return 'pushed';
                }
            };
        }
    }

    /** A queued job with a time limit, as `queue:retry` moves forward. */
    class AdminQueuesGapTimedJob
    {
        public function retryUntil(): DateTimeInterface
        {
            return Carbon::now()->addHour();
        }
    }

    /** A failed job provider that does not keep its jobs in the database. */
    class AdminQueuesGapFileFailer
    {
        public function all(): array
        {
            return [(object) ['id' => 'f-1', 'queue' => 'default', 'payload' => '{}', 'exception' => 'RuntimeException', 'failed_at' => '2026-12-17 09:00:00']];
        }
    }

    class AdminQueuesGapEventMutex implements EventMutex
    {
        public function create($event)
        {
            return true;
        }

        public function exists($event)
        {
            return false;
        }

        public function forget($event)
        {
        }
    }

    class AdminQueuesGapSchedulingMutex implements SchedulingMutex
    {
        public function create($event, DateTimeInterface $time)
        {
            return true;
        }

        public function exists($event, DateTimeInterface $time)
        {
            return false;
        }
    }

    class AdminQueuesGapBrokenCache
    {
        public function __call($method, $arguments)
        {
            throw new RuntimeException('Cache connection refused');
        }
    }

    function admin_queues_gap_fixture(array $config = []): array
    {
        EloquentModel::clearBootedModels();
        Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'UTC'));
        Container::setInstance(new FleetbaseTestContainer());

        $sqlite    = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => ''];
        $container = bind_test_container(array_merge([
            'database.default'           => 'mysql',
            'database.connections.mysql' => $sqlite,
            'queue.default'              => 'redis',
            'queue.connections.redis'    => ['driver' => 'redis', 'queue' => 'default'],
            'queue.failed'               => ['driver' => 'database', 'database' => 'mysql', 'table' => 'failed_jobs'],
        ], $config));

        $container->instance('cache', new CacheRepository(new ArrayStore()));
        $events = new Dispatcher($container);
        $container->instance('events', $events);
        $queue = new AdminQueuesGapQueue();
        $container->instance('queue', $queue);
        Facade::clearResolvedInstances();

        $capsule = new Capsule($container);
        $capsule->addConnection($sqlite, 'mysql');
        $capsule->setEventDispatcher($events);
        $capsule->setAsGlobal();
        $capsule->bootEloquent();
        $capsule->getDatabaseManager()->setDefaultConnection('mysql');
        $container->instance('db', $capsule->getDatabaseManager());
        Facade::clearResolvedInstance('db');

        $capsule->getConnection('mysql')->getSchemaBuilder()->create('failed_jobs', function ($table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->nullable();
        });

        $container->instance('queue.failer', new DatabaseFailedJobProvider($capsule->getDatabaseManager(), 'mysql', 'failed_jobs'));

        AdminQueues::flush();
        QueueHeartbeat::reset();

        return compact('container', 'capsule', 'queue', 'events');
    }

    function admin_queues_gap_failed(string $uuid, string $queue, string $payload, string $failedAt = '2026-12-17 09:00:00'): int
    {
        return (int) app('db')->connection('mysql')->table('failed_jobs')->insertGetId([
            'uuid'       => $uuid,
            'connection' => 'redis',
            'queue'      => $queue,
            'payload'    => $payload,
            'exception'  => 'RuntimeException: Boom in /app/Job.php:12',
            'failed_at'  => $failedAt,
        ]);
    }

    function admin_queues_gap_job(array $data = [], int $attempts = 3): string
    {
        return json_encode(['uuid' => 'job', 'displayName' => 'App\\Jobs\\SendInvoice', 'job' => 'Illuminate\\Queue\\CallQueuedHandler@call', 'attempts' => $attempts, 'data' => $data]);
    }

    afterEach(function () {
        Carbon::setTestNow();
        AdminQueues::flush();
        QueueHeartbeat::reset();
        EloquentModel::unsetConnectionResolver();
        EloquentModel::clearBootedModels();
        Container::setInstance(new FleetbaseTestContainer());
        Facade::clearResolvedInstances();
    });

    // ---------------------------------------------------------------------------------------
    // Failed jobs on the `database` provider, which looks jobs up by their numeric id
    // ---------------------------------------------------------------------------------------

    test('on the database provider a failed job is found by its numeric id or by its uuid', function () {
        admin_queues_gap_fixture();
        $id = admin_queues_gap_failed('uuid-1', 'default', admin_queues_gap_job());

        expect(AdminQueues::findFailed((string) $id)->uuid)->toBe('uuid-1')
            ->and(AdminQueues::findFailed('uuid-1')->id)->toBe($id)
            ->and(AdminQueues::findFailed('uuid-unknown'))->toBeNull()
            ->and(AdminQueues::forget('uuid-unknown'))->toBeFalse()
            ->and(AdminQueues::forget('uuid-1'))->toBeTrue()
            ->and(AdminQueues::findFailed((string) $id))->toBeNull();
    });

    test('retry all can be limited to one queue', function () {
        admin_queues_gap_fixture();
        admin_queues_gap_failed('uuid-1', 'default', admin_queues_gap_job(), '2026-12-17 08:00:00');
        admin_queues_gap_failed('uuid-2', 'webhooks', admin_queues_gap_job(), '2026-12-17 08:30:00');
        admin_queues_gap_failed('uuid-3', 'webhooks', admin_queues_gap_job(), '2026-12-17 09:00:00');

        expect(AdminQueues::failedIds('webhooks'))->toBe(['uuid-3', 'uuid-2'])
            ->and(AdminQueues::failedIds())->toBe(['uuid-3', 'uuid-2', 'uuid-1']);
    });

    test('retry moves a timed job\'s deadline forward, pushes unreadable payloads unchanged and reports a queue it cannot reach', function () {
        $fixture = admin_queues_gap_fixture();
        $fixture['container']->instance(Encrypter::class, new TestEncrypter());
        $fixture['queue']->down = ['reports'];

        admin_queues_gap_failed('timed', 'default', admin_queues_gap_job(['commandName' => AdminQueuesGapTimedJob::class, 'command' => serialize(new AdminQueuesGapTimedJob())]));
        $raw       = admin_queues_gap_failed('raw', 'default', 'not json');
        $encrypted = admin_queues_gap_job(['commandName' => 'App\\Jobs\\Secret', 'command' => 'cipher-text-from-another-app-key']);
        admin_queues_gap_failed('foreign-key', 'default', $encrypted);
        $plain = admin_queues_gap_job(['commandName' => 'App\\Jobs\\Closure']);
        admin_queues_gap_failed('no-command', 'default', $plain);
        admin_queues_gap_failed('unreachable', 'reports', admin_queues_gap_job());

        $result = AdminQueues::retry(['timed', (string) $raw, 'foreign-key', 'no-command', 'unreachable']);
        $pushed = collect($fixture['queue']->pushed);

        expect(array_column($result['retried'], 'id'))->toBe(['timed', (string) $raw, 'foreign-key', 'no-command'])
            ->and($result['errors'])->toBe([['id' => 'unreachable', 'error' => 'Connection refused [tcp://redis:6379]']])
            ->and($result['missing'])->toBe([]);

        $timed = json_decode($pushed[0]['payload'], true);
        expect($timed['attempts'])->toBe(0)
            ->and($timed['retryUntil'])->toBe(Carbon::parse('2026-12-17 11:00:00')->getTimestamp())
            // A payload that is not JSON, a command this app cannot decrypt and one without a command go back as they were.
            ->and($pushed[1]['payload'])->toBe('not json')
            ->and(json_decode($pushed[2]['payload'], true))->toBe(array_merge(json_decode($encrypted, true), ['attempts' => 0]))
            ->and(json_decode($pushed[3]['payload'], true))->toBe(array_merge(json_decode($plain, true), ['attempts' => 0]))
            // The job that could not be pushed stays in the failed list.
            ->and(AdminQueues::failedIds())->toBe(['unreachable']);
    });

    test('a failed job with a failed_at that is not a date is shown as stored', function () {
        expect(AdminQueues::present((object) ['id' => 7, 'queue' => 'default', 'payload' => admin_queues_gap_job(), 'exception' => 'RuntimeException: Boom', 'failed_at' => 'yesterday-ish'])['failed_at'])->toBe('yesterday-ish');
    });

    // ---------------------------------------------------------------------------------------
    // Which queues are known
    // ---------------------------------------------------------------------------------------

    test('a database queue lists the queues its jobs table holds, and an unreadable failed jobs table is passed over', function () {
        $fixture = admin_queues_gap_fixture([
            'queue.default'              => 'database',
            'queue.connections.database' => ['driver' => 'database', 'table' => 'jobs', 'queue' => 'default'],
            'queue.failed'               => ['driver' => 'database-uuids', 'database' => 'mysql', 'table' => 'failed_jobs_archive'],
        ]);
        $schema = $fixture['capsule']->getConnection('mysql')->getSchemaBuilder();
        $schema->create('jobs', function ($table) {
            $table->id();
            $table->string('queue');
            $table->longText('payload');
        });
        app('db')->connection('mysql')->table('jobs')->insert([['queue' => 'imports', 'payload' => '{}'], ['queue' => 'imports', 'payload' => '{}'], ['queue' => 'default', 'payload' => '{}']]);

        // No webhook queue is configured, and the failed jobs table does not exist.
        expect(AdminQueues::queues())->toBe([
            ['name' => 'default', 'connection' => 'database'],
            ['name' => 'imports', 'connection' => 'database'],
        ]);

        $schema->drop('jobs');
        expect(AdminQueues::queues())->toBe([['name' => 'default', 'connection' => 'database']]);
    });

    test('a failed jobs connection that does not exist counts jobs through the provider', function () {
        $fixture = admin_queues_gap_fixture(['queue.failed' => ['driver' => 'database-uuids', 'database' => 'reporting', 'table' => 'failed_jobs']]);
        $fixture['container']->instance('queue.failer', new AdminQueuesGapFileFailer());

        expect(AdminQueues::failedTable())->toBeNull()
            ->and(AdminQueues::failedCount())->toBe(1);
    });

    test('the failed jobs list answers 503 when the table cannot be read', function () {
        admin_queues_gap_fixture(['queue.failed' => ['driver' => 'database-uuids', 'database' => 'mysql', 'table' => 'failed_jobs_archive']]);

        $response = (new AdminJobController())->failed(Request::create('/int/v1/admin/jobs/failed', 'GET', ['queue' => 'default']));

        expect($response->getStatusCode())->toBe(503)
            ->and($response->getData(true)['errors'][0])->toStartWith('Failed jobs cannot be read: ');
    });

    // ---------------------------------------------------------------------------------------
    // The worker heartbeat with a cache that is down or holds something else
    // ---------------------------------------------------------------------------------------

    test('the worker heartbeat never fails a worker loop and reads as stopped while the cache is down', function () {
        $fixture = admin_queues_gap_fixture();
        $fixture['container']->instance('cache', new AdminQueuesGapBrokenCache());
        Facade::clearResolvedInstance('cache');

        QueueHeartbeat::beat('redis', 'default');

        expect(QueueHeartbeat::last())->toBeNull()
            ->and(QueueHeartbeat::age())->toBeNull()
            ->and(QueueHeartbeat::status()['alive'])->toBeFalse();
    });

    test('a heartbeat whose time cannot be read has no age', function () {
        admin_queues_gap_fixture();
        app('cache')->put(QueueHeartbeat::CACHE_KEY, ['at' => 'not-a-time', 'connection' => 'redis', 'queue' => 'default'], 60);

        expect(QueueHeartbeat::age())->toBeNull()
            ->and(QueueHeartbeat::status())->toMatchArray(['alive' => false, 'last_heartbeat_at' => 'not-a-time', 'queue' => 'default']);
    });

    // ---------------------------------------------------------------------------------------
    // Running a scheduled task now
    // ---------------------------------------------------------------------------------------

    test('a scheduled task that throws is reported as failed to the schedule monitor and fails the job', function () {
        $fixture = admin_queues_gap_fixture(['schedule-monitor.models' => [
            'monitored_scheduled_task'     => Spatie\ScheduleMonitor\Models\MonitoredScheduledTask::class,
            'monitored_scheduled_log_item' => Spatie\ScheduleMonitor\Models\MonitoredScheduledTaskLogItem::class,
        ]]);
        $fixture['capsule']->getConnection('mysql')->getSchemaBuilder()->create('monitored_scheduled_tasks', function ($table) {
            $table->bigIncrements('id');
            $table->string('name');
            $table->string('type')->nullable();
            $table->string('cron_expression');
            $table->string('timezone')->nullable();
            $table->string('ping_url')->nullable();
            $table->dateTime('last_started_at')->nullable();
            $table->dateTime('last_finished_at')->nullable();
            $table->dateTime('last_failed_at')->nullable();
            $table->dateTime('last_skipped_at')->nullable();
            $table->dateTime('registered_on_oh_dear_at')->nullable();
            $table->dateTime('last_pinged_at')->nullable();
            $table->integer('grace_time_in_minutes');
            $table->timestamps();
        });
        app()->instance(EventMutex::class, new AdminQueuesGapEventMutex());
        app()->instance(SchedulingMutex::class, new AdminQueuesGapSchedulingMutex());
        $schedule = new Schedule('UTC');
        app()->instance(Schedule::class, $schedule);
        $monitored = new Spatie\ScheduleMonitor\Support\ScheduledTasks\MonitoredScheduledTasks();
        app()->instance(Spatie\ScheduleMonitor\Support\ScheduledTasks\MonitoredScheduledTasks::class, $monitored);

        $event = $schedule->call(function () {
            throw new RuntimeException('The sandbox database is unreachable.');
        });
        $monitored->setMonitorName($event, 'sandbox-sync');

        $seen = [];
        foreach ([ScheduledTaskStarting::class => 'starting', ScheduledTaskFinished::class => 'finished', ScheduledTaskFailed::class => 'failed'] as $class => $name) {
            $fixture['events']->listen($class, function ($event) use (&$seen, $name) {
                $seen[] = $name . ($event instanceof ScheduledTaskFailed ? ': ' . $event->exception->getMessage() : '');
            });
        }

        expect(fn () => (new RunScheduledTask('sandbox-sync'))->handle())->toThrow(RuntimeException::class, 'The sandbox database is unreachable.')
            ->and($seen)->toBe(['starting', 'failed: The sandbox database is unreachable.']);
    });
}
