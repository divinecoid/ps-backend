<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Pengantaran Gagal": orders the courier could not deliver, tracked until the
 * seller's appeal to the marketplace is settled. Kept apart from trx_orders so
 * the order sync (which only moves an order forward) never touches the status.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trx_failed_deliveries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('order_id')->unique();
            $table->uuid('marketplace_id')->nullable()->index();
            $table->uuid('online_store_id')->nullable()->index();
            $table->string('order_sn', 64)->index();
            $table->string('awb_code', 100)->nullable()->index();
            $table->string('customer_name')->nullable();
            // Total pieces in the order (sum of item quantities).
            $table->unsignedInteger('item_qty')->default(0);

            // pending | appealed | resolved
            $table->string('status', 20)->default('pending')->index();
            $table->text('note')->nullable();

            // What the marketplace reported: TikTok action_code or Shopee logistics_status.
            $table->string('failure_code', 60)->nullable();
            $table->text('failure_reason')->nullable();
            $table->json('last_event')->nullable();

            $table->timestamp('failed_at')->nullable()->index();
            $table->timestamp('detected_at')->nullable();
            $table->timestamp('appealed_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trx_failed_deliveries');
    }
};
