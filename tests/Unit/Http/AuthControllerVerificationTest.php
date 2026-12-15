<?php

use Fleetbase\Http\Controllers\Internal\v1\AuthController;
use Fleetbase\Models\User;
use Fleetbase\Models\VerificationCode;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Events\Dispatcher;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class AuthControllerVerificationRedisFake
{
    public array $deleted = [];

    public array $ttls = [];

    public array $values = [];

    public function get(string $key): mixed
    {
        return $this->values[$key] ?? null;
    }

    public function del(string $key): int
    {
        $this->deleted[] = $key;
        unset($this->values[$key]);

        return 1;
    }

    public function set(string $key, mixed $value, mixed ...$options): bool
    {
        $this->values[$key] = $value;

        return true;
    }

    public function setex(string $key, int $ttl, mixed $value): bool
    {
        $this->ttls[$key]   = $ttl;
        $this->values[$key] = $value;

        return true;
    }
}

class AuthControllerVerificationTwilioFake
{
    public array $messages = [];

    public ?Throwable $exception = null;

    public function message(string $to, string $message): void
    {
        if ($this->exception) {
            throw $this->exception;
        }

        $this->messages[] = compact('to', 'message');
    }
}

class AuthControllerVerificationMailerFake
{
    public array $recipients = [];

    public array $sent = [];

    public function to(mixed $recipient): self
    {
        $this->recipients[] = $recipient;

        return $this;
    }

    public function send(mixed $mail): void
    {
        $this->sent[] = $mail;
    }
}

class AuthControllerVerificationCacheFake
{
    public array $values = [];

    public function tags(array|string $tags): self
    {
        return $this;
    }

    public function flush(): bool
    {
        $this->values = [];

        return true;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->values[$key] ?? $default;
    }

    public function put(string $key, mixed $value, mixed $ttl = null): bool
    {
        $this->values[$key] = $value;

        return true;
    }

    public function increment(string $key, mixed $value = 1): int
    {
        $this->values[$key] = (int) ($this->values[$key] ?? 0) + (int) $value;

        return $this->values[$key];
    }
}

class AuthControllerVerificationAuthFake
{
    public array $loggedIn = [];

    public function login(User $user): void
    {
        $this->loggedIn[] = $user->uuid;
    }
}

class AuthControllerVerificationResponseCacheFake
{
    public function clear(): void
    {
    }
}

function auth_controller_verification_fixtures(array $config = []): AuthControllerVerificationRedisFake
{
    $container = bind_test_container(array_merge([
        'app.env'                        => 'testing',
        'fleetbase.sms_auth_bypass_code' => null,
    ], $config));

    $redis = new AuthControllerVerificationRedisFake();
    $container->instance('redis', $redis);
    Facade::clearResolvedInstance('redis');
    session()->flush();

    return $redis;
}

