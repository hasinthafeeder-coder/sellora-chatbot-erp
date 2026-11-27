<?php

namespace App\Domain\AI\Services;

use Illuminate\Support\Facades\File;
use InvalidArgumentException;

/**
 * Loads versioned prompt templates from resources/ai/prompts.
 */
class PromptLoader
{
    public function load(string $category, string $name): string
    {
        $path = resource_path("ai/prompts/{$category}/{$name}");

        if (! str_ends_with($path, '.md')) {
            $path .= '.md';
        }

        if (! File::exists($path)) {
            throw new InvalidArgumentException("Prompt not found: {$category}/{$name}");
        }

        return File::get($path);
    }
}
