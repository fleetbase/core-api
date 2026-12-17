<?php

namespace Fleetbase\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A plain email a system admin's moderation action sends: to an organization's owner when it
 * is suspended, archived or about to be deleted, to a user whose account an admin changed, or
 * to the other admins when someone is made an admin. Sent through
 * Fleetbase\Support\AdminNotices::send(), which never lets a mail failure undo the action.
 */
class AdminActionNotice extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param array<int, string> $lines
     */
    public function __construct(
        public string $kind,
        public string $subject,
        public array $lines = [],
        public ?string $actionText = null,
        public ?string $actionUrl = null,
    ) {
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $message = (new MailMessage())
            ->subject($this->subject)
            ->greeting('Hello' . (filled($notifiable->name ?? null) ? ', ' . $notifiable->name : '') . ',');

        foreach ($this->lines as $line) {
            $message->line($line);
        }

        if ($this->actionText && $this->actionUrl) {
            $message->action($this->actionText, $this->actionUrl);
        }

        return $message;
    }

    public function toArray($notifiable): array
    {
        return [
            'kind'    => $this->kind,
            'subject' => $this->subject,
            'lines'   => $this->lines,
        ];
    }
}
