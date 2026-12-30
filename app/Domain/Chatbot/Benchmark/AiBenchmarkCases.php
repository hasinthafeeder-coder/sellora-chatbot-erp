<?php

namespace App\Domain\Chatbot\Benchmark;

use InvalidArgumentException;

/**
 * Loads the benchmark test set and finds its media files.
 *
 * Voice notes and photos may contain personal data, so they live in private
 * storage (ai.benchmark.media_path) and are never committed.
 */
class AiBenchmarkCases
{
    public const TYPES = ['text', 'voice', 'image'];

    private const MIMES = [
        'voice' => [
            'ogg' => 'audio/ogg',
            'opus' => 'audio/ogg',
            'mp3' => 'audio/mpeg',
            'm4a' => 'audio/m4a',
            'aac' => 'audio/aac',
            'wav' => 'audio/wav',
        ],
        'image' => [
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
        ],
    ];

    /**
     * @param  list<string>  $types
     * @return array{cases: list<array<string, mixed>>, missing: list<string>}
     */
    public function load(array $types = self::TYPES, ?int $limit = null): array
    {
        $path = (string) config('ai.benchmark.cases_path');
        $decoded = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        if (! is_array($decoded) || ! is_array($decoded['cases'] ?? null)) {
            throw new InvalidArgumentException("Benchmark test set is missing or is not valid JSON: {$path}");
        }

        $cases = [];
        $missing = [];
        $seen = [];

        foreach ($decoded['cases'] as $case) {
            $id = (string) ($case['id'] ?? '');
            $type = (string) ($case['type'] ?? '');

            if ($id === '' || isset($seen[$id]) || ! in_array($type, self::TYPES, true)) {
                throw new InvalidArgumentException("Benchmark case [{$id}] has a missing or duplicate id, or an unknown type.");
            }
            $seen[$id] = true;

            if (! in_array($type, $types, true)) {
                continue;
            }

            if ($type === 'text') {
                if (trim((string) ($case['text'] ?? '')) === '') {
                    throw new InvalidArgumentException("Benchmark case [{$id}] has no text.");
                }
            } else {
                $file = $this->findMedia($type, (string) ($case['media'] ?? $id));
                if ($file === null) {
                    $missing[] = $id;

                    continue;
                }
                $case['media_file'] = $file['path'];
                $case['media_mime'] = $file['mime'];
            }

            $cases[] = $case;
        }

        return [
            'cases' => $limit !== null ? array_slice($cases, 0, max(0, $limit)) : $cases,
            'missing' => $missing,
        ];
    }

    /**
     * @return array{path: string, mime: string}|null
     */
    private function findMedia(string $type, string $name): ?array
    {
        $base = rtrim((string) config('ai.benchmark.media_path'), '/\\').DIRECTORY_SEPARATOR.basename($name);

        foreach (self::MIMES[$type] as $extension => $mime) {
            if (is_file("{$base}.{$extension}")) {
                return ['path' => "{$base}.{$extension}", 'mime' => $mime];
            }
        }

        return null;
    }
}
