<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Batas stok menipis per warna (dalam lusin), default 5 dan bisa diubah di
     * Master Warna. Warna utama diberi nilai awal 10 berdasarkan namanya.
     */
    private const MAIN_COLOR_NAMES = [
        'hitam', 'putih', 'navy', 'maroon', 'marun', 'krem', 'cream',
        'coklat', 'cokelat', 'skyblue', 'sky blue', 'abu muda', 'abu-abu muda', 'army',
    ];

    public function up(): void
    {
        Schema::table('mdx_colors', function (Blueprint $table) {
            $table->unsignedInteger('low_stock_dozen')->default(5)->after('name');
        });

        DB::table('mdx_colors')
            ->whereIn(DB::raw('LOWER(name)'), self::MAIN_COLOR_NAMES)
            ->update(['low_stock_dozen' => 10]);
    }

    public function down(): void
    {
        Schema::table('mdx_colors', function (Blueprint $table) {
            $table->dropColumn('low_stock_dozen');
        });
    }
};
