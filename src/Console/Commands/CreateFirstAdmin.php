<?php

namespace Fleetbase\Console\Commands;

use Fleetbase\Services\FirstAccountService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Creates the first organization and its administrator, so an installer can set Fleetbase up without
 * leaving the onboard form open. The password comes on standard input, so it never shows in the
 * process list or the shell history.
 *
 *   echo "$PASSWORD" | php artisan fleetbase:create-admin --name="Ada Lovelace" \
 *     --email=ada@example.com --organization="Parcel Co" --password-stdin --notify
 *
 * Exit codes: 0 created, or this admin was already created; 1 the input is wrong or the email
 * couldn't be sent (nothing is created); 2 Fleetbase already has an organization.
 */
class CreateFirstAdmin extends Command
{
    public const ALREADY_SET_UP = 2;

    protected $signature = 'fleetbase:create-admin
        {--name= : The administrator\'s full name}
        {--email= : The administrator\'s email address, used to sign in}
        {--organization= : The organization\'s name}
        {--password-stdin : Read the password from standard input}
        {--notify : Email the administrator: a sign-in link, or a link to set their password when none was given}
        {--timezone= : The administrator\'s timezone, such as Asia/Singapore}';

    protected $description = 'Creates the first organization and its administrator, for installers.';

    /** Reads the password. Tests replace it. */
    public $readPassword;

    public function handle(FirstAccountService $accounts): int
    {
        $name         = trim((string) $this->option('name'));
        $email        = strtolower(trim((string) $this->option('email')));
        $organization = trim((string) $this->option('organization'));
        $notify       = (bool) $this->option('notify');
        $password     = $this->option('password-stdin') ? $this->passwordFromStdin() : null;

        $validator = Validator::make(
            ['name' => $name, 'email' => $email, 'organization' => $organization, 'password' => $password, 'timezone' => $this->option('timezone')],
            [
                'name'         => ['required', 'min:2', 'max:50'],
                'email'        => ['required', 'email'],
                'organization' => ['required', 'min:4', 'max:100'],
                'password'     => ['nullable', 'string', Password::min(8)->mixedCase()->letters()->numbers()->symbols()],
                'timezone'     => ['nullable', 'timezone'],
            ],
            [
                'password.min'     => 'The password needs at least 8 characters.',
                'password.mixed'   => 'The password needs both uppercase and lowercase letters.',
                'password.letters' => 'The password needs at least 1 letter.',
                'password.numbers' => 'The password needs at least 1 number.',
                'password.symbols' => 'The password needs at least 1 symbol.',
            ]
        );
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }
        if ($password === null && !$notify) {
            $this->error('Give a password with --password-stdin. Without one, use --notify so the administrator gets an email to set it, which needs email to be working.');

            return self::FAILURE;
        }

        if ($accounts->organizationExists()) {
            if ($accounts->adminExists($email)) {
                $this->info("{$email} is already the administrator. Nothing to do.");

                return self::SUCCESS;
            }
            $this->error('Fleetbase already has an organization, so no administrator was created. Sign in with an existing account.');

            return self::ALREADY_SET_UP;
        }

        try {
            $accounts->createFirstAdmin($name, $email, $organization, $password, $notify, $this->option('timezone') ?: null);
        } catch (\Throwable $e) {
            $this->error('Nothing was created: ' . $e->getMessage());
            if ($notify) {
                $this->error('If the email couldn\'t be sent, check the mail settings, or give a password with --password-stdin and leave out --notify.');
            }

            return self::FAILURE;
        }

        $this->info("Created {$organization}, with {$email} as its administrator.");
        if ($notify) {
            $this->info($password === null ? "Emailed {$email} a link to set their password." : "Emailed {$email} a sign-in link.");
        }

        return self::SUCCESS;
    }

    private function passwordFromStdin(): ?string
    {
        $read     = $this->readPassword ?? fn () => stream_get_contents(STDIN);
        $password = rtrim((string) $read(), "\r\n");

        return $password === '' ? null : $password;
    }
}
