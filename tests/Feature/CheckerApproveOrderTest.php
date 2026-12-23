<?php

namespace Tests\Feature;

use App\Http\Controllers\Transaction\CheckerController;
use App\Models\MasterData\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class CheckerApproveOrderTest extends TestCase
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
        $table('users', ['username']);
        $table('mdx_marketplaces', ['is_need_checker']);
        $table('trx_orders', ['marketplace_id', 'online_store_id', 'is_approved', 'is_need_checker', 'checked_by']);
        $table('trx_order_items', ['order_id', 'sku', 'color', 'size', 'quantity_purchased', 'is_checked']);

        DB::table('mdx_marketplaces')->insert(['id' => 'm', 'is_need_checker' => 1]);
        DB::table('trx_orders')->insert(['id' => 'o', 'marketplace_id' => 'm']);

        $user = new User();
        $user->id = 'u1';
        auth()->setUser($user);
    }

    private function item(string $sku, int $quantity, string $color = 'Hitam'): void
    {
        DB::table('trx_order_items')->insert([
            'id' => 'i1', 'order_id' => 'o', 'sku' => $sku, 'color' => $color, 'size' => 'L', 'quantity_purchased' => $quantity,
        ]);
    }

    /** @param array<int, string> $pieces "SKU|COLOR" per scanned piece */
    private function approve(array $pieces): int
    {
        $barcodes = [];
        foreach ($pieces as $i => $piece) {
            $barcodes[] = "CMT|1|$piece|L|1|$i";
        }
        $this->app->instance('request', Request::create('/', 'PATCH', ['scanned_barcodes' => $barcodes]));

        return app(CheckerController::class)->approveOrder('o')->getStatusCode();
    }

    public function test_a_plain_sku_needs_one_scan_per_ordered_piece(): void
    {
        $this->item('POLOS', 2);

        $this->assertSame(400, $this->approve(['POLOS|Hitam']));
        $this->assertSame(200, $this->approve(['POLOS|Hitam', 'POLOS|Hitam']));
    }

    public function test_a_package_ordered_twice_needs_every_piece_twice(): void
    {
        $this->item('PAKET2-LOGO48*PANJANG+OBLONG', 2, 'Merah=Biru');
        $once = ['PANJANG|Merah', 'PANJANG|Biru', 'OBLONG|Hitam'];

        $this->assertSame(400, $this->approve($once));
        $this->assertSame(200, $this->approve([...$once, ...$once]));
    }
}
