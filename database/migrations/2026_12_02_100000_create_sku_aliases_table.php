<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Maps the names marketplace orders use ("WPE ( PANJANG )", "Maron 01") to the
 * master-data values printed in barcodes (model sku, colour/size code).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mdx_sku_aliases', function (Blueprint $table) {
            $table->id();
            $table->string('type', 10);      // sku | color | size
            $table->string('alias_key');     // normalized alias, see SkuAlias::normalize()
            $table->string('alias');         // alias as typed, for display
            $table->string('target');        // master value as it appears in the barcode
            $table->timestamps();

            $table->unique(['type', 'alias_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mdx_sku_aliases');
    }
};
