<?php

namespace App\Domain\AI\Enums;

/**
 * Distinguishes provider-reported token counts from unavailable values.
 * Never fabricate estimates into this structure as if they were measured.
 */
enum AiTokenUsageSource: string
{
    case ProviderReported = 'provider_reported';
    case Unavailable = 'unavailable';
}
