<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * The four customer emails (docs/rules.md, Customer emails): received, returned, rejected, voucher. One view, one
 * hero image per kind, embedded in the message so it shows without a public address. Never mentions BOS or ERP.
 */
class RequestMail extends Mailable
{
    public const KINDS = ['received', 'returned', 'rejected', 'voucher'];

    /** @param array<string, mixed> $d name, ticket, dr, pcs, issue, note, code, amount */
    public function __construct(public string $kind, public array $d) {}

    public function envelope(): Envelope
    {
        $subject = match ($this->kind) {
            'received' => 'We received your request '.$this->d['ticket'],
            'returned' => 'Your request needs a quick fix',
            'rejected' => 'Your request was rejected',
            'voucher' => 'Your Bounty Eggs voucher '.$this->d['code'],
        };

        return new Envelope(subject: $subject);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.request', with: ['kind' => $this->kind, 'd' => $this->d,
            'hero' => resource_path("mail/hero-{$this->kind}.png")]);
    }
}
