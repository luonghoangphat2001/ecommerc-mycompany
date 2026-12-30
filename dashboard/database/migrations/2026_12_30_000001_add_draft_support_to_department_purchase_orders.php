<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('department_purchase_orders', function (Blueprint $table) {
            $table->enum('status', ['draft', 'shipping', 'partial', 'completed', 'defective_return'])
                ->default('shipping')
                ->change();
        });

        Schema::table('department_purchase_orders', function (Blueprint $table) {
            // Set only on drafts created by an agent. The unique index is what stops a
            // repeated request from creating a second draft.
            $table->string('idempotency_key', 191)->nullable()->unique();
            $table->char('request_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        // The old status list has no value for a draft, and a draft was never ordered.
        DB::table('department_purchase_orders')->where('status', 'draft')->delete();

        Schema::table('department_purchase_orders', function (Blueprint $table) {
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn(['idempotency_key', 'request_hash']);
        });

        Schema::table('department_purchase_orders', function (Blueprint $table) {
            $table->enum('status', ['shipping', 'partial', 'completed', 'defective_return'])
                ->default('shipping')
                ->change();
        });
    }
};
