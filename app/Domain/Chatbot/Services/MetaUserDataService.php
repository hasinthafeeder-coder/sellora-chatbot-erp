<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Models\MetaDataDeletionRequest;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformOAuthPendingSelection;
use App\Domain\Security\Services\SecurityAuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Handles Meta deauthorize and data-deletion callbacks for Facebook Login users.
 *
 * Matching uses the stored app-scoped Meta user ID only. Client business IDs
 * are never accepted. Tenant operational records (conversations, orders,
 * customers) are retained so historical transactions remain understandable.
 */
class MetaUserDataService
{
    public function __construct(
        private readonly PlatformConnectionService $connections,
        private readonly SecurityAuditLogger $audit,
    ) {}

    /**
     * @return array{connections_cleared: int, pending_selections_cleared: int}
     */
    public function deauthorize(string $metaUserId): array
    {
        $result = $this->clearFacebookDerivedAccess($metaUserId);

        $this->audit->record('meta.deauthorize', metadata: [
            'meta_user_id_hash' => hash('sha256', $metaUserId),
            'connections_cleared' => $result['connections_cleared'],
            'pending_selections_cleared' => $result['pending_selections_cleared'],
        ]);

        return $result;
    }

    public function requestDeletion(string $metaUserId): MetaDataDeletionRequest
    {
        $existing = MetaDataDeletionRequest::query()
            ->where('meta_user_id', $metaUserId)
            ->where('status', MetaDataDeletionRequest::STATUS_COMPLETED)
            ->where('completed_at', '>=', now()->subDay())
            ->orderByDesc('id')
            ->first();

        if ($existing !== null && ! $this->hasRemainingFacebookDerivedAccess($metaUserId)) {
            return $existing;
        }

        $result = $this->clearFacebookDerivedAccess($metaUserId);

        $detail = $result['connections_cleared'] === 0 && $result['pending_selections_cleared'] === 0
            ? 'No Facebook Login connection data matching this request was found. Unknown Meta user IDs can be disregarded. Business workspace records, if any, remain because they belong to the business and are needed for historical integrity.'
            : 'Facebook Login credentials and pending authorization sessions for this Meta user were cleared. Conversation, order, customer, and billing records stay with the business workspace so historical transactions remain understandable. A business member can request further deletion through the Privacy Policy contact process.';

        $request = MetaDataDeletionRequest::query()->create([
            'confirmation_code' => $this->newConfirmationCode(),
            'meta_user_id' => $metaUserId,
            'status' => MetaDataDeletionRequest::STATUS_COMPLETED,
            'connections_cleared' => $result['connections_cleared'],
            'pending_selections_cleared' => $result['pending_selections_cleared'],
            'status_detail' => $detail,
            'completed_at' => now(),
        ]);

        $this->audit->record('meta.data_deletion', metadata: [
            'meta_user_id_hash' => hash('sha256', $metaUserId),
            'confirmation_code' => $request->confirmation_code,
            'connections_cleared' => $result['connections_cleared'],
            'pending_selections_cleared' => $result['pending_selections_cleared'],
        ]);

        return $request;
    }

    public function findByConfirmationCode(string $confirmationCode): ?MetaDataDeletionRequest
    {
        $code = strtoupper(trim($confirmationCode));

        if ($code === '' || ! preg_match('/^[A-Z0-9]{8,64}$/', $code)) {
            return null;
        }

        return MetaDataDeletionRequest::query()
            ->where('confirmation_code', $code)
            ->first();
    }

    /**
     * @return array{connections_cleared: int, pending_selections_cleared: int}
     */
    private function clearFacebookDerivedAccess(string $metaUserId): array
    {
        return DB::transaction(function () use ($metaUserId): array {
            $connectionsCleared = 0;
            $pendingCleared = 0;

            $connections = PlatformConnection::query()
                ->where('meta_user_id', $metaUserId)
                ->where(function ($query): void {
                    $query->whereNull('disconnected_at')
                        ->orWhereNotNull('credentials');
                })
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($connections as $connection) {
                $business = Business::query()->whereKey($connection->business_id)->first();
                if ($business === null) {
                    continue;
                }

                if ((int) $connection->business_id !== (int) $business->id) {
                    continue;
                }

                if ($connection->status !== PlatformConnectionStatus::Disconnected || $connection->credentials !== null) {
                    $this->connections->disconnect($connection, $business, confirmed: true);
                    $connectionsCleared++;
                }
            }

            $pendingRows = PlatformOAuthPendingSelection::query()
                ->where('meta_user_id', $metaUserId)
                ->whereNull('consumed_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            foreach ($pendingRows as $pending) {
                $pending->assets = [];
                $pending->consumed_at = now();
                $pending->save();
                $pendingCleared++;
            }

            return [
                'connections_cleared' => $connectionsCleared,
                'pending_selections_cleared' => $pendingCleared,
            ];
        });
    }

    private function hasRemainingFacebookDerivedAccess(string $metaUserId): bool
    {
        $activeConnection = PlatformConnection::query()
            ->where('meta_user_id', $metaUserId)
            ->where(function ($query): void {
                $query->whereNull('disconnected_at')
                    ->orWhereNotNull('credentials');
            })
            ->exists();

        if ($activeConnection) {
            return true;
        }

        return PlatformOAuthPendingSelection::query()
            ->where('meta_user_id', $metaUserId)
            ->whereNull('consumed_at')
            ->exists();
    }

    private function newConfirmationCode(): string
    {
        do {
            $code = strtoupper(Str::random(16));
        } while (MetaDataDeletionRequest::query()->where('confirmation_code', $code)->exists());

        return $code;
    }
}
