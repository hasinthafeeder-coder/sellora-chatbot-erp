<?php

namespace App\Support;

/**
 * Centralized customer-facing brand accessors.
 */
final class Brand
{
    public static function productName(): string
    {
        return (string) config('brand.product_name', 'BizBot');
    }

    public static function attribution(): string
    {
        return (string) config('brand.attribution', 'BizBot by FeederGlobal');
    }

    public static function operatorName(): string
    {
        return (string) config('brand.operator_name', 'FeederGlobal');
    }

    public static function markLetter(): string
    {
        $mark = (string) config('brand.mark_letter', 'B');

        return $mark !== '' ? mb_substr($mark, 0, 1) : 'B';
    }

    public static function tagline(): string
    {
        return (string) config('brand.tagline', 'Turn every conversation into a sales opportunity.');
    }

    public static function description(): string
    {
        return (string) config(
            'brand.description',
            'BizBot helps businesses automate customer conversations, manage products and orders, and organize sales operations from one platform.'
        );
    }

    public static function announcement(): ?string
    {
        $value = trim((string) config('brand.announcement', ''));

        return $value !== '' ? $value : null;
    }

    public static function contactEmail(): ?string
    {
        $value = trim((string) config('brand.contact_email', ''));

        return $value !== '' ? $value : null;
    }

    public static function privacyContactEmail(): ?string
    {
        foreach ([config('brand.privacy_contact_email'), config('brand.contact_email')] as $candidate) {
            $value = trim((string) $candidate);
            if ($value !== '' && filter_var($value, FILTER_VALIDATE_EMAIL) !== false) {
                return $value;
            }
        }

        return null;
    }

    public static function supportUrl(): ?string
    {
        $value = trim((string) config('brand.support_url', ''));

        return $value !== '' ? $value : null;
    }

    public static function pageTitle(?string $page = null): string
    {
        $product = self::productName();

        if ($page === null || trim($page) === '') {
            return $product;
        }

        return trim($page).' · '.$product;
    }
}
