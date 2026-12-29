<?php

namespace Tests\Feature\Reports;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Reports\Services\BusinessReportService;
use App\Domain\Reports\Support\BusinessDateRange;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use App\Support\CsvCellSanitizer;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * Phase 0A fixes E (business-timezone report boundaries) and I (CSV formula injection).
 */
class ReportTimezoneAndCsvSafetyTest extends TestCase
{
    use RefreshDatabase;

    public function test_date_range_converts_colombo_calendar_days_to_utc_instants(): void
    {
        $business = $this->makeBusiness();

        $range = BusinessDateRange::resolve($business, ['from' => '2026-12-01', 'to' => '2026-12-01']);

        $this->assertSame('Asia/Colombo', $range['timezone']);
        $this->assertSame('2026-12-01', $range['from_date']);
        $this->assertSame('2026-12-01', $range['to_date']);
        $this->assertSame('2026-11-30 18:30:00', $range['starts_at']->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', $range['starts_at']->timezoneName);
        $this->assertSame('2026-12-01 18:29:59', $range['ends_at']->format('Y-m-d H:i:s'));
    }

    public function test_default_range_uses_business_local_month_and_today(): void
    {
        $business = $this->makeBusiness();
        // 2026-12-31 20:00 UTC is already 2027-01-01 01:30 in Colombo.
        $now = CarbonImmutable::parse('2026-12-31 20:00:00', 'UTC');

        $range = BusinessDateRange::resolve($business, [], $now);

        $this->assertSame('2027-01-01', $range['from_date']);
        $this->assertSame('2027-01-01', $range['to_date']);
        $this->assertSame('2026-12-31 18:30:00', $range['starts_at']->format('Y-m-d H:i:s'));
    }

    public function test_invalid_or_inverted_dates_are_rejected(): void
    {
        $business = $this->makeBusiness();

        foreach ([['from' => '2026-02-30'], ['from' => '12/01/2026'], ['to' => '2026-13-01'], ['from' => '2026-12-05', 'to' => '2026-12-01']] as $filters) {
            try {
                BusinessDateRange::resolve($business, $filters);
                $this->fail('Expected rejection for '.json_encode($filters));
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        [$user, $shop] = $this->memberWithVariant();
        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $shop->id])
            ->get(route('reports.sales-csv', ['from' => '2026-02-30']))
            ->assertStatus(422);
    }

    public function test_report_totals_and_csv_respect_local_day_boundaries(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant();

        // 00:30 Colombo on 1 Dec (still 30 Nov in UTC) → belongs to 1 Dec.
        $early = $this->confirmedOrder($business, $variant, $user, 'tz-early', 'Early Customer');
        $this->setConfirmedAt($early, '2026-11-30 19:00:00');

        // 00:15 Colombo on 2 Dec (still 1 Dec in UTC) → belongs to 2 Dec.
        $late = $this->confirmedOrder($business, $variant, $user, 'tz-late', 'Late Customer');
        $this->setConfirmedAt($late, '2026-12-01 18:45:00');

        $reports = app(BusinessReportService::class);
        $day1 = $reports->overview($business, ['from' => '2026-12-01', 'to' => '2026-12-01']);
        $day2 = $reports->overview($business, ['from' => '2026-12-02', 'to' => '2026-12-02']);

        $this->assertSame(1, $day1['sales']['confirmed_order_count']);
        $this->assertSame(1, $day2['sales']['confirmed_order_count']);

        $range = $reports->resolveRange($business, ['from' => '2026-12-01', 'to' => '2026-12-01']);
        $ids = array_column($reports->salesCsvRows($business, $range['starts_at'], $range['ends_at']), 'order_id');
        $this->assertSame([(int) $early->id], $ids);

        $csv = $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('reports.sales-csv', ['from' => '2026-12-01', 'to' => '2026-12-01']))
            ->assertOk()
            ->streamedContent();
        $this->assertStringContainsString('Early Customer', $csv);
        $this->assertStringNotContainsString('Late Customer', $csv);
    }

    public function test_csv_export_neutralises_formula_cells(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant();
        $this->confirmedOrder($business, $variant, $user, 'csv-evil', '=HYPERLINK("http://evil.test","click")');

        $csv = $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('reports.sales-csv'))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString("'=HYPERLINK", $csv);
        $this->assertDoesNotMatchRegularExpression('/(^|,)"?=HYPERLINK/m', $csv);
    }

    public function test_csv_sanitizer_cases(): void
    {
        $dangerous = [
            '=1+1' => "'=1+1",
            '+SUM(A1:A2)' => "'+SUM(A1:A2)",
            '-2+3+cmd|x' => "'-2+3+cmd|x",
            '@SUM(A1)' => "'@SUM(A1)",
            '  =cmd' => "'  =cmd",
            "\t=1" => "'\t=1",
            "\r=1" => "'\r=1",
            '＝1+1' => "'＝1+1",
        ];
        foreach ($dangerous as $in => $out) {
            $this->assertSame($out, CsvCellSanitizer::sanitize($in), 'Input: '.json_encode($in));
        }

        $safe = ['Nimal Perera', '+94 77 123 4567', '-12.50', '1500.00', '2026-12-01T10:00:00+05:30', 'LKR', 'a=b', ''];
        foreach ($safe as $value) {
            $this->assertSame($value, CsvCellSanitizer::sanitize($value), 'Input: '.json_encode($value));
        }

        $this->assertSame('', CsvCellSanitizer::sanitize(null));
        $this->assertSame('1', CsvCellSanitizer::sanitize(true));
        $this->assertSame('42', CsvCellSanitizer::sanitize(42));
        $this->assertSame(['7', "'=x", 'ok'], CsvCellSanitizer::row(['a' => 7, 'b' => '=x', 'c' => 'ok']));
    }

    private function confirmedOrder(Business $business, ProductVariant $variant, User $user, string $key, string $customer): Order
    {
        $order = app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 1]],
            'customer_name' => $customer,
            'delivery_fee_amount' => '0.00',
            'user' => $user,
            'idempotency_key' => $key,
        ]);

        return app(OrderService::class)->confirm($business, $order, $user);
    }

    private function setConfirmedAt(Order $order, string $utc): void
    {
        DB::table('orders')->where('id', $order->id)->update(['confirmed_at' => $utc]);
    }

    private function makeBusiness(): Business
    {
        return app(BusinessService::class)->create(['name' => 'TZ Shop', 'slug' => 'tz-shop-'.uniqid()]);
    }

    /**
     * @return array{0: User, 1: Business, 2: ProductVariant}
     */
    private function memberWithVariant(): array
    {
        $user = User::factory()->create(['is_platform_admin' => false]);
        $business = $this->makeBusiness();
        BusinessMembership::query()->create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'member',
            'is_active' => true,
        ]);

        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'TZ-P-'.$business->id,
            'name' => 'TZ Product',
            'is_active' => true,
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'TZ-V-'.$business->id,
            'name' => 'Default',
            'price' => '100.00',
            'stock_quantity' => 0,
            'is_available' => true,
        ]);
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 20,
            'idempotency_key' => 'tz-open-'.$business->id,
        ]);

        return [$user, $business, $variant];
    }
}
