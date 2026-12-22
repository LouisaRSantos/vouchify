<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/** The 6-digit code for a customer's "Set up your account" (slice 30a). `$code` is a secret: never logged. */
class CustomerCodeMail extends Mailable
{
    public function __construct(public string $code, public int $minutes) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Your Vouchify sign-in code');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.customer-code');
    }
}
