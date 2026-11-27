<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SchemaFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_core_tables_exist_after_migrations(): void
    {
        $this->assertTrue(Schema::hasTable('products'));
        $this->assertTrue(Schema::hasTable('product_variants'));
        $this->assertTrue(Schema::hasTable('conversations'));
        $this->assertTrue(Schema::hasTable('messages'));
        $this->assertTrue(Schema::hasTable('orders'));
        $this->assertTrue(Schema::hasTable('order_items'));
        $this->assertTrue(Schema::hasColumn('orders', 'business_id'));
        $this->assertTrue(Schema::hasColumn('orders', 'idempotency_key'));
        $this->assertTrue(Schema::hasColumn('order_items', 'sku'));
        $this->assertTrue(Schema::hasTable('businesses'));
        $this->assertTrue(Schema::hasTable('business_memberships'));
        $this->assertTrue(Schema::hasColumn('users', 'is_platform_admin'));
        $this->assertTrue(Schema::hasColumn('conversations', 'business_id'));
        $this->assertTrue(Schema::hasColumn('products', 'business_id'));
        $this->assertTrue(Schema::hasTable('categories'));
        $this->assertTrue(Schema::hasColumn('products', 'category_id'));
        $this->assertTrue(Schema::hasColumn('product_variants', 'cost_price'));
        $this->assertTrue(Schema::hasTable('stock_movements'));
        $this->assertTrue(Schema::hasColumn('stock_movements', 'quantity_delta'));
        $this->assertTrue(Schema::hasColumn('stock_movements', 'resulting_quantity'));
        $this->assertTrue(Schema::hasColumn('stock_movements', 'idempotency_key'));
        $this->assertTrue(Schema::hasTable('customers'));
        $this->assertTrue(Schema::hasColumn('customers', 'business_id'));
        $this->assertTrue(Schema::hasColumn('customers', 'name'));
        $this->assertTrue(Schema::hasColumn('customers', 'phone'));
        $this->assertTrue(Schema::hasColumn('customers', 'is_active'));
    }
}
