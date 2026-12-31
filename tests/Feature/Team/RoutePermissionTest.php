<?php

namespace Tests\Feature\Team;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Http\Middleware\EnsureRoutePermission;
use App\Models\User;
use App\Support\Workspace\RoutePermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route as Router;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClassConstant;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * The approved role matrix (SELLORA_BUSINESS_RULES_V1 §4) against every tenant route.
 *
 * The lists below are written out on purpose instead of being read from the code: a
 * change to the matrix has to be made here as well.
 */
class RoutePermissionTest extends TestCase
{
    use CreatesTeams;
    use RefreshDatabase;

    private const DENIED = 'Your role in this business does not allow this action.';

    /** Open to agents, managers and owners. */
    private const AGENT_ROUTES = [
        'workspace.search',
        'inbox.index', 'conversations', 'conversations.proof', 'conversations.show',
        'conversations.claim', 'conversations.takeover', 'conversations.resolve',
        'conversations.reopen', 'conversations.reply', 'conversations.notes', 'conversations.resume-ai',
        'api.chat.conversations.store', 'api.chat.conversations.show', 'api.chat.conversations.messages.store',
        'customers.index', 'customers.create', 'customers.store', 'customers.show', 'customers.edit', 'customers.update',
        'sales', 'sales.show', 'orders.index', 'orders.create', 'orders.store', 'orders.show',
        'orders.confirm', 'orders.fulfil', 'orders.deliveries.store',
        'orders.payments.cod-collect', 'orders.payments.bank-evidence',
        'products.index', 'products.edit', 'products.image', 'products.variants.image',
        'categories.index', 'inventory.index', 'inventory.show',
    ];

    /** Closed to agents and managers. */
    private const OWNER_ROUTES = [
        'chatbot.knowledge.update', 'chatbot.knowledge.approve',
        'chatbot.platforms.whatsapp.manual-connect', 'chatbot.platforms.whatsapp.embedded-signup',
        'chatbot.connections.disconnect', 'chatbot.connections.verify',
        'integrations.meta.oauth.start', 'integrations.meta.oauth.callback',
        'integrations.meta.oauth.select', 'integrations.meta.oauth.select.submit',
        'integrations.commerce.connect', 'integrations.commerce.disconnect', 'integrations.commerce.pull',
        'integrations.meta-ads.connect', 'integrations.meta-ads.disconnect', 'integrations.meta-ads.sync',
        'integrations.meta-ads.conversions.dataset', 'integrations.meta-ads.conversions.verify',
        'integrations.meta-ads.conversions.enable', 'integrations.meta-ads.conversions.disable',
        'integrations.feeder.connect', 'integrations.feeder.revoke',
        'settings', 'settings.update',
        'billing.usage', 'billing.top-up', 'billing.checkout.subscription', 'billing.checkout.top-up',
        'billing.checkout.success', 'billing.checkout.cancel', 'billing.payhere.create', 'billing.payhere.start',
        'billing.payhere.return', 'billing.payhere.cancel', 'billing.payhere.cancel-auto-renewal',
        'billing.bank-transfer', 'billing.bank-transfer.store', 'billing.bank-transfer.slip.store', 'billing.bank-transfer.slip',
        'team.index', 'team.invitations.store', 'team.invitations.revoke', 'team.members.update', 'team.members.remove',
    ];

    public function test_every_tenant_route_has_a_permission_and_checks_it_after_the_business_is_resolved(): void
    {
        $routes = $this->tenantRoutes();
        $this->assertGreaterThan(100, count($routes));

        foreach ($routes as $route) {
            $label = implode('|', $route->methods()).' '.$route->uri();
            $middleware = $route->gatherMiddleware();

            $this->assertNotNull(RoutePermissions::for($route->getName()), $label.' has no entry in RoutePermissions.');
            $this->assertContains('business.permission', $middleware, $label.' does not check the role.');
            $this->assertLessThan(
                array_search('business.permission', $middleware, true),
                array_search('business.context', $middleware, true),
                $label.' checks the role before the business is known.',
            );
        }
    }

