<?php

namespace Tests\Feature\AI;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Benchmark\AiBenchmarkCases;
use App\Domain\Products\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Sleep;
use Tests\Support\AiProviderTestResponses;
use Tests\TestCase;

class AiBenchmarkCommandTest extends TestCase
{
    use RefreshDatabase;

    private const MODELS = ['gemini-2.5-flash-lite', 'gemini-3.5-flash-lite'];

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.uniqid('ai-benchmark-');
        File::ensureDirectoryExists($this->directory.'/media');
        File::put($this->directory.'/media/voice-1.ogg', 'OggS');
        File::put($this->directory.'/media/image-1.jpg', 'JPEG');
        File::put($this->directory.'/cases.json', (string) json_encode(['cases' => [
            ['id' => 'text-1', 'type' => 'text', 'text' => 'මේක තියෙනවද?'],
            ['id' => 'voice-1', 'type' => 'voice'],
            ['id' => 'image-1', 'type' => 'image', 'caption' => 'meka kiyada'],
            ['id' => 'image-2', 'type' => 'image'],
        ]]));

        config([
            'ai.gemini.api_key' => 'test-gemini-key',
            'ai.vision_enabled' => true,
            'ai.benchmark' => [
                'models' => self::MODELS,
                'cases_path' => $this->directory.'/cases.json',
                'media_path' => $this->directory.'/media',
                'output_path' => $this->directory.'/out',
            ],
        ]);
        Sleep::fake();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_compares_models_side_by_side_without_writing_tenant_data(): void
    {
        $business = $this->business('shop-a', 'Alpha Mug');
        $this->business('shop-b', 'Secret Bravo Lamp');
        $this->fakeGemini();
        $before = $this->rowCounts();

        $this->assertSame(0, Artisan::call('sellora:ai-benchmark', ['--business' => $business->slug]));
        $output = Artisan::output();

        $this->assertSame($before, $this->rowCounts(), 'The benchmark must not write to the database');
        $this->assertStringContainsString('image-2', $output);

        // 2 model checks, then 2 + 3 + 3 calls for each model.
        Http::assertSentCount(2 + 8 * 2);
        Http::assertNotSent(fn (Request $request): bool => str_contains($request->body(), 'Secret Bravo Lamp'));
        Http::assertSent(fn (Request $request): bool => str_contains($request->body(), 'Alpha Mug'));

        $html = File::get(File::glob($this->directory.'/out/*/report.html')[0]);
        $csv = File::get(File::glob($this->directory.'/out/*/results.csv')[0]);
        foreach (self::MODELS as $model) {
            $this->assertStringContainsString("Answer from {$model}", $html);
            $this->assertStringContainsString("Answer from {$model}", $csv);
        }
        $this->assertStringContainsString('මේක තියෙනවද?', $html);
        $this->assertStringContainsString('මේක තියෙනවද?', $csv);

        // Text reply on 3.5: 2 calls x (100 x 0.30 + 10 x 2.50) / 1,000,000
        $this->assertStringContainsString('0.0001100000', $csv);
    }

    public function test_unavailable_model_is_skipped_and_rate_limits_are_retried(): void
    {
        $business = $this->business('shop-a', 'Alpha Mug');
        $limited = false;
        $this->fakeGemini(function (string $model, string $userText) use (&$limited) {
            if ($model === 'gemini-2.5-flash-lite') {
                return Http::response(['error' => ['message' => 'Not available to new users']], 404);
            }
            if (! $limited && $userText !== 'ping') {
                $limited = true;

                return Http::response(['error' => ['message' => 'quota']], 429, ['Retry-After' => '7']);
            }

            return null;
        });

        $this->artisan('sellora:ai-benchmark', ['--business' => (string) $business->id, '--only' => 'text'])
            ->expectsOutputToContain('Skipping gemini-2.5-flash-lite')
            ->assertSuccessful();

        Sleep::assertSleptTimes(1);
        // 2 model checks, 1 rate-limited try, 2 calls for the reply.
        Http::assertSentCount(5);
    }

    public function test_dry_run_and_production_never_call_gemini(): void
    {
        $business = $this->business('shop-a', 'Alpha Mug');
        Http::fake();

        $this->artisan('sellora:ai-benchmark', ['--business' => $business->slug, '--dry-run' => true])->assertSuccessful();
        $this->artisan('sellora:ai-benchmark')->assertFailed();

        $this->app->detectEnvironment(fn (): string => 'production');
        $this->artisan('sellora:ai-benchmark', ['--business' => $business->slug])->assertFailed();

        Http::assertNothingSent();
    }

    public function test_shipped_test_set_has_50_valid_messages(): void
    {
        config(['ai.benchmark.cases_path' => resource_path('ai/benchmark/cases.json')]);
        $loader = app(AiBenchmarkCases::class);

        ['cases' => $text, 'missing' => $noMissing] = $loader->load(['text']);
        ['cases' => $media, 'missing' => $missing] = $loader->load(['voice', 'image']);

        $this->assertSame([], $noMissing);
        $this->assertCount(30, $text);
        $this->assertCount(50, [...$text, ...$media, ...$missing]);
    }

    private function business(string $slug, string $productName): Business
    {
        $business = app(BusinessService::class)->create(['name' => $slug, 'slug' => $slug]);
        Product::query()->create([
            'business_id' => $business->id,
            'sku' => strtoupper($slug),
            'name' => $productName,
            'description' => $productName,
            'is_active' => true,
        ]);

        return $business;
    }

    private function fakeGemini(?callable $override = null): void
    {
        Http::fake(function (Request $request) use ($override) {
            $data = $request->data();
            $input = $data['input'];
            $response = $override === null ? null : $override($data['model'], end($input)['content'][0]['text']);

            return $response ?? Http::response([
                'status' => 'completed',
                'model' => $data['model'],
                'usage' => [
                    'total_input_tokens' => 100,
                    'total_output_tokens' => 10,
                    'total_tokens' => 110,
                    'input_tokens_by_modality' => [['modality' => 'text', 'tokens' => 100]],
                ],
                'steps' => [['type' => 'model_output', 'content' => [[
                    'type' => 'text',
                    'text' => AiProviderTestResponses::isOrderExtractionPrompt($data['system_instruction'])
                        ? AiProviderTestResponses::notReadyExtraction()->text
                        : 'Answer from '.$data['model'],
                ]]]],
            ]);
        });
    }

    /**
     * @return array<string, int>
     */
    private function rowCounts(): array
    {
        $counts = [];
        foreach (Schema::getTableListing(schemaQualified: false) as $table) {
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }
}
