<?php

namespace Tests\Feature;

use App\Http\Controllers\MasterData\SmallInventoryController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SmallInventoryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $table = function (string $name, array $columns) {
            Schema::create($name, function ($t) use ($columns) {
                $t->string('id')->primary();
                foreach ($columns as $column) {
                    $t->string($column)->nullable();
                }
                $t->timestamps();
                $t->softDeletes();
            });
        };
        $table('mdx_warehouses', ['name', 'type']);
        $table('mdx_racks', ['code', 'name', 'warehouse_id', 'model_id', 'color_id', 'size_id']);
        $table('mdx_products', ['barcode', 'model_id', 'color_id', 'size_id', 'rack_id']);
        $table('mdx_sizes', ['name']);
        $table('mdx_colors', ['name']);

        DB::table('mdx_warehouses')->insert([
            ['id' => 'small', 'name' => 'Kecil', 'type' => 'KECIL'],
            ['id' => 'big', 'name' => 'Besar', 'type' => 'BESAR'],
        ]);
        foreach (['stocked' => 'small', 'sold' => 'small', 'assigned' => 'small', 'bigEmpty' => 'big'] as $id => $warehouse) {
            DB::table('mdx_racks')->insert(['id' => $id, 'code' => $id, 'name' => $id, 'warehouse_id' => $warehouse]);
        }
        DB::table('mdx_racks')->where('id', 'assigned')->update(['color_id' => 'red']);
        DB::table('mdx_products')->insert([
            ['id' => 'p1', 'rack_id' => 'stocked', 'color_id' => 'blue', 'deleted_at' => null],
            ['id' => 'p2', 'rack_id' => 'stocked', 'color_id' => 'red', 'deleted_at' => now()],
            ['id' => 'p3', 'rack_id' => 'sold', 'color_id' => 'red', 'deleted_at' => now()],
        ]);
    }

    /** @return array<string, int> product count by rack code */
    private function listing(string $method, array $query = []): array
    {
        $rows = app(SmallInventoryController::class)->$method(Request::create('/', 'GET', $query))->getData(true)['data'];
        $totals = array_column($rows, 'total', 'code');
        ksort($totals);

        return $totals;
    }

    public function test_sold_out_small_racks_stay_listed_with_zero_stock(): void
    {
        foreach (['index', 'master'] as $method) {
            $this->assertSame(['assigned' => 0, 'sold' => 0, 'stocked' => 1], $this->listing($method));
        }
    }

    public function test_color_filter_follows_contents_then_the_trace_of_empty_racks(): void
    {
        $this->assertSame(['assigned' => 0, 'sold' => 0], $this->listing('index', ['color_id' => 'red']));
        $this->assertSame(['stocked' => 1], $this->listing('index', ['color_id' => 'blue']));
    }
}