    public function test_the_permission_map_only_names_existing_tenant_routes_once(): void
    {
        $mapped = array_merge(...array_values((new ReflectionClassConstant(RoutePermissions::class, 'MAP'))->getValue()));
        $tenantRoutes = array_map(fn (Route $route): ?string => $route->getName(), $this->tenantRoutes());

        $this->assertSame([], array_values(array_diff($mapped, $tenantRoutes)));
        $this->assertSame($mapped, array_values(array_unique($mapped)));
    }

    public function test_only_known_signed_in_routes_skip_the_business_check(): void
    {
        $withoutContext = [];

        foreach (Router::getRoutes() as $route) {
            $middleware = $route->gatherMiddleware();

            if (in_array('auth', $middleware, true)
                && ! in_array('business.context', $middleware, true)
                && ! in_array('platform.admin', $middleware, true)) {
                $withoutContext[] = $route->getName();
            }
        }

        $this->assertEqualsCanonicalizing([
            'sign-out', 'dashboard', 'business.switch', 'businesses.create', 'businesses.store', 'team-invitations.accept',
        ], $withoutContext);
    }

    #[DataProvider('roles')]
    public function test_every_tenant_route_follows_the_role_matrix(string $role): void
    {
        $business = $this->makeBusiness();
        $user = $this->addMember($business, $role);
        app(BusinessContext::class)->resolve($user, $business->id);

        foreach ($this->tenantRoutes() as $route) {
            $name = (string) $route->getName();

            $this->assertSame($this->expected($role, $name), $this->passes($route, $user), $role.' → '.$name);
        }
    }

