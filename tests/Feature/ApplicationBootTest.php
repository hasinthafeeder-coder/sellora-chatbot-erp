<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApplicationBootTest extends TestCase
{
    use RefreshDatabase;

    public function test_health_endpoint_returns_ok(): void
    {
        $response = $this->getJson('/api/health');

        $response->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('phase', 'ai-sales-proof-v0.1');
    }

    public function test_framework_health_endpoint_is_available(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_workspace_shell_requires_authentication(): void
    {
        $this->get('/')->assertOk()->assertSee('BizBot by FeederGlobal', false);
        $this->get('/dashboard')->assertRedirect(route('sign-in'));
    }

    public function test_authenticated_workspace_shell_loads(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get('/dashboard')
            ->assertOk();
    }
}
