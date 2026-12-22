<?php

namespace Tests\Feature;

use App\Enums\FailedDeliveryStatus;
use App\Http\Controllers\Transaction\FailedDeliveryController;
use App\Http\Services\TiktokShopService;
use App\Models\MasterData\OnlineStore;
use App\Models\Transactions\FailedDelivery;
use App\Services\FailedDeliveryDetector;
use App\Services\ShopeeService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class FailedDeliveryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('mdx_marketplaces', function ($t) {
            $t->string('id')->primary();
            $t->string('name')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('mdx_online_stores', function ($t) {
            $t->string('id')->primary();
            $t->string('store_name')->nullable();
            $t->string('marketplace_id')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('trx_orders', function ($t) {
            $t->string('booking_sn')->nullable();
            $t->string('id')->primary();
            $t->string('order_sn');
            $t->string('awb_code')->nullable();
            $t->string('online_store_id')->nullable();
            $t->string('marketplace_id')->nullable();
            $t->string('status');
            $t->string('customer_name')->nullable();
            $t->timestamp('ordered_at')->nullable();
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('trx_order_items', function ($t) {
            $t->string('id')->primary();
            $t->string('order_id');
            $t->integer('quantity_purchased')->default(1);
            $t->timestamps();
            $t->softDeletes();
        });
        (require base_path('database/migrations/2026_12_06_100000_create_trx_failed_deliveries_table.php'))->up();

        DB::table('mdx_marketplaces')->insert(['id' => 'tt', 'name' => 'TikTok Shop']);
        DB::table('mdx_online_stores')->insert(['id' => 'st', 'store_name' => 'Toko A', 'marketplace_id' => 'tt']);
    }

    private function order(string $id, string $status = 'shipped', ?string $awb = 'AWB1', string $when = 'now'): void
    {
        DB::table('trx_orders')->insert([
            'id' => $id, 'order_sn' => "SN-$id", 'awb_code' => $awb, 'online_store_id' => 'st',
            'marketplace_id' => 'tt', 'status' => $status, 'customer_name' => 'Budi',
            'ordered_at' => now()->modify($when), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function items(string $orderId, array $quantities): void
    {
        foreach ($quantities as $i => $q) {
            DB::table('trx_order_items')->insert(['id' => "$orderId-$i", 'order_id' => $orderId, 'quantity_purchased' => $q]);
        }
    }

    private function tiktokTracking(array $codes): array
    {
        $events = [];
        foreach ($codes as $i => $code) {
            $events[] = ['action_code' => $code, 'description' => "event $code", 'update_time_millis' => 1_796_000_000_000 + $i * 1000];
        }

        return ['code' => 0, 'data' => ['tracking' => array_reverse($events)]];
    }

    public function test_tiktok_failure_codes_are_detected_and_retryable_ones_are_not(): void
    {
        $d = app(FailedDeliveryDetector::class);

        $this->assertNull($d->classifyTiktok($this->tiktokTracking([20101, 30901, 31301, 40501])));
        // A failed attempt the courier retries, and a failed pickup, are not failures yet.
        $this->assertNull($d->classifyTiktok($this->tiktokTracking([20101, 40801, 41001])));
        $this->assertNull($d->classifyTiktok($this->tiktokTracking([20101, 20301])));

        $hit = $d->classifyTiktok($this->tiktokTracking([20101, 40501, 40601, 70201]));
        $this->assertSame('40601', $hit['code']);
        $this->assertSame('event 40601', $hit['reason']);
        $this->assertSame(1_796_000_002, $hit['failed_at']->getTimestamp());
    }

    public function test_shopee_delivery_failed_is_detected(): void
    {
        $d = app(FailedDeliveryDetector::class);

        $this->assertNull($d->classifyShopee(['response' => ['logistics_status' => 'LOGISTICS_PICKUP_DONE']]));
        $this->assertNull($d->classifyShopee(['response' => ['logistics_status' => 'LOGISTICS_DELIVERY_DONE']]));

        $hit = $d->classifyShopee(['response' => [
            'logistics_status' => 'LOGISTICS_DELIVERY_FAILED',
            'tracking_info' => [
                ['update_time' => 1726561500, 'description' => 'older', 'logistics_status' => 'DELIVERING'],
                ['update_time' => 1726561900, 'description' => 'Paket gagal diantar', 'logistics_status' => 'FAILED_DELIVERED'],
            ],
        ]]);
        $this->assertSame('LOGISTICS_DELIVERY_FAILED', $hit['code']);
        $this->assertSame('Paket gagal diantar', $hit['reason']);
        $this->assertSame(1726561900, $hit['failed_at']->getTimestamp());
    }

    public function test_scan_records_only_failed_orders_once_with_item_quantity(): void
    {
        $this->order('ok');
        $this->order('bad');
        $this->items('bad', [2, 3]);
        $this->order('unshipped', 'pending');
        $this->order('noawb', 'shipped', null);
        $this->order('old', 'shipped', 'AWB9', '-60 days');

        $tracking = ['ok' => [20101, 40501], 'bad' => [20101, 41801]];
        $this->mock(TiktokShopService::class, function ($m) use ($tracking) {
            $m->shouldReceive('forStore')->andReturnSelf();
            $m->shouldReceive('getOrderTracking')->andReturnUsing(
                fn($sn) => $this->tiktokTracking($tracking[str_replace('SN-', '', $sn)]),
            );
        });

        $store = (new OnlineStore())->forceFill(['id' => 'st']);
        $result = app(FailedDeliveryDetector::class)->scanStore($store, 'tiktok');

        $this->assertSame(['checked' => 2, 'found' => 1, 'errors' => 0], $result);
        $row = FailedDelivery::sole();
        $this->assertSame('bad', $row->order_id);
        $this->assertSame('AWB1', $row->awb_code);
        $this->assertSame('Budi', $row->customer_name);
        $this->assertSame(5, $row->item_qty);
        $this->assertSame(FailedDeliveryStatus::PENDING, $row->status);
        $this->assertSame('41801', $row->failure_code);

        // A second run neither re-checks recent orders nor duplicates the row.
        $again = app(FailedDeliveryDetector::class)->scanStore($store, 'tiktok');
        $this->assertSame(['checked' => 0, 'found' => 0, 'errors' => 0], $again);
        $this->assertSame(1, FailedDelivery::count());
    }

    public function test_api_error_is_counted_and_retried_next_run(): void
    {
        $this->order('a');
        $this->mock(TiktokShopService::class, function ($m) {
            $m->shouldReceive('forStore')->andReturnSelf();
            $m->shouldReceive('getOrderTracking')->once()->andThrow(new \RuntimeException('boom'));
        });

        $store = (new OnlineStore())->forceFill(['id' => 'st']);
        $result = app(FailedDeliveryDetector::class)->scanStore($store, 'tiktok');

        $this->assertSame(['checked' => 1, 'found' => 0, 'errors' => 1], $result);
        $this->assertSame(0, FailedDelivery::count());

        $this->mock(TiktokShopService::class, function ($m) {
            $m->shouldReceive('forStore')->andReturnSelf();
            $m->shouldReceive('getOrderTracking')->once()->andReturn($this->tiktokTracking([40601]));
        });
        $retry = app(FailedDeliveryDetector::class)->scanStore($store, 'tiktok');
        $this->assertSame(1, $retry['found']);
    }

    public function test_shopee_scan_treats_api_error_as_error_not_ok(): void
    {
        $this->order('s1');
        $this->mock(ShopeeService::class, function ($m) {
            $m->shouldReceive('setStore');
            $m->shouldReceive('getTrackingInfo')->andReturn(['error' => 'error_auth', 'message' => 'bad token']);
        });

        $store = (new OnlineStore())->forceFill(['id' => 'st']);
        $result = app(FailedDeliveryDetector::class)->scanStore($store, 'shopee');

        $this->assertSame(['checked' => 1, 'found' => 0, 'errors' => 1], $result);
    }

    public function test_status_flow_list_filter_and_summary(): void
    {
        $this->order('x');
        $this->order('y');
        $detector = app(FailedDeliveryDetector::class);
        foreach (['x', 'y'] as $id) {
            $detector->record(\App\Models\Transactions\Order::find($id), [
                'code' => '40601', 'reason' => 'r', 'failed_at' => now(), 'event' => [],
            ]);
        }
        $x = FailedDelivery::where('order_id', 'x')->first();
        $controller = app(FailedDeliveryController::class);

        $controller->update(Request::create('/', 'PATCH', ['status' => 'appealed', 'note' => 'banding #1']), $x->id);
        $x->refresh();
        $this->assertSame(FailedDeliveryStatus::APPEALED, $x->status);
        $this->assertNotNull($x->appealed_at);
        $this->assertSame('banding #1', $x->note);
        $this->assertNull($x->resolved_at);

        $controller->update(Request::create('/', 'PATCH', ['status' => 'resolved']), $x->id);
        $x->refresh();
        $this->assertNotNull($x->resolved_at);
        $this->assertSame('banding #1', $x->note, 'a status change without a note keeps the note');

        $json = $controller->index(Request::create('/', 'GET', ['status' => 'pending']))->getData(true)['data'];
        $this->assertSame(['total' => 2, 'pending' => 1, 'appealed' => 0, 'resolved' => 1], $json['summary']);
        $this->assertCount(1, $json['rows']);
        $this->assertSame('Pending', $json['rows'][0]['status_label']);
        $this->assertSame('AWB1', $json['rows'][0]['awb_code']);

        $search = $controller->index(Request::create('/', 'GET', ['search' => 'nomatch']))->getData(true)['data'];
        $this->assertCount(0, $search['rows']);
    }

    public function test_invalid_status_is_rejected(): void
    {
        $this->order('z');
        $row = app(FailedDeliveryDetector::class)->record(\App\Models\Transactions\Order::find('z'), [
            'code' => '1', 'reason' => '', 'failed_at' => now(), 'event' => [],
        ]);

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(FailedDeliveryController::class)->update(Request::create('/', 'PATCH', ['status' => 'done']), $row->id);
    }
}
