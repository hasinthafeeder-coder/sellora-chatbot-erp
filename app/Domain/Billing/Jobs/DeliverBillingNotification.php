<?php

namespace App\Domain\Billing\Jobs;

use App\Domain\Billing\Mail\BillingNotificationMail;
use App\Domain\Billing\Models\BillingNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Delivers one billing notification row.
 *
 * Never throws back into the caller (payment callbacks must not fail because
 * mail is down). Failures are recorded on the row; the scheduled
 * sellora:billing-notifications:retry command re-dispatches failed rows.
 */
class DeliverBillingNotification implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public const MAX_ATTEMPTS = 3;

    public int $tries = 1;

    public function __construct(
        public readonly int $notificationId,
    ) {}

    public function handle(): void
    {
        $notification = BillingNotification::query()->find($this->notificationId);
        if ($notification === null || $notification->status === BillingNotification::STATUS_SENT) {
            return;
        }

        if (! (bool) config('sellora.notifications.billing_email_enabled', false)) {
            $notification->status = BillingNotification::STATUS_NOT_SENT;
            $notification->last_error = 'Billing email is disabled (SELLORA_BILLING_EMAIL_ENABLED=false). Follow up manually.';
            $notification->save();

            return;
        }

        $context = is_array($notification->context) ? $notification->context : [];

        try {
            Mail::to($notification->recipient_email)->send(new BillingNotificationMail(
                subjectLine: $notification->subject,
                lines: array_values(array_filter((array) ($context['lines'] ?? []), 'is_string')),
                actionUrl: is_string($context['action_url'] ?? null) ? $context['action_url'] : null,
            ));
        } catch (Throwable $e) {
            $notification->attempts = $notification->attempts + 1;
            $notification->status = BillingNotification::STATUS_FAILED;
            $notification->failed_at = now()->utc();
            $notification->last_error = mb_substr($this->redact($e->getMessage()), 0, 500);
            $notification->save();

            Log::warning('billing.notification.delivery_failed', [
                'billing_notification_id' => $notification->id,
                'type' => $notification->type,
                'attempts' => $notification->attempts,
                'error_class' => class_basename($e),
            ]);

            return;
        }

        $notification->attempts = $notification->attempts + 1;
        $notification->status = BillingNotification::STATUS_SENT;
        $notification->mailer = mb_substr((string) config('mail.default', ''), 0, 32);
        $notification->sent_at = now()->utc();
        $notification->last_error = null;
        $notification->save();
    }

    private function redact(string $message): string
    {
        $message = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email]', $message) ?? $message;

        return preg_replace('/(password|secret|token|key)=\S+/i', '$1=[REDACTED]', $message) ?? $message;
    }
}
