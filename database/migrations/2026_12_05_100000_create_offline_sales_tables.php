<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('trx_offline_sales', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained('users');
            $table->dateTime('sale_date');
            $table->string('customer_name')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('trx_offline_sale_details', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('offline_sale_id')->constrained('trx_offline_sales')->cascadeOnDelete();
            $table->string('type', 10); // DOZEN | PIECE
            $table->foreignUuid('rack_id')->nullable()->constrained('mdx_racks')->nullOnDelete();
            $table->foreignUuid('product_id')->nullable()->constrained('mdx_products')->nullOnDelete();
            $table->string('barcode')->nullable()->index(); // null for a dozen entered by quantity
            $table->string('series')->nullable();
            $table->foreignUuid('model_id')->nullable()->constrained('mdx_models')->nullOnDelete();
            $table->foreignUuid('color_id')->nullable()->constrained('mdx_colors')->nullOnDelete();
            $table->foreignUuid('size_id')->nullable()->constrained('mdx_sizes')->nullOnDelete();
            $table->unsignedInteger('qty_pieces'); // pieces taken out of stock by this line
            $table->decimal('sell_price', 15, 2)->nullable(); // price of the whole line
            $table->timestamps();
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trx_offline_sale_details');
        Schema::dropIfExists('trx_offline_sales');
    }
};
