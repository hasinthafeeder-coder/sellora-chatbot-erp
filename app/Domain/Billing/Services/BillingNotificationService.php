<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Jobs\DeliverBillingNotification;
use App\Domain\Billing\Models\BillingNotification;
use App\Domain\Businesses\Models\Business;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Records billing notifications in an outbox and queues delivery.
 *
 * - One row per (type, dedupe base, recipient); retries of the same callback
 *   or admin action never create a second notification.
 * - Rows are always recorded, even when email is disabled, so the admin console
 *   can show what still needs manual follow-up.
 * - Context carries only display text and links: no secrets, card data or
 *   payment signatures.
 */
class BillingNotificationService
{
    /**
     * @param  list<string>  $lines
     */
    public function notifyAdmins(
        string $type,
        string $dedupeBase,
        string $subject,
        array $lines,
        ?Business $business = null,
        ?int $billingOwnerId = null,
        ?string $actionUrl = null,
    ): void {
        foreach ($this->adminRecipients() as $recipient) {
            $this->record(
                type: $type,
                dedupeBase: $dedupeBase,
                audience: BillingNotification::AUDIENCE_ADMIN,
                email: $recipient['email'],
                userId: $recipient['user_id'],
                subject: $subject,
                lines: $lines,
                business: $business,
                billingOwnerId: $billingOwnerId,
                actionUrl: $actionUrl,
            );
        }
    }

    /**
     * @param  list<string>  $lines
     */
    public function notifyCustomer(
        string $type,
        string $dedupeBase,
        ?string $email,
        string $subject,
        array $lines,
        ?User $user = null,
        ?Business $business = null,
        ?int $billingOwnerId = null,
        ?string $actionUrl = null,
    ): void {
        $email = mb_strtolower(trim((string) ($email ?? $user?->email ?? '')));
        if ($email === '' || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            return;
        }

        $this->record(
            type: $type,
            dedupeBase: $dedupeBase,
            audience: BillingNotification::AUDIENCE_CUSTOMER,
            email: $email,
            userId: $user?->id,
            subject: $subject,
            lines: $lines,
            business: $business,
            billingOwnerId: $billingOwnerId,
            actionUrl: $actionUrl,
        );
    }

    public function emailEnabled(): bool
    {
        return (bool) config('sellora.notifications.billing_email_enabled', false);
    }

    /**
     * @return list<array{email: string, user_id: int|null}>
     */
    private function adminRecipients(): array
    {
        $configured = config('sellora.notifications.billing_admin_emails', []);
        $configured = is_array($configured) ? $configured : [];

        $recipients = [];
        foreach ($configured as $email) {
            $email = mb_strtolower(trim((string) $email));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $recipients[$email] = ['email' => $email, 'user_id' => null];
            }
        }

        if ($recipients === []) {
            User::query()
                ->where('is_platform_admin', true)
                ->orderBy('id')
                ->limit(20)
                ->get(['id', 'email'])
                ->each(function (User $admin) use (&$recipients): void {
                    $email = mb_strtolower(trim((string) $admin->email));
                    if ($email !== '') {
                        $recipients[$email] = ['email' => $email, 'user_id' => (int) $admin->id];
                    }
                });
        }

        return array_values($recipients);
    }

    /**
     * @param  list<string>  $lines
     */
    private function record(
        string $type,
        string $dedupeBase,
        string $audience,
        string $email,
        ?int $userId,
        string $subject,
        array $lines,
        ?Business $business,
        ?int $billingOwnerId,
        ?string $actionUrl,
    ): void {
        $dedupeKey = $type.':'.hash('sha256', $dedupeBase.'|'.$audience.'|'.$email);
        $now = now()->utc();

        // ON CONFLICT DO NOTHING keeps an enclosing PostgreSQL transaction healthy.
        $inserted = BillingNotification::query()->insertOrIgnore([
            'dedupe_key' => mb_substr($dedupeKey, 0, 191),
            'type' => $type,
            'audience' => $audience,
            'recipient_email' => mb_substr($email, 0, 191),
            'recipient_user_id' => $userId,
            'business_id' => $business?->id,
            'billing_owner_id' => $billingOwnerId,
            'subject' => mb_substr($subject, 0, 191),
            'context' => json_encode([
                'lines' => array_values(array_map(fn ($line) => mb_substr((string) $line, 0, 500), $lines)),
                'action_url' => $actionUrl,
            ]),
            'status' => BillingNotification::STATUS_PENDING,
            'attempts' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($inserted < 1) {
            return;
        }

        $id = BillingNotification::query()->where('dedupe_key', mb_substr($dedupeKey, 0, 191))->value('id');
        if ($id === null) {
            return;
        }

        $dispatch = fn () => DeliverBillingNotification::dispatch((int) $id);

        if (DB::transactionLevel() > 0) {
            DB::afterCommit($dispatch);
        } else {
            $dispatch();
        }
    }
}
