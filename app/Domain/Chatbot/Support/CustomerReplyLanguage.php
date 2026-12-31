<?php

namespace App\Domain\Chatbot\Support;

use App\Domain\Chatbot\Data\SalesContext;

/**
 * Checks that a customer-visible reply uses the customer's language and script.
 *
 * Product and variant names from this business are ignored during the script
 * check and are never rewritten. Tamil is allowed only when the customer wrote
 * Tamil. Kannada is never allowed. Failed replies are regenerated or handed
 * over; characters are not stripped.
 */
final class CustomerReplyLanguage
{
    public const OUTCOME = 'language_mismatch';

    /**
     * @param  list<string>  $catalogNames
     */
    public function passes(string $customerText, string $reply, array $catalogNames): bool
    {
        $customer = $this->scripts($customerText);
        $remainder = $this->withoutCatalogNames($reply, $catalogNames);
        $replyScripts = $this->scripts($remainder);

        if ($replyScripts['kannada']) {
            return false;
        }

        if ($replyScripts['tamil'] && ! $customer['tamil']) {
            return false;
        }

        if ($customer['sinhala'] && ! $replyScripts['sinhala']) {
            return false;
        }

        if ($customer['tamil'] && ! $replyScripts['tamil']) {
            return false;
        }

        if (! $customer['sinhala'] && ! $customer['tamil'] && ($replyScripts['sinhala'] || $replyScripts['tamil'])) {
            return false;
        }

        if (! $customer['sinhala'] && ! $customer['tamil'] && $this->hasLetters($remainder) && ! $replyScripts['latin']) {
            return false;
        }

        return true;
    }

    /**
     * Names that may appear unchanged in a reply. Only this context's catalog.
     *
     * @return list<string>
     */
    public function catalogNames(SalesContext $context): array
    {
        $names = [];

        foreach ($context->products as $product) {
            $this->pushName($names, $product['name'] ?? null);
            $this->pushName($names, $product['sku'] ?? null);

            foreach ($product['variants'] ?? [] as $variant) {
                if (! is_array($variant)) {
                    continue;
                }

                $this->pushName($names, $variant['name'] ?? null);
                $this->pushName($names, $variant['sku'] ?? null);
            }
        }

        foreach ($context->feederProducts as $product) {
            if (! is_array($product)) {
                continue;
            }

            $this->pushName($names, $product['name'] ?? null);

            foreach ($product['variants'] ?? [] as $variant) {
                if (! is_array($variant)) {
                    continue;
                }

                $this->pushName($names, $variant['name'] ?? null);
            }
        }

        usort($names, fn (string $left, string $right): int => mb_strlen($right) <=> mb_strlen($left));

        return array_values(array_unique($names));
    }

    /**
     * Prefer the customer's own caption or transcript when media processing
     * wrapped the turn in English pipeline text.
     *
     * @param  array<string, mixed>  $inboundMeta
     */
    public function languageSource(string $content, array $inboundMeta = []): string
    {
        $caption = $inboundMeta['original_caption'] ?? null;
        if (is_string($caption) && trim($caption) !== '') {
            return trim($caption);
        }

        if (! empty($inboundMeta['from_audio_transcription'])) {
            return $content;
        }

        return $content;
    }

    /**
     * @return array{latin: bool, sinhala: bool, tamil: bool, kannada: bool}
     */
    public function scripts(string $text): array
    {
        return [
            'latin' => preg_match('/\p{Latin}/u', $text) === 1,
            'sinhala' => preg_match('/\p{Sinhala}/u', $text) === 1,
            'tamil' => preg_match('/\p{Tamil}/u', $text) === 1,
            'kannada' => preg_match('/\p{Kannada}/u', $text) === 1,
        ];
    }

    /**
     * @param  list<string>  $catalogNames
     */
    public function withoutCatalogNames(string $reply, array $catalogNames): string
    {
        $remainder = $reply;

        foreach ($catalogNames as $name) {
            $name = trim($name);
            if ($name === '') {
                continue;
            }

            $remainder = str_ireplace($name, ' ', $remainder);
        }

        return $remainder;
    }

    /**
     * @param  list<string>  $names
     */
    private function pushName(array &$names, mixed $value): void
    {
        if (! is_string($value)) {
            return;
        }

        $name = trim($value);
        if ($name !== '') {
            $names[] = $name;
        }
    }

    private function hasLetters(string $text): bool
    {
        return preg_match('/\p{L}/u', $text) === 1;
    }
}
