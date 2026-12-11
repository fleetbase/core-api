<?php

namespace Fleetbase\Notifications;

use Fleetbase\Models\VerificationCode;
use Fleetbase\Services\FirstAccountService;
use Fleetbase\Support\Utils;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the first administrator when Fleetbase was installed without a password for them. It links
 * to the console's reset-password page, which sets the first one.
 */
class FirstAdminSetPassword extends Notification
{
    public string $url;

    public function __construct(public VerificationCode $verificationCode, public string $organizationName)
    {
        $this->url = Utils::consoleUrl('auth/reset-password/' . $verificationCode->uuid, ['code' => $verificationCode->code]);
    }

    public function via($notifiable)
    {
        return ['mail'];
    }

    public function toMail($notifiable)
    {
        return (new MailMessage())
            ->subject('Set your password for Fleetbase')
            ->greeting('Hello, ' . $notifiable->name)
            ->line('Fleetbase is installed, and you are the administrator of ' . $this->organizationName . '.')
            ->line('Choose a password to sign in. The link works for ' . FirstAccountService::SET_PASSWORD_HOURS . ' hours. After that, use "Forgot password" on the sign-in page.')
            ->line('Your code: ' . $this->verificationCode->code)
            ->action('Set your password', $this->url);
    }

    public function toArray($notifiable)
    {
        return ['code' => $this->verificationCode->code];
    }
}
