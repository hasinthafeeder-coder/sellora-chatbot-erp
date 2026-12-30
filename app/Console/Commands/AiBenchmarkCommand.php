<?php

namespace App\Console\Commands;

use App\Domain\AI\Services\AiCostCalculator;
use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Benchmark\AiBenchmarkCases;
use App\Domain\Chatbot\Benchmark\AiBenchmarkReport;
use App\Domain\Chatbot\Benchmark\AiBenchmarkRunner;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Makes real, paid Gemini calls. Reads one business; writes only report files.
 */
class AiBenchmarkCommand extends Command
{
    protected $signature = 'sellora:ai-benchmark
                            {--business= : Business id or slug whose catalog is used (required; demo catalog recommended)}
                            {--models= : Comma-separated model ids (default: AI_BENCHMARK_MODELS)}
                            {--only= : Comma-separated message types: text, voice, image}
                            {--limit= : Run only the first N messages}
                            {--dry-run : Show what would run without calling Gemini}';

    protected $description = 'Compare Gemini models on the Sinhala/Singlish test set: cost per reply, latency and answers';

    public function handle(
        AiBenchmarkCases $caseLoader,
        AiBenchmarkRunner $runner,
        AiBenchmarkReport $report,
        AiCostCalculator $costs,
    ): int {
        if (app()->isProduction()) {
            $this->error('Refusing to run in production.');

            return self::FAILURE;
        }

        $selector = trim((string) $this->option('business'));
        $business = $selector === '' ? null : Business::query()
            ->where(ctype_digit($selector) ? 'id' : 'slug', $selector)
            ->first();
        if ($business === null) {
            $this->error('Pass an existing business: --business=<id or slug>.');

            return self::FAILURE;
        }

        $types = $this->listOption('only') ?: AiBenchmarkCases::TYPES;
        if (array_diff($types, AiBenchmarkCases::TYPES) !== []) {
            $this->error('--only accepts: '.implode(', ', AiBenchmarkCases::TYPES).'.');

            return self::FAILURE;
        }

        $limit = $this->option('limit');

        try {
            ['cases' => $cases, 'missing' => $missing] = $caseLoader->load($types, $limit !== null ? (int) $limit : null);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if ($missing !== []) {
            $this->warn(count($missing).' message(s) skipped because their media file is missing: '.implode(', ', $missing));
            $this->line('Add the files to '.config('ai.benchmark.media_path'));
        }

        $models = $this->listOption('models') ?: (array) config('ai.benchmark.models');
        if ($cases === [] || $models === []) {
            $this->error('Nothing to run.');

            return self::FAILURE;
        }

        if (! config('ai.vision_enabled') && in_array('image', array_column($cases, 'type'), true)) {
            $this->error('AI_VISION_ENABLED is off, so photos would not be sent. Turn it on or use --only=text,voice.');

            return self::FAILURE;
        }

        foreach ($models as $model) {
            if (! $costs->hasPriceFor($model)) {
                $this->warn("{$model} has no price in config/ai_pricing.php, so its cost will be unknown.");
            }
        }

        $callsPerModel = array_sum(array_map(AiBenchmarkRunner::callsFor(...), $cases));
        $this->info(count($cases).' messages x '.count($models).' models = up to '.($callsPerModel * count($models)).' Gemini calls.');

        if ($this->option('dry-run')) {
            return self::SUCCESS;
        }

        $models = array_values(array_filter($models, function (string $model) use ($runner): bool {
            $reason = $runner->unavailableReason($model);
            if ($reason !== null) {
                $this->warn("Skipping {$model}: {$reason}");
            }

            return $reason === null;
        }));
        if ($models === []) {
            $this->error('None of the models are available for this API key.');

            return self::FAILURE;
        }

        $prompts = $runner->systemPrompts($business);
        $results = [];
        $progress = $this->output->createProgressBar(count($cases) * count($models));

        foreach ($cases as $index => $case) {
            // Rotate the order so no model always goes first.
            $offset = $index % count($models);
            foreach ([...array_slice($models, $offset), ...array_slice($models, 0, $offset)] as $model) {
                $results[] = $runner->run($prompts, $case, $model);
                $progress->advance();
            }
        }

        $progress->finish();
        $this->newLine(2);

        $summaries = array_map(fn (string $model): array => $report->summarise($results, $model), $models);
        $this->table(
            ['Model', 'Answered', 'Failed', 'Avg cost/reply (USD)', 'Unknown cost', 'Avg latency', 'p95 latency', 'Input', 'Cached', 'Output', 'Thinking'],
            array_map(static fn (array $row): array => [
                $row['model'],
                $row['replies'],
                $row['failed'],
                $row['avg_cost_usd'] ?? 'unknown',
                $row['unknown_cost'],
                $row['avg_latency_ms'] === null ? '-' : $row['avg_latency_ms'].' ms',
                $row['p95_latency_ms'] === null ? '-' : $row['p95_latency_ms'].' ms',
                $row['avg_input_tokens'] ?? '-',
                $row['avg_cached_tokens'] ?? '-',
                $row['avg_output_tokens'] ?? '-',
                $row['avg_thinking_tokens'] ?? '-',
            ], $summaries),
        );

        $rerouted = [];
        foreach ($results as $result) {
            foreach ($result['calls'] as $call) {
                if ($call['served_model'] !== $result['model']) {
                    $rerouted["{$result['model']} was answered by {$call['served_model']}"] = true;
                }
            }
        }
        foreach (array_keys($rerouted) as $message) {
            $this->warn($message);
        }

        $files = $report->write(
            config('ai.benchmark.output_path').DIRECTORY_SEPARATOR.now()->format('Y-m-d_His'),
            $cases,
            $results,
            $models,
            [
                'Run at' => now()->toDateTimeString(),
                'Business' => "{$business->name} (id={$business->id})",
                'Prices' => $costs->priceVersion(),
                'Messages' => count($cases).($missing !== [] ? ' ('.count($missing).' skipped, no media file)' : ''),
                'Cost and latency' => 'All calls behind one reply: media analysis, sales reply and order extraction',
            ],
        );

        $this->info("Side by side: {$files['html']}");
        $this->line("Spreadsheet:  {$files['csv']}");

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function listOption(string $name): array
    {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', (string) $this->option($name))))));
    }
}
