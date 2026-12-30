<?php

namespace Tests\Support;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\ChatbotStatus;
use App\Domain\Chatbot\Models\ChatbotSetting;

/**
 * Puts a test tenant in the activated state that automatic messages require.
 * The knowledge approval gate has its own tests and is bypassed here.
 */
trait ActivatesChatbot
{
    private function activateChatbot(Business $business): void
    {
        ChatbotSetting::query()->updateOrCreate(
            ['business_id' => $business->id],
            ['status' => ChatbotStatus::Active],
        );
    }
}
