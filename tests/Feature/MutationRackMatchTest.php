<?php

namespace Tests\Feature;

use App\Http\Controllers\Transaction\MutationController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class MutationRackMatchTest extends TestCase
{
    /** Not on any rack yet, from a CMT request. */
    private const NEW_PIECE = 'CMT|NEW|LP|RED|L|P|1';
    /** Already on a rack. */
    private const RACKED_PIECE = 'CMT|OLD|LP|RED|L|P|2';
    /** Old stock, not on any rack yet. */
    private const LEGACY_PIECE = 'CMT|LAMA|LP|RED|L|P|3';

    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Only the tables this feature touches; the full migration set is MySQL-specific.
        $table = function (string $name, array $columns) {
            Schema::create($name, function ($t) use ($columns) {
                $t->uuid('id')->primary();
                foreach ($columns as $column) {
                    $column === 'quantity' ? $t->integer($column)->default(0) : $t->string($column)->nullable();
                }
                $t->timestamps();
                $t->softDeletes();
            });
        };
        $table('mdx_warehouses', ['name', 'type']);
        $table('mdx_racks', ['code', 'name', 'warehouse_id', 'model_id', 'color_id', 'size_id']);
        $table('mdx_models', ['sku', 'name']);
        $table('mdx_colors', ['code', 'name']);
        $table('mdx_sizes', ['code', 'name']);
        $table('mdx_cmts', ['code', 'name', 'contact_person', 'phone', 'address']);
        $table('mdx_products', ['model_id', 'rack_id', 'color_id', 'size_id', 'series', 'barcode', 'stock_batch_id']);
        $table('mdx_inventories', ['model_id', 'color_id', 'size_id', 'rack_id']);
        $table('mdx_inventory_details', ['inventory_id', 'series', 'quantity']);
        $table('mdx_clothes', ['color_id']);
        $table('trx_requests', ['cmt_id']);
        $table('trx_request_details', ['request_id', 'model_id', 'size_id', 'cloth_id', 'barcode', 'req_qty']);
        $table('trx_fabric_cuttings', []);
        $table('trx_fabric_cutting_fabrics', ['fabric_cutting_id', 'fabric_id']);
        $table('trx_receivedlogs', ['cmt_id', 'warehouse_id', 'request_id', 'user_id', 'received_date', 'notes', 'source_rack_id']);
        $table('trx_receivedlog_details', ['receivedlog_id', 'request_detail_id', 'model_id', 'color_id', 'size_id', 'qty', 'barcode']);
        $table('trx_offline_sale_details', ['barcode']);
        $table('trx_mutation_histories', ['receivedlog_id', 'barcode', 'model_id', 'color_id', 'size_id', 'from_rack_id', 'to_rack_id', 'from_warehouse_id', 'to_warehouse_id', 'user_id']);

        $this->ids['model'] = $this->insert('mdx_models', ['sku' => 'LP', 'name' => 'Long Pants']);
        $this->ids['otherModel'] = $this->insert('mdx_models', ['sku' => 'TS', 'name' => 'T-Shirt']);
        $this->ids['red'] = $this->insert('mdx_colors', ['code' => 'RED', 'name' => 'Merah']);
        $this->ids['blue'] = $this->insert('mdx_colors', ['code' => 'BLU', 'name' => 'Biru']);
        $this->ids['L'] = $this->insert('mdx_sizes', ['code' => 'L', 'name' => 'L']);
        $this->ids['XL'] = $this->insert('mdx_sizes', ['code' => 'XL', 'name' => 'XL']);

        $small = $this->insert('mdx_warehouses', ['name' => 'Kecil', 'type' => 'KECIL']);
        $big = $this->insert('mdx_warehouses', ['name' => 'Besar', 'type' => 'BESAR']);
        $match = ['model_id' => $this->ids['model'], 'color_id' => $this->ids['red'], 'size_id' => $this->ids['L']];
        foreach ([
            'match' => [$small, $match],
            'untied' => [$small, []],
            'wrongSize' => [$small, ['size_id' => $this->ids['XL']] + $match],
            'wrongColor' => [$small, ['color_id' => $this->ids['blue']] + $match],
            'wrongModel' => [$small, ['model_id' => $this->ids['otherModel']] + $match],
            'start' => [$small, []],
            'big' => [$big, ['size_id' => $this->ids['XL']]],
        ] as $name => [$warehouse, $tied]) {
            $this->ids[$name] = $this->insert('mdx_racks', ['code' => $name, 'name' => $name, 'warehouse_id' => $warehouse] + $tied);
        }

        $cmt = $this->insert('mdx_cmts', ['code' => 'CMT', 'name' => 'CMT Lama']);
        $cloth = $this->insert('mdx_clothes', ['color_id' => $this->ids['red']]);
        $cutting = $this->insert('trx_fabric_cuttings', []);
        $this->insert('trx_fabric_cutting_fabrics', ['fabric_cutting_id' => $cutting, 'fabric_id' => $cloth]);
        $request = $this->insert('trx_requests', ['cmt_id' => $cmt]);
        $this->insert('trx_request_details', ['request_id' => $request, 'model_id' => $this->ids['model'], 'size_id' => $this->ids['L'], 'cloth_id' => $cutting, 'barcode' => 'CMT|NEW|LP|RED|L', 'req_qty' => 12]);

        $this->insert('mdx_products', $match + ['rack_id' => $this->ids['start'], 'barcode' => self::RACKED_PIECE]);
        $this->insert('mdx_products', $match + ['barcode' => self::LEGACY_PIECE, 'stock_batch_id' => 'batch']);
    }

    private function insert(string $table, array $values): string
    {
        $id = (string) Str::uuid();
        DB::table($table)->insert(['id' => $id] + $values);

        return $id;
    }

    private function call_(string $method, array $input): array
    {
        $response = app(MutationController::class)->{$method}(Request::create('/', 'POST', $input));

        return [$response->getStatusCode(), $response->getData(true)];
    }

    private function scan(string $barcode, ?string $rack): array
    {
        return $this->call_('validate', ['barcode' => $barcode] + ($rack ? ['rack_id' => $this->ids[$rack]] : []));
    }

    private function send(string $rack, array $barcodes): array
    {
        return $this->call_('store', ['items' => [['rack_id' => $this->ids[$rack], 'barcodes' => $barcodes]]]);
    }

    public function test_scan_rejects_a_small_rack_with_a_different_model_color_or_size(): void
    {
        foreach ([self::NEW_PIECE, self::RACKED_PIECE, self::LEGACY_PIECE] as $barcode) {
            foreach (['wrongSize' => 'ukuran rak XL, barang L', 'wrongColor' => 'warna rak Biru, barang Merah', 'wrongModel' => 'model rak T-Shirt, barang Long Pants'] as $rack => $reason) {
                [$status, $body] = $this->scan($barcode, $rack);

                $this->assertSame(422, $status, "$barcode -> $rack");
                $this->assertSame("Barang tidak sesuai rak {$rack}: {$reason}", $body['message']);
            }
        }
    }

    public function test_scan_accepts_matching_untied_and_big_racks_and_older_apps(): void
    {
        foreach ([self::NEW_PIECE, self::RACKED_PIECE, self::LEGACY_PIECE] as $barcode) {
            foreach (['match', 'untied', 'big', null] as $rack) {
                [$status, $body] = $this->scan($barcode, $rack);

                $this->assertSame(200, $status, "$barcode -> $rack: " . json_encode($body));
            }
        }
    }

    public function test_submit_rejects_the_whole_mutation_without_changing_anything(): void
    {
        foreach ([self::NEW_PIECE, self::RACKED_PIECE, self::LEGACY_PIECE] as $barcode) {
            [$status, $body] = $this->send('wrongSize', [$barcode]);

            $this->assertSame(422, $status, $barcode);
            $this->assertSame('1 barcode tidak sesuai rak tujuan. Barang tidak sesuai rak wrongSize: ukuran rak XL, barang L', $body['message']);
        }

        // One good destination does not let a wrong one through.
        [$status] = $this->call_('store', ['items' => [
            ['rack_id' => $this->ids['match'], 'barcodes' => [self::RACKED_PIECE]],
            ['rack_id' => $this->ids['wrongColor'], 'barcodes' => [self::LEGACY_PIECE]],
        ]]);

        $this->assertSame(422, $status);
        $this->assertSame($this->ids['start'], DB::table('mdx_products')->where('barcode', self::RACKED_PIECE)->value('rack_id'));
        $this->assertNull(DB::table('mdx_products')->where('barcode', self::LEGACY_PIECE)->value('rack_id'));
        $this->assertSame(0, DB::table('trx_receivedlogs')->count());
        $this->assertSame(2, DB::table('mdx_products')->count());
    }

    public function test_submit_moves_items_into_a_matching_rack(): void
    {
        [$status, $body] = $this->send('match', [self::RACKED_PIECE, self::NEW_PIECE]);

        $this->assertSame(200, $status, json_encode($body));
        $this->assertSame(2, DB::table('mdx_products')->where('rack_id', $this->ids['match'])->count());
        $this->assertSame(2, DB::table('trx_mutation_histories')->count());
    }
}
