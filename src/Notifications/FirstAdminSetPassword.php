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

    /**
     * The code to send: a hashed code's plain value lives only on the instance that issued it.
     */
    public string $code;

    public function __construct(public VerificationCode $verificationCode, public string $organizationName)
    {
        $this->code = (string) ($verificationCode->plainCode ?? $verificationCode->code);
        $this->url  = Utils::consoleUrl('auth/reset-password/' . $verificationCode->uuid, ['code' => $this->code]);
    }

    public function via($notifiable)
    {
        return ['mail'];
    }

    public function toMail($notifiable)
    {
        return (new MailMessage())
            ->markdown('fleetbase::mail.notice')
            ->subject('Set your password for Fleetbase')
            ->greeting('Hi ' . $notifiable->name . ',')
            ->line('Fleetbase is installed, and you are the administrator of ' . $this->organizationName . '.')
            ->line('Choose a password to sign in.')
            ->action('Set your password', $this->url)
            ->line('If you are asked for a code, enter ' . $this->code . '.')
            ->line('The link works for ' . FirstAccountService::SET_PASSWORD_HOURS . ' hours. After that, use "Forgot password" on the sign-in page.');
    }

    public function toArray($notifiable)
    {
        return ['code' => $this->code];
    }
}
