<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shop_orders', function (Blueprint $table) {
            if (! Schema::hasColumn('shop_orders', 'discount_total')) {
                $table->bigInteger('discount_total')->default(0)->after('subtotal');
            }
            if (! Schema::hasColumn('shop_orders', 'loyalty_discount_total')) {
                $table->bigInteger('loyalty_discount_total')->default(0)->after('discount_total');
            }
            if (! Schema::hasColumn('shop_orders', 'shipping_total')) {
                $table->bigInteger('shipping_total')->default(0)->after('loyalty_discount_total');
            }
            if (! Schema::hasColumn('shop_orders', 'manual_tax_amount')) {
                $table->bigInteger('manual_tax_amount')->nullable()->after('tax_amount');
            }
            if (! Schema::hasColumn('shop_orders', 'redeemed_points')) {
                $table->unsignedInteger('redeemed_points')->default(0)->after('manual_tax_amount');
            }
            if (! Schema::hasColumn('shop_orders', 'earned_points')) {
                $table->unsignedInteger('earned_points')->default(0)->after('redeemed_points');
            }
            if (! Schema::hasColumn('shop_orders', 'internal_note')) {
                $table->text('internal_note')->nullable()->after('earned_points');
            }
            if (! Schema::hasColumn('shop_orders', 'customer_notes')) {
                $table->text('customer_notes')->nullable()->after('internal_note');
            }
            if (! Schema::hasColumn('shop_orders', 'cancellation_reason')) {
                $table->text('cancellation_reason')->nullable()->after('customer_notes');
            }
            if (! Schema::hasColumn('shop_orders', 'cancelled_at')) {
                $table->timestamp('cancelled_at')->nullable()->after('cancellation_reason');
            }
        });

        Schema::table('shop_order_items', function (Blueprint $table) {
            if (! Schema::hasColumn('shop_order_items', 'sku')) {
                $table->string('sku')->nullable()->after('name');
            }
            if (! Schema::hasColumn('shop_order_items', 'variant_attributes')) {
                $table->json('variant_attributes')->nullable()->after('sku');
            }
        });

        Schema::table('shop_order_addresses', function (Blueprint $table) {
            if (Schema::hasColumn('shop_order_addresses', 'addressable_type')) {
                $table->string('addressable_type')->nullable()->change();
            }
            if (Schema::hasColumn('shop_order_addresses', 'addressable_id')) {
                $table->unsignedBigInteger('addressable_id')->nullable()->change();
            }
        });
    }

    public function down(): void
    {
        // Non-destructive sync migration; columns are part of the canonical schema.
    }
};
