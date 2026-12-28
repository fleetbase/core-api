<?php

namespace Fleetbase\Notifications;

use Fleetbase\Support\Utils;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to the first administrator when Fleetbase was installed with their password already set.
 * It never contains the password.
 */
class FirstAdminReady extends Notification
{
    public function __construct(public string $organizationName)
    {
    }

    public function via($notifiable)
    {
        return ['mail'];
    }

    public function toMail($notifiable)
    {
        return (new MailMessage())
            ->markdown('fleetbase::mail.notice')
            ->subject('Your Fleetbase is ready')
            ->greeting('Hi ' . $notifiable->name . ',')
            ->line('Fleetbase is installed, and you are the administrator of ' . $this->organizationName . '.')
            ->line('Sign in with this email address and the password you chose during the install.')
            ->action('Sign in', Utils::consoleUrl('auth/login'));
    }

    public function toArray($notifiable)
    {
        return ['organization' => $this->organizationName];
    }
}
