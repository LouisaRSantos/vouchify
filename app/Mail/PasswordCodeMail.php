<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The 6-digit code for "Forgot password" (slice 21c). `$code` is a secret: never logged. Same look as the other mails. */
class PasswordCodeMail extends Mailable
{
    public function __construct(public string $code, public int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your Vouchify password code');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.password-code');
    }
}
