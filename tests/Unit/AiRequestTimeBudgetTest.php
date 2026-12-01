<?php

namespace Tests\Unit;

use App\Domain\AI\Support\AiRequestTimeBudget;
use Tests\TestCase;

class AiRequestTimeBudgetTest extends TestCase
{
    public function test_cap_timeout_never_exceeds_configured_value_when_unlimited(): void
    {
        $previous = ini_get('max_execution_time');
        ini_set('max_execution_time', '0');

        try {
            $this->assertSame(20, AiRequestTimeBudget::capTimeoutSeconds(20, bufferSeconds: 2));
            $this->assertTrue(AiRequestTimeBudget::hasTimeForSeconds(8, bufferSeconds: 2));
        } finally {
            ini_set('max_execution_time', (string) $previous);
        }
    }

    public function test_cap_timeout_leaves_buffer_under_php_limit(): void
    {
        $previous = ini_get('max_execution_time');
        ini_set('max_execution_time', '30');
        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true);

        try {
            $capped = AiRequestTimeBudget::capTimeoutSeconds(30, bufferSeconds: 2);
            $this->assertLessThanOrEqual(28, $capped);
            $this->assertGreaterThanOrEqual(1, $capped);
        } finally {
            ini_set('max_execution_time', (string) $previous);
        }
    }

    public function test_has_time_for_seconds_is_false_near_php_limit(): void
    {
        $previous = ini_get('max_execution_time');
        ini_set('max_execution_time', '30');
        $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 25;

        try {
            $this->assertFalse(AiRequestTimeBudget::hasTimeForSeconds(8, bufferSeconds: 2));
            $this->assertTrue(AiRequestTimeBudget::hasTimeForSeconds(1, bufferSeconds: 1));
        } finally {
            ini_set('max_execution_time', (string) $previous);
        }
    }
}
