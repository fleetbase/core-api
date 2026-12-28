<?php

namespace Fleetbase\Mail;

use Fleetbase\Models\VerificationCode;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class VerificationMail extends Mailable
{
    use Queueable;
    use SerializesModels;

    /**
     * The verification code to email.
     */
    public VerificationCode $verificationCode;

    /**
     * Custom content to render if supplied.
     */
    public ?string $content;

    /**
     * Create a new message instance.
     *
     * @return void
     */
    public function __construct(VerificationCode $verificationCode, ?string $content = null)
    {
        $this->verificationCode = $verificationCode;
        $this->content          = $content;
    }

    /**
     * Build the message.
     *
     * @return $this
     */
    public function build()
    {
        return $this
            ->subject($this->verificationCode->code . ' is your ' . config('app.name') . ' verification code')
            ->markdown('fleetbase::mail.verification', [
                'appName'   => config('app.name'),
                'user'      => $this->verificationCode->subject,
                'code'      => $this->verificationCode->code,
                'type'      => $this->verificationCode->for,
                'expiresIn' => $this->expiresIn(),
                'content'   => $this->content,
            ]);
    }

    /**
     * How long the code still works, in words ("1 hour", "10 minutes"), or null when it never
     * expires. Rounded up, so a code sent a moment ago reads as its full time.
     */
    protected function expiresIn(): ?string
    {
        $expiresAt = $this->verificationCode->expires_at;
        if (!$expiresAt) {
            return null;
        }

        $minutes = max(1, (int) ceil(($expiresAt->getTimestamp() - now()->getTimestamp()) / 60));
        $hours   = intdiv($minutes, 60);

        return $minutes % 60 === 0
            ? $hours . ' ' . ($hours === 1 ? 'hour' : 'hours')
            : $minutes . ' ' . ($minutes === 1 ? 'minute' : 'minutes');
    }
}