function auth_controller_verification_database(): array
{
    EloquentModel::clearBootedModels();
    Carbon::setTestNow(Carbon::parse('2026-07-18 14:00:00', 'UTC'));

    $connection = [
        'driver'   => 'sqlite',
        'database' => ':memory:',
        'prefix'   => '',
    ];

    $container = bind_test_container([
        'app.env'                      => 'testing',
        'database.default'             => 'mysql',
        'database.connections.mysql'   => $connection,
        'database.connections.testing' => $connection,
        'fleetbase.connection.db'      => 'mysql',
        'activitylog.enabled'          => false,
    ]);

    $redis  = new AuthControllerVerificationRedisFake();
    $mailer = new AuthControllerVerificationMailerFake();
    $cache  = new AuthControllerVerificationCacheFake();
    $twilio = new AuthControllerVerificationTwilioFake();
    $container->instance('redis', $redis);
    $container->instance('cache', $cache);
    $container->instance('twilio', $twilio);
    $container->instance(Illuminate\Contracts\Config\Repository::class, $container->make('config'));
    $container->instance('responsecache', new AuthControllerVerificationResponseCacheFake());
    $container->instance('mail.manager', $mailer);
    $container->instance('mailer', $mailer);
    Cache::swap($cache);
    Facade::clearResolvedInstance('redis');
    Facade::clearResolvedInstance('cache');
    Facade::clearResolvedInstance('twilio');
    Facade::clearResolvedInstance('mail.manager');
    Mail::swap($mailer);

    $capsule = new Capsule($container);
    $capsule->addConnection($connection, 'mysql');
    $capsule->addConnection($connection, 'testing');
    $capsule->setEventDispatcher(new Dispatcher($container));
    $capsule->setAsGlobal();
    $capsule->bootEloquent();

    $databaseManager = $capsule->getDatabaseManager();
    $databaseManager->setDefaultConnection('mysql');
    $container->instance('db', $databaseManager);
    Facade::clearResolvedInstance('db');

    $schema = $capsule->getConnection('mysql')->getSchemaBuilder();
    $schema->create('users', function ($table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable();
        $table->string('company_uuid')->nullable();
        $table->string('name')->nullable();
        $table->string('email')->nullable()->index();
        $table->string('phone')->nullable();
        $table->string('password')->nullable();
        $table->string('type')->nullable();
        $table->string('status')->nullable();
        $table->timestamp('email_verified_at')->nullable();
        $table->timestamp('last_login')->nullable();
        $table->timestamp('deleted_at')->nullable();
        $table->timestamps();
    });
    $schema->create('companies', function ($table) {
        $table->string('uuid')->primary();
        $table->string('public_id')->nullable();
        $table->string('name')->nullable();
        $table->string('owner_uuid')->nullable();
        $table->timestamp('deleted_at')->nullable();
        $table->timestamps();
    });
    $schema->create('verification_codes', function ($table) {
        $table->string('uuid')->primary();
        $table->string('subject_uuid')->nullable()->index();
        $table->string('subject_type')->nullable();
        $table->string('code')->nullable();
        $table->string('for')->nullable();
        $table->timestamp('expires_at')->nullable();
        $table->text('meta')->nullable();
        $table->string('status')->nullable();
        $table->timestamp('deleted_at')->nullable();
        $table->timestamps();
    });
    $schema->create('company_users', function ($table) {
        $table->string('uuid')->primary();
        $table->string('company_uuid')->index();
        $table->string('user_uuid')->index();
        $table->string('status')->nullable();
        $table->timestamp('deleted_at')->nullable();
        $table->timestamps();
    });
    $schema->create('personal_access_tokens', function ($table) {
        $table->increments('id');
        $table->string('tokenable_type');
        $table->string('tokenable_id');
        $table->string('name');
        $table->string('token', 64)->unique();
        $table->text('abilities')->nullable();
        $table->timestamp('last_used_at')->nullable();
        $table->timestamp('expires_at')->nullable();
        $table->timestamps();
    });

    return [$capsule, $redis, $mailer, $twilio];
}

function auth_controller_verification_insert_user(Capsule $capsule, array $attributes = []): void
{
    $capsule->getConnection('mysql')->table('companies')->insert([
        'uuid'       => $attributes['company_uuid'] ?? 'company-1',
        'public_id'  => 'company_public_1',
        'name'       => 'Verification Company',
        'owner_uuid' => $attributes['uuid'] ?? 'verification-user',
        'deleted_at' => null,
        'created_at' => '2026-07-18 14:00:00',
        'updated_at' => '2026-07-18 14:00:00',
    ]);
    $capsule->getConnection('mysql')->table('users')->insert(array_merge([
        'uuid'              => 'verification-user',
        'public_id'         => 'user_verification',
        'company_uuid'      => 'company-1',
        'name'              => 'Verification User',
        'email'             => 'verify@example.test',
        'phone'             => '+15555550123',
        'password'          => null,
        'type'              => 'user',
        'status'            => 'pending',
        'email_verified_at' => null,
        'last_login'        => null,
        'deleted_at'        => null,
        'created_at'        => '2026-07-18 14:00:00',
        'updated_at'        => '2026-07-18 14:00:00',
    ], $attributes));
    $capsule->getConnection('mysql')->table('company_users')->insert([
        'uuid'         => 'verification-company-user',
        'company_uuid' => $attributes['company_uuid'] ?? 'company-1',
        'user_uuid'    => $attributes['uuid'] ?? 'verification-user',
        'status'       => 'pending',
        'deleted_at'   => null,
        'created_at'   => '2026-07-18 14:00:00',
        'updated_at'   => '2026-07-18 14:00:00',
    ]);
}

