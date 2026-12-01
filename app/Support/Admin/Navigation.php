<?php

namespace App\Support\Admin;

/**
 * Platform-admin navigation definitions.
 *
 * Separate from tenant Workspace\Navigation — never mixes tenant routes
 * or BusinessContext into the System Admin shell.
 */
final class Navigation
{
    /**
     * @return list<array{id: string, label: string, items: list<array{id: string, label: string, href: string, route: string, icon: string}>}>
     */
    public static function groups(): array
    {
        /** @var list<array{id: string, label: string, items: list<array{id: string, label: string, href: string, route: string, icon: string}>}> $navigation */
        $navigation = config('sellora.admin_navigation', []);

        return $navigation;
    }

    public static function isItemActive(string $href, ?string $pathname = null): bool
    {
        $pathname ??= '/'.ltrim(request()->path(), '/');

        if ($pathname === '') {
            $pathname = '/';
        }

        if ($href === '/admin') {
            return $pathname === '/admin';
        }

        return $pathname === $href || str_starts_with($pathname, $href.'/');
    }
}
