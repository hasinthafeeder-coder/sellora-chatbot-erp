<?php

namespace App\Domain\Chatbot\Integrations\Meta\Providers;

use App\Domain\Chatbot\Models\PlatformOAuthPendingSelection;
use RuntimeException;

/**
 * Signals that OAuth succeeded but the tenant must pick an Instagram-linked Page.
 */
class InstagramAccountSelectionRequiredException extends RuntimeException
{
    public function __construct(
        public readonly PlatformOAuthPendingSelection $pending,
    ) {
        parent::__construct('Multiple Instagram-linked Pages are available. Select which account to connect.');
    }
}