    #[DataProvider('roles')]
    public function test_the_matrix_holds_over_http(string $role): void
    {
        Http::preventStrayRequests();
        $this->withoutMiddleware(ThrottleRequests::class);

        $business = $this->makeBusiness();
        $this->enableAllModules($business);
        $user = $this->addMember($business, $role);

        foreach ($this->tenantRoutes() as $route) {
            $name = (string) $route->getName();
            $method = $route->methods()[0];
            $allowed = $this->expected($role, $name);

            // Record routes are covered above. Allowed writes have their own feature tests.
            if ($route->parameterNames() !== [] || ($allowed && $method !== 'GET')) {
                continue;
            }

            $response = $this->actingIn($business, $user)->call($method, '/'.$route->uri());
            $label = $role.' → '.$name;
            // Streamed downloads have no exception property.
            $message = isset($response->baseResponse->exception) ? $response->baseResponse->exception->getMessage() : null;

            if ($allowed) {
                $this->assertLessThan(500, $response->getStatusCode(), $label.': '.$message);
                $this->assertNotSame(self::DENIED, $message, $label);
            } else {
                $this->assertSame(403, $response->getStatusCode(), $label);
                $this->assertSame(self::DENIED, $message, $label);
            }
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function roles(): array
    {
        return [
            'owner' => ['owner'],
            'manager' => ['manager'],
            'agent' => ['agent'],
            'old placeholder role' => ['member'],
            'unknown role' => ['superuser'],
        ];
    }

    public function test_a_tenant_route_without_a_permission_is_refused_even_for_the_owner(): void
    {
        $business = $this->makeBusiness();
        $owner = $this->addMember($business, 'owner');
        Router::middleware(['web', 'auth', 'business.context', 'business.permission'])
            ->get('/new-unlisted-route', fn (): string => 'open')
            ->name('new.unlisted');

        $this->actingIn($business, $owner)->get('/new-unlisted-route')->assertForbidden();
    }

    public function test_a_role_in_one_business_gives_nothing_in_another(): void
    {
        $businessA = $this->makeBusiness('shop-a');
        $businessB = $this->makeBusiness('shop-b');
        $user = $this->addMember($businessA, 'owner');
        $this->addMember($businessB, 'agent', $user);

        $this->actingIn($businessA, $user)->get(route('settings'))->assertOk();
        $this->actingIn($businessB, $user)->get(route('settings'))->assertForbidden();
        // Naming the other business in the request selects that business and its role.
        $this->actingIn($businessA, $user)->get(route('settings', ['business_id' => $businessB->id]))->assertForbidden();
    }

    public function test_agents_see_products_without_cost_or_minimum_price(): void
    {
        $business = $this->makeBusiness();
        $product = $this->makeProduct($business->id);
        $agent = $this->addMember($business, 'agent');
        $manager = $this->addMember($business, 'manager');

        $variant = $product->variants()->sole();
        foreach ([
            route('products.index'),
            route('products.edit', $product),
            route('inventory.index'),
            route('inventory.show', $variant),
            route('orders.create'),
            route('workspace.search', ['q' => 'Blue']),
        ] as $url) {
            $this->actingIn($business, $agent)->get($url)
                ->assertOk()
                ->assertDontSee('641.37', false)
                ->assertDontSee('777.41', false)
                ->assertDontSee('cost_price', false);
        }

        $this->actingIn($business, $agent)->get(route('products.edit', $product))
            ->assertSee('Blue shirt')
            ->assertSee('999.00', false)
            ->assertDontSee(route('products.update', $product).'"', false);

        $this->actingIn($business, $manager)->get(route('products.edit', $product))
            ->assertOk()
            ->assertSee('641.37', false);
    }

    public function test_managers_can_read_but_not_change_business_knowledge(): void
    {
        $business = $this->makeBusiness();
        $this->enableAllModules($business);
        $manager = $this->addMember($business, 'manager');
        $owner = $this->addMember($business, 'owner');

        $managerPage = $this->actingIn($business, $manager)->get(route('chatbot.knowledge.edit'))->assertOk();
        $ownerPage = $this->actingIn($business, $owner)->get(route('chatbot.knowledge.edit'))->assertOk();

        $this->assertMatchesRegularExpression('/<fieldset[^>]*\sdisabled/', $managerPage->getContent());
        $this->assertDoesNotMatchRegularExpression('/<fieldset[^>]*\sdisabled/', $ownerPage->getContent());
    }

    public function test_the_sidebar_only_lists_pages_the_role_can_open(): void
    {
        $business = $this->makeBusiness();
        $this->enableAllModules($business);
        $links = [
            'team.index' => ['owner'],
            'settings' => ['owner'],
            'reports' => ['owner', 'manager'],
            'suppliers.index' => ['owner', 'manager'],
            'orders.index' => ['owner', 'manager', 'agent'],
        ];

        foreach (['owner', 'manager', 'agent'] as $role) {
            $page = $this->actingIn($business, $this->addMember($business, $role))->get(route('products.index'))->assertOk();

            foreach ($links as $routeName => $roles) {
                $href = 'href="'.route($routeName, absolute: false).'"';
                in_array($role, $roles, true) ? $page->assertSee($href, false) : $page->assertDontSee($href, false);
            }
        }
    }

    private function expected(string $role, string $routeName): bool
    {
        return match ($role) {
            'owner' => true,
            'manager' => ! in_array($routeName, self::OWNER_ROUTES, true),
            'agent' => in_array($routeName, self::AGENT_ROUTES, true),
            default => false,
        };
    }

    private function passes(Route $route, User $user): bool
    {
        $request = Request::create('/'.$route->uri(), $route->methods()[0]);
        $request->setUserResolver(fn (): User => $user);
        $request->setRouteResolver(fn (): Route => $route);

        try {
            app(EnsureRoutePermission::class)->handle($request, fn () => response('ok'));
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());

            return false;
        }

        return true;
    }

    /**
     * @return list<Route>
     */
    private function tenantRoutes(): array
    {
        return array_values(array_filter(
            Router::getRoutes()->getRoutes(),
            fn (Route $route): bool => in_array('business.context', $route->gatherMiddleware(), true),
        ));
    }

    private function makeProduct(int $businessId): Product
    {
        $product = Product::query()->create([
            'business_id' => $businessId,
            'name' => 'Blue shirt',
            'sku' => 'BLUE-1',
            'is_active' => true,
        ]);
        ProductVariant::query()->create([
            'product_id' => $product->id,
            'name' => 'Default',
            'sku' => 'BLUE-1-V1',
            'price' => '999.00',
            'cost_price' => '641.37',
            'minimum_selling_price' => '777.41',
            'is_available' => true,
        ]);

        return $product;
    }
}
