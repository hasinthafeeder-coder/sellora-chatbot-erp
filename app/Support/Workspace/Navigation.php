<?php

namespace App\Support\Workspace;

final class Navigation
{
    /**
     * @return list<array{id: string, label: string, items: list<array{id: string, label: string, href: string, route: string, icon: string}>}>
     */
    public static function groups(): array
    {
        /** @var list<array{id: string, label: string, items: list<array{id: string, label: string, href: string, route: string, icon: string}>}> $navigation */
        $navigation = config('sellora.navigation', []);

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
