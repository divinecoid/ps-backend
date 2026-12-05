<?php

namespace Tests\Feature;

use App\Http\Controllers\Transaction\FinanceReportController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflineSaleProfitReportTest extends TestCase
{
    private function table(string $name, array $columns): void
    {
        Schema::create($name, function ($t) use ($columns) {
            $t->uuid('id')->primary();
            foreach ($columns as $c => $type) {
                $t->{$type}($c)->nullable();
            }
            $t->timestamps();
            $t->softDeletes();
        });
    }

    private function insert(string $table, array $values): string
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert(['id' => $id] + $values);

        return $id;
    }

    public function test_offline_lines_appear_in_the_profit_report_with_their_cost(): void
    {
        $this->table('trx_order_items', ['order_id' => 'string', 'product_id' => 'string', 'price' => 'decimal', 'discounted_price' => 'decimal']);
        $this->table('trx_orders', ['marketplace_id' => 'string']);
        $this->table('mdx_products', ['model_id' => 'string', 'color_id' => 'string', 'size_id' => 'string', 'barcode' => 'string']);
        $this->table('mdx_product_costs', ['product_id' => 'string', 'total_hpp' => 'decimal', 'is_estimated' => 'boolean']);
        $this->table('mdx_models', ['name' => 'string']);
        $this->table('mdx_sizes', ['name' => 'string']);
        $this->table('trx_manual_outbounds', ['outbound_date' => 'dateTime']);
        $this->table('trx_manual_outbound_details', ['manual_outbound_id' => 'string', 'product_id' => 'string', 'model_id' => 'string', 'size_id' => 'string', 'sell_price' => 'decimal']);
        $this->table('trx_offline_sales', ['sale_date' => 'dateTime']);
        $this->table('trx_offline_sale_details', ['offline_sale_id' => 'string', 'product_id' => 'string', 'model_id' => 'string', 'color_id' => 'string', 'size_id' => 'string', 'qty_pieces' => 'integer', 'sell_price' => 'decimal', 'type' => 'string']);

        $model = $this->insert('mdx_models', ['name' => 'Long Pants']);
        $size = $this->insert('mdx_sizes', ['name' => 'L']);
        $combo = ['model_id' => $model, 'color_id' => 'c1', 'size_id' => $size];

        // A piece of this item already has a cost (trashed rows count too).
        $known = $this->insert('mdx_products', $combo + ['barcode' => 'x', 'deleted_at' => now()]);
        $this->insert('mdx_product_costs', ['product_id' => $known, 'total_hpp' => 50000, 'is_estimated' => false]);

        $sale = $this->insert('trx_offline_sales', ['sale_date' => now()]);
        // One scanned piece with its own cost, and 2 dozens typed in.
        $piece = $this->insert('mdx_products', $combo + ['barcode' => 'p']);
        $this->insert('mdx_product_costs', ['product_id' => $piece, 'total_hpp' => 60000, 'is_estimated' => false]);
        $this->insert('trx_offline_sale_details', $combo + ['offline_sale_id' => $sale, 'type' => 'PIECE', 'product_id' => $piece, 'qty_pieces' => 1, 'sell_price' => 100000]);
        $this->insert('trx_offline_sale_details', $combo + ['offline_sale_id' => $sale, 'type' => 'DOZEN', 'qty_pieces' => 24, 'sell_price' => 2000000]);

        $response = app(FinanceReportController::class)->profitReport(Request::create('/', 'GET'));
        $rows = collect($response->getData(true)['data']['rows'])->where('channel', 'offline')->values();

        $this->assertCount(2, $rows);
        $this->assertEquals(60000, $rows[0]['hpp']);
        $this->assertFalse($rows[0]['is_estimated']);
        // (50000 + 60000) / 2 = 55000 per piece x 24
        $this->assertEquals(1320000, $rows[1]['hpp']);
        $this->assertTrue($rows[1]['is_estimated']);
        $this->assertEquals(680000, $rows[1]['margin_rp']);
    }
}
