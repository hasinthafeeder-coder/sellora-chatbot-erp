<?php

namespace Tests\Unit;

use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Support\IntegrationSetupPresenter;
use PHPUnit\Framework\TestCase;

class IntegrationSetupPresenterTest extends TestCase
{
    private const WEBHOOK_READY = [
        'ready' => true,
        'app_secret_configured' => true,
        'verify_token_configured' => true,
        'callback_path' => '/integrations/meta/webhook',
    ];

    private const WEBHOOK_MISSING = [
        'ready' => false,
        'app_secret_configured' => false,
        'verify_token_configured' => false,
        'callback_path' => '/integrations/meta/webhook',
    ];

    public function test_whatsapp_without_connection_is_not_connected(): void
    {
        $result = IntegrationSetupPresenter::present(PlatformIdentifier::WhatsappBusiness, false, [], self::WEBHOOK_MISSING);

        $this->assertSame(IntegrationSetupPresenter::NOT_CONNECTED, $result['state']);
        $this->assertSame(0, $result['progress']['done']);
        $this->assertSame('Connect WhatsApp', $result['primary_action']['label']);
        $this->assertNotEmpty($result['missing']);
    }

    public function test_connected_whatsapp_without_evidence_requires_verification(): void
    {
        $result = IntegrationSetupPresenter::present(PlatformIdentifier::WhatsappBusiness, false, [[
            'status' => 'connected',
            'is_successfully_connected' => true,
            'webhook_subscribed' => true,
            'verification_status' => 'assets_validated',
            'last_verified_at' => now()->toIso8601String(),
            'operational_state' => 'connected_unverified',
            'action_required' => false,
        ]], self::WEBHOOK_READY);

        $this->assertSame(IntegrationSetupPresenter::VERIFICATION_REQUIRED, $result['state']);
        $this->assertGreaterThanOrEqual(3, $result['progress']['done']);
    }

    public function test_operational_evidence_is_the_only_path_to_connected(): void
    {
        $result = IntegrationSetupPresenter::present(PlatformIdentifier::WhatsappBusiness, false, [[
            'status' => 'connected',
            'is_successfully_connected' => true,
            'webhook_subscribed' => true,
            'verification_status' => 'assets_validated',
            'last_verified_at' => now()->toIso8601String(),
            'operational_state' => 'operational',
            'action_required' => false,
        ]], self::WEBHOOK_READY);

        $this->assertSame(IntegrationSetupPresenter::CONNECTED, $result['state']);
        $this->assertSame(100, $result['progress']['percent']);
        $this->assertSame([], $result['missing']);
        $this->assertSame('Connected and verified', $result['state_label']);
    }

    public function test_action_required_and_reauth_states(): void
    {
        $attention = IntegrationSetupPresenter::present(PlatformIdentifier::WhatsappBusiness, false, [[
            'status' => 'error',
            'is_successfully_connected' => false,
            'operational_state' => 'action_required',
            'action_required' => true,
        ]], self::WEBHOOK_READY);

        $this->assertSame(IntegrationSetupPresenter::ATTENTION_REQUIRED, $attention['state']);

        $reauth = IntegrationSetupPresenter::present(PlatformIdentifier::WhatsappBusiness, true, [[
            'status' => 'expired',
            'is_successfully_connected' => false,
            'verification_status' => 'reauthorization_required',
            'token_expired' => true,
            'action_required' => true,
        ]], self::WEBHOOK_READY);

        $this->assertSame(IntegrationSetupPresenter::REAUTHORIZATION_REQUIRED, $reauth['state']);

        $disconnected = IntegrationSetupPresenter::present(PlatformIdentifier::WhatsappBusiness, false, [[
            'status' => 'disconnected',
            'is_successfully_connected' => false,
            'operational_state' => 'disconnected',
            'action_required' => true,
        ]], self::WEBHOOK_READY);

        $this->assertSame(IntegrationSetupPresenter::NOT_CONNECTED, $disconnected['state']);
    }

    public function test_connecting_state_only_without_existing_connection(): void
    {
        $connecting = IntegrationSetupPresenter::present(
            PlatformIdentifier::FacebookMessenger,
            true,
            [],
            self::WEBHOOK_READY,
            connecting: true,
        );

        $this->assertSame(IntegrationSetupPresenter::CONNECTING, $connecting['state']);
        $this->assertSame('Connecting', $connecting['state_label']);
    }

    public function test_messenger_and_instagram_setup_required_without_oauth(): void
    {
        foreach ([PlatformIdentifier::FacebookMessenger, PlatformIdentifier::Instagram] as $platform) {
            $empty = IntegrationSetupPresenter::present($platform, false, [], self::WEBHOOK_READY);
            $this->assertSame(IntegrationSetupPresenter::NEEDS_SETUP, $empty['state']);
            $this->assertSame('Setup required', $empty['state_label']);
            $this->assertSame('View setup status', $empty['primary_action']['label']);
        }
    }

    public function test_messenger_connection_without_operational_evidence_is_not_fully_connected(): void
    {
        $result = IntegrationSetupPresenter::present(PlatformIdentifier::FacebookMessenger, true, [[
            'status' => 'connected',
            'is_successfully_connected' => true,
            'verification_status' => 'assets_validated',
            'last_verified_at' => now()->toIso8601String(),
            'webhook_subscribed' => false,
            'operational_state' => 'connected_unverified',
            'action_required' => false,
        ]], self::WEBHOOK_READY);

        $this->assertSame(IntegrationSetupPresenter::VERIFICATION_REQUIRED, $result['state']);
        $this->assertNotSame(IntegrationSetupPresenter::CONNECTED, $result['state']);
    }
}
