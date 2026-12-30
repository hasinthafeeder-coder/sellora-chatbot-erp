<?php

namespace App\Domain\Chatbot\Benchmark;

use App\Domain\AI\Services\AiCostCalculator;
use App\Support\CsvCellSanitizer;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\File;

/**
 * Turns benchmark results into a per-model summary, a side-by-side HTML page and a CSV.
 */
class AiBenchmarkReport
{
    /**
     * Averages use answered replies only; failures are counted separately.
     *
     * @param  list<array<string, mixed>>  $results
     * @return array<string, mixed>
     */
    public function summarise(array $results, string $model, ?string $type = null): array
    {
        $rows = array_values(array_filter($results, static fn (array $row): bool => $row['model'] === $model
            && ($type === null || $row['type'] === $type)));
        $answered = array_values(array_filter($rows, static fn (array $row): bool => $row['error'] === null));
        $costs = array_values(array_filter(array_column($answered, 'cost_usd'), static fn ($cost): bool => $cost !== null));
        $latencies = array_column($answered, 'latency_ms');
        sort($latencies);
        $count = count($answered);

        $average = static fn (string $key): ?int => $count === 0
            ? null
            : (int) round(array_sum(array_column($answered, $key)) / $count);

        return [
            'model' => $model,
            'replies' => $count,
            'failed' => count($rows) - $count,
            'avg_cost_usd' => $costs === [] ? null : (string) array_reduce(
                $costs,
                static fn (BigDecimal $sum, string $cost): BigDecimal => $sum->plus($cost),
                BigDecimal::zero(),
            )->dividedBy(count($costs), AiCostCalculator::SCALE, RoundingMode::HalfUp),
            'unknown_cost' => $count - count($costs),
            'avg_latency_ms' => $average('latency_ms'),
            'p95_latency_ms' => $count === 0 ? null : $latencies[(int) ceil(0.95 * $count) - 1],
            'avg_input_tokens' => $average('input_tokens'),
            'avg_cached_tokens' => $average('cached_tokens'),
            'avg_output_tokens' => $average('output_tokens'),
            'avg_thinking_tokens' => $average('thinking_tokens'),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $cases
     * @param  list<array<string, mixed>>  $results
     * @param  list<string>  $models
     * @param  array<string, string>  $details
     * @return array{html: string, csv: string}
     */
    public function write(string $directory, array $cases, array $results, array $models, array $details): array
    {
        File::ensureDirectoryExists($directory);

        $byCase = [];
        foreach ($results as $row) {
            $byCase[$row['case_id']][$row['model']] = $row;
        }

        $summaries = [];
        foreach ($models as $model) {
            foreach ([null, ...AiBenchmarkCases::TYPES] as $type) {
                $summary = $this->summarise($results, $model, $type);
                if ($summary['replies'] + $summary['failed'] > 0) {
                    $summaries[] = ['type' => $type ?? 'all'] + $summary;
                }
            }
        }

        $html = $directory.DIRECTORY_SEPARATOR.'report.html';
        File::put($html, view('ai-benchmark.report', [
            'cases' => $cases,
            'byCase' => $byCase,
            'models' => $models,
            'summaries' => $summaries,
            'details' => $details,
        ])->render());

        $csv = $directory.DIRECTORY_SEPARATOR.'results.csv';
        $this->writeCsv($csv, $cases, $byCase, $models);

        return ['html' => $html, 'csv' => $csv];
    }

    /**
     * @param  list<array<string, mixed>>  $cases
     * @param  array<string, array<string, array<string, mixed>>>  $byCase
     * @param  list<string>  $models
     */
    private function writeCsv(string $path, array $cases, array $byCase, array $models): void
    {
        $handle = fopen($path, 'wb');
        // Byte order mark so Excel shows Sinhala correctly.
        fwrite($handle, "\xEF\xBB\xBF");

        $header = ['case', 'type', 'language', 'message', 'expected'];
        foreach ($models as $model) {
            foreach (['answer', 'understood', 'cost_usd', 'latency_ms', 'error'] as $column) {
                $header[] = "{$model} {$column}";
            }
        }
        fputcsv($handle, $header, escape: '');

        foreach ($cases as $case) {
            $row = [$case['id'], $case['type'], $case['language'] ?? '', self::message($case), $case['expect'] ?? ''];
            foreach ($models as $model) {
                $result = $byCase[$case['id']][$model] ?? [];
                foreach (['answer', 'understood', 'cost_usd', 'latency_ms', 'error'] as $column) {
                    $row[] = $result[$column] ?? '';
                }
            }
            fputcsv($handle, CsvCellSanitizer::row($row), escape: '');
        }

        fclose($handle);
    }

    /**
     * What the customer sent, for display.
     *
     * @param  array<string, mixed>  $case
     */
    public static function message(array $case): string
    {
        return match ($case['type']) {
            'voice' => '[voice] '.($case['record'] ?? $case['id']),
            'image' => '[photo: '.($case['photo'] ?? $case['id']).'] '.($case['caption'] ?? ''),
            default => (string) $case['text'],
        };
    }
}
