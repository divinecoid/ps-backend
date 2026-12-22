<?php

namespace Tests\Feature;

use App\Http\Controllers\Transaction\OrderItemController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class OutboundValidateAwbTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('trx_orders', function ($t) {
            $t->string('id')->primary();
            foreach (['order_sn', 'booking_sn', 'awb_code', 'status', 'is_outbounded', 'marketplace_id', 'online_store_id'] as $column) {
                $t->string($column)->nullable();
            }
            $t->timestamps();
            $t->softDeletes();
        });
    }

    public static function orders(): array
    {
        $unarranged = 'Pengiriman order ini belum diatur. Atur dulu di menu Pesanan.';
        $prepared = 'Resi ini sudah disiapkan sebelumnya';
        $refused = fn(string $status) => "Order dengan status '$status' tidak bisa disiapkan.";

        return [
            'arranged' => ['ready_to_pickup', false, 200, 'Order ditemukan dan valid'],
            'not arranged' => ['ready_to_ship', false, 400, $unarranged],
            'prepared' => ['ready_to_pickup', true, 400, $prepared],
            'prepared and collected' => ['shipped', true, 400, $prepared],
            'prepared then cancelled' => ['cancelled', true, 400, $refused('cancelled')],
            'shipped without scan' => ['shipped', false, 400, $refused('shipped')],
        ];
    }

    #[DataProvider('orders')]
    public function test_only_an_arranged_unprepared_order_is_accepted(string $status, bool $outbounded, int $code, string $message): void
    {
        DB::table('trx_orders')->insert(['id' => 'o', 'awb_code' => 'JY1', 'status' => $status, 'is_outbounded' => $outbounded]);

        $response = app(OrderItemController::class)->validateAwb(Request::create('/', 'POST', ['awb_code' => 'JY1']));

        $this->assertSame([$code, $message], [$response->getStatusCode(), $response->getData(true)['message']]);
    }
}
