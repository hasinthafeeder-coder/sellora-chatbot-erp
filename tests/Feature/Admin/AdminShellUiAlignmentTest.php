<?php

namespace Tests\Feature\Admin;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Super Admin shell should reuse tenant design tokens/layout patterns
 * while keeping route and authorization boundaries separate.
 */
class AdminShellUiAlignmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_shell_reuses_tenant_shell_patterns(): void
    {
        $admin = User::factory()->platformAdmin()->create();

        $response = $this->actingAs($admin)
            ->get(route('admin.landing'))
            ->assertOk()
            ->assertSee('BizBot System Administration', false)
            ->assertSee('aria-label="Open navigation"', false)
            ->assertSee('aria-label="System administration navigation"', false)
            ->assertSee("x-data=\"appShell('sellora.adminSidebarCollapsed')\"", false)
            ->assertSee('[x-cloak]{display:none!important}', false)
            ->assertSee('Billing plans', false)
            ->assertSee('Usage &amp; ledger', false)
            ->assertSee('sellora:reconcile-ai-usage-billing', false);

        // Shared design-system class tokens also used by tenant workspace.
        $html = $response->getContent();
        $this->assertStringContainsString('bg-background', $html);
        $this->assertStringContainsString('shell-brand-mark', $html);
        $this->assertStringContainsString('shell-nav-link', $html);
        $this->assertStringContainsString('--sellora-sidebar-width', $html);
    }

    public function test_admin_billing_pages_use_aligned_shell_and_remain_admin_only(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $tenant = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'UI Tenant',
            'slug' => 'ui-tenant',
        ]);
        app(BusinessService::class)->addMembership($business, $tenant, 'member');

        $this->actingAs($admin)
            ->get(route('admin.billing.plans.index'))
            ->assertOk()
            ->assertSee('AI usage billing plans', false)
            ->assertSee('BizBot System Administration', false);

        $this->actingAs($admin)
            ->get(route('admin.billing.usage.index'))
            ->assertOk()
            ->assertSee('Tenant AI usage', false)
            ->assertSee('Diagnostics', false);

        $this->actingAs($tenant)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('admin.billing.plans.index'))
            ->assertForbidden();
    }
}
