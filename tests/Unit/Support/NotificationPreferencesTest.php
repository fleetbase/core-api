<?php

use Fleetbase\Models\User;
use Fleetbase\Support\NotificationPreferences;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Support\Facades\Facade;

function notification_preferences_database(): Capsule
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

    $capsule->getConnection('mysql')->getSchemaBuilder()->create('users', function ($table) {
        $table->increments('id');
        $table->string('uuid')->unique();
        $table->string('name')->nullable();
        $table->text('meta')->nullable();
        $table->timestamps();
        $table->softDeletes();
    });
    $capsule->getConnection('mysql')->table('users')->insert([
        ['uuid' => 'user-quiet', 'name' => 'Quiet Driver', 'meta' => json_encode(['notification_preferences' => ['messages' => false, 'offers' => '0']])],
        ['uuid' => 'user-default', 'name' => 'Default Driver', 'meta' => null],
    ]);

    return $capsule;
}

afterEach(function () {
    EloquentModel::clearBootedModels();
    Facade::clearResolvedInstances();
});

test('notification preferences find the person behind a notifiable', function () {
    notification_preferences_database();

    $user = User::where('uuid', 'user-quiet')->first();

    // A driver or contact record with its user already loaded
    $withRelation = new class($user) extends EloquentModel {
        public function __construct(?User $user = null)
        {
            parent::__construct();
            $this->setRawAttributes(['user_uuid' => 'user-quiet'], true);
            $this->setRelation('user', $user);
        }
    };
    // One that only knows the user's uuid
    $withUuid = (object) ['user_uuid' => 'user-default'];

    expect(NotificationPreferences::userFor($user))->toBe($user)
        ->and(NotificationPreferences::userFor($withRelation))->toBe($user)
        ->and(NotificationPreferences::userFor($withUuid)?->uuid)->toBe('user-default')
        ->and(NotificationPreferences::userFor((object) ['user_uuid' => 'user-missing']))->toBeNull()
        ->and(NotificationPreferences::userFor((object) ['name' => 'no user']))->toBeNull()
        ->and(NotificationPreferences::userFor('user-quiet'))->toBeNull();
});

test('notification preferences keep broadcast for a switched off category and everything otherwise', function () {
    notification_preferences_database();
    $channels = ['broadcast', 'database', 'mail', 'fcm', 'apn'];

    expect(NotificationPreferences::for(User::where('uuid', 'user-quiet')->first()))->toBe([
        'new_work'      => true,
        'order_changes' => true,
        'messages'      => false,
        'offers'        => false,
    ])
        ->and(NotificationPreferences::channels((object) ['user_uuid' => 'user-quiet'], 'messages', $channels))->toBe(['broadcast', 'database'])
        ->and(NotificationPreferences::channels((object) ['user_uuid' => 'user-quiet'], 'new_work', $channels))->toBe($channels)
        ->and(NotificationPreferences::channels((object) ['user_uuid' => 'user-default'], 'messages', $channels))->toBe($channels)
        // A category nobody offers is never silenced
        ->and(NotificationPreferences::allows((object) ['user_uuid' => 'user-quiet'], 'something_else'))->toBeTrue();
});

test('notification preferences save only the categories given', function () {
    notification_preferences_database();
    $user = User::where('uuid', 'user-quiet')->first();

    $saved = NotificationPreferences::update($user, ['messages' => 'true', 'new_work' => 'off', 'unknown' => false]);

    expect($saved)->toBe([
        'new_work'      => false,
        'order_changes' => true,
        'messages'      => true,
        'offers'        => false,
    ])
        ->and(NotificationPreferences::for(User::where('uuid', 'user-quiet')->first()))->toBe($saved);
});

test('notification preferences that cannot be read never cost a notification', function () {
    notification_preferences_database();

    $unreadable = new class {
        public string $user_uuid = 'user-quiet';

        public function relationLoaded(string $relation): bool
        {
            throw new RuntimeException('relations unavailable');
        }
    };

    expect(NotificationPreferences::allows($unreadable, 'messages'))->toBeTrue()
        ->and(NotificationPreferences::channels($unreadable, 'messages', ['broadcast', 'fcm']))->toBe(['broadcast', 'fcm']);
});
