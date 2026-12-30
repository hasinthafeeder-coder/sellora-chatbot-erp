<?php

namespace App\Domain\Users\Services;

use App\Domain\Security\Services\SecurityAuditLogger;
use App\Domain\Users\Jobs\SendPasswordResetLink;
use App\Domain\Users\Mail\PasswordResetMail;
use App\Models\User;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Support\Timebox;
use Throwable;

/**
 * Email password reset on top of Laravel's password broker.
 *
 * Callers must never learn whether an account exists. Platform admins are
 * excluded: they reset with sellora:create-platform-admin on the server.
 */
class PasswordResetService
{
    /**
     * Minimum duration of a failed reset. The broker's own 200 ms can be shorter
     * than one bcrypt check, which would reveal accounts with an open token.
     */
    private const FAILED_RESET_MICROSECONDS = 1_000_000;

    public function __construct(
        private readonly SecurityAuditLogger $securityAudit,
    ) {}

    /**
     * Same work for every email: the account lookup happens in the queued job.
     */
    public function requestLink(string $email, Request $request): void
    {
        SendPasswordResetLink::dispatch($email);

        $this->securityAudit->record('auth.password_reset_requested', request: $request);
    }

    /**
     * Runs on the queue. Unknown, ambiguous and platform-admin emails are ignored.
     */
    public function sendLink(string $email): void
    {
        $user = $this->findEligibleUser($email);

        if ($user === null) {
            return;
        }

        $status = Password::sendResetLink(
            $this->brokerCredentials($user->email),
            function (User $user, #[\SensitiveParameter] string $token): void {
                try {
                    Mail::to($user->email)->send(new PasswordResetMail(
                        resetUrl: $this->resetUrl($user, $token),
                        expiresInMinutes: $this->expiresInMinutes(),
                    ));
                } catch (Throwable $e) {
                    // Otherwise the broker's resend throttle would block the job's retry.
                    Password::deleteToken($user);

                    throw $e;
                }
            },
        );

        if ($status === Password::RESET_LINK_SENT) {
            $this->securityAudit->record('auth.password_reset_link_sent', $user);
        }
    }

    /**
     * @return bool false for any failure; the reason is deliberately not exposed
     */
    public function reset(
        string $email,
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] string $password,
        Request $request,
    ): bool {
        $user = (new Timebox)->call(function (Timebox $timebox) use ($email, $token, $password): ?User {
            $user = $this->resetWithLockedToken($email, $token, $password);

            if ($user !== null) {
                $timebox->returnEarly();
            }

            return $user;
        }, self::FAILED_RESET_MICROSECONDS);

        if ($user === null) {
            return false;
        }

        event(new PasswordReset($user));

        $this->securityAudit->record('auth.password_reset_completed', $user, request: $request);

        return true;
    }

    private function resetWithLockedToken(
        string $email,
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] string $password,
    ): ?User {
        return DB::transaction(function () use ($email, $token, $password): ?User {
            $accountEmail = $this->findEligibleUser($email)?->email ?? $email;

            // Serialises concurrent submissions so one token can only be spent once.
            User::query()->where('email', $accountEmail)->lockForUpdate()->first();

            $resetUser = null;

            $status = Password::reset(
                [
                    ...$this->brokerCredentials($accountEmail),
                    'token' => $token,
                    'password' => $password,
                ],
                function (User $user, #[\SensitiveParameter] string $password) use (&$resetUser): void {
                    $user->forceFill([
                        'password' => $password,
                        'remember_token' => Str::random(60),
                    ])->save();

                    $resetUser = $user;
                },
            );

            return $status === Password::PASSWORD_RESET ? $resetUser : null;
        });
    }

    /**
     * Sign-up does not normalise email case, so fall back to a case-insensitive
     * match, but only when it identifies exactly one account.
     */
    private function findEligibleUser(string $email): ?User
    {
        $email = trim($email);

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $matches = User::query()
                ->whereRaw('lower(email) = ?', [Str::lower($email)])
                ->limit(2)
                ->get();

            $user = $matches->count() === 1 ? $matches->first() : null;
        }

        return $user === null || $user->isPlatformAdmin() ? null : $user;
    }

    /**
     * The broker applies every key as a lookup condition, so an admin account is
     * "not found" here as well.
     *
     * @return array<string, mixed>
     */
    private function brokerCredentials(string $email): array
    {
        return ['email' => $email, 'is_platform_admin' => false];
    }

    /**
     * Built from APP_URL, never from the request's Host header.
     */
    private function resetUrl(User $user, #[\SensitiveParameter] string $token): string
    {
        $path = route('password.reset', ['token' => $token, 'email' => $user->email], absolute: false);

        return rtrim((string) config('app.url'), '/').$path;
    }

    private function expiresInMinutes(): int
    {
        return (int) config('auth.passwords.'.config('auth.defaults.passwords').'.expire', 60);
    }
}
