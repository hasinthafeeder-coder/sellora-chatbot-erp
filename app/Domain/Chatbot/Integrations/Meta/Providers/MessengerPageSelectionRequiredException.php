<?php

namespace App\Domain\Chatbot\Integrations\Meta\Providers;

use App\Domain\Chatbot\Models\PlatformOAuthPendingSelection;
use RuntimeException;

/**
 * Signals that OAuth succeeded but the tenant must pick a Facebook Page.
 * Controllers catch this and redirect to the selection UI — never treat as Connected.
 */
class MessengerPageSelectionRequiredException extends RuntimeException
{
    public function __construct(
        public readonly PlatformOAuthPendingSelection $pending,
    ) {
        parent::__construct('Multiple Facebook Pages are available. Select which Page to connect.');
    }
}
