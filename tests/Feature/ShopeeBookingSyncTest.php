<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Http\Controllers\Transaction\OrderItemController;
use App\Models\MasterData\OnlineStore;
use App\Models\Transactions\Order;
use App\Models\Transactions\OrderItem;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class ShopeeBookingSyncTest extends TestCase
{
    private const BOOKING = '261217AASBEPAUOVQIY';

    private const ORDER = '261220C7DJ3G33';

    private OnlineStore $store;

    private string $storagePath;

    /** What the fake Shopee currently holds */
    private array $bookings = [];

    private array $orders = [];

    private ?string $resi = 'SPXID06731139421C';

    protected function setUp(): void
    {
        parent::setUp();

        $this->storagePath = sys_get_temp_dir() . '/shopee-booking-' . Str::random(8);
        $this->app->useStoragePath($this->storagePath);

        // The migration under test adds booking_sn to this table
        $table = function (string $name, array $columns) {
            Schema::create($name, function ($t) use ($columns) {
                $t->uuid('id')->primary();
                foreach ($columns as $column) {
                    $t->string($column)->nullable();
                }
                $t->timestamps();
                $t->softDeletes();
            });
        };
        $table('mdx_marketplaces', ['code', 'name', 'alias', 'base_api_url']);
        $table('mdx_online_stores', ['marketplace_id', 'store_code', 'store_name', 'shop_id', 'client_id', 'client_secret', 'access_token', 'refresh_token', 'is_active', 'access_token_expires_at', 'refresh_token_expires_at']);
        $table('trx_orders', ['order_sn', 'status', 'online_store_id', 'marketplace_id', 'total_price', 'total_shipping', 'total_amount', 'customer_name', 'customer_phone', 'customer_address', 'awb_code', 'item_count', 'unique_item_count', 'service_type', 'shipping_courier', 'delivery_option', 'ship_by_at', 'ordered_at', 'read_at']);
        $table('trx_order_items', ['order_id', 'order_item_id', 'product_id', 'sku', 'item_name', 'color', 'size', 'price', 'discounted_price', 'quantity_purchased', 'item_prepared_at']);
        Schema::table('trx_orders', fn ($t) => $t->boolean('is_outbounded')->default(false));
        (require database_path('migrations/2026_12_22_100000_add_booking_sn_to_trx_orders.php'))->up();

        $marketplaceId = (string) Str::uuid();
        DB::table('mdx_marketplaces')->insert(['id' => $marketplaceId, 'code' => 'shopee', 'name' => 'Shopee', 'alias' => 'shopee', 'base_api_url' => 'https://shopee.example.test']);
        $this->store = OnlineStore::create([
            'marketplace_id' => $marketplaceId, 'store_code' => 'sp', 'store_name' => 'Shopee A', 'shop_id' => '1',
            'client_id' => '2', 'client_secret' => 'secret', 'access_token' => 'access', 'refresh_token' => 'refresh',
            'access_token_expires_at' => now()->addDay(), 'is_active' => true,
        ]);

        Http::preventStrayRequests();
        Http::fake(fn (Request $request) => Http::response(['error' => '', 'response' => match (true) {
            str_contains($request->url(), 'get_booking_list') => ['booking_list' => $this->bookings, 'more' => false],
            str_contains($request->url(), 'get_booking_detail') => ['booking_list' => $this->bookings],
            str_contains($request->url(), 'get_booking_tracking_number'),
            str_contains($request->url(), 'get_tracking_number') => ['tracking_number' => $this->resi],
            str_contains($request->url(), 'get_order_list') => ['order_list' => array_map(fn ($o) => ['order_sn' => $o['order_sn']], $this->orders)],
            str_contains($request->url(), 'get_order_detail') => ['order_list' => $this->orders],
        }]));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->storagePath);

        parent::tearDown();
    }

    private function booking(string $status, string $orderSn = ''): void
    {
        $this->bookings = [[
            'booking_sn' => self::BOOKING, 'order_sn' => $orderSn, 'booking_status' => $status,
            'shipping_carrier' => 'SPX Instant', 'create_time' => 1_797_000_000, 'ship_by_date' => 1_797_090_000,
            'item_list' => [['item_id' => 10, 'model_id' => 20, 'item_name' => 'Kaos', 'model_sku' => 'PJG', 'model_name' => 'Hitam,L', 'model_quantity_purchased' => 1]],
        ]];
    }

    private function order(string $status, string $model = 'Hitam,L', int $modelId = 20): void
    {
        $this->orders = [[
            'order_sn' => self::ORDER, 'booking_sn' => self::BOOKING, 'order_status' => $status,
            'buyer_username' => 'buyer', 'total_amount' => 55000,
            'item_list' => [['order_item_id' => 999, 'item_id' => 10, 'model_id' => $modelId, 'item_name' => 'Kaos', 'model_sku' => 'PJG', 'model_name' => $model,
                'model_quantity_purchased' => 1, 'model_original_price' => 60000, 'model_discounted_price' => 55000]],
        ]];
    }

    private function sync(): void
    {
        $this->artisan('shopee:fetch-orders')->assertExitCode(0);
    }

    /** What the warehouse submit leaves behind */
    private function outbound(): void
    {
        Order::query()->update(['is_outbounded' => true]);
        OrderItem::query()->update(['item_prepared_at' => now(), 'product_id' => 'piece-1']);
    }

    private function scan(string $code): array
    {
        $response = app(OrderItemController::class)->validateAwb(\Illuminate\Http\Request::create('/', 'POST', ['awb_code' => $code]));

        return [$response->getStatusCode(), $response->getData(true)];
    }

    public function test_booking_can_be_scanned_before_its_order_exists(): void
    {
        $this->booking('PROCESSED');
        $this->sync();

        $order = Order::sole();
        $this->assertTrue($order->isUnmatchedBooking());
        $this->assertSame(OrderStatus::READY_TO_PICKUP, $order->status);
        $this->assertSame($this->resi, $order->awb_code);
        $this->assertSame(['PJG', 'Hitam', 'L'], array_values(OrderItem::sole()->only(['sku', 'color', 'size'])));

        foreach ([$this->resi, self::BOOKING, '261217AASBEPAUOV', "261217AASBEPAUOV(QIY)({$this->resi})"] as $code) {
            $this->assertSame(200, $this->scan($code)[0], $code);
        }
    }

    public function test_resi_that_arrives_later_is_filled_in(): void
    {
        $this->resi = null;
        $this->booking('PROCESSED');
        $this->sync();
        $this->assertSame(self::BOOKING, Order::sole()->awb_code);

        $this->resi = 'SPXID1';
        $this->sync();
        $this->assertSame('SPXID1', Order::sole()->awb_code);
    }

    public function test_unarranged_booking_points_to_seller_center(): void
    {
        $this->booking('READY_TO_SHIP');
        $this->sync();

        [$code, $body] = $this->scan(self::BOOKING);

        $this->assertSame(400, $code);
        $this->assertStringContainsString('Seller Center', $body['message']);
    }

    public function test_matched_order_takes_over_an_outbounded_booking(): void
    {
        $this->booking('PROCESSED');
        $this->sync();
        $this->outbound();
        $id = Order::sole()->id;
        $itemId = OrderItem::sole()->id;

        $this->booking('MATCHED', self::ORDER);
        $this->order('PROCESSED');
        $this->sync();
        $this->sync();

        $order = Order::sole();
        $this->assertSame([$id, self::ORDER, self::BOOKING], [$order->id, $order->order_sn, $order->booking_sn]);
        $this->assertSame(OrderStatus::WAIT_COURIER, $order->status);
        $this->assertEquals(55000, $order->total_amount);

        $item = OrderItem::withTrashed()->sole();
        $this->assertSame([$itemId, '999', 'piece-1'], [$item->id, $item->order_item_id, $item->product_id]);
        $this->assertEquals(55000, $item->discounted_price);
    }

    public function test_items_are_not_added_to_an_outbounded_booking(): void
    {
        $this->booking('PROCESSED');
        $this->sync();
        $this->outbound();

        $this->booking('MATCHED', self::ORDER);
        $this->order('SHIPPED', 'Putih,L', 21);
        $this->sync();

        $this->assertSame('Hitam', OrderItem::sole()->color);
    }

    public function test_items_of_an_unscanned_booking_follow_the_order(): void
    {
        $this->booking('PROCESSED');
        $this->sync();

        $this->booking('MATCHED', self::ORDER);
        $this->order('PROCESSED', 'Putih,L', 21);
        $this->sync();

        $this->assertSame('Putih', OrderItem::sole()->color);
        $this->assertSame('999', OrderItem::sole()->order_item_id);
    }

    public function test_order_saved_before_its_booking_is_not_duplicated(): void
    {
        $this->order('PROCESSED');
        unset($this->orders[0]['booking_sn']);
        $this->sync();

        $this->booking('MATCHED', self::ORDER);
        $this->sync();

        $this->assertSame(self::BOOKING, Order::sole()->booking_sn);
    }

    public function test_two_rows_for_one_parcel_are_merged_into_the_outbounded_one(): void
    {
        $this->booking('PROCESSED');
        $this->sync();
        $this->outbound();
        $id = Order::sole()->id;
        Order::create(['order_sn' => self::ORDER, 'online_store_id' => $this->store->id, 'status' => OrderStatus::READY_TO_PICKUP]);

        $this->booking('MATCHED', self::ORDER);
        $this->order('PROCESSED');
        $this->sync();

        $order = Order::withTrashed()->sole();
        $this->assertSame([$id, self::ORDER], [$order->id, $order->order_sn]);
        $this->assertSame(1, OrderItem::count());
    }

    public function test_shipping_cannot_be_arranged_for_a_booking(): void
    {
        $this->booking('READY_TO_SHIP');
        $this->sync();

        $this->withoutMiddleware()
            ->postJson('/api/shopee/ship-order', ['order_sn' => self::BOOKING, 'address_id' => 1])
            ->assertStatus(422);
    }
}
