<?php

/*
|--------------------------------------------------------------------------
| AI model prices
|--------------------------------------------------------------------------
|
| USD per 1,000,000 tokens, paid tier, standard processing.
| Source: https://ai.google.dev/gemini-api/docs/pricing (checked 2026-12-30).
|
| Used for ai_request_events.cost_usd and sellora:ai-benchmark. Tenant credit
| billing charges from ai_model_rate_cards, which `sellora:sync-ai-prices` fills
| from this file. Run that command after every change here.
|
| Prices are strings so they are never handled as floats. `output` also covers
| thinking tokens. When a price changes, bump `version` and either edit the row
| or add a dated entry under `changes` (applies from 00:00 UTC on that date).
| A model that is not listed is logged with an unknown (null) cost, never 0.
|
*/

return [

    'version' => env('AI_PRICING_VERSION', '2026-12-30'),

    // Credits held before each AI call are based on these token counts. The real usage
    // is charged afterwards, also when it is higher.
    'reservation' => [
        'input_tokens' => 12000,
        'output_tokens' => 2048,
    ],

    'models' => [
        'gemini-2.5-flash-lite' => [
            'input' => '0.10',
            'audio_input' => '0.30',
            'cached_input' => '0.01',
            'cached_audio_input' => '0.03',
            'output' => '0.40',
        ],
        'gemini-3.1-flash-lite' => [
            'input' => '0.25',
            'audio_input' => '0.50',
            'cached_input' => '0.025',
            'cached_audio_input' => '0.05',
            'output' => '1.50',
        ],
        'gemini-3.5-flash-lite' => [
            'input' => '0.30',
            'audio_input' => '0.30',
            'cached_input' => '0.03',
            'cached_audio_input' => '0.03',
            'output' => '2.50',
        ],
        'gemini-3.6-flash' => [
            'input' => '0.75',
            'audio_input' => '0.75',
            'cached_input' => '0.075',
            'cached_audio_input' => '0.075',
            'output' => '3.75',
            'changes' => [
                '2027-01-01' => [
                    'input' => '1.50',
                    'audio_input' => '1.50',
                    'cached_input' => '0.15',
                    'cached_audio_input' => '0.15',
                    'output' => '7.50',
                ],
            ],
        ],
    ],

];
