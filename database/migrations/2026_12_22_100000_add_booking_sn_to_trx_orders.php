<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Shopee booking number (advance fulfilment, "Pengiriman Kilat"). While a booking
     * has no order yet, order_sn holds the same value.
     */
    public function up(): void
    {
        Schema::table('trx_orders', function (Blueprint $table) {
            $table->string('booking_sn', 40)->nullable()->unique();
        });
    }

    public function down(): void
    {
        Schema::table('trx_orders', function (Blueprint $table) {
            $table->dropUnique(['booking_sn']);
            $table->dropColumn('booking_sn');
        });
    }
};
