<?php

namespace App\Domain\AI\Enums;

/**
 * Normalized AI request outcomes for telemetry and diagnostics.
 *
 * Distinct from tenant billing (successful_ai_reply). Failures are never billable.
 */
enum AiRequestOutcome: string
{
    case Success = 'success';
    case Timeout = 'timeout';
    case RateLimited = 'rate_limited';
    case ProviderError = 'provider_error';
    case InvalidResponse = 'invalid_response';
    case Authentication = 'authentication';
    case Configuration = 'configuration';
    case ConnectionError = 'connection_error';
    case Unknown = 'unknown';
}
