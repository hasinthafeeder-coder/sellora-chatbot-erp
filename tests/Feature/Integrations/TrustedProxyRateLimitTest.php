<?php

namespace Tests\Feature\Integrations;

use App\Providers\AppServiceProvider;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Per-IP webhook rate limits must key on the real client only when the proxy
 * in front of the app is explicitly trusted (TRUSTED_PROXIES).
 */
class TrustedProxyRateLimitTest extends TestCase
{
    private const PATH = '/integrations/feeder/webhook';

    protected function setUp(): void
    {
        parent::setUp();

        config(['feeder.webhook_enabled' => false, 'feeder.webhook_rate_limit_per_minute' => 1]);
        RateLimiter::clear('feeder-webhook:10.0.0.5');
    }

    protected function tearDown(): void
    {
        TrustProxies::flushState();
        parent::tearDown();
    }

    public function test_without_trusted_proxies_forwarded_headers_cannot_evade_the_limit(): void
    {
        $this->bootTrustedProxies('');

        $this->postFrom('10.0.0.5', '203.0.113.1')->assertNotFound();
        $this->postFrom('10.0.0.5', '203.0.113.2')->assertStatus(429);
    }

    public function test_trusted_proxy_limits_each_forwarded_client_separately(): void
    {
        $this->bootTrustedProxies('10.0.0.5');

        $this->postFrom('10.0.0.5', '203.0.113.11')->assertNotFound();
        $this->postFrom('10.0.0.5', '203.0.113.12')->assertNotFound();
        $this->postFrom('10.0.0.5', '203.0.113.11')->assertStatus(429);
    }

    public function test_untrusted_peer_cannot_spoof_forwarded_for_even_when_a_proxy_is_configured(): void
    {
        $this->bootTrustedProxies('10.0.0.5');

        $this->postFrom('198.51.100.7', '203.0.113.21')->assertNotFound();
        $this->postFrom('198.51.100.7', '203.0.113.22')->assertStatus(429);
    }

    private function bootTrustedProxies(string $proxies): void
    {
        TrustProxies::flushState();
        config(['trustedproxy.proxies' => $proxies]);

        $method = new ReflectionMethod(AppServiceProvider::class, 'configureTrustedProxies');
        $method->invoke(new AppServiceProvider($this->app));
    }

    private function postFrom(string $peer, string $forwardedFor): TestResponse
    {
        return $this->call('POST', self::PATH, [], [], [], [
            'REMOTE_ADDR' => $peer,
            'HTTP_X_FORWARDED_FOR' => $forwardedFor,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], '{}');
    }
}
