<?php

namespace Fleetbase\Support;

use Fleetbase\Mail\TestMail;
use Fleetbase\Mail\UserCredentialsMail;
use Fleetbase\Mail\VerificationMail;
use Fleetbase\Models\DatabaseBackup;
use Fleetbase\Notifications\AdminActionNotice;
use Fleetbase\Notifications\DatabaseBackupFailed;
use Fleetbase\Notifications\FirstAdminReady;
use Fleetbase\Notifications\FirstAdminSetPassword;
use Fleetbase\Notifications\OAuthAppAuthorized;
use Fleetbase\Notifications\OAuthProviderLinked;
use Fleetbase\Notifications\OAuthProviderUnlinked;
use Fleetbase\Notifications\PasswordReset;
use Fleetbase\Notifications\SmsGuardAlert;
use Fleetbase\Notifications\UserAcceptedCompanyInvite;
use Fleetbase\Notifications\UserContactVerificationRequested;
use Fleetbase\Notifications\UserCreated;
use Fleetbase\Notifications\UserEmailChange;
use Fleetbase\Notifications\UserForgotPassword;
use Fleetbase\Notifications\UserInvited;

/**
 * Core's own emails, for {@see MailPreviews}.
 */
class CoreMailPreviews
{
    public static function register(): void
    {
        MailPreviews::register('Core', [
            [
                'class'  => VerificationMail::class,
                'name'   => 'Confirm your email',
                'group'  => 'Sign-up',
                'sent'   => 'When an account is created with an email and password, or a new code is asked for',
                'to'     => 'The person signing up',
                'sample' => fn () => new VerificationMail(MailSamples::verificationCode()),
            ],
            [
                'class'  => FirstAdminReady::class,
                'name'   => 'Your Fleetbase is ready',
                'group'  => 'Sign-up',
                'sent'   => 'After an install that set the first administrator\'s password',
                'to'     => 'The first administrator',
                'sample' => fn () => new FirstAdminReady('Northline Freight'),
            ],
            [
                'class'  => FirstAdminSetPassword::class,
                'name'   => 'Set your first password',
                'group'  => 'Sign-up',
                'sent'   => 'After an install that left the first administrator without a password',
                'to'     => 'The first administrator',
                'sample' => fn () => new FirstAdminSetPassword(MailSamples::verificationCode('password_reset'), 'Northline Freight'),
            ],
            [
                'class'  => UserInvited::class,
                'name'   => 'Organization invite',
                'group'  => 'Team',
                'sent'   => 'When someone is invited to an organization',
                'to'     => 'The person invited',
                'sample' => fn () => [new UserInvited(MailSamples::invite()), MailSamples::user(['name' => 'Sam Okafor'])],
            ],
            [
                'class'  => UserCredentialsMail::class,
                'name'   => 'Sign-in details',
                'group'  => 'Team',
                'sent'   => 'When an administrator sends a user a password they set for them',
                'to'     => 'The user',
                'sample' => fn () => new UserCredentialsMail('sample-password', MailSamples::user()),
            ],
            [
                'class'  => UserAcceptedCompanyInvite::class,
                'name'   => 'Invite accepted',
                'group'  => 'Team',
                'sent'   => 'When an invited person joins',
                'to'     => 'Recipients chosen in notification settings',
                'sample' => fn () => new UserAcceptedCompanyInvite(MailSamples::company(), MailSamples::user(['name' => 'Sam Okafor'])),
            ],
            [
                'class'  => UserCreated::class,
                'name'   => 'User added',
                'group'  => 'Team',
                'sent'   => 'When a user is added to an organization',
                'to'     => 'Recipients chosen in notification settings',
                'sample' => fn () => new UserCreated(MailSamples::user(['name' => 'Sam Okafor', 'email' => 'sam@northlinefreight.example']), MailSamples::company()),
            ],
            [
                'class'  => VerificationMail::class,
                'name'   => 'Two-factor code',
                'group'  => 'Account and security',
                'sent'   => 'When a person with two-factor sign-in by email signs in',
                'to'     => 'The person signing in',
                'sample' => fn () => new VerificationMail(MailSamples::verificationCode('2fa'), 'Your two-factor authentication code is: 482913'),
            ],
            [
                'class'  => UserForgotPassword::class,
                'name'   => 'Forgot password',
                'group'  => 'Account and security',
                'sent'   => 'When a password reset is asked for on the sign-in page',
                'to'     => 'The account holder',
                'sample' => fn () => new UserForgotPassword(MailSamples::verificationCode('password_reset')),
            ],
            [
                'class'  => PasswordReset::class,
                'name'   => 'Password reset',
                'group'  => 'Account and security',
                'sent'   => 'Not sent by core today; the forgot password email is used instead',
                'to'     => 'The account holder',
                'sample' => fn () => new PasswordReset(MailSamples::verificationCode('password_reset')),
            ],
            [
                'class'  => UserEmailChange::class,
                'name'   => 'Confirm an email change',
                'group'  => 'Account and security',
                'sent'   => 'When a person changes the email they sign in with',
                'to'     => 'The new address',
                'sample' => fn () => new UserEmailChange(MailSamples::verificationCode('email_change', [
                    'meta' => ['old_email' => 'maya@northlinefreight.example', 'new_email' => 'maya.chen@northlinefreight.example'],
                ])),
            ],
            [
                'class'  => UserContactVerificationRequested::class,
                'name'   => 'Verify a contact email',
                'group'  => 'Account and security',
                'sent'   => 'When an administrator asks a user to verify their email',
                'to'     => 'The user',
                'sample' => fn () => new UserContactVerificationRequested(MailSamples::verificationCode('email_verification', [
                    'meta' => ['value' => 'maya@northlinefreight.example'],
                ])),
            ],
            [
                'class'  => OAuthProviderLinked::class,
                'name'   => 'Sign-in provider linked',
                'group'  => 'Account and security',
                'sent'   => 'When a provider such as Google is linked to an account',
                'to'     => 'The account holder',
                'sample' => fn () => new OAuthProviderLinked('google', 'maya@northlinefreight.example'),
            ],
            [
                'class'  => OAuthProviderUnlinked::class,
                'name'   => 'Sign-in provider removed',
                'group'  => 'Account and security',
                'sent'   => 'When a linked provider is removed from an account',
                'to'     => 'The account holder',
                'sample' => fn () => new OAuthProviderUnlinked('google'),
            ],
            [
                'class'  => OAuthAppAuthorized::class,
                'name'   => 'App given access',
                'group'  => 'Account and security',
                'sent'   => 'When a person lets an app use their account',
                'to'     => 'The account holder',
                'sample' => fn () => new OAuthAppAuthorized('Route Planner', 'Northline Freight', ['Read your orders', 'Read your drivers and vehicles']),
            ],
            [
                'class'  => AdminActionNotice::class,
                'name'   => 'Action by a system admin',
                'group'  => 'System',
                'sent'   => 'When a system admin does something an account or organization is told about',
                'to'     => 'The people affected',
                'sample' => fn () => new AdminActionNotice('sample', 'Your organization was suspended', [
                    'Northline Freight was suspended by a system administrator.',
                    'Nobody can sign in to it until it is restored.',
                ]),
            ],
            [
                'class'  => DatabaseBackupFailed::class,
                'name'   => 'Database backup failed',
                'group'  => 'System',
                'sent'   => 'When a scheduled database backup fails',
                'to'     => 'Backup alert recipients',
                'sample' => fn () => new DatabaseBackupFailed([
                    MailSamples::model(DatabaseBackup::class, ['connection_name' => 'mysql', 'database' => 'fleetbase', 'error' => 'The backup disk is full.']),
                ]),
            ],
            [
                'class'  => SmsGuardAlert::class,
                'name'   => 'SMS guard alert',
                'group'  => 'System',
                'sent'   => 'When SMS sending looks abnormal or is paused',
                'to'     => 'SMS alert recipients',
                'sample' => fn () => new SmsGuardAlert('sample', 'SMS sending was paused', ['More than 200 texts were sent in 10 minutes.', 'Sending resumes in 30 minutes.']),
            ],
            [
                'class'  => TestMail::class,
                'name'   => 'Test email',
                'group'  => 'System',
                'sent'   => 'When a system admin presses Send test',
                'to'     => 'The system admin',
                'sample' => fn () => new TestMail(MailSamples::user(), (string) config('mail.default', 'smtp')),
            ],
        ]);
    }
}
