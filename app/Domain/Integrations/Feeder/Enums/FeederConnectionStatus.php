<?php

namespace App\Domain\Integrations\Feeder\Enums;

enum FeederConnectionStatus: string
{
    case Connected = 'connected';
    case Revoked = 'revoked';
    case Invalid = 'invalid';

    public function isTechnicallyConnected(): bool
    {
        return $this === self::Connected;
    }
}
