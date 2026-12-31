<?php

namespace App\Domain\Conversations\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Models\Conversation;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

class ConversationInboxService
{
    /**
     * @param  array{
     *     q?: ?string,
     *     status?: ?string,
     *     channel?: ?string,
     *     needs_human?: bool|string|null,
     *     per_page?: int
     * }  $filters
     * @return LengthAwarePaginator<int, Conversation>
     */
    public function paginateForBusiness(Business $business, array $filters = []): LengthAwarePaginator
    {
        $query = Conversation::query()
            ->where('business_id', $business->id)
            ->with(['assignedTo']);

        $search = trim((string) ($filters['q'] ?? ''));
        if ($search !== '') {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $search).'%';
            $query->where(function (Builder $inner) use ($term) {
                $inner->where('customer_name', 'like', $term)
                    ->orWhere('customer_phone', 'like', $term)
                    ->orWhere('external_id', 'like', $term);
            });
        }

        $status = $filters['status'] ?? null;
        if (is_string($status) && $status !== '' && $status !== 'all') {
            $enum = ConversationStatus::tryFrom($status);
            if ($enum !== null) {
                $query->where('status', $enum->value);
            }
        }

        $channel = $filters['channel'] ?? null;
        if (is_string($channel) && $channel !== '' && $channel !== 'all') {
            $query->where('channel', $channel);
        }

        // The attention filter includes handovers and chats whose customer wrote
        // while the chatbot was paused or not activated.
        $needsHuman = $filters['needs_human'] ?? null;
        if ($needsHuman === true || $needsHuman === '1' || $needsHuman === 'true') {
            $query->where(function (Builder $inner): void {
                $inner->where('needs_human', true)
                    ->orWhereNotNull('missed_while_paused_at');
            });
        } elseif ($needsHuman === false || $needsHuman === '0' || $needsHuman === 'false') {
            $query->where('needs_human', false)
                ->whereNull('missed_while_paused_at');
        }

        return $query
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate(max(1, (int) ($filters['per_page'] ?? 20)))
            ->withQueryString();
    }

    /**
     * @return array{
     *     total: int,
     *     needs_human: int,
     *     assigned: int,
     *     resolved: int,
     *     ai_handling: int
     * }
     */
    public function countsForBusiness(Business $business): array
    {
        $base = Conversation::query()->where('business_id', $business->id);

        return [
            'total' => (clone $base)->count(),
            'needs_human' => (clone $base)->where(function (Builder $inner): void {
                $inner->where('needs_human', true)
                    ->orWhereNotNull('missed_while_paused_at');
            })->count(),
            'assigned' => (clone $base)->where('status', ConversationStatus::Assigned->value)->count(),
            'resolved' => (clone $base)->where('status', ConversationStatus::Resolved->value)->count(),
            'ai_handling' => (clone $base)->where('status', ConversationStatus::AiHandling->value)->count(),
        ];
    }

    public function findForBusiness(Business $business, int $conversationId): ?Conversation
    {
        return Conversation::query()
            ->where('business_id', $business->id)
            ->whereKey($conversationId)
            ->first();
    }
}
