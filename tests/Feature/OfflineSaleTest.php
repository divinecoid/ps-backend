<?php

namespace Tests\Feature;

use App\Http\Controllers\Transaction\OfflineSaleController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class OfflineSaleTest extends TestCase
{
    private const LEGACY_DOZEN = 'CMT|LAMA|LP|RED|L|D|1';
    private const CMT_DOZEN = 'CMT|NEW|LP|RED|L|D|1';
    private const PIECE = 'CMT|LAMA|LP|RED|L|P|40';

    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        $table = function (string $name, array $columns) {
            Schema::create($name, function ($t) use ($columns) {
                $t->uuid('id')->primary();
                foreach ($columns as $column) {
                    in_array($column, ['quantity', 'qty_pieces', 'req_qty']) ? $t->integer($column)->default(0) : $t->string($column)->nullable();
                }
                $t->timestamps();
                $t->softDeletes();
            });
        };
        $table('users', ['name']);
        $table('mdx_warehouses', ['name', 'type']);
        $table('mdx_racks', ['code', 'name', 'warehouse_id', 'model_id', 'color_id', 'size_id']);
        $table('mdx_models', ['sku', 'name']);
        $table('mdx_colors', ['code', 'name']);
        $table('mdx_sizes', ['code', 'name']);
        $table('mdx_products', ['model_id', 'rack_id', 'color_id', 'size_id', 'series', 'barcode', 'stock_batch_id']);
        $table('mdx_inventories', ['model_id', 'color_id', 'size_id', 'rack_id']);
        $table('mdx_inventory_details', ['inventory_id', 'series', 'quantity']);
        $table('mdx_clothes', ['color_id']);
        $table('trx_fabric_cuttings', []);
        $table('trx_fabric_cutting_fabrics', ['fabric_cutting_id', 'fabric_id']);
        $table('trx_requests', ['cmt_id']);
        $table('trx_request_details', ['request_id', 'model_id', 'size_id', 'cloth_id', 'barcode', 'req_qty']);
        $table('trx_offline_sales', ['user_id', 'sale_date', 'customer_name', 'notes']);
        $table('trx_offline_sale_details', ['offline_sale_id', 'type', 'rack_id', 'product_id', 'barcode', 'series', 'model_id', 'color_id', 'size_id', 'qty_pieces', 'sell_price']);

        $user = $this->insert('users', ['name' => 'Kasir']);
        $this->actingAs(\App\Models\MasterData\User::make(['name' => 'Kasir'])->forceFill(['id' => $user]));

        $m = $this->ids['model'] = $this->insert('mdx_models', ['sku' => 'LP', 'name' => 'Long Pants']);
        $c = $this->ids['color'] = $this->insert('mdx_colors', ['code' => 'RED', 'name' => 'Merah']);
        $s = $this->ids['size'] = $this->insert('mdx_sizes', ['code' => 'L', 'name' => 'L']);
        $small = $this->insert('mdx_warehouses', ['name' => 'Kecil', 'type' => 'KECIL']);
        $big = $this->insert('mdx_warehouses', ['name' => 'Besar', 'type' => 'BESAR']);
        $this->ids['big'] = $this->insert('mdx_racks', ['code' => 'B1', 'name' => 'Besar 1', 'warehouse_id' => $big]);
        $this->ids['otherBig'] = $this->insert('mdx_racks', ['code' => 'B2', 'name' => 'Besar 2', 'warehouse_id' => $big]);
        $this->ids['small'] = $this->insert('mdx_racks', ['code' => 'K1', 'name' => 'Kecil 1', 'warehouse_id' => $small]);
        $this->ids['otherSmall'] = $this->insert('mdx_racks', ['code' => 'K2', 'name' => 'Kecil 2', 'warehouse_id' => $small]);

        // 30 pcs in the big rack: 24 from series LAMA, 6 from NEW.
        $inventory = $this->insert('mdx_inventories', ['model_id' => $m, 'color_id' => $c, 'size_id' => $s, 'rack_id' => $this->ids['big']]);
        $this->insert('mdx_inventory_details', ['inventory_id' => $inventory, 'series' => 'LAMA', 'quantity' => 24]);
        $this->insert('mdx_inventory_details', ['inventory_id' => $inventory, 'series' => 'NEW', 'quantity' => 6]);

        $match = ['model_id' => $m, 'color_id' => $c, 'size_id' => $s];
        $this->insert('mdx_products', $match + ['barcode' => self::LEGACY_DOZEN, 'series' => 'LAMA', 'stock_batch_id' => 'b']);
        for ($i = 1; $i <= 12; $i++) {
            $this->insert('mdx_products', $match + ['barcode' => "CMT|LAMA|LP|RED|L|P|$i", 'series' => 'LAMA', 'stock_batch_id' => 'b']);
        }
        $this->insert('mdx_products', $match + ['barcode' => self::PIECE, 'series' => 'LAMA', 'rack_id' => $this->ids['small']]);

        $cloth = $this->insert('mdx_clothes', ['color_id' => $c]);
        $cutting = $this->insert('trx_fabric_cuttings', []);
        $this->insert('trx_fabric_cutting_fabrics', ['fabric_cutting_id' => $cutting, 'fabric_id' => $cloth]);
        $request = $this->insert('trx_requests', []);
        $this->insert('trx_request_details', ['request_id' => $request, 'model_id' => $m, 'size_id' => $s, 'cloth_id' => $cutting, 'barcode' => 'CMT|NEW|LP|RED|L', 'req_qty' => 12]);
    }

    private function insert(string $table, array $values): string
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert(['id' => $id] + $values);

        return $id;
    }

    private function call_(string $method, array $input): array
    {
        $response = app(OfflineSaleController::class)->{$method}(Request::create('/', 'POST', $input));

        return [$response->getStatusCode(), $response->getData(true)];
    }

    private function sell(array $items): array
    {
        return $this->call_('submit', ['items' => $items]);
    }

    private function stock(): int
    {
        return (int) DB::table('mdx_inventory_details')->sum('quantity');
    }

    public function test_scanned_old_stock_dozen_takes_12_pcs_and_retires_its_barcodes(): void
    {
        [$status, $body] = $this->sell([['rack_id' => $this->ids['big'], 'barcode' => self::LEGACY_DOZEN]]);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame(18, $this->stock());
        $this->assertSame(12, DB::table('mdx_inventory_details')->where('series', 'LAMA')->value('quantity'));
        $this->assertSame(0, DB::table('mdx_products')->whereNull('deleted_at')->where('barcode', 'like', 'CMT|LAMA|LP|RED|L|%')->where('rack_id', null)->count());

        // The same dozen cannot be sold twice.
        [$status] = $this->sell([['rack_id' => $this->ids['big'], 'barcode' => self::LEGACY_DOZEN]]);
        $this->assertSame(422, $status);
        $this->assertSame(18, $this->stock());
    }

    public function test_scanned_cmt_dozen_is_checked_and_sold_once(): void
    {
        [$status, $body] = $this->sell([['rack_id' => $this->ids['big'], 'barcode' => self::CMT_DOZEN]]);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame(18, $this->stock());

        [$status] = $this->sell([['rack_id' => $this->ids['big'], 'barcode' => self::CMT_DOZEN]]);
        $this->assertSame(422, $status);

        [$status, $body] = $this->call_('validateBarcode', ['barcode' => 'CMT|NEW|LP|RED|L|D|2', 'rack_id' => $this->ids['big']]);
        $this->assertSame(422, $status);
        $this->assertStringContainsString('jangkauan', $body['message']);
    }

    public function test_dozen_must_be_in_the_scanned_rack_and_a_big_rack(): void
    {
        [$status, $body] = $this->call_('validateBarcode', ['barcode' => self::CMT_DOZEN, 'rack_id' => $this->ids['otherBig']]);
        $this->assertSame(422, $status);
        $this->assertSame('Barang tidak berada di rak Besar 2.', $body['message']);

        [$status] = $this->call_('validateBarcode', ['barcode' => self::CMT_DOZEN, 'rack_id' => $this->ids['small']]);
        $this->assertSame(422, $status);

        [$status] = $this->call_('validateBarcode', ['barcode' => self::PIECE, 'rack_id' => $this->ids['big']]);
        $this->assertSame(422, $status);
    }

    public function test_dozens_typed_in_use_oldest_series_and_never_go_below_zero(): void
    {
        $item = ['rack_id' => $this->ids['big'], 'model_id' => $this->ids['model'], 'color_id' => $this->ids['color'], 'size_id' => $this->ids['size']];

        [$status, $body] = $this->sell([$item + ['dozens' => 2]]);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame(6, $this->stock());
        $this->assertSame(0, DB::table('mdx_inventory_details')->where('series', 'LAMA')->value('quantity'));

        [$status, $body] = $this->sell([$item + ['dozens' => 1]]);
        $this->assertSame(422, $status);
        $this->assertStringContainsString('tidak cukup', $body['message']);
        $this->assertSame(6, $this->stock());
    }

    public function test_a_failing_item_rolls_the_whole_sale_back(): void
    {
        [$status] = $this->sell([
            ['rack_id' => $this->ids['big'], 'barcode' => self::CMT_DOZEN],
            ['rack_id' => $this->ids['small'], 'barcode' => 'CMT|LAMA|LP|RED|L|P|999'],
        ]);

        $this->assertSame(422, $status);
        $this->assertSame(30, $this->stock());
        $this->assertSame(0, DB::table('trx_offline_sales')->count());
        $this->assertSame(0, DB::table('trx_offline_sale_details')->count());
    }

    public function test_scanned_piece_must_be_in_the_chosen_small_rack_and_is_taken_out(): void
    {
        [$status, $body] = $this->call_('validateBarcode', ['barcode' => self::PIECE, 'rack_id' => $this->ids['otherSmall']]);
        $this->assertSame(422, $status);
        $this->assertSame('Barang tidak berada di rak Kecil 2.', $body['message']);

        [$status, $body] = $this->sell([['rack_id' => $this->ids['small'], 'barcode' => self::PIECE, 'sell_price' => 50000]]);
        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame(1, $body['data']['total_pieces']);
        $this->assertNotNull(DB::table('mdx_products')->where('barcode', self::PIECE)->value('deleted_at'));
        $this->assertSame(30, $this->stock(), 'pieces never touch the big warehouse');

        [$status, $body] = $this->sell([['rack_id' => $this->ids['small'], 'barcode' => self::PIECE]]);
        $this->assertSame(422, $status);
        $this->assertSame('Barang ini sudah keluar dari stok.', $body['message']);
    }

    public function test_pieces_cannot_be_typed_in_and_rack_scan_lists_big_stock(): void
    {
        [$status] = $this->sell([['rack_id' => $this->ids['small'], 'model_id' => $this->ids['model'], 'color_id' => $this->ids['color'], 'size_id' => $this->ids['size'], 'dozens' => 1]]);
        $this->assertSame(422, $status);

        [$status, $body] = $this->call_('validateRack', ['code' => 'B1']);
        $this->assertSame(200, $status);
        $this->assertSame('BESAR', $body['data']['rack']['type']);
        $this->assertSame(30, $body['data']['items'][0]['pieces']);
        $this->assertSame(2, $body['data']['items'][0]['dozens']);

        [$status] = $this->call_('validateRack', ['code' => 'NOPE']);
        $this->assertSame(404, $status);
    }

    public function test_pieces_of_a_sold_cmt_dozen_cannot_be_mutated_later(): void
    {
        $this->sell([['rack_id' => $this->ids['big'], 'barcode' => self::CMT_DOZEN]]);

        $this->assertTrue(app(\App\Services\OfflineSaleService::class)->pieceInSoldDozen('CMT|NEW|LP|RED|L|P|7'));
        $this->assertFalse(app(\App\Services\OfflineSaleService::class)->pieceInSoldDozen('CMT|NEW|LP|RED|L|P|13'));
    }

    public function test_items_and_racks_list_only_what_has_stock(): void
    {
        $item = ['model_id' => $this->ids['model'], 'color_id' => $this->ids['color'], 'size_id' => $this->ids['size']];

        [$status, $body] = $this->call_('items', []);
        $this->assertSame(200, $status);
        $this->assertCount(1, $body['data']);
        $this->assertSame('Long Pants / Merah / L', $body['data'][0]['label']);
        $this->assertSame(30, $body['data'][0]['big_pieces']);
        $this->assertSame(1, $body['data'][0]['small_pieces']);

        $this->assertCount(1, app(OfflineSaleController::class)->items(Request::create('/', 'GET', ['search' => 'merah']))->getData(true)['data']);
        $this->assertCount(0, app(OfflineSaleController::class)->items(Request::create('/', 'GET', ['search' => 'biru']))->getData(true)['data']);

        [$status, $body] = $this->call_('racks', $item);
        $this->assertSame(200, $status, json_encode($body));
        $racks = collect($body['data'])->keyBy('code');
        $this->assertSame(['B1', 'K1'], $racks->keys()->sort()->values()->all(), 'racks without the item are not listed');
        $this->assertSame(30, $racks['B1']['pieces']);
        $this->assertSame(2, $racks['B1']['dozens']);
        $this->assertSame('KECIL', $racks['K1']['type']);
        $this->assertSame(1, $racks['K1']['pieces']);

        // A dozen barcode sitting on a small rack is not scannable stock.
        $this->insert('mdx_products', $item + ['barcode' => 'CMT|LAMA|LP|RED|L|D|9', 'series' => 'LAMA', 'rack_id' => $this->ids['otherSmall']]);
        [, $body] = $this->call_('racks', $item);
        $this->assertSame(['B1', 'K1'], collect($body['data'])->pluck('code')->sort()->values()->all());

        // A sold-out piece disappears from the list.
        $this->sell([['rack_id' => $this->ids['small'], 'barcode' => self::PIECE]]);
        [, $body] = $this->call_('racks', $item);
        $this->assertSame(['B1'], collect($body['data'])->pluck('code')->all());
        [, $body] = $this->call_('items', []);
        $this->assertSame(0, $body['data'][0]['small_pieces']);
    }

    public function test_scanned_piece_must_be_the_item_that_was_picked(): void
    {
        $other = $this->insert('mdx_sizes', ['code' => 'XL', 'name' => 'XL']);

        [$status, $body] = $this->sell([['rack_id' => $this->ids['small'], 'barcode' => self::PIECE, 'size_id' => $other]]);
        $this->assertSame(422, $status);
        $this->assertStringContainsString('bukan barang yang dipilih', $body['message']);
        $this->assertNotNull(DB::table('mdx_products')->where('barcode', self::PIECE)->whereNull('deleted_at')->first());

        [$status] = $this->sell([['rack_id' => $this->ids['small'], 'barcode' => self::PIECE, 'size_id' => $this->ids['size']]]);
        $this->assertSame(200, $status);
    }

    public function test_item_list_filters_by_model_color_and_size_with_matching_options(): void
    {
        $blue = $this->insert('mdx_colors', ['code' => 'BLU', 'name' => 'Biru']);
        $xl = $this->insert('mdx_sizes', ['code' => 'XL', 'name' => 'XL']);
        $shirt = $this->insert('mdx_models', ['sku' => 'TS', 'name' => 'T-Shirt']);
        // A second item: T-Shirt / Biru / XL, one piece on a small rack.
        $this->insert('mdx_products', ['model_id' => $shirt, 'color_id' => $blue, 'size_id' => $xl, 'rack_id' => $this->ids['otherSmall'], 'barcode' => 'CMT|X|TS|BLU|XL|P|1', 'series' => 'X']);

        $labels = fn(array $filters) => collect(app(OfflineSaleController::class)->items(Request::create('/', 'GET', $filters))->getData(true)['data'])->pluck('label')->all();
        $facets = fn(array $filters) => app(OfflineSaleController::class)->itemFilterOptions(Request::create('/', 'GET', $filters))->getData(true)['data'];

        $this->assertSame(['Long Pants / Merah / L', 'T-Shirt / Biru / XL'], $labels([]));
        $this->assertSame(['T-Shirt / Biru / XL'], $labels(['model_id' => $shirt]));
        $this->assertSame(['Long Pants / Merah / L'], $labels(['color_id' => $this->ids['color']]));
        $this->assertSame([], $labels(['model_id' => $shirt, 'size_id' => $this->ids['size']]));

        $all = $facets([]);
        $this->assertSame(['Long Pants', 'T-Shirt'], array_column($all['models'], 'name'));
        $this->assertSame(['Biru', 'Merah'], array_column($all['colors'], 'name'));
        $this->assertSame(['L', 'XL'], array_column($all['sizes'], 'name'));

        // Picking a model narrows the other lists, but not its own.
        $byModel = $facets(['model_id' => $shirt]);
        $this->assertSame(['Long Pants', 'T-Shirt'], array_column($byModel['models'], 'name'));
        $this->assertSame(['Biru'], array_column($byModel['colors'], 'name'));
        $this->assertSame(['XL'], array_column($byModel['sizes'], 'name'));
    }
}
