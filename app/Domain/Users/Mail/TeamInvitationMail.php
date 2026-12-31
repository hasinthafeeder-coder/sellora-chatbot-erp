<?php

namespace App\Domain\Users\Mail;

use App\Support\Brand;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Plain-text invitation link. Sent from inside a queued job, so it is not queueable
 * itself: queueing it would store the raw token.
 */
class TeamInvitationMail extends Mailable
{
    public function __construct(
        #[\SensitiveParameter]
        public readonly string $invitationUrl,
        public readonly string $businessName,
        public readonly string $roleLabel,
        public readonly int $expiresInDays,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'You are invited to join '.$this->businessName.' on '.Brand::productName());
    }

    public function content(): Content
    {
        return new Content(
            text: 'emails.team-invitation',
            with: ['productName' => Brand::productName()],
        );
    }
}
