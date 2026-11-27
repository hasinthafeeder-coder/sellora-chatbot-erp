<?php

namespace Tests\Unit\Support;

use App\Support\Ui\MoneyFormatter;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MoneyFormatterTest extends TestCase
{
    #[DataProvider('exactDecimalCases')]
    public function test_formats_decimal_strings_exactly(string $amount, string $expected): void
    {
        $this->assertSame($expected, MoneyFormatter::format($amount, 'LKR'));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function exactDecimalCases(): array
    {
        return [
            'trailing zero preserved' => ['12.10', 'LKR 12.10'],
            'pad short fraction' => ['12.1', 'LKR 12.10'],
            'integer zero' => ['0', 'LKR 0.00'],
            'zero with decimals' => ['0.00', 'LKR 0.00'],
            'negative amount' => ['-5.50', 'LKR -5.50'],
            'large grouped' => ['1234567.89', 'LKR 1,234,567.89'],
            'decimal scale twelve two' => ['9999999999.99', 'LKR 9,999,999,999.99'],
        ];
    }

    public function test_null_and_empty_follow_prefix_only_contract(): void
    {
        $this->assertSame('LKR', MoneyFormatter::format(null, 'LKR'));
        $this->assertSame('LKR', MoneyFormatter::format('', 'LKR'));
        $this->assertSame('Rs', MoneyFormatter::format(null, 'LKR', 'Rs'));
    }

    public function test_malformed_amounts_are_rendered_raw_with_prefix(): void
    {
        $this->assertSame('LKR not-a-number', MoneyFormatter::format('not-a-number', 'LKR'));
        $this->assertSame('LKR 12.10.5', MoneyFormatter::format('12.10.5', 'LKR'));
    }

    public function test_integers_are_formatted_without_float_cast(): void
    {
        $this->assertSame('LKR 42.00', MoneyFormatter::format(42, 'LKR'));
    }

    public function test_symbol_overrides_code_prefix(): void
    {
        $this->assertSame('Rs 10.00', MoneyFormatter::format('10.00', 'LKR', 'Rs'));
    }

    public function test_to_decimal_string_rejects_malformed_input(): void
    {
        $this->assertNull(MoneyFormatter::toDecimalString('abc'));
        $this->assertNull(MoneyFormatter::toDecimalString('12.10.5'));
        $this->assertSame('12.10', MoneyFormatter::toDecimalString('12.10'));
    }

    public function test_blade_money_component_does_not_float_cast_exact_decimals(): void
    {
        $html = Blade::render(
            '<x-ui.money :amount="$amount" code="LKR" size="sm" />',
            ['amount' => '12.10'],
        );

        $this->assertStringContainsString('LKR 12.10', $html);
        $this->assertStringContainsString('font-financial', $html);
        $this->assertStringNotContainsString('(float)', $html);
    }

    public function test_blade_money_component_groups_large_values(): void
    {
        $html = Blade::render(
            '<x-ui.money :amount="$amount" code="LKR" />',
            ['amount' => '1000000.00'],
        );

        $this->assertStringContainsString('LKR 1,000,000.00', $html);
    }
}
