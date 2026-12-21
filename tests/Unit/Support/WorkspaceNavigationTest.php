<?php

namespace Tests\Unit\Support;

use App\Support\Workspace\Navigation;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class WorkspaceNavigationTest extends TestCase
{
    #[Test]
    public function groups_without_business_context_keep_only_dashboard(): void
    {
        $groups = Navigation::groups(false);

        $this->assertCount(1, $groups);
        $this->assertSame('overview', $groups[0]['id']);
        $this->assertCount(1, $groups[0]['items']);
        $this->assertSame('dashboard', $groups[0]['items'][0]['id']);
        $this->assertSame('/dashboard', $groups[0]['items'][0]['href']);
    }

    #[Test]
    public function groups_with_business_context_return_full_configured_navigation(): void
    {
        $configured = config('sellora.navigation');
        $groups = Navigation::groups(true);

        $this->assertSame($configured, $groups);
        $this->assertGreaterThan(1, count($groups));

        $hrefs = collect($groups)
            ->flatMap(fn (array $group) => collect($group['items'])->pluck('href'))
            ->all();

        $this->assertContains('/products', $hrefs);
        $this->assertContains('/orders', $hrefs);
        $this->assertContains('/inventory', $hrefs);
        $this->assertContains('/customers', $hrefs);
        $this->assertContains('/reports', $hrefs);
        $this->assertContains('/settings', $hrefs);
        $this->assertContains('/delivery-fees', $hrefs);
        $this->assertContains('/chatbot/follow-ups', $hrefs);
        $this->assertContains('/integrations/feeder', $hrefs);
        $this->assertContains('/integrations/commerce', $hrefs);
        $this->assertContains('/integrations/meta-ads', $hrefs);
    }

    #[Test]
    public function groups_with_null_flag_return_full_configured_navigation(): void
    {
        $this->assertSame(config('sellora.navigation'), Navigation::groups(null));
        $this->assertSame(config('sellora.navigation'), Navigation::groups());
    }
}