function auth_controller_verification_request(array $input = []): Request
{
    return Request::create('/int/v1/auth/verification', 'POST', $input);
}

function auth_controller_verification_phone_key(string $phone): string
{
    return Str::slug($phone . '_verify_code', '_');
}

afterEach(function () {
    session()->flush();
    Carbon::setTestNow();
    EloquentModel::clearBootedModels();
    Facade::clearResolvedInstances();
});

test('validate verification session reports false when token is missing or mismatched', function () {
    $redis                          = auth_controller_verification_fixtures();
    $redis->values['session-token'] = json_encode([
        'email'     => 'owner@example.test',
        'user_uuid' => '11111111-1111-4111-8111-111111111111',
    ]);

    $missingToken = (new AuthController())->validateVerificationSession(auth_controller_verification_request([
        'email' => 'owner@example.test',
    ]));
    $mismatchedEmail = (new AuthController())->validateVerificationSession(auth_controller_verification_request([
        'email' => 'other@example.test',
        'token' => 'session-token',
    ]));

    expect($missingToken->getStatusCode())->toBe(200)
        ->and($missingToken->getData(true))->toBe(['valid' => false])
        ->and($mismatchedEmail->getStatusCode())->toBe(200)
        ->and($mismatchedEmail->getData(true))->toBe(['valid' => false]);
});

test('verification email endpoints reject invalid sessions with stable error contracts', function () {
    auth_controller_verification_fixtures();

    $sendResponse = (new AuthController())->sendVerificationEmail(auth_controller_verification_request([
        'email' => 'owner@example.test',
        'token' => 'missing-token',
    ]));
    $verifyResponse = (new AuthController())->verifyEmail(auth_controller_verification_request([
        'email' => 'owner@example.test',
        'token' => 'missing-token',
        'code'  => '123456',
    ]));

    expect($sendResponse->getStatusCode())->toBe(400)
        ->and($sendResponse->getData(true))->toBe([
            'errors' => ['Invalid verification session.'],
        ])
        ->and($verifyResponse->getStatusCode())->toBe(400)
        ->and($verifyResponse->getData(true))->toBe([
            'errors' => ['Invalid verification session.'],
        ]);
});

test('verification sessions reject malformed redis payloads and missing user records', function () {
    [, $redis]                             = auth_controller_verification_database();
    $redis->values['malformed-session']    = '{not-json';
    $redis->values['missing-user-session'] = json_encode([
        'email'     => 'missing@example.test',
        'user_uuid' => 'missing-user',
    ]);

    $malformed = (new AuthController())->validateVerificationSession(auth_controller_verification_request([
        'email' => 'verify@example.test',
        'token' => 'malformed-session',
    ]));
    $missingUser = (new AuthController())->sendVerificationEmail(auth_controller_verification_request([
        'email' => 'missing@example.test',
        'token' => 'missing-user-session',
    ]));

    expect($malformed->getStatusCode())->toBe(200)
        ->and($malformed->getData(true))->toBe(['valid' => false])
        ->and($missingUser->getStatusCode())->toBe(400)
        ->and($missingUser->getData(true))->toBe([
            'errors' => ['Invalid verification session.'],
        ]);
});

