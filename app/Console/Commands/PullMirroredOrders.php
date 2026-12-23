<?php

namespace App\Console\Commands;

use App\Enums\OrderStatus;
use App\Models\MasterData\Marketplace;
use App\Models\MasterData\OnlineStore;
use App\Models\Transactions\Order;
use App\Models\Transactions\OrderItem;
use App\Services\ShopeeBookingSync;
use App\Support\PiiMask;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Test app: copies Shopee/TikTok orders from the app that owns the marketplace
 * tokens (prod) so the two never share or rotate tokens.
 *
 * New orders are created in full. Existing orders get marketplace-side fields
 * refreshed. Their status only moves forward while shipment is not yet arranged
 * here (this app cannot arrange it itself); after that, testers move orders
 * through the warehouse flow locally, unless --sync-status is given.
 */
class PullMirroredOrders extends Command
{
    private const CURSOR_KEY = 'orders-mirror-cursor';

    protected $signature = 'orders:mirror-pull
        {--days=1 : Look back this many days on the first run, or with --reset}
        {--reset : Ignore the saved cursor and start from --days ago}
        {--sync-status : Also overwrite the status of orders that already exist here}';

    protected $description = 'Copy marketplace orders from the source (prod) app';

    public function handle(): int
    {
        $source = rtrim((string) config('marketplace.mirror.source_url'), '/');
        $token = (string) config('marketplace.mirror.token');

        if ($source === '' || $token === '') {
            $this->error('Set MIRROR_SOURCE_URL and MIRROR_TOKEN first.');

            return self::FAILURE;
        }

        $cursor = $this->option('reset') ? null : Cache::get(self::CURSOR_KEY);
        $cursor ??= [
            'since' => now()->subDays(max(1, (int) $this->option('days')))->format('Y-m-d H:i:s'),
            'after_id' => '',
        ];

        $total = 0;
        $failed = 0;

        do {
            $response = Http::withToken($token)->acceptJson()->timeout(60)->get($source . '/api/mirror/orders', [
                'since' => $cursor['since'],
                'after_id' => $cursor['after_id'],
                'limit' => 100,
            ]);

            if (!$response->successful()) {
                $this->error("Source answered HTTP {$response->status()}.");

                return self::FAILURE;
            }

            $page = $response->json();

            foreach ($page['data'] ?? [] as $payload) {
                // One bad order must not stop the ones behind it: the cursor would never move again.
                try {
                    $this->upsert($payload, (bool) $this->option('sync-status'));
                    $total++;
                } catch (Throwable $e) {
                    $sn = $payload['order_sn'] ?? '?';
                    $this->error("Order {$sn} skipped: {$e->getMessage()}");
                    Log::error("Order mirror skipped {$sn}", ['error' => $e->getMessage()]);
                    $failed++;
                }
            }

            // Saved per page so a failure later in the run does not repeat finished pages.
            if (!empty($page['next'])) {
                $cursor = $page['next'];
                Cache::forever(self::CURSOR_KEY, $cursor);
            }
        } while (!empty($page['more']));

        $this->info("Mirrored {$total} order(s).");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function upsert(array $p, bool $syncStatus): void
    {
        if (config('marketplace.mirror.mask_pii')) {
            $p['customer_name'] = PiiMask::name($p['customer_name'] ?? null);
            $p['customer_phone'] = PiiMask::phone($p['customer_phone'] ?? null);
            $p['customer_address'] = PiiMask::address($p['customer_address'] ?? null);
        }

        $store = $this->resolveStore($p['store'] ?? null);
        $incoming = OrderStatus::tryFrom((string) ($p['status'] ?? ''));

        if (!$store || !$incoming) {
            throw new RuntimeException("Order {$p['order_sn']} has no usable store or status.");
        }

        DB::transaction(function () use ($p, $store, $incoming, $syncStatus) {
            // wait_courier means "scanned outbound"; that scan has not happened in this app.
            $unscanned = $incoming === OrderStatus::WAIT_COURIER ? OrderStatus::READY_TO_PICKUP : $incoming;

            $bookingSn = $p['booking_sn'] ?? null;
            // A booking is renamed to its order number once matched, so look for both.
            $order = Order::where('order_sn', $p['order_sn'])->first();
            $booking = $bookingSn ? Order::withTrashed()->where('booking_sn', $bookingSn)->first() : null;

            if ($booking?->trashed()) {
                // Deleted by hand: it stays deleted, and it still holds the unique booking number.
                $bookingSn = null;
            } elseif ($order && $booking && !$order->is($booking)) {
                // Both were stored before prod matched them: keep one, as prod does.
                $order = app(ShopeeBookingSync::class)->merge($order, $booking);
                if ($booking->exists && !$order->is($booking)) {
                    $bookingSn = null; // both outbounded: merge() keeps both rows and logs it
                }
            }
            $order ??= $booking?->trashed() ? null : $booking;

            $fields = collect($p)->only([
                'awb_code', 'total_price', 'total_shipping', 'total_amount', 'customer_name', 'customer_phone',
                'customer_address', 'item_count', 'unique_item_count', 'service_type', 'shipping_courier',
                'delivery_option', 'ship_by_at', 'ordered_at',
            ])->all();

            if (!$order) {
                $order = Order::create($fields + [
                    'order_sn' => $p['order_sn'],
                    'booking_sn' => $bookingSn,
                    'status' => $unscanned,
                    'online_store_id' => $store->id,
                    'marketplace_id' => $store->marketplace_id,
                    'read_at' => now(),
                ]);
            } else {
                // Fill gaps and refresh marketplace data, but never blank a local value.
                $status = $syncStatus ? $incoming : $this->advancedStatus($order->status, $unscanned);

                $order->update(array_filter($fields, fn ($v) => $v !== null)
                    + ['order_sn' => $p['order_sn']]
                    + ($bookingSn ? ['booking_sn' => $bookingSn] : [])
                    + ($status ? ['status' => $status] : []));
            }

            $items = $p['items'] ?? [];
            $incomingIds = array_map(fn ($item) => (string) $item['order_item_id'], $items);
            // Rows stored under the booking, which the order now lists under its own item ids.
            $fromBooking = $order->order_items()
                ->where('order_item_id', 'like', ShopeeBookingSync::ITEM_PREFIX . '%')
                ->whereNotIn('order_item_id', $incomingIds)
                ->get();

            foreach ($items as $item) {
                $bookingItem = $fromBooking->first(fn ($row) => (string) $row->color === (string) ($item['color'] ?? null)
                    && (string) $row->size === (string) ($item['size'] ?? null)
                    && (string) $row->sku === (string) ($item['sku'] ?? null));
                if ($bookingItem) {
                    // Renamed rather than replaced, so scan progress stays with it.
                    $bookingItem->update(['order_item_id' => (string) $item['order_item_id']]);
                    $fromBooking = $fromBooking->reject(fn ($row) => $row->is($bookingItem));
                }

                OrderItem::updateOrCreate(
                    [
                        'order_id' => $order->id,
                        'order_item_id' => (string) $item['order_item_id'],
                        'color' => $item['color'] ?? null,
                        'size' => $item['size'] ?? null,
                    ],
                    collect($item)->only(['sku', 'item_name', 'price', 'discounted_price', 'quantity_purchased'])->all()
                );
            }

            // Booking rows the order does not have, unless the warehouse already worked on them.
            if ($items && !$order->is_outbounded) {
                $fromBooking->whereNull('item_prepared_at')->each->forceDelete();
            }
        });
    }

    /** The status an unarranged local order should move to, or null to keep the local one. */
    private function advancedStatus(OrderStatus $local, OrderStatus $source): ?OrderStatus
    {
        $behind = match ($local) {
            OrderStatus::PENDING => [OrderStatus::PENDING],
            OrderStatus::READY_TO_SHIP, OrderStatus::RETRY_SHIP => [OrderStatus::PENDING, OrderStatus::READ, OrderStatus::READY_TO_SHIP, OrderStatus::RETRY_SHIP],
            default => null,
        };

        return $behind === null || in_array($source, $behind, true) ? null : $source;
    }

    /** Same store_code as the source; created without credentials and inactive when missing. */
    private function resolveStore(?array $s): ?OnlineStore
    {
        if (!$s || empty($s['store_code'])) {
            return null;
        }

        $marketplaceData = $s['marketplace'] ?? null;
        $marketplace = $marketplaceData ? Marketplace::firstOrCreate(
            ['code' => $marketplaceData['code']],
            collect($marketplaceData)->only(['name', 'alias', 'base_api_url'])->all()
        ) : null;

        return OnlineStore::withTrashed()->firstOrCreate(
            ['store_code' => $s['store_code'], 'marketplace_id' => $marketplace?->id],
            ['store_name' => $s['store_name'] ?? $s['store_code'], 'is_active' => false]
        );
    }
}
