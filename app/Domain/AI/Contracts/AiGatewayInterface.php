<?php

namespace App\Domain\AI\Contracts;

use App\Domain\AI\Data\AiGatewayRequest;
use App\Domain\AI\Data\AiGatewayResult;
use App\Domain\AI\Exceptions\AiGatewayException;

/**
 * Shared AI gateway: timeouts, bounded retries, normalized results/errors.
 */
interface AiGatewayInterface
{
    /**
     * Execute a text completion with reliability policy applied.
     *
     * @throws AiGatewayException on non-success (never returns an empty success)
     */
    public function generate(AiGatewayRequest $request): AiGatewayResult;
}
