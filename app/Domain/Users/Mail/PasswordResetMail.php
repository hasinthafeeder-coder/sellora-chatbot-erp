<?php

namespace App\Domain\Users\Mail;

use App\Support\Brand;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Plain-text reset link. Sent from inside a queued job, so it is not queueable
 * itself: queueing it would store the raw token.
 */
class PasswordResetMail extends Mailable
{
    public function __construct(
        #[\SensitiveParameter]
        public readonly string $resetUrl,
        public readonly int $expiresInMinutes,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Reset your '.Brand::productName().' password');
    }

    public function content(): Content
    {
        return new Content(
            text: 'emails.password-reset',
            with: ['productName' => Brand::productName()],
        );
    }
}
