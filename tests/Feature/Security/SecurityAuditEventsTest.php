<?php

namespace Tests\Feature\Security;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Security\Models\SecurityAuditEvent;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SecurityAuditEventsTest extends TestCase
{
    use RefreshDatabase;

    private const MEMBER_ROLE = 'member';

    public function test_login_and_business_create_record_audit_events_without_secrets(): void
    {
        $user = User::factory()->create([
            'email' => 'auditor@example.com',
            'password' => Hash::make('secret-password'),
        ]);

        $this->post(route('sign-in.store'), [
            'email' => 'auditor@example.com',
            'password' => 'secret-password',
        ])->assertRedirect(route('dashboard'));

        $login = SecurityAuditEvent::query()
            ->where('event_type', 'auth.login_workspace')
            ->where('user_id', $user->id)
            ->first();

        $this->assertNotNull($login);
        $this->assertNotNull($login->ip_address);
        $this->assertSame('workspace', data_get($login->metadata, 'portal'));
        $this->assertArrayNotHasKey('password', $login->metadata ?? []);
        $this->assertArrayNotHasKey('email', $login->metadata ?? []);

        $this->actingAs($user)
            ->post(route('businesses.store'), ['name' => 'Audit Shop'])
            ->assertRedirect(route('dashboard'));

        $created = SecurityAuditEvent::query()
            ->where('event_type', 'business.created')
            ->where('user_id', $user->id)
            ->first();

        $this->assertNotNull($created);
        $this->assertNotNull($created->business_id);
        $this->assertSame('member', data_get($created->metadata, 'membership_role_label'));
    }

    public function test_sanitize_metadata_strips_secrets_and_excessive_pii(): void
    {
        $logger = app(SecurityAuditLogger::class);
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'Sanitize Co',
            'slug' => 'sanitize-co',
        ]);

        $logger->record('test.hygiene', $user, $business, [
            'order_id' => 42,
            'password' => 'should-not-persist',
            'api_key' => 'sk-live-secret',
            'email' => 'customer@example.com',
            'phone' => '+94770000000',
            'nested' => [
                'refresh_token' => 'abc',
                'safe_flag' => true,
            ],
        ]);

        $event = SecurityAuditEvent::query()
            ->where('event_type', 'test.hygiene')
            ->first();

        $this->assertNotNull($event);
        $this->assertSame(42, data_get($event->metadata, 'order_id'));
        $this->assertTrue((bool) data_get($event->metadata, 'nested.safe_flag'));
        $this->assertArrayNotHasKey('password', $event->metadata ?? []);
        $this->assertArrayNotHasKey('api_key', $event->metadata ?? []);
        $this->assertArrayNotHasKey('email', $event->metadata ?? []);
        $this->assertArrayNotHasKey('phone', $event->metadata ?? []);
        $this->assertArrayNotHasKey('refresh_token', data_get($event->metadata, 'nested', []));
    }

    public function test_denied_business_switch_is_audited(): void
    {
        $user = User::factory()->create();
        $owned = app(BusinessService::class)->create([
            'name' => 'Owned',
            'slug' => 'owned-audit',
        ]);
        $foreign = app(BusinessService::class)->create([
            'name' => 'Foreign',
            'slug' => 'foreign-audit',
        ]);
        app(BusinessService::class)->addMembership($owned, $user, self::MEMBER_ROLE);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $owned->id])
            ->from(route('dashboard'))
            ->post(route('business.switch'), ['business_id' => $foreign->id])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('business_id');

        $this->assertTrue(
            SecurityAuditEvent::query()
                ->where('event_type', 'business.switch_denied')
                ->where('user_id', $user->id)
                ->exists()
        );
    }
}
