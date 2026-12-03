<?php

namespace App\Support\Workspace;

final class Navigation
{
    /**
     * @return list<array{id: string, label: string, items: list<array{id: string, label: string, href: string, route: string, icon: string}>}>
     */
    public static function groups(?bool $hasBusinessContext = null): array
    {
        /** @var list<array{id: string, label: string, items: list<array{id: string, label: string, href: string, route: string, icon: string}>}> $navigation */
        $navigation = config('sellora.navigation', []);

        // Zero-business (post-/register) shell: only Dashboard is reachable without
        // business.context. Hide tenant module links that would 403.
        if ($hasBusinessContext === false) {
            $filtered = [];

            foreach ($navigation as $group) {
                $items = array_values(array_filter(
                    $group['items'] ?? [],
                    static fn (array $item): bool => ($item['id'] ?? '') === 'dashboard',
                ));

                if ($items === []) {
                    continue;
                }

                $filtered[] = array_merge($group, ['items' => $items]);
            }

            return $filtered;
        }

        return $navigation;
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
