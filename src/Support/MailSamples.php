<?php

namespace Fleetbase\Support;

use Fleetbase\Models\Company;
use Fleetbase\Models\Invite;
use Fleetbase\Models\User;
use Fleetbase\Models\VerificationCode;
use Illuminate\Support\Carbon;

/**
 * The made-up people and records email previews are built from. One cast across every package, so
 * the same sign-up reads the same in each email. Nothing here outlives the preview.
 */
class MailSamples
{
    public const COMPANY_UUID = '00000000-0000-4000-8000-000000000001';
    public const USER_UUID    = '00000000-0000-4000-8000-000000000002';

    /**
     * An unsaved model holding these attributes and relations.
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    public static function model(string $class, array $attributes = [], array $relations = [])
    {
        $model = new $class();
        $model->forceFill($attributes);

        foreach ($relations as $name => $related) {
            $model->setRelation($name, $related);
        }

        return $model;
    }

    /**
     * The sample company as a real row, for an email that looks its company up by uuid. Only for
     * a preview's sample: MailPreviews rolls the row back once the email is rendered.
     */
    public static function storedCompany(): Company
    {
        // Without its owner, who would have to be a row as well
        $company = static::company(['owner_uuid' => null]);
        Company::withoutEvents(fn () => $company->save());

        return $company;
    }

    /**
     * Maya Chen as a real row, on the same terms as {@see storedCompany()}.
     */
    public static function storedUser(): User
    {
        $user = static::person(['company_uuid' => null]);
        User::withoutEvents(fn () => $user->save());

        return $user;
    }

    /**
     * Maya Chen, who owns Northline Freight.
     */
    public static function user(array $attributes = []): User
    {
        $user = static::person($attributes);

        return $user->setRelation('company', static::company([], $user));
    }

    /**
     * Northline Freight, owned by Maya Chen.
     */
    public static function company(array $attributes = [], ?User $owner = null): Company
    {
        return static::model(Company::class, array_merge([
            'uuid'       => static::COMPANY_UUID,
            'public_id'  => 'company_sample',
            'name'       => 'Northline Freight',
            'owner_uuid' => static::USER_UUID,
            'country'    => 'SG',
            'timezone'   => 'Asia/Singapore',
            'created_at' => Carbon::now()->subDays(3),
        ], $attributes), ['owner' => $owner ?? static::person()]);
    }

    public static function verificationCode(string $for = 'email_verification', array $attributes = []): VerificationCode
    {
        return static::model(VerificationCode::class, array_merge([
            'uuid'       => '00000000-0000-4000-8000-000000000003',
            'code'       => '482913',
            'for'        => $for,
            'expires_at' => Carbon::now()->addHour(),
        ], $attributes), ['subject' => static::user()]);
    }

    /**
     * An invite from Maya Chen to join something, her organization unless another is given.
     */
    public static function invite($subject = null): Invite
    {
        return static::model(Invite::class, [
            'uuid' => '00000000-0000-4000-8000-000000000004',
            'uri'  => 'sample-invite',
            'code' => 'N7K2QX',
        ], ['subject' => $subject ?? static::company(), 'createdBy' => static::user()]);
    }

    protected static function person(array $attributes = []): User
    {
        return static::model(User::class, array_merge([
            'uuid'         => static::USER_UUID,
            'public_id'    => 'user_sample',
            'company_uuid' => static::COMPANY_UUID,
            'name'         => 'Maya Chen',
            'email'        => 'maya@northlinefreight.example',
            'phone'        => '+6560000000',
            'timezone'     => 'Asia/Singapore',
        ], $attributes));
    }
}
