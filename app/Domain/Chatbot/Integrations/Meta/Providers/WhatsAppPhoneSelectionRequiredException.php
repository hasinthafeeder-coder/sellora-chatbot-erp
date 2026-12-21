<?php

namespace App\Domain\Chatbot\Integrations\Meta\Providers;

use App\Domain\Chatbot\Models\PlatformOAuthPendingSelection;
use RuntimeException;

/**
 * Signals that WhatsApp OAuth succeeded but the tenant must pick a phone number.
 * Controllers catch this and redirect to the selection UI — never treat as Connected.
 */
class WhatsAppPhoneSelectionRequiredException extends RuntimeException
{
    public function __construct(
        public readonly PlatformOAuthPendingSelection $pending,
    ) {
        parent::__construct('Multiple WhatsApp phone numbers are available. Select which number to connect.');
    }
}
