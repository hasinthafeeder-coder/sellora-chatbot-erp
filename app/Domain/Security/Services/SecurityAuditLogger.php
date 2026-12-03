<?php

namespace App\Domain\Security\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Security\Models\SecurityAuditEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Append-only security audit writer.
 *
 * Failures must never break the primary request path. Never log secrets.
 */
class SecurityAuditLogger
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function record(
        string $eventType,
        ?User $user = null,
        ?Business $business = null,
        array $metadata = [],
        ?Request $request = null,
    ): void {
        $eventType = trim($eventType);

        if ($eventType === '') {
            return;
        }

        $request ??= request();

        try {
            SecurityAuditEvent::query()->create([
                'business_id' => $business?->id,
                'user_id' => $user?->id,
                'event_type' => mb_substr($eventType, 0, 80),
                'ip_address' => $request instanceof Request ? $request->ip() : null,
                'user_agent' => $request instanceof Request
                    ? mb_substr((string) $request->userAgent(), 0, 512)
                    : null,
                'metadata' => $this->sanitizeMetadata($metadata),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            Log::warning('security.audit_write_failed', [
                'event_type' => $eventType,
                'business_id' => $business?->id,
                'user_id' => $user?->id,
                'error_class' => class_basename($e),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    private function sanitizeMetadata(array $metadata): array
    {
        $blocked = [
            'password',
            'password_confirmation',
            'token',
            'access_token',
            'refresh_token',
            'secret',
            'api_key',
            'authorization',
            'bank_account_number',
            'account_number',
            'email',
            'phone',
            'phone_number',
            'mobile',
            'national_id',
            'nic',
            'content',
            'message_body',
            'raw_body',
            'credentials',
        ];

        $clean = [];

        foreach ($metadata as $key => $value) {
            $normalized = strtolower((string) $key);

            foreach ($blocked as $needle) {
                if (str_contains($normalized, $needle)) {
                    continue 2;
                }
            }

            if (is_scalar($value) || $value === null) {
                $clean[$key] = is_string($value) ? mb_substr($value, 0, 500) : $value;
            } elseif (is_array($value)) {
                $clean[$key] = $this->sanitizeMetadata($value);
            }
        }

        return $clean;
    }
}
