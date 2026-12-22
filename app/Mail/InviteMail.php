<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The staff invite and password-reset link (slice 21b; docs/rules.md, Users). `$link` holds the token, so it is never logged.
 * Same look as the customer mails, without the hero image.
 */
class InviteMail extends Mailable
{
    public function __construct(public string $name, public string $role, public string $link, public string $expires, public bool $hasPassword, public bool $google) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->hasPassword ? 'Set a new Vouchify password' : 'You are invited to Vouchify');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.invite');
    }
}
