<?php

namespace Tests\Feature\Auth;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class AuthThrottleTest extends TestCase
{
    use RefreshDatabase;

    public function test_auth_throttle_limits_register_attempts_by_ip(): void
    {
        RateLimiter::clear('auth:127.0.0.1');

        // Stay on guest middleware: invalid payloads still hit throttle:auth.
        for ($i = 0; $i < 10; $i++) {
            $this->from(route('register'))
                ->post(route('register.store'), [
                    'name' => '',
                    'email' => 'not-an-email',
                    'password' => 'short',
                    'password_confirmation' => 'mismatch',
                ])
                ->assertRedirect(route('register'));
        }

        $this->from(route('register'))
            ->post(route('register.store'), [
                'name' => '',
                'email' => 'not-an-email',
                'password' => 'short',
                'password_confirmation' => 'mismatch',
            ])
            ->assertStatus(429);
    }

    public function test_auth_throttle_limits_sign_in_attempts_by_ip(): void
    {
        RateLimiter::clear('auth:127.0.0.1');

        // Vary email so LoginRequest's credential lockout (email|ip) does not
        // short-circuit before the IP-scoped throttle:auth limit is reached.
        for ($i = 0; $i < 10; $i++) {
            $this->from(route('sign-in'))
                ->post(route('sign-in.store'), [
                    'email' => "missing-{$i}@example.com",
                    'password' => 'wrong-password',
                ])
                ->assertRedirect(route('sign-in'));
        }

        $this->from(route('sign-in'))
            ->post(route('sign-in.store'), [
                'email' => 'missing-overflow@example.com',
                'password' => 'wrong-password',
            ])
            ->assertStatus(429);
    }
}