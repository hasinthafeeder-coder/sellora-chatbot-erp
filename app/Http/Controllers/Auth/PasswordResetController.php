<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Users\Services\PasswordResetService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\ForgotPasswordRequest;
use App\Http\Requests\Auth\ResetPasswordRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PasswordResetController extends Controller
{
    public const LINK_REQUESTED_MESSAGE = 'If an account exists for that email, we have sent a link to reset the password. Check your inbox and spam folder.';

    public const RESET_FAILED_MESSAGE = 'This reset link is invalid or has expired. Request a new one.';

    public function __construct(
        private readonly PasswordResetService $passwordReset,
    ) {}

    public function create(): View
    {
        return view('pages.forgot-password');
    }

    public function store(ForgotPasswordRequest $request): RedirectResponse
    {
        $this->passwordReset->requestLink($request->validated('email'), $request);

        return redirect()->route('password.request')
            ->with('reset_link_requested', self::LINK_REQUESTED_MESSAGE);
    }

    /**
     * Always shows the form; checking the token here would reveal its state.
     */
    public function edit(Request $request, string $token): Response
    {
        $email = $request->query('email');

        return response()
            ->view('pages.reset-password', [
                'token' => $token,
                'email' => is_string($email) ? $email : '',
            ])
            // The URL contains the token: keep it out of caches and external referrers.
            ->withHeaders([
                'Cache-Control' => 'no-store, private',
                'Referrer-Policy' => 'same-origin',
            ]);
    }

    public function update(ResetPasswordRequest $request): RedirectResponse
    {
        $reset = $this->passwordReset->reset(
            email: $request->validated('email'),
            token: $request->validated('token'),
            password: $request->validated('password'),
            request: $request,
        );

        if (! $reset) {
            throw ValidationException::withMessages(['email' => self::RESET_FAILED_MESSAGE]);
        }

        return redirect()->route('sign-in')
            ->with('success', 'Your password has been changed. Sign in with your new password.');
    }
}
