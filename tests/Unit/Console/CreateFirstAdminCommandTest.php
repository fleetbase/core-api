<?php

use Fleetbase\Console\Commands\CreateFirstAdmin;
use Fleetbase\Services\FirstAccountService;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory as ValidationFactory;

class FirstAccountServiceFake extends FirstAccountService
{
    public bool $hasOrganization = false;

    public bool $hasAdmin = false;

    public ?Throwable $failWith = null;

    public array $created = [];

    public function organizationExists(): bool
    {
        return $this->hasOrganization;
    }

    public function adminExists(string $email): bool
    {
        return $this->hasAdmin;
    }

    public function createFirstAdmin(string $name, string $email, string $organizationName, ?string $password, bool $notify, ?string $timezone = null): Fleetbase\Models\User
    {
        if ($this->failWith) {
            throw $this->failWith;
        }
        $this->created[] = compact('name', 'email', 'organizationName', 'password', 'notify', 'timezone');

        return new Fleetbase\Models\User();
    }
}

class CreateFirstAdminFixture extends CreateFirstAdmin
{
    public array $messages = [];

    public function __construct(public array $options = [], ?string $stdin = null)
    {
        parent::__construct();
        $this->readPassword = fn () => $stdin;
    }

    public function option($key = null)
    {
        return $key === null ? $this->options : ($this->options[$key] ?? null);
    }

    public function error($string, $verbosity = null): void
    {
        $this->messages[] = ['error', $string];
    }

    public function info($string, $verbosity = null): void
    {
        $this->messages[] = ['info', $string];
    }
}

function create_admin_fixture(array $options = [], ?string $stdin = null): array
{
    $container = bind_test_container();
    $container->instance('validator', new ValidationFactory(new Translator(new ArrayLoader(), 'en'), $container));

    $options += ['name' => 'Ada Lovelace', 'email' => 'Ada@Example.com', 'organization' => 'Parcel Co'];

    return [new CreateFirstAdminFixture($options, $stdin), new FirstAccountServiceFake()];
}

it('creates the first admin with the password from standard input, trimming its newline', function () {
    [$command, $accounts] = create_admin_fixture(['password-stdin' => true, 'notify' => true], "Str0ng!Pass\n");

    expect($command->handle($accounts))->toBe(0)
        ->and($accounts->created)->toBe([[
            'name'     => 'Ada Lovelace', 'email' => 'ada@example.com', 'organizationName' => 'Parcel Co',
            'password' => 'Str0ng!Pass', 'notify' => true, 'timezone' => null,
        ]])
        ->and($command->messages)->toContain(['info', 'Emailed ada@example.com a sign-in link.']);
});

it('without a password, emails a link to set one', function () {
    [$command, $accounts] = create_admin_fixture(['notify' => true]);

    expect($command->handle($accounts))->toBe(0)
        ->and($accounts->created[0]['password'])->toBeNull()
        ->and($command->messages)->toContain(['info', 'Emailed ada@example.com a link to set their password.']);
});

it('refuses no password and no email, since nobody could sign in', function () {
    [$command, $accounts] = create_admin_fixture();

    expect($command->handle($accounts))->toBe(1)
        ->and($accounts->created)->toBe([]);
});

it('refuses a weak password and says why', function () {
    [$command, $accounts] = create_admin_fixture(['password-stdin' => true], "short\n");

    expect($command->handle($accounts))->toBe(1)
        ->and($accounts->created)->toBe([])
        ->and($command->messages)->toContain(['error', 'The password needs at least 8 characters.']);
});

it('is done already when this admin exists, so a retried install carries on', function () {
    [$command, $accounts]      = create_admin_fixture(['password-stdin' => true], "Str0ng!Pass\n");
    $accounts->hasOrganization = true;
    $accounts->hasAdmin        = true;

    expect($command->handle($accounts))->toBe(0)
        ->and($accounts->created)->toBe([]);
});

it('never adds an admin to a Fleetbase that already has an organization', function () {
    [$command, $accounts]      = create_admin_fixture(['password-stdin' => true], "Str0ng!Pass\n");
    $accounts->hasOrganization = true;

    expect($command->handle($accounts))->toBe(CreateFirstAdmin::ALREADY_SET_UP)
        ->and($accounts->created)->toBe([]);
});

it('reports a failed email as nothing created', function () {
    [$command, $accounts] = create_admin_fixture(['notify' => true]);
    $accounts->failWith   = new RuntimeException('Connection refused');

    expect($command->handle($accounts))->toBe(1)
        ->and($command->messages[0])->toBe(['error', 'Nothing was created: Connection refused']);
});