test('verification session creation answers unknown and verified addresses alike without a session or a code', function (array $user, string $email) {
    [$capsule, $redis, $mailer] = auth_controller_verification_database();
    auth_controller_verification_insert_user($capsule, $user);

    $response = (new AuthController())->createVerificationSession(auth_controller_verification_request([
        'email' => $email,
        'send'  => true,
    ]));
    $payload = $response->getData(true);

    expect($response->getStatusCode())->toBe(200)
        ->and(array_keys($payload))->toBe(['token', 'session'])
        ->and($payload['token'])->toBeString()->toHaveLength(40)
        ->and($payload['session'])->toBe(base64_encode($payload['token']))
        ->and($redis->values)->toBe([])
        ->and($mailer->sent)->toHaveCount(0)
        ->and(VerificationCode::where('subject_uuid', 'verification-user')->exists())->toBeFalse();
})->with([
    'unknown'  => [[], 'missing@example.test'],
    'verified' => [['email_verified_at' => '2026-07-17 08:00:00'], 'verify@example.test'],
]);

test('verification session creation stores a redis session and optionally sends email verification', function () {
    [$capsule, $redis, $mailer] = auth_controller_verification_database();
    auth_controller_verification_insert_user($capsule);

    $response = (new AuthController())->createVerificationSession(auth_controller_verification_request([
        'email' => 'VERIFY@example.test',
        'send'  => true,
    ]));
    $payload = $response->getData(true);

    $sessionPayload = json_decode($redis->values[$payload['token']], true);
    $code           = VerificationCode::where('subject_uuid', 'verification-user')->where('for', 'email_verification')->first();

    expect($response->getStatusCode())->toBe(200)
        // The session is opaque: an email address must not buy the account's uuid.
        ->and($payload['session'])->toBe(base64_encode($payload['token']))
        ->and(base64_decode($payload['session']))->not->toContain('verification-user')
        ->and($payload['token'])->toBeString()->toHaveLength(40)
        ->and($sessionPayload)->toBe([
            'email'     => 'verify@example.test',
            'user_uuid' => 'verification-user',
        ])
        ->and($code)->not->toBeNull()
        ->and($code->status)->toBe('active')
        ->and($code->meta)->toBe(['email' => 'verify@example.test'])
        ->and($mailer->recipients)->toHaveCount(1)
        ->and($mailer->sent)->toHaveCount(1);
});

test('verification email resend accepts valid sessions and persists a new verification code', function () {
    [$capsule, $redis, $mailer] = auth_controller_verification_database();
    auth_controller_verification_insert_user($capsule);
    $redis->values['session-token'] = json_encode([
        'email'     => 'verify@example.test',
        'user_uuid' => 'verification-user',
    ]);

    $valid = (new AuthController())->validateVerificationSession(auth_controller_verification_request([
        'email' => 'verify@example.test',
        'token' => 'session-token',
    ]));
    $resent = (new AuthController())->sendVerificationEmail(auth_controller_verification_request([
        'email' => 'verify@example.test',
        'token' => 'session-token',
    ]));

    $codes = VerificationCode::where('subject_uuid', 'verification-user')->where('for', 'email_verification')->get();

    expect($valid->getData(true))->toBe(['valid' => true])
        ->and($resent->getStatusCode())->toBe(200)
        ->and($resent->getData(true))->toBe(['status' => 'success'])
        ->and($codes)->toHaveCount(1)
        ->and($codes->first()->status)->toBe('active')
        ->and($codes->first()->meta)->toBe(['email' => 'verify@example.test'])
        ->and($mailer->recipients)->toHaveCount(1)
        ->and($mailer->sent)->toHaveCount(1);
});

test('verify email rejects already verified users and invalid active code attempts', function () {
    [$capsule, $redis] = auth_controller_verification_database();
    auth_controller_verification_insert_user($capsule, [
        'email_verified_at' => '2026-07-17 14:00:00',
        'status'            => 'active',
    ]);
    $redis->values['verified-session'] = json_encode([
        'email'     => 'verify@example.test',
        'user_uuid' => 'verification-user',
    ]);

    $alreadyVerified = (new AuthController())->verifyEmail(auth_controller_verification_request([
        'email' => 'verify@example.test',
        'token' => 'verified-session',
        'code'  => '123456',
    ]));

    $capsule = auth_controller_verification_database()[0];
    auth_controller_verification_insert_user($capsule);
    app('redis')->values['pending-session'] = json_encode([
        'email'     => 'verify@example.test',
        'user_uuid' => 'verification-user',
    ]);

    $invalidCode = (new AuthController())->verifyEmail(auth_controller_verification_request([
        'email' => 'verify@example.test',
        'token' => 'pending-session',
        'code'  => '000000',
    ]));

    expect($alreadyVerified->getStatusCode())->toBe(400)
        ->and($alreadyVerified->getData(true))->toBe([
            'errors' => ['User is already verified.'],
        ])
        ->and($invalidCode->getStatusCode())->toBe(400)
        ->and($invalidCode->getData(true))->toBe([
            'errors' => ['Invalid verification code.'],
        ]);
});

