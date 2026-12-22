<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\ShopeeService;
use App\Services\ShopeeBookingSync;
use App\Models\MasterData\OnlineStore;
use App\Models\MasterData\Marketplace;
use App\Models\Transactions\Order;
use App\Models\Transactions\OrderItem;
use App\Enums\OrderStatus;
use App\Support\ShippingClassifier;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Carbon\Carbon;

class FetchShopeeOrders extends Command
{
    /** Shopee menolak rentang waktu get_order_list yang lebih dari 15 hari */
    private const MAX_WINDOW_SECONDS = 15 * 24 * 60 * 60;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'shopee:fetch-orders {--days=1 : Number of days to look back}
        {--minutes= : Look back this many minutes instead (frequent sync for instant orders)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Fetch orders from Shopee and process them';

    /**
     * Execute the console command.
     */
    private ShopeeService $shopeeService;

    public function handle(ShopeeService $shopeeService)
    {
        $this->shopeeService = $shopeeService;

        $this->info('Starting Shopee Order Fetch...');

        $days = max(1, (int) $this->option('days'));
        $timeTo = time();
        $minutes = (int) $this->option('minutes');
        $timeFrom = $timeTo - ($minutes > 0 ? $minutes * 60 : $days * 24 * 60 * 60);

        // Fetch all active Shopee stores
        $stores = OnlineStore::whereHas('marketplace', function ($q) {
            $q->where('name', 'like', '%Shopee%')
                ->orWhere('alias', 'like', '%shopee%');
        })->where('is_active', true)->get();

        if ($stores->isEmpty()) {
            $this->warn("No active Shopee stores found.");
            return 0;
        }

        $this->info("Found " . $stores->count() . " active Shopee stores.");

        foreach ($stores as $store) {
            $this->info("Processing Store: " . $store->store_name . " (" . $store->store_code . ")");

            try {
                // Check and refresh token if expired before fetching
                if ($store->isTokenExpired()) {
                    if (!$store->refresh_token) {
                        $this->error("Store [{$store->store_name}] skipped: access token expired and no refresh token available.");
                        Log::warning("FetchShopeeOrders skipped store [{$store->store_name}]: token expired, no refresh_token.");
                        continue;
                    }

                    $this->info("Access token expired for store [{$store->store_name}], refreshing...");
                    try {
                        $shopeeService->setStore($store);
                        $shopeeService->refreshAccessToken();
                        $store->refresh(); // Reload updated token
                        $this->info("Token refreshed successfully for store [{$store->store_name}].");
                    } catch (\Exception $e) {
                        $this->error("Store [{$store->store_name}] skipped: token refresh failed — " . $e->getMessage());
                        Log::error("FetchShopeeOrders skipped store [{$store->store_name}]: token refresh failed.", ['error' => $e->getMessage()]);
                        continue;
                    }
                }

                // Set the store context for the service
                $shopeeService->setStore($store);

                $this->info("Fetching orders from " . date('Y-m-d H:i:s', $timeFrom) . " to " . date('Y-m-d H:i:s', $timeTo));

                // Bookings first, so an order matched to one finds its row.
                // A failure here must not stop the order sync.
                try {
                    $bookings = app()->makeWith(ShopeeBookingSync::class, ['shopee' => $shopeeService])
                        ->sync($store, $timeFrom, $timeTo);
                    $this->info("Found {$bookings} bookings for store {$store->store_name}.");
                } catch (\Throwable $e) {
                    $this->error('Booking sync failed for store ' . $store->store_name . ': ' . $e->getMessage());
                    Log::error('Shopee booking sync failed for store ' . $store->store_name, ['error' => $e->getMessage()]);
                }

                // 1. Get List of Orders
                $orderSns = $this->collectOrderSns($shopeeService, $store, $timeFrom, $timeTo);
                $count = count($orderSns);

                $this->info("Found {$count} orders for store {$store->store_name}.");

                if ($count > 0) {
                    // Chunk them if necessary (Shopee might have a limit per request, e.g. 50)
                    $snChunks = array_chunk($orderSns, 50);

                    foreach ($snChunks as $chunk) {
                        $this->info("Fetching details for " . count($chunk) . " orders...");

                        // 2. Get Details for these orders
                        $detailResponse = $shopeeService->getOrderDetail($chunk);

                        // Log response to file
                        $this->saveApiResponse('order_detail', $store->store_name, $detailResponse);

                        if (isset($detailResponse['error']) && !empty($detailResponse['error'])) {
                            $this->error('Shopee Detail API Error: ' . ($detailResponse['message'] ?? 'Unknown error'));
                            continue;
                        }

                        $detailedOrders = $detailResponse['response']['order_list'] ?? [];

                        foreach ($detailedOrders as $detail) {
                            $this->line("--------------------------------------------------");
                            $this->line("🆔 Order SN   : " . $detail['order_sn']);
                            $this->line("👤 Buyer      : " . ($detail['buyer_username'] ?? '-'));
                            $this->line("💰 Total      : " . ($detail['total_amount'] ?? '-'));
                            $this->line("✉️  Note       : " . ($detail['message_to_seller'] ?? '-'));

                            if (isset($detail['item_list'])) {
                                $this->line("📦 Items:");
                                foreach ($detail['item_list'] as $index => $item) {
                                    $this->line("   " . ($index + 1) . ". " . $item['item_name'] . " [x" . $item['model_quantity_purchased'] . "]");
                                }
                            }

                            // Save to Database
                            $this->saveOrder($detail, $store);
                        }
                    }
                }

            } catch (\Exception $e) {
                $this->error('Exception for store ' . $store->store_name . ': ' . $e->getMessage());
                Log::error('FetchShopeeOrders command failed for store ' . $store->store_name, ['error' => $e->getMessage()]);
            }
        }

        $this->info('All stores processed.');
        return 0;
    }

    /**
     * Semua order_sn yang berubah dalam rentang waktu, dari semua jendela dan halaman.
     * Jika satu halaman gagal, order yang sudah terkumpul tetap diproses.
     */
    private function collectOrderSns(ShopeeService $shopeeService, OnlineStore $store, int $timeFrom, int $timeTo): array
    {
        $orderSns = [];

        for ($from = $timeFrom; $from < $timeTo; $from += self::MAX_WINDOW_SECONDS) {
            $to = min($from + self::MAX_WINDOW_SECONDS, $timeTo);
            $cursor = '';

            do {
                $response = $shopeeService->getOrderList($from, $to, 50, $cursor);

                // Log response to file
                $this->saveApiResponse('order_list', $store->store_name, $response);

                if (!empty($response['error'])) {
                    $message = $response['message'] ?? 'Unknown error';
                    $this->error('Shopee API Error: ' . $message);
                    Log::error('FetchShopeeOrders order list failed for store ' . $store->store_name, ['error' => $message]);
                    break 2;
                }

                array_push($orderSns, ...array_column($response['response']['order_list'] ?? [], 'order_sn'));
                $cursor = (string) ($response['response']['next_cursor'] ?? '');
            } while (!empty($response['response']['more']) && $cursor !== '');
        }

        // Order yang berubah tepat di batas jendela bisa muncul dua kali
        return array_values(array_unique($orderSns));
    }

    private function saveApiResponse($type, $storeName, $data)
    {
        try {
            $path = storage_path("logs/shopee/orders/" . date('Y-m-d'));
            if (!file_exists($path)) {
                mkdir($path, 0777, true);
            }

            $filename = sprintf(
                "%s_%s_%s_%s.json",
                date('H-i-s'),
                str_replace([' ', '/', '\\'], '_', $storeName),
                $type,
                uniqid()
            );

            file_put_contents($path . '/' . $filename, json_encode($data, JSON_PRETTY_PRINT));
            $this->info("   Saved JSON response to: " . $path . '/' . $filename);
        } catch (\Exception $e) {
            $this->warn("   Failed to save JSON response: " . $e->getMessage());
        }
    }

    private function saveOrder($detail, $store)
    {
        try {
            DB::beginTransaction();

            // Map Status
            $statusMap = [
                'UNPAID' => null, // Skip per user request
                'READY_TO_SHIP' => OrderStatus::READY_TO_SHIP,
                'RETRY_SHIP' => OrderStatus::RETRY_SHIP,
                'PROCESSED' => OrderStatus::WAIT_COURIER,
                'SHIPPED' => OrderStatus::SHIPPED,
                'TO_CONFIRM_RECEIVE' => OrderStatus::SHIPPED,
                'COMPLETED' => OrderStatus::COMPLETED,
                'CANCELLED' => OrderStatus::CANCELLED,
                'TO_RETURN' => OrderStatus::RETURNED,
            ];

            $status = $statusMap[$detail['order_status']] ?? null;

            if ($status === null) {
                $this->info("   Skipping order " . $detail['order_sn'] . " with status: " . $detail['order_status']);
                DB::rollBack();
                return;
            }

            $recipient = $detail['recipient_address'] ?? [];

            $this->info("   Saving Order: " . $detail['order_sn']);

            // Get Shopee marketplace ID
            $shopeeMarketplace = Marketplace::where('code', 'shopee')->first();

            // Find existing order by order_sn, or the booking it was matched to
            $bookingSn = ($detail['booking_sn'] ?? '') ?: null;
            $order = Order::where('order_sn', $detail['order_sn'])->lockForUpdate()->first();
            $booking = $bookingSn ? Order::where('booking_sn', $bookingSn)->lockForUpdate()->first() : null;

            if ($booking && $order && !$order->is($booking)) {
                $order = app()->makeWith(ShopeeBookingSync::class, ['shopee' => $this->shopeeService])->merge($order, $booking);
            }
            $order ??= $booking;

            // The row still carries the booking number: it becomes this order now.
            $adopting = (bool) $order?->isUnmatchedBooking();

            // PROCESSED = pengiriman sudah diatur. Gudang hanya bisa scan order ready_to_pickup,
            // jadi order baru boleh menjadi wait_courier setelah di-scan outbound.
            if ($status === OrderStatus::WAIT_COURIER && !$order?->is_outbounded) {
                $status = OrderStatus::READY_TO_PICKUP;
            }

            // Prepare order data
            $orderData = [
                'online_store_id' => $store->id,
                'status' => $status,
                'total_price' => $detail['goods_to_declare'] ?? 0,
                'total_shipping' => $detail['estimated_shipping_fee'] ?? 0,
                'total_amount' => $detail['total_amount'] ?? 0,
                'customer_name' => $recipient['name'] ?? $detail['buyer_username'],
                'customer_phone' => $recipient['phone'] ?? null,
                'customer_address' => $this->formatAddress($recipient),
                'item_count' => count($detail['item_list'] ?? []),
                'unique_item_count' => count($detail['item_list'] ?? []),
                'read_at' => now(),
                'marketplace_id' => $shopeeMarketplace?->id,
            ];

            if ($adopting) {
                $order->update(array_filter($orderData, fn ($value) => $value !== null)
                    + ['order_sn' => $detail['order_sn']]
                    + $this->shippingInfo($detail));

                $this->info("   Booking {$bookingSn} is now order " . $detail['order_sn']);
            } elseif ($order) {
                // Jika order sudah ada, HANYA UPDATE STATUS dan info pengiriman
                // (kurir sering baru ditentukan setelah order masuk).
                // Jangan timpa data lain seperti customer_address, awb_code, dll yang mungkin sudah diubah manual/sistem lain.
                $order->update([
                    'status' => $status,
                    'read_at' => now(), // Update waktu terakhir ditarik
                ] + $this->shippingInfo($detail));

                $this->info("   Updating Order Status only: " . $detail['order_sn'] . " -> " . $detail['order_status']);
            } else {
                // Jika order belum ada (baru), buat data lengkap
                $orderData['order_sn'] = $detail['order_sn'];
                $orderData += $this->shippingInfo($detail);

                $order = Order::create($orderData);
                $this->info("   Creating New Order: " . $detail['order_sn']);
            }

            if ($bookingSn && !$order->booking_sn && !Order::withTrashed()->where('booking_sn', $bookingSn)->exists()) {
                $order->update(['booking_sn' => $bookingSn]);
            }

            $this->syncTrackingNumber($order, $detail);

            if (isset($detail['item_list'])) {
                $fromBooking = $this->bookingItems($order);
                // Pieces were already taken from stock for the booking's items
                $frozen = $order->is_outbounded && $fromBooking->isNotEmpty();

                foreach ($detail['item_list'] as $itemData) {

                    // Logic to extract color and size from model_name
                    // Assumed format "Color,Size" or similar. Shopee usually sends "VariationName, VariationName2"
                    // If model_name is "Merah,L" -> color=Merah, size=L
                    // We will split by comma.
                    $color = null;
                    $size = null;
                    if (!empty($itemData['model_name'])) {
                        $parts = explode(',', $itemData['model_name']);
                        $color = trim($parts[0] ?? '');
                        $size = trim($parts[1] ?? '');
                    }

                    // Keep the row scanned (or being scanned) under the booking
                    $bookingItem = $fromBooking->first(fn ($row) => $row->order_item_id === ShopeeBookingSync::itemKey($itemData)
                        && (string) $row->color === (string) $color
                        && (string) $row->size === (string) $size);
                    if ($bookingItem) {
                        $bookingItem->update(['order_item_id' => (string) $itemData['order_item_id']]);
                        $fromBooking = $fromBooking->reject(fn ($row) => $row->is($bookingItem));
                    } elseif ($frozen) {
                        Log::warning("Order {$order->order_sn} has an item its outbounded booking did not have; check the stock", [
                            'sku' => $itemData['model_sku'] ?? null, 'color' => $color, 'size' => $size,
                        ]);
                        continue;
                    }

                    // Shopee reuses the same order_item_id for every variation of one
                    // product in an order (e.g. "Abu Misty Tua,L" and "Maroon,L"), so the
                    // variation (color + size) must be part of the key or the later
                    // variation overwrites the earlier one and one line disappears.
                    OrderItem::updateOrCreate(
                        [
                            'order_id' => $order->id,
                            'order_item_id' => (string) $itemData['order_item_id'],
                            'color' => $color,
                            'size' => $size,
                        ],
                        [
                            'item_name' => $itemData['item_name'],
                            // Prefer the variation SKU (what the shipping label prints);
                            // fall back to the product-level SKU when it is empty.
                            'sku' => (isset($itemData['model_sku']) && trim((string) $itemData['model_sku']) !== '')
                                ? trim((string) $itemData['model_sku'])
                                : ($itemData['item_sku'] ?? null),
                            'color' => $color,
                            'size' => $size,
                            'quantity_purchased' => $itemData['model_quantity_purchased'],
                            'price' => $itemData['model_original_price'],
                            'discounted_price' => $itemData['model_discounted_price'],
                        ]
                    );
                }

                // Booking rows the order does not have
                foreach ($fromBooking as $row) {
                    if ($row->item_prepared_at === null && !$order->is_outbounded) {
                        $row->forceDelete();
                    } else {
                        Log::warning("Order {$order->order_sn}: a prepared booking item is not in the order; check the stock", [
                            'sku' => $row->sku, 'color' => $row->color, 'size' => $row->size,
                        ]);
                    }
                }
            }

            DB::commit();
            $this->info("   ✅ Order saved successfully.");

        } catch (\Exception $e) {
            DB::rollBack();
            $this->error("   ❌ Failed to save order " . $detail['order_sn'] . ": " . $e->getMessage());
            Log::error("Failed to save order " . $detail['order_sn'], [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
                'data' => $detail
            ]);
        }
    }

    /** Items still keyed as booking items, empty for ordinary orders. */
    private function bookingItems(Order $order): \Illuminate\Support\Collection
    {
        if (!$order->booking_sn) {
            return collect();
        }

        return OrderItem::where('order_id', $order->id)
            ->where('order_item_id', 'like', ShopeeBookingSync::ITEM_PREFIX . '%')
            ->get();
    }

    /**
     * Simpan nomor resi asli (barcode label) ke awb_code. Hanya setelah pengiriman
     * diatur di Shopee; sebelum itu Shopee belum punya resi. awb_code lama yang
     * berisi order_sn ikut diganti.
     */
    private function syncTrackingNumber(Order $order, array $detail): void
    {
        $arranged = in_array($detail['order_status'] ?? '', ['PROCESSED', 'SHIPPED', 'TO_CONFIRM_RECEIVE'], true);
        $missing = empty($order->awb_code) || in_array($order->awb_code, [$order->order_sn, $order->booking_sn], true);

        if (!$arranged || !$missing) {
            return;
        }

        $tracking = $this->shopeeService->fetchTrackingNumber($order->order_sn);

        if ($tracking) {
            $order->update(['awb_code' => $tracking]);
            $this->info("   AWB saved: {$tracking}");
        }
    }

    /** Service type, courier and deadlines; only what Shopee actually sent. */
    private function shippingInfo(array $detail): array
    {
        $package = $detail['package_list'][0] ?? [];
        // What the buyer picked at checkout, and the courier actually assigned.
        $chosen = $detail['checkout_shipping_carrier'] ?? null;
        $carrier = ($detail['shipping_carrier'] ?? '') ?: ($package['shipping_carrier'] ?? null);

        $type = ShippingClassifier::fromNames($chosen, $carrier);
        $option = trim((string) ($chosen ?: $carrier));
        $paidAt = (int) ($detail['pay_time'] ?? $detail['create_time'] ?? 0);

        return array_filter([
            'service_type' => $type,
            'shipping_courier' => ShippingClassifier::courier($carrier, $chosen),
            'delivery_option' => $option !== '' ? mb_substr($option, 0, 120) : null,
            'ship_by_at' => ShippingClassifier::shopeeShipBy(
                $type,
                "{$chosen} {$carrier}",
                (int) ($detail['ship_by_date'] ?? 0) ?: null,
                $paidAt ?: null
            ),
            'ordered_at' => empty($detail['create_time']) ? null : Carbon::createFromTimestamp((int) $detail['create_time']),
        ]);
    }

    private function formatAddress($recipient)
    {
        if (empty($recipient))
            return null;

        $parts = [
            $recipient['full_address'] ?? '',
            $recipient['district'] ?? '',
            $recipient['city'] ?? '',
            $recipient['state'] ?? '',
            $recipient['zipcode'] ?? '',
            $recipient['region'] ?? ''
        ];

        return implode(', ', array_filter($parts));
    }
}
