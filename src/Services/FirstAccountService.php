<?php

namespace Fleetbase\Services;

use Fleetbase\Models\Company;
use Fleetbase\Models\User;
use Fleetbase\Models\VerificationCode;
use Fleetbase\Notifications\FirstAdminReady;
use Fleetbase\Notifications\FirstAdminSetPassword;
use Fleetbase\Support\Utils;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Builds an organization and the account that owns it. The onboard form and fleetbase:create-admin
 * both go through build(), so an account made either way is the same.
 */
class FirstAccountService
{
    /** How long the link to set a first password stays valid. */
    public const SET_PASSWORD_HOURS = 24;

    public function organizationExists(): bool
    {
        return Company::exists();
    }

    public function adminExists(string $email): bool
    {
        return User::where('email', $email)->whereNull('deleted_at')->where('type', 'admin')->exists();
    }

    /**
     * Creates the company, then the user in it as its owner and Administrator.
     *
     * @return array{0: User, 1: Company}
     */
    public function build(array $attributes, string $organizationName, ?string $password, bool $isAdmin): array
    {
        // Company first: billing resource tracking needs the user's company_uuid when the user is created.
        $company                    = Company::create(['name' => $organizationName, 'onboarding_completed_at' => now()]);
        $attributes['company_uuid'] = $company->uuid;
        $user                       = User::create($attributes);

        // users.password is nullable and guarded: an account without one can't sign in by password.
        if ($password !== null && $password !== '') {
            $user->password = $password;
        }

        $user->setUserType($isAdmin ? 'admin' : 'user');
        $company->setOwner($user, true)->save();
        $user->assignCompany($company, 'Administrator');
        $user->assignSingleRole('Administrator');

        return [$user, $company];
    }

    /**
     * The first administrator, made by whoever installed Fleetbase. The address counts as verified,
     * because the installer typed it. With $notify, the admin gets an email: a sign-in link, or a link
     * to set their password when none was given. The account is only kept if that email went out,
     * so a failed send never leaves an account nobody can sign in to.
     */
    public function createFirstAdmin(string $name, string $email, string $organizationName, ?string $password, bool $notify, ?string $timezone = null): User
    {
        return DB::transaction(function () use ($name, $email, $organizationName, $password, $notify, $timezone) {
            [$user] = $this->build([
                'name'              => $name,
                'email'             => $email,
                'username'          => Str::slug($name . '_' . Str::random(4), '_'),
                'timezone'          => $timezone ?: date_default_timezone_get(),
                'status'            => 'active',
                'email_verified_at' => now(),
            ], $organizationName, $password, true);

            if ($notify) {
                if ($password === null || $password === '') {
                    $code = VerificationCode::create([
                        'subject_uuid' => $user->uuid,
                        'subject_type' => Utils::getModelClassName($user),
                        'for'          => 'password_reset',
                        'expires_at'   => Carbon::now()->addHours(self::SET_PASSWORD_HOURS),
                        'meta'         => ['email' => $email],
                        'status'       => 'active',
                    ]);
                    $user->notifyNow(new FirstAdminSetPassword($code, $organizationName));
                } else {
                    $user->notifyNow(new FirstAdminReady($organizationName));
                }
            }

            return $user;
        });
    }
}
