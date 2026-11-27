<?php

namespace App\Domain\Conversations\Enums;

/**
 * Outbound message delivery lifecycle for external transports (WhatsApp first).
 *
 * Provider HTTP acceptance is not the same as device delivery.
 */
enum MessageDeliveryStatus: string
{
    case Queued = 'queued';
    case Submitted = 'submitted';
    case Accepted = 'accepted';
    case Sent = 'sent';
    case Delivered = 'delivered';
    case Read = 'read';
    case Failed = 'failed';
    case ActionRequired = 'action_required';
    case Cancelled = 'cancelled';
    case LocalOnly = 'local_only';

    public function label(): string
    {
        return match ($this) {
            self::Queued => 'Queued',
            self::Submitted => 'Submitted to provider',
            self::Accepted => 'Provider accepted',
            self::Sent => 'Sent',
            self::Delivered => 'Delivered',
            self::Read => 'Read',
            self::Failed => 'Failed',
            self::ActionRequired => 'Action required',
            self::Cancelled => 'Cancelled',
            self::LocalOnly => 'Local only',
        };
    }

    public function rank(): int
    {
        return match ($this) {
            self::Queued => 10,
            self::Submitted => 20,
            self::Accepted => 30,
            self::Sent => 40,
            self::Delivered => 50,
            self::Read => 60,
            self::Failed, self::ActionRequired, self::Cancelled, self::LocalOnly => 100,
        };
    }

    public function isTerminalFailure(): bool
    {
        return in_array($this, [self::Failed, self::ActionRequired, self::Cancelled], true);
    }

    public function canAdvanceTo(self $next): bool
    {
        if ($this->isTerminalFailure()) {
            return false;
        }

        if ($next->isTerminalFailure()) {
            return true;
        }

        return $next->rank() >= $this->rank();
    }

    public static function fromProviderStatus(string $status): ?self
    {
        return match (strtolower($status)) {
            'sent' => self::Sent,
            'delivered' => self::Delivered,
            'read' => self::Read,
            'failed' => self::Failed,
            default => null,
        };
    }
}
