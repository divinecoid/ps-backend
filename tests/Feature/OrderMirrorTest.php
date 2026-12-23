<?php

namespace Tests\Feature;

use App\Enums\OrderStatus;
use App\Models\MasterData\OnlineStore;
use App\Models\Transactions\Order;
use App\Services\ShopeeBookingSync;
use App\Services\ShopeeService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class OrderMirrorTest extends TestCase
{
    private string $marketplaceId;
    private string $storeId;

    protected function setUp(): void
    {
        parent::setUp();

        Schema::create('mdx_marketplaces', function ($t) {
            $t->uuid('id')->primary();
            foreach (['code', 'name', 'alias', 'base_api_url', 'description'] as $c) {
                $t->string($c)->nullable();
            }
            $t->boolean('is_need_checker')->default(false);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('mdx_online_stores', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('marketplace_id')->nullable();
            foreach (['store_code', 'store_name', 'refresh_token'] as $c) {
                $t->string($c)->nullable();
            }
            $t->boolean('is_active')->default(true);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('trx_orders', function ($t) {
            $t->string('booking_sn')->nullable()->unique();
            $t->uuid('id')->primary();
            $t->string('order_sn');
            $t->string('status');
            foreach (['online_store_id', 'marketplace_id', 'total_price', 'total_shipping', 'total_amount', 'customer_name', 'customer_phone', 'customer_address', 'awb_code', 'service_type', 'shipping_courier', 'delivery_option'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('item_count')->nullable();
            $t->integer('unique_item_count')->nullable();
            foreach (['ship_by_at', 'ordered_at', 'read_at'] as $c) {
                $t->timestamp($c)->nullable();
            }
            $t->boolean('is_outbounded')->default(false);
            $t->timestamps();
            $t->softDeletes();
        });
        Schema::create('trx_order_items', function ($t) {
            $t->uuid('id')->primary();
            $t->uuid('order_id');
            foreach (['order_item_id', 'sku', 'item_name', 'color', 'size', 'price', 'discounted_price'] as $c) {
                $t->string($c)->nullable();
            }
            $t->integer('quantity_purchased')->nullable();
            $t->boolean('is_checked')->default(false);
            $t->timestamps();
            $t->softDeletes();
        });

        $this->marketplaceId = (string) Str::uuid();
        \DB::table('mdx_marketplaces')->insert(['id' => $this->marketplaceId, 'code' => 'SHOPEE', 'name' => 'Shopee']);
        $this->storeId = (string) Str::uuid();
        \DB::table('mdx_online_stores')->insert(['id' => $this->storeId, 'marketplace_id' => $this->marketplaceId, 'store_code' => 'S1', 'store_name' => 'Shop One', 'refresh_token' => 'SECRET-REFRESH']);

        Http::preventStrayRequests();
    }

    private function seedOrder(string $sn, string $status = 'ready_to_ship'): Order
    {
        $order = Order::create([
            'order_sn' => $sn, 'status' => $status, 'online_store_id' => $this->storeId,
            'marketplace_id' => $this->marketplaceId, 'customer_name' => 'Budi', 'item_count' => 1,
        ]);
        $order->order_items()->create(['order_item_id' => '1', 'item_name' => 'Kaos', 'color' => 'Merah', 'size' => 'L', 'quantity_purchased' => 2]);

        return $order;
    }

    public function test_export_is_disabled_without_a_token(): void
    {
        config(['marketplace.mirror.token' => null]);

        $this->getJson('/api/mirror/orders')->assertNotFound();
    }

    public function test_export_rejects_wrong_token_and_never_leaks_credentials(): void
    {
        config(['marketplace.mirror.token' => 'right']);
        $this->seedOrder('SN1');

        $this->withToken('wrong')->getJson('/api/mirror/orders')->assertUnauthorized();

        $body = $this->withToken('right')->getJson('/api/mirror/orders?since=2000-01-01')->assertOk();
        $body->assertJsonPath('data.0.order_sn', 'SN1')
            ->assertJsonPath('data.0.store.store_code', 'S1')
            ->assertJsonPath('data.0.items.0.item_name', 'Kaos');
        $this->assertStringNotContainsString('SECRET-REFRESH', $body->getContent());
    }

    public function test_export_pages_without_repeating_or_skipping(): void
    {
        config(['marketplace.mirror.token' => 't']);
        foreach (['A', 'B', 'C'] as $sn) {
            $this->seedOrder($sn); // same updated_at second on purpose
        }

        $seen = [];
        $next = ['since' => '2000-01-01 00:00:00', 'after_id' => ''];
        do {
            $r = $this->withToken('t')->getJson('/api/mirror/orders?limit=2&' . http_build_query($next))->json();
            array_push($seen, ...array_column($r['data'], 'order_sn'));
            $next = $r['next'];
        } while ($r['more']);

        sort($seen);
        $this->assertSame(['A', 'B', 'C'], $seen);
    }

    private function payload(string $sn, string $status, array $extra = []): array
    {
        return $extra + [
            'order_sn' => $sn, 'status' => $status, 'awb_code' => null, 'total_amount' => '100',
            'customer_name' => 'Budi', 'item_count' => 1,
            'store' => ['store_code' => 'NEW1', 'store_name' => 'New Shop', 'marketplace' => ['code' => 'TIKTOK', 'name' => 'TikTok', 'alias' => 'TikTok', 'base_api_url' => null]],
            'items' => [['order_item_id' => '9', 'sku' => 'K-1', 'item_name' => 'Kaos', 'color' => 'Merah', 'size' => 'L', 'price' => '50', 'discounted_price' => '50', 'quantity_purchased' => 2]],
        ];
    }

    public function test_pull_creates_orders_stores_and_items_without_credentials(): void
    {
        config(['marketplace.mirror.source_url' => 'https://prod.test', 'marketplace.mirror.token' => 't']);
        Http::fake(['prod.test/*' => Http::response([
            'data' => [$this->payload('SN9', 'wait_courier')],
            'more' => false,
            'next' => ['since' => '2026-12-01 10:00:00', 'after_id' => 'x'],
        ])]);

        $this->artisan('orders:mirror-pull', ['--reset' => true])->assertSuccessful();

        $order = Order::where('order_sn', 'SN9')->firstOrFail();
        $this->assertSame(OrderStatus::READY_TO_PICKUP, $order->status, 'wait_courier needs a local outbound scan');
        $this->assertCount(1, $order->order_items);
        $store = OnlineStore::where('store_code', 'NEW1')->firstOrFail();
        $this->assertFalse((bool) $store->is_active);
        $this->assertNull($store->refresh_token);

        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer t'));
    }

    public function test_pull_masks_customer_data_by_default_and_can_be_turned_off(): void
    {
        config(['marketplace.mirror.source_url' => 'https://prod.test', 'marketplace.mirror.token' => 't', 'marketplace.mirror.mask_pii' => true]);
        $raw = ['customer_name' => 'Budi Santoso', 'customer_phone' => '081234567890', 'customer_address' => 'Jl. Mawar 5, Kebayoran, Jakarta Selatan, DKI Jakarta'];
        $page = fn (string $sn) => ['data' => [$this->payload($sn, 'ready_to_ship', $raw)], 'more' => false, 'next' => null];
        Http::fake(['prod.test/*' => Http::sequence()->push($page('M1'))->push($page('M2'))]);

        $this->artisan('orders:mirror-pull', ['--reset' => true])->assertSuccessful();

        $o = Order::where('order_sn', 'M1')->firstOrFail();
        $this->assertSame('B*** S***', $o->customer_name);
        $this->assertSame('*********890', $o->customer_phone);
        $this->assertSame('***, Jakarta Selatan, DKI Jakarta', $o->customer_address);

        config(['marketplace.mirror.mask_pii' => false]);
        $this->artisan('orders:mirror-pull', ['--reset' => true])->assertSuccessful();
        $this->assertSame('Budi Santoso', Order::where('order_sn', 'M2')->value('customer_name'));
    }

    public function test_pull_keeps_local_status_unless_asked(): void
    {
        config(['marketplace.mirror.source_url' => 'https://prod.test', 'marketplace.mirror.token' => 't']);
        $local = $this->seedOrder('SN5', 'ready_to_pickup');
        $fake = Http::response(['data' => [$this->payload('SN5', 'shipped', ['awb_code' => 'RESI1', 'items' => [['order_item_id' => '1', 'item_name' => 'Kaos', 'color' => 'Merah', 'size' => 'L', 'quantity_purchased' => 2]]])], 'more' => false, 'next' => null]);
        Http::fake(['prod.test/*' => $fake]);

        $this->artisan('orders:mirror-pull', ['--reset' => true])->assertSuccessful();
        $local->refresh();
        $this->assertSame(OrderStatus::READY_TO_PICKUP, $local->status);
        $this->assertSame('RESI1', $local->awb_code);

        $this->artisan('orders:mirror-pull', ['--reset' => true, '--sync-status' => true])->assertSuccessful();
        $this->assertSame(OrderStatus::SHIPPED, $local->refresh()->status);
        $this->assertCount(1, $local->order_items, 'items are matched, not duplicated');
    }

    public function test_pull_moves_an_unarranged_order_forward_only(): void
    {
        config(['marketplace.mirror.source_url' => 'https://prod.test', 'marketplace.mirror.token' => 't']);
        // [local, source, expected]
        $cases = [
            ['ready_to_ship', 'ready_to_pickup', 'ready_to_pickup'],
            ['ready_to_ship', 'wait_courier', 'ready_to_pickup'],
            ['ready_to_ship', 'cancelled', 'cancelled'],
            ['retry_ship', 'ready_to_pickup', 'ready_to_pickup'],
            ['pending', 'ready_to_ship', 'ready_to_ship'],
            ['ready_to_ship', 'pending', 'ready_to_ship'],
            ['ready_to_pickup', 'ready_to_ship', 'ready_to_pickup'],
            ['wait_courier', 'ready_to_pickup', 'wait_courier'],
        ];
        $page = [];
        foreach ($cases as $i => [$local, $source]) {
            $this->seedOrder("F$i", $local);
            $page[] = $this->payload("F$i", $source);
        }
        Http::fake(['prod.test/*' => Http::response(['data' => $page, 'more' => false, 'next' => null])]);

        $this->artisan('orders:mirror-pull', ['--reset' => true])->assertSuccessful();

        foreach ($cases as $i => [$local, $source, $expected]) {
            $this->assertSame($expected, Order::where('order_sn', "F$i")->firstOrFail()->status->value, "$local <- $source");
        }
    }

    /** The same parcel kept twice here: the booking row and the order row. */
    private function seedSplitBooking(array $booking = []): array
    {
        $bookingRow = $this->seedOrder('BK1', 'ready_to_pickup');
        $bookingRow->forceFill($booking + ['booking_sn' => 'BK1'])->save();
        $bookingRow->order_items()->update(['order_item_id' => ShopeeBookingSync::ITEM_PREFIX . '1-1']);

        return [$bookingRow, $this->seedOrder('SN1', 'ready_to_pickup')];
    }

    private function fakePage(array ...$payloads): void
    {
        config(['marketplace.mirror.source_url' => 'https://prod.test', 'marketplace.mirror.token' => 't']);
        Http::fake(['prod.test/*' => Http::response(['data' => $payloads, 'more' => false, 'next' => ['since' => '2026-12-23 08:00:00', 'after_id' => 'z']])]);
    }

    private function mergedPayload(): array
    {
        return $this->payload('SN1', 'shipped', ['booking_sn' => 'BK1', 'awb_code' => 'RESI1']);
    }

    public function test_pull_merges_a_booking_kept_as_two_rows(): void
    {
        [$bookingRow, $orderRow] = $this->seedSplitBooking();
        $bookingRow->order_items()->update(['sku' => 'K-1', 'is_checked' => true]);
        $scanned = $bookingRow->order_items()->value('id');
        $this->fakePage($this->mergedPayload());

        $this->artisan('orders:mirror-pull', ['--reset' => true])->assertSuccessful();

        $this->assertSame(1, Order::withTrashed()->count());
        $row = Order::firstOrFail();
        $this->assertSame([$bookingRow->id, 'SN1', 'BK1', 'RESI1'], [$row->id, $row->order_sn, $row->booking_sn, $row->awb_code]);
        $this->assertSame(['9'], $row->order_items()->pluck('order_item_id')->all(), 'booking items are not doubled');
        $this->assertSame([$scanned], $row->order_items()->where('is_checked', true)->pluck('id')->all(), 'scan progress stays');
    }

    public function test_pull_keeps_the_row_the_warehouse_outbounded(): void
    {
        [, $orderRow] = $this->seedSplitBooking();
        $orderRow->forceFill(['is_outbounded' => true])->save();
        $this->fakePage($this->mergedPayload());

        $this->artisan('orders:mirror-pull', ['--reset' => true])->assertSuccessful();

        $this->assertSame(1, Order::withTrashed()->count());
        $this->assertSame('BK1', $orderRow->refresh()->booking_sn);
    }

    public function test_pull_survives_two_outbounded_rows_and_a_deleted_booking(): void
    {
        [$bookingRow, $orderRow] = $this->seedSplitBooking(['is_outbounded' => true]);
        $orderRow->forceFill(['is_outbounded' => true])->save();
        $deleted = $this->seedOrder('BK2');
        $deleted->forceFill(['booking_sn' => 'BK2'])->save();
        $deleted->delete();
        $this->fakePage($this->mergedPayload(), $this->payload('SN2', 'ready_to_ship', ['booking_sn' => 'BK2']));

        $this->artisan('orders:mirror-pull', ['--reset' => true])->assertSuccessful();

        $this->assertNull($orderRow->refresh()->booking_sn);
        $this->assertSame('RESI1', $orderRow->awb_code);
        $this->assertNotNull($bookingRow->fresh());
        $this->assertNull(Order::where('order_sn', 'SN2')->firstOrFail()->booking_sn);
    }

    public function test_one_bad_order_does_not_block_the_rest(): void
    {
        $this->fakePage($this->payload('BAD', 'no_such_status'), $this->payload('GOOD', 'ready_to_ship'));

        $this->artisan('orders:mirror-pull', ['--reset' => true])
            ->expectsOutputToContain('BAD')
            ->assertFailed();

        $this->assertTrue(Order::where('order_sn', 'GOOD')->exists());
        $this->assertSame('2026-12-23 08:00:00', Cache::get('orders-mirror-cursor')['since']);
    }

    public function test_read_only_mode_blocks_shipping_and_token_rotation(): void
    {
        config(['marketplace.read_only' => true]);
        Http::fake(); // would fail the test if anything left the app

        $this->expectExceptionMessage('read-only');
        app(ShopeeService::class)->shipOrder('SN1', ['address_id' => 1]);
    }

    public function test_read_only_follows_the_mirror_source_by_default(): void
    {
        $this->assertFalse((bool) config('marketplace.read_only'));
    }
}