test('verify email consumes the session and returns token only when authentication is requested', function (bool $authenticate) {
    [$capsule, $redis] = auth_controller_verification_database();
    auth_controller_verification_insert_user($capsule);
    $redis->values['session-token'] = json_encode([
        'email'     => 'verify@example.test',
        'user_uuid' => 'verification-user',
    ]);
    $verificationCode = VerificationCode::generateEmailVerificationFor(User::find('verification-user'), 'email_verification', [
        'meta' => ['email' => 'verify@example.test'],
    ]);

    $response = (new AuthController())->verifyEmail(auth_controller_verification_request([
        'email'        => 'verify@example.test',
        'token'        => 'session-token',
        'code'         => (string) $verificationCode->code,
        'authenticate' => $authenticate,
    ]));
    $payload = $response->getData(true);
    $user    = User::find('verification-user');

    expect($response->getStatusCode())->toBe(200)
        ->and($payload['status'])->toBe('ok')
        ->and($payload['verified_at'])->not->toBeNull()
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->status)->toBe('active')
        ->and($redis->deleted)->toBe(['session-token'])
        ->and(VerificationCode::withTrashed()->where('uuid', $verificationCode->uuid)->whereNotNull('deleted_at')->exists())->toBeTrue();

    if ($authenticate) {
        expect($payload['token'])->toContain('|')
            ->and($user->last_login)->not->toBeNull();
    } else {
        expect($payload['token'])->toBeNull()
            ->and($user->last_login)->toBeNull();
    }
})->with([false, true]);

test('verify email refuses a code that is not a string and locks after the allowed wrong attempts', function () {
    [$capsule, $redis] = auth_controller_verification_database();
    auth_controller_verification_insert_user($capsule);
    $redis->values['session-token'] = json_encode([
        'email'     => 'verify@example.test',
        'user_uuid' => 'verification-user',
    ]);
    $verificationCode = VerificationCode::generateEmailVerificationFor(User::find('verification-user'), 'email_verification');
    $plainCode        = (string) $verificationCode->code;
    $attempt          = fn (mixed $code) => (new AuthController())->verifyEmail(auth_controller_verification_request([
        'email'        => 'verify@example.test',
        'token'        => 'session-token',
        'code'         => $code,
        'authenticate' => true,
    ]))->getData(true);

    $invalid = ['errors' => ['Invalid verification code.']];
    $locked  = ['errors' => ['Too many wrong codes. Request a new code.']];
    $wrong   = $plainCode === '100000' ? '100001' : '100000';

    // A number, boolean or array is refused before it can touch the code or count against it.
    expect($attempt((int) $plainCode))->toBe($invalid)
        ->and($attempt(true))->toBe($invalid)
        ->and($attempt([$plainCode]))->toBe($invalid)
        ->and($verificationCode->refresh()->getMeta('attempts'))->toBeNull();

    foreach (range(1, VerificationCode::MAX_ATTEMPTS - 1) as $guess) {
        expect($attempt($wrong))->toBe($invalid);
    }

    expect($attempt($wrong))->toBe($locked)
        ->and($verificationCode->refresh()->status)->toBe(VerificationCode::STATUS_LOCKED)
        ->and($verificationCode->getMeta('attempts'))->toBe(VerificationCode::MAX_ATTEMPTS)
        // The right code no longer verifies, and the answer says to ask for a new one.
        ->and($attempt($plainCode))->toBe($locked)
        ->and(User::find('verification-user')->email_verified_at)->toBeNull();
});
