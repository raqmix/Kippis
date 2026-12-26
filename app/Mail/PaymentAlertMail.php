<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class PaymentAlertMail extends Mailable
{
    /** @param array<string, string> $details Only what is safe to email. */
    public function __construct(
        public string $title,
        public string $action,
        public string $happenedAt,
        public array $details = [],
        public ?string $code = null,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: '[Kippis alert] ' . $this->title);
    }

    public function content(): Content
    {
        return new Content(text: 'emails.payment-alert');
    }
}
