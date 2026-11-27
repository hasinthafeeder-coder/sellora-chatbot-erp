<?php

namespace App\Domain\Chatbot\Enums;

/**
 * Connection lifecycle for a tenant-owned platform account.
 *
 * Only Connected (with persisted evidence) may be presented as successfully connected.
 */
enum PlatformConnectionStatus: string
{
    case PendingSetup = 'pending_setup';
    case Connected = 'connected';
    case Disconnected = 'disconnected';
    case Error = 'error';
    case Expired = 'expired';

    public function label(): string
    {
        return match ($this) {
            self::PendingSetup => 'Setup not configured',
            self::Connected => 'Connected',
            self::Disconnected => 'Disconnected',
            self::Error => 'Error',
            self::Expired => 'Expired',
        };
    }

    public function isSuccessfullyConnected(): bool
    {
        return $this === self::Connected;
    }
}
