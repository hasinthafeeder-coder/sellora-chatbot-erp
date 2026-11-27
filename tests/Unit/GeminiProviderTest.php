<?php

namespace Tests\Unit;

use App\Domain\AI\Providers\GeminiProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Tests\TestCase;

class GeminiProviderTest extends TestCase
{
    private function provider(): GeminiProvider
    {
        config([
            'ai.gemini.api_key' => 'test-gemini-key',
            'ai.gemini.model' => 'gemini-3.6-flash',
            'ai.gemini.base_url' => 'https://generativelanguage.googleapis.com/v1beta',
            'ai.gemini.temperature' => 0.2,
            'ai.gemini.max_output_tokens' => 2048,
            'ai.gemini.timeout' => 30,
        ]);

        return new GeminiProvider;
    }

    public function test_config_exposes_gemini_3_6_flash_model(): void
    {
        config(['ai.gemini.model' => 'gemini-3.6-flash']);

        $this->assertSame('gemini-3.6-flash', config('ai.gemini.model'));
    }

    public function test_successful_interactions_response_extracts_text(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'id' => 'int_test_1',
                'object' => 'interaction',
                'status' => 'completed',
                'model' => 'gemini-3.6-flash',
                'steps' => [
                    [
                        'type' => 'thought',
                        'content' => [
                            ['type' => 'text', 'text' => 'Internal reasoning — ignore me'],
                        ],
                    ],
                    [
                        'type' => 'model_output',
                        'content' => [
                            ['type' => 'text', 'text' => 'Hello! How can I help you today?'],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $text = $this->provider()->generate('You are a sales assistant.', 'Hello');

        $this->assertSame('Hello! How can I help you today?', $text);

        Http::assertSent(function ($request): bool {
            $data = $request->data();

            return $request->url() === 'https://generativelanguage.googleapis.com/v1beta/interactions'
                && $request->hasHeader('x-goog-api-key', 'test-gemini-key')
                && ($data['model'] ?? null) === 'gemini-3.6-flash'
                && ($data['system_instruction'] ?? null) === 'You are a sales assistant.'
                && ($data['store'] ?? null) === false
                && is_array($data['input'] ?? null)
                && ($data['input'][0]['type'] ?? null) === 'user_input'
                && ($data['input'][0]['content'][0]['text'] ?? null) === 'Hello'
                && ($data['generation_config']['temperature'] ?? null) === 0.2
                && ($data['generation_config']['max_output_tokens'] ?? null) === 2048;
        });
    }

    public function test_multilingual_response_is_returned(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'status' => 'completed',
                'steps' => [
                    [
                        'type' => 'model_output',
                        'content' => [
                            ['type' => 'text', 'text' => 'Ow, Black colour eka thiyenawa. Size eka mokadda?'],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $text = $this->provider()->generate(
            'Sales agent',
            'black colour eka thiyenawada?',
            [
                'history' => [
                    ['role' => 'user', 'text' => 'hi'],
                    ['role' => 'model', 'text' => 'Hello!'],
                ],
            ]
        );

        $this->assertSame('Ow, Black colour eka thiyenawa. Size eka mokadda?', $text);

        Http::assertSent(function ($request): bool {
            $input = $request->data()['input'] ?? [];

            return count($input) === 3
                && ($input[0]['type'] ?? null) === 'user_input'
                && ($input[1]['type'] ?? null) === 'model_output'
                && ($input[2]['type'] ?? null) === 'user_input'
                && ($input[2]['content'][0]['text'] ?? null) === 'black colour eka thiyenawada?';
        });
    }

    public function test_prefers_last_model_output_text_group(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'status' => 'completed',
                'steps' => [
                    [
                        'type' => 'model_output',
                        'content' => [
                            ['type' => 'text', 'text' => 'draft answer'],
                        ],
                    ],
                    [
                        'type' => 'model_output',
                        'content' => [
                            ['type' => 'text', 'text' => 'Final '],
                            ['type' => 'text', 'text' => 'answer'],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $text = $this->provider()->generate('system', 'user');

        $this->assertSame('Final answer', $text);
    }

    public function test_empty_model_output_throws(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'status' => 'completed',
                'steps' => [
                    [
                        'type' => 'model_output',
                        'content' => [
                            ['type' => 'text', 'text' => ''],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('no usable assistant text');

        $this->provider()->generate('system', 'hello');
    }

    public function test_malformed_response_without_steps_throws(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'status' => 'completed',
                'candidates' => [],
            ], 200),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('missing steps array');

        $this->provider()->generate('system', 'hello');
    }

    public function test_http_400_throws_useful_message(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'error' => ['message' => 'Invalid argument', 'code' => 400],
            ], 400),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 400');

        $this->provider()->generate('system', 'hello');
    }

    public function test_http_401_throws_auth_message(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'error' => ['message' => 'API key not valid', 'code' => 401],
            ], 401),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 401');
        $this->expectExceptionMessage('GEMINI_API_KEY');

        $this->provider()->generate('system', 'hello');
    }

    public function test_http_403_throws_auth_message(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'error' => ['message' => 'Permission denied', 'code' => 403],
            ], 403),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 403');

        $this->provider()->generate('system', 'hello');
    }

    public function test_http_404_mentions_model_and_endpoint(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'error' => [
                    'code' => 404,
                    'message' => 'This model models/gemini-2.0-flash is no longer available.',
                    'status' => 'NOT_FOUND',
                ],
            ], 404),
        ]);

        try {
            $this->provider()->generate('system', 'hello');
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('HTTP 404', $e->getMessage());
            $this->assertStringContainsString('gemini-3.6-flash', $e->getMessage());
            $this->assertStringContainsString('/interactions', $e->getMessage());
            $this->assertStringContainsString('unavailable', $e->getMessage());
        }
    }

    public function test_http_429_throws_rate_limit_message(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'error' => ['message' => 'Resource exhausted', 'code' => 429],
            ], 429),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 429');

        $this->provider()->generate('system', 'hello');
    }

    public function test_http_500_throws_server_error_message(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'error' => ['message' => 'Internal error', 'code' => 500],
            ], 500),
        ]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 500');

        $this->provider()->generate('system', 'hello');
    }

    public function test_network_timeout_throws(): void
    {
        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('network/timeout');

        $this->provider()->generate('system', 'hello');
    }

    public function test_does_not_expose_api_key_in_exceptions(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'error' => [
                    'message' => 'Denied for key=super-secret-key-value and header',
                ],
            ], 401),
        ]);

        try {
            $this->provider()->generate('system', 'hello');
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (RuntimeException $e) {
            $this->assertStringNotContainsString('super-secret-key-value', $e->getMessage());
            $this->assertStringNotContainsString('test-gemini-key', $e->getMessage());
        }
    }
}
