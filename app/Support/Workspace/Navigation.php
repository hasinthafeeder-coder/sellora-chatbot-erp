<?php

namespace App\Support\Workspace;

use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use Illuminate\Support\Facades\Route;

final class Navigation
{
    /**
     * @param  list<string>|null  $enabledModules  Effective module values for the active business;
     *                                             null skips module filtering (admin shell).
     * @return list<array{id: string, label: string, items: list<array{id: string, label: string, href: string, route: string, icon: string}>}>
     */
    public static function groups(?bool $hasBusinessContext = null, ?array $enabledModules = null): array
    {
        /** @var list<array{id: string, label: string, items: list<array{id: string, label: string, href: string, route: string, icon: string}>}> $navigation */
        $navigation = config('sellora.navigation', []);

        // Zero-business (post-/register) shell: only Dashboard is reachable without
        // business.context. Hide tenant module links that would 403.
        if ($hasBusinessContext === false) {
            return self::filter(
                $navigation,
                static fn (array $item): bool => ($item['id'] ?? '') === 'dashboard',
            );
        }

        if ($enabledModules !== null) {
            return self::filter(
                $navigation,
                static function (array $item) use ($enabledModules): bool {
                    $module = self::moduleForRoute((string) ($item['route'] ?? ''));

                    return $module === null || in_array($module, $enabledModules, true);
                },
            );
        }

        return $navigation;
    }

    /**
     * Module a named route is gated by (its module:* middleware), so navigation
     * hiding always matches server-side enforcement.
     */
    public static function moduleForRoute(string $routeName): ?string
    {
        $route = $routeName !== '' ? Route::getRoutes()->getByName($routeName) : null;

        if ($route === null) {
            return null;
        }

        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'module:')) {
                return substr($middleware, strlen('module:'));
            }
        }

        return null;
    }

    /**
     * Whether a module-gated route is usable for the active business (display only;
     * EnsureModuleEnabled is the enforcement point).
     */
    public static function routeAvailable(string $routeName): bool
    {
        $module = self::moduleForRoute($routeName);

        if ($module === null) {
            return true;
        }

        $business = app(BusinessContext::class)->business();

        return $business !== null
            && app(ModuleEntitlementService::class)->isEnabled($business, BusinessModule::from($module));
    }

    /**
     * @param  list<array<string, mixed>>  $navigation
     * @param  callable(array<string, mixed>): bool  $keep
     * @return list<array<string, mixed>>
     */
    private static function filter(array $navigation, callable $keep): array
    {
        $filtered = [];

        foreach ($navigation as $group) {
            $items = array_values(array_filter($group['items'] ?? [], $keep));

            if ($items === []) {
                continue;
            }

            $filtered[] = array_merge($group, ['items' => $items]);
        }

        return $filtered;
    }

    public static function isItemActive(string $href, ?string $pathname = null): bool
    {
        $pathname ??= '/'.ltrim(request()->path(), '/');

        if ($pathname === '') {
            $pathname = '/';
        }

        if ($href === '/dashboard') {
            return $pathname === '/' || $pathname === '/dashboard';
        }

        return $pathname === $href || str_starts_with($pathname, $href.'/');
    }
}
