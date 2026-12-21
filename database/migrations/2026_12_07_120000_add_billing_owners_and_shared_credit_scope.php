<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Centralized billing ownership for multi-business reseller accounts.
 *
 * Additive / backward-compatible:
 * - Creates billing_owners and links businesses.
 * - Adds nullable billing_owner_id on billing tables (keeps business_id for attribution).
 * - Backfills owner from earliest active membership user per business.
 * - Does not cancel, merge, or duplicate Stripe subscriptions.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_owners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('owner_user_id')->constrained('users')->cascadeOnDelete();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique('owner_user_id', 'billing_owners_owner_user_unique');
        });

        Schema::table('businesses', function (Blueprint $table) {
            $table->foreignId('billing_owner_id')
                ->nullable()
                ->after('is_active')
                ->constrained('billing_owners')
                ->nullOnDelete();
            $table->index('billing_owner_id');
        });

        $billingTables = [
            'billing_subscriptions',
            'billing_credit_allocations',
            'billing_credit_reservations',
            'billing_credit_ledger_entries',
            'billing_payment_purchases',
            'billing_stripe_customers',
            'billing_reporting_daily_summaries',
            'billing_low_credit_notifications',
            'ai_provider_usage_attempts',
        ];

        foreach ($billingTables as $tableName) {
            if (! Schema::hasTable($tableName)) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                if (! Schema::hasColumn($tableName, 'billing_owner_id')) {
                    $table->foreignId('billing_owner_id')
                        ->nullable()
                        ->after('business_id')
                        ->constrained('billing_owners')
                        ->nullOnDelete();
                    $table->index('billing_owner_id');
                }
            });
        }

        if (Schema::hasTable('ai_provider_usage_attempts')
            && ! Schema::hasColumn('ai_provider_usage_attempts', 'platform_connection_id')
        ) {
            Schema::table('ai_provider_usage_attempts', function (Blueprint $table) {
                $table->foreignId('platform_connection_id')
                    ->nullable()
                    ->after('business_id')
                    ->constrained('platform_connections')
                    ->nullOnDelete();
                $table->index(['business_id', 'platform_connection_id'], 'ai_usage_business_connection_idx');
            });
        }

        $this->backfillBillingOwners();
    }

    public function down(): void
    {
        if (Schema::hasTable('ai_provider_usage_attempts')
            && Schema::hasColumn('ai_provider_usage_attempts', 'platform_connection_id')
        ) {
            Schema::table('ai_provider_usage_attempts', function (Blueprint $table) {
                $table->dropConstrainedForeignId('platform_connection_id');
            });
        }

        $billingTables = [
            'ai_provider_usage_attempts',
            'billing_low_credit_notifications',
            'billing_reporting_daily_summaries',
            'billing_stripe_customers',
            'billing_payment_purchases',
            'billing_credit_ledger_entries',
            'billing_credit_reservations',
            'billing_credit_allocations',
            'billing_subscriptions',
        ];

        foreach ($billingTables as $tableName) {
            if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'billing_owner_id')) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) {
                $table->dropConstrainedForeignId('billing_owner_id');
            });
        }

        if (Schema::hasColumn('businesses', 'billing_owner_id')) {
            Schema::table('businesses', function (Blueprint $table) {
                $table->dropConstrainedForeignId('billing_owner_id');
            });
        }

        Schema::dropIfExists('billing_owners');
    }

    private function backfillBillingOwners(): void
    {
        $businesses = DB::table('businesses')->orderBy('id')->get(['id']);

        foreach ($businesses as $business) {
            $membership = DB::table('business_memberships')
                ->where('business_id', $business->id)
                ->where('is_active', true)
                ->orderBy('id')
                ->first(['user_id']);

            if ($membership === null) {
                $membership = DB::table('business_memberships')
                    ->where('business_id', $business->id)
                    ->orderBy('id')
                    ->first(['user_id']);
            }

            if ($membership === null) {
                continue;
            }

            $ownerUserId = (int) $membership->user_id;
            $ownerId = DB::table('billing_owners')->where('owner_user_id', $ownerUserId)->value('id');

            if ($ownerId === null) {
                $ownerId = DB::table('billing_owners')->insertGetId([
                    'owner_user_id' => $ownerUserId,
                    'metadata' => json_encode(['backfilled' => true]),
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            DB::table('businesses')
                ->where('id', $business->id)
                ->whereNull('billing_owner_id')
                ->update(['billing_owner_id' => $ownerId]);

            $tables = [
                'billing_subscriptions',
                'billing_credit_allocations',
                'billing_credit_reservations',
                'billing_credit_ledger_entries',
                'billing_payment_purchases',
                'billing_stripe_customers',
                'billing_reporting_daily_summaries',
                'billing_low_credit_notifications',
                'ai_provider_usage_attempts',
            ];

            foreach ($tables as $tableName) {
                if (! Schema::hasTable($tableName) || ! Schema::hasColumn($tableName, 'billing_owner_id')) {
                    continue;
                }

                DB::table($tableName)
                    ->where('business_id', $business->id)
                    ->whereNull('billing_owner_id')
                    ->update(['billing_owner_id' => $ownerId]);
            }
        }

        // Prefer a single Stripe customer mapping per owner when duplicates exist:
        // keep the earliest row; leave others for manual review via metadata (do not delete).
        if (Schema::hasTable('billing_stripe_customers') && Schema::hasColumn('billing_stripe_customers', 'billing_owner_id')) {
            $ownerGroups = DB::table('billing_stripe_customers')
                ->whereNotNull('billing_owner_id')
                ->select('billing_owner_id')
                ->groupBy('billing_owner_id')
                ->havingRaw('COUNT(*) > 1')
                ->pluck('billing_owner_id');

            foreach ($ownerGroups as $billingOwnerId) {
                $rows = DB::table('billing_stripe_customers')
                    ->where('billing_owner_id', $billingOwnerId)
                    ->orderBy('id')
                    ->get(['id', 'metadata']);

                foreach ($rows as $index => $row) {
                    if ($index === 0) {
                        continue;
                    }

                    $meta = [];
                    if (is_string($row->metadata) && $row->metadata !== '') {
                        $decoded = json_decode($row->metadata, true);
                        $meta = is_array($decoded) ? $decoded : [];
                    }

                    $meta['superseded_by_owner_primary'] = true;
                    $meta['billing_owner_id'] = $billingOwnerId;

                    DB::table('billing_stripe_customers')
                        ->where('id', $row->id)
                        ->update([
                            'metadata' => json_encode($meta),
                            'updated_at' => now(),
                        ]);
                }
            }
        }
    }
};
