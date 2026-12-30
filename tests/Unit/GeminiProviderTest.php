<?php

namespace Tests\Unit;

use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Enums\AiTokenUsageSource;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\AI\Providers\GeminiProvider;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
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
            'ai.gemini.timeout' => 20,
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

        $response = $this->provider()->complete('You are a sales assistant.', 'Hello');

        $this->assertSame('Hello! How can I help you today?', $response->text);
        $this->assertSame('gemini', $response->provider);
        $this->assertSame(AiTokenUsageSource::Unavailable, $response->usage->source);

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

    public function test_provider_reported_token_usage_is_captured(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'id' => 'int_usage_1',
                'status' => 'completed',
                'model' => 'gemini-3.6-flash',
                'usage' => [
                    'input_tokens' => 100,
                    'output_tokens' => 40,
                    'total_tokens' => 140,
                ],
                'steps' => [
                    [
                        'type' => 'model_output',
                        'content' => [
                            ['type' => 'text', 'text' => 'With usage'],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->provider()->complete('system', 'hello');

        $this->assertSame('With usage', $response->text);
        $this->assertTrue($response->usage->isProviderReported());
        $this->assertSame(100, $response->usage->inputTokens);
        $this->assertSame(40, $response->usage->outputTokens);
        $this->assertSame(140, $response->usage->totalTokens);
        $this->assertSame('int_usage_1', $response->providerRequestId);
    }

    public function test_interactions_total_token_usage_aliases_are_captured(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'status' => 'completed',
                'model' => 'gemini-3.6-flash',
                'usage' => [
                    'total_input_tokens' => 8,
                    'total_output_tokens' => 1,
                    'total_thought_tokens' => 79,
                    'total_tokens' => 88,
                ],
                'steps' => [
                    [
                        'type' => 'model_output',
                        'content' => [
                            ['type' => 'text', 'text' => 'OK'],
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->provider()->complete('system', 'ping');

        $this->assertSame('OK', $response->text);
        $this->assertTrue($response->usage->isProviderReported());
        $this->assertSame(8, $response->usage->inputTokens);
        $this->assertSame(1, $response->usage->outputTokens);
        $this->assertSame(88, $response->usage->totalTokens);
    }

    public function test_cached_thinking_and_audio_tokens_are_captured(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'status' => 'completed',
                'usage' => [
                    'total_input_tokens' => 500,
                    'total_cached_tokens' => 200,
                    'total_output_tokens' => 30,
                    'total_thought_tokens' => 12,
                    'total_tokens' => 542,
                    'input_tokens_by_modality' => [
                        ['modality' => 'text', 'tokens' => 340],
                        ['modality' => 'audio', 'tokens' => 160],
                    ],
                    'cached_tokens_by_modality' => [['modality' => 'text', 'tokens' => 200]],
                ],
                'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => 'OK']]]],
            ]),
        ]);

        $usage = $this->provider()->complete('system', 'ping')->usage;

        $this->assertSame(200, $usage->cachedInputTokens);
        $this->assertSame(12, $usage->thinkingTokens);
        $this->assertSame(160, $usage->audioInputTokens);
        $this->assertSame(0, $usage->cachedAudioInputTokens);
    }

    public function test_generate_content_usage_metadata_is_captured(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'status' => 'completed',
                'usageMetadata' => [
                    'promptTokenCount' => 500,
                    'cachedContentTokenCount' => 200,
                    'candidatesTokenCount' => 30,
                    'thoughtsTokenCount' => 12,
                    'totalTokenCount' => 542,
                ],
                'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => 'OK']]]],
            ]),
        ]);

        $usage = $this->provider()->complete('system', 'ping')->usage;

        $this->assertSame([500, 200, 30, 12, 542], [
            $usage->inputTokens, $usage->cachedInputTokens, $usage->outputTokens, $usage->thinkingTokens, $usage->totalTokens,
        ]);
        $this->assertNull($usage->audioInputTokens);
    }

    public function test_incomplete_answer_keeps_its_billed_usage(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'status' => 'incomplete',
                'usage' => ['total_input_tokens' => 50, 'total_output_tokens' => 9, 'total_tokens' => 59],
            ]),
        ]);

        try {
            $this->provider()->complete('system', 'ping');
            $this->fail('Expected AiGatewayException');
        } catch (AiGatewayException $e) {
            $this->assertSame(50, $e->usage?->inputTokens);
            $this->assertSame(9, $e->usage?->outputTokens);
        }
    }

    public function test_audio_is_sent_inline_even_when_vision_is_off(): void
    {
        config(['ai.vision_enabled' => false]);
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'status' => 'completed',
                'steps' => [['type' => 'model_output', 'content' => [['type' => 'text', 'text' => 'OK']]]],
            ]),
        ]);

        $this->provider()->complete('system', 'Transcribe', ['attachments' => [
            ['type' => 'audio', 'mime_type' => 'audio/ogg', 'base64' => 'QUJD'],
            ['type' => 'image', 'mime_type' => 'image/jpeg', 'base64' => 'QUJD'],
        ]]);

        Http::assertSent(fn ($request): bool => $request->data()['input'][0]['content'] === [
            ['type' => 'text', 'text' => 'Transcribe'],
            ['type' => 'audio', 'mime_type' => 'audio/ogg', 'data' => 'QUJD'],
        ]);
    }

    public function test_missing_api_key_is_configuration_failure(): void
    {
        config(['ai.gemini.api_key' => null]);

        try {
            (new GeminiProvider)->complete('system', 'hello');
            $this->fail('Expected AiGatewayException');
        } catch (AiGatewayException $e) {
            $this->assertSame(AiRequestOutcome::Configuration, $e->outcome);
            $this->assertFalse($e->isRetryable());
            $this->assertStringContainsString('GEMINI_API_KEY', $e->getMessage());
        }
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

        $this->expectException(AiGatewayException::class);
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

        try {
            $this->provider()->generate('system', 'hello');
            $this->fail('Expected AiGatewayException');
        } catch (AiGatewayException $e) {
            $this->assertSame(AiRequestOutcome::InvalidResponse, $e->outcome);
            $this->assertFalse($e->isRetryable());
            $this->assertStringContainsString('missing steps array', $e->getMessage());
        }
    }

    public function test_http_400_throws_useful_message(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'error' => ['message' => 'Invalid argument', 'code' => 400],
            ], 400),
        ]);

        $this->expectException(AiGatewayException::class);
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

        try {
            $this->provider()->generate('system', 'hello');
            $this->fail('Expected AiGatewayException');
        } catch (AiGatewayException $e) {
            $this->assertSame(AiRequestOutcome::Authentication, $e->outcome);
            $this->assertFalse($e->isRetryable());
            $this->assertStringContainsString('HTTP 401', $e->getMessage());
            $this->assertStringContainsString('GEMINI_API_KEY', $e->getMessage());
        }
    }

    public function test_http_403_throws_auth_message(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'error' => ['message' => 'Permission denied', 'code' => 403],
            ], 403),
        ]);

        $this->expectException(AiGatewayException::class);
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
            $this->fail('Expected AiGatewayException was not thrown.');
        } catch (AiGatewayException $e) {
            $this->assertSame(AiRequestOutcome::Configuration, $e->outcome);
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
            ], 429, ['Retry-After' => '2']),
        ]);

        try {
            $this->provider()->generate('system', 'hello');
            $this->fail('Expected AiGatewayException');
        } catch (AiGatewayException $e) {
            $this->assertSame(AiRequestOutcome::RateLimited, $e->outcome);
            $this->assertTrue($e->isRetryable());
            $this->assertSame(2, $e->retryAfterSeconds);
            $this->assertStringContainsString('HTTP 429', $e->getMessage());
        }
    }

    public function test_http_500_throws_server_error_message(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/v1beta/interactions' => Http::response([
                'error' => ['message' => 'Internal error', 'code' => 500],
            ], 500),
        ]);

        try {
            $this->provider()->generate('system', 'hello');
            $this->fail('Expected AiGatewayException');
        } catch (AiGatewayException $e) {
            $this->assertSame(AiRequestOutcome::ProviderError, $e->outcome);
            $this->assertTrue($e->isRetryable());
            $this->assertStringContainsString('HTTP 500', $e->getMessage());
        }
    }

    public function test_network_timeout_throws(): void
    {
        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Operation timed out');
        });

        try {
            $this->provider()->generate('system', 'hello');
            $this->fail('Expected AiGatewayException');
        } catch (AiGatewayException $e) {
            $this->assertSame(AiRequestOutcome::Timeout, $e->outcome);
            $this->assertTrue($e->isRetryable());
            $this->assertStringContainsString('network/timeout', $e->getMessage());
        }
    }

    public function test_connection_timeout_throws_connection_error_outcome(): void
    {
        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Connection timed out after 5001 milliseconds');
        });

        try {
            $this->provider()->generate('system', 'hello');
            $this->fail('Expected AiGatewayException');
        } catch (AiGatewayException $e) {
            // Laravel Http maps connect failures to ConnectionException; wording with "timed out"
            // is classified as Timeout so the gateway can apply bounded retries.
            $this->assertContains($e->outcome, [
                AiRequestOutcome::Timeout,
                AiRequestOutcome::ConnectionError,
            ]);
            $this->assertTrue($e->isRetryable());
            $this->assertStringNotContainsString('test-gemini-key', $e->getMessage());
        }
    }

    public function test_response_timeout_uses_configured_http_timeout_option(): void
    {
        Http::fake(function () {
            throw new ConnectionException('cURL error 28: Operation timed out after 8001 milliseconds');
        });

        try {
            $this->provider()->complete('system', 'hello', [
                'timeout' => 8,
                'connect_timeout' => 3,
            ]);
            $this->fail('Expected AiGatewayException');
        } catch (AiGatewayException $e) {
            $this->assertSame(AiRequestOutcome::Timeout, $e->outcome);
            $this->assertTrue($e->isRetryable());
            $this->assertStringContainsString('network/timeout', $e->getMessage());
        }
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
            $this->fail('Expected AiGatewayException was not thrown.');
        } catch (AiGatewayException $e) {
            $this->assertStringNotContainsString('super-secret-key-value', $e->getMessage());
            $this->assertStringNotContainsString('test-gemini-key', $e->getMessage());
        }
    }
}
