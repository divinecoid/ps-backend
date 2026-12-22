<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\MasterData\Marketplace;
use App\Models\MasterData\OnlineStore;
use App\Models\Transactions\Order;
use App\Models\Transactions\OrderItem;
use App\Support\ShippingClassifier;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Shopee bookings ("Pengiriman Kilat"): the label is printed and the parcel packed
 * before the order exists. A booking is kept as an order row (order_sn = booking_sn)
 * so the warehouse can scan it; the order sync later turns that same row into the
 * real order.
 */
class ShopeeBookingSync
{
    private const MAX_WINDOW_SECONDS = 15 * 24 * 60 * 60;

    /** Items of a booking have no order_item_id yet */
    public const ITEM_PREFIX = 'BK-';

    public function __construct(private ShopeeService $shopee) {}

    public static function itemKey(array $item): string
    {
        return self::ITEM_PREFIX . ($item['item_id'] ?? '') . '-' . ($item['model_id'] ?? '');
    }

    /** The service must already be set to this store. Returns the number of bookings read. */
    public function sync(OnlineStore $store, int $timeFrom, int $timeTo): int
    {
        $sns = $this->collectBookingSns($store, $timeFrom, $timeTo);

        foreach (array_chunk($sns, 50) as $chunk) {
            $response = $this->shopee->getBookingDetail($chunk);

            if (!empty($response['error'])) {
                Log::error('Shopee booking detail failed for store ' . $store->store_name, ['error' => $response['message'] ?? $response['error']]);
                continue;
            }

            foreach ($response['response']['booking_list'] ?? [] as $booking) {
                try {
                    DB::transaction(fn () => $this->save($booking, $store));
                } catch (\Throwable $e) {
                    Log::error('Failed to save Shopee booking ' . ($booking['booking_sn'] ?? '?'), ['error' => $e->getMessage()]);
                }
            }
        }

        $this->fillTrackingNumbers($store);

        return count($sns);
    }

    /**
     * An order and its booking were stored as two rows. Keep the one the warehouse
     * already worked on and return it.
     */
    public function merge(Order $order, Order $booking): Order
    {
        if ($order->is_outbounded && $booking->is_outbounded) {
            Log::error("Order {$order->order_sn} and booking {$booking->booking_sn} were both outbounded; check the stock");

            return $order;
        }

        if ($order->is_outbounded) {
            $bookingSn = $booking->booking_sn;
            $booking->forceDelete();
            $order->update(['booking_sn' => $bookingSn]);

            return $order;
        }

        // The order row goes first: its order_sn must be free for the booking row.
        $order->order_items()->forceDelete();
        $order->forceDelete();

        return $booking;
    }

    private function collectBookingSns(OnlineStore $store, int $timeFrom, int $timeTo): array
    {
        $sns = [];

        for ($from = $timeFrom; $from < $timeTo; $from += self::MAX_WINDOW_SECONDS) {
            $to = min($from + self::MAX_WINDOW_SECONDS, $timeTo);
            $cursor = '';

            do {
                $response = $this->shopee->getBookingList($from, $to, 100, $cursor);

                if (!empty($response['error'])) {
                    Log::error('Shopee booking list failed for store ' . $store->store_name, ['error' => $response['message'] ?? $response['error']]);
                    break 2;
                }

                array_push($sns, ...array_column($response['response']['booking_list'] ?? [], 'booking_sn'));
                $cursor = (string) ($response['response']['next_cursor'] ?? '');
            } while (!empty($response['response']['more']) && $cursor !== '');
        }

        return array_values(array_unique($sns));
    }

    private function save(array $booking, OnlineStore $store): void
    {
        $bookingSn = $booking['booking_sn'];
        $orderSn = (string) ($booking['order_sn'] ?? '');

        $row = Order::withTrashed()->where('booking_sn', $bookingSn)->lockForUpdate()->first();

        // Deleted by hand: leave it deleted
        if ($row?->trashed()) {
            return;
        }

        // Matched to an order: from here on the order sync owns the row.
        if ($orderSn !== '') {
            $order = Order::where('order_sn', $orderSn)->lockForUpdate()->first();

            if ($order && !$row) {
                $order->update(['booking_sn' => $bookingSn]);
            } elseif ($order && $row && !$order->is($row)) {
                $survivor = $this->merge($order, $row);
                if ($survivor->is($row)) {
                    $row->update(['order_sn' => $orderSn]);
                }
            }

            return;
        }

        $status = match ($booking['booking_status'] ?? '') {
            'READY_TO_SHIP' => OrderStatus::READY_TO_SHIP,
            // Arranged: scannable until the warehouse has outbounded it
            'PROCESSED' => $row?->is_outbounded ? OrderStatus::WAIT_COURIER : OrderStatus::READY_TO_PICKUP,
            'SHIPPED' => OrderStatus::SHIPPED,
            'CANCELLED' => OrderStatus::CANCELLED,
            default => null,
        };

        if ($status === null || (!$row && $status === OrderStatus::CANCELLED)) {
            return;
        }

        if ($row) {
            $row->update(['status' => $status, 'read_at' => now()] + $this->shippingInfo($booking));
        } else {
            $items = $booking['item_list'] ?? [];

            $row = Order::create([
                'order_sn' => $bookingSn,
                'booking_sn' => $bookingSn,
                // The mobile app needs a resi; replaced as soon as Shopee has one
                'awb_code' => $bookingSn,
                'online_store_id' => $store->id,
                'marketplace_id' => Marketplace::where('code', 'shopee')->value('id'),
                'status' => $status,
                'total_price' => 0,
                'total_shipping' => 0,
                'total_amount' => 0,
                'customer_name' => ($booking['recipient_address']['name'] ?? '') ?: 'Booking Shopee',
                'item_count' => count($items),
                'unique_item_count' => count($items),
                'read_at' => now(),
            ] + $this->shippingInfo($booking));
        }

        // Prepared items are tied to the pieces taken from stock
        if (!$row->is_outbounded) {
            $this->saveItems($row, $booking['item_list'] ?? []);
        }
    }

    private function saveItems(Order $row, array $items): void
    {
        foreach ($items as $item) {
            $parts = explode(',', (string) ($item['model_name'] ?? ''));
            $color = trim($parts[0]) !== '' ? trim($parts[0]) : null;
            $size = isset($parts[1]) ? trim($parts[1]) : ($color === null ? null : '');
            $sku = trim((string) ($item['model_sku'] ?? ''));

            OrderItem::updateOrCreate(
                ['order_id' => $row->id, 'order_item_id' => self::itemKey($item), 'color' => $color, 'size' => $size],
                [
                    'item_name' => $item['item_name'] ?? null,
                    'sku' => $sku !== '' ? $sku : ($item['item_sku'] ?? null),
                    'quantity_purchased' => $item['model_quantity_purchased'] ?? 1,
                    'price' => 0,
                    'discounted_price' => 0,
                ]
            );
        }
    }

    /** Shopee issues the resi some time after the shipment is arranged. */
    private function fillTrackingNumbers(OnlineStore $store): void
    {
        $rows = Order::where('online_store_id', $store->id)
            ->whereNotNull('booking_sn')
            ->whereColumn('awb_code', 'booking_sn')
            ->whereIn('status', [OrderStatus::READY_TO_PICKUP, OrderStatus::SHIPPED])
            ->where('created_at', '>=', now()->subDays(15))
            ->get();

        foreach ($rows as $row) {
            $tracking = $this->shopee->fetchBookingTrackingNumber($row->booking_sn);

            if ($tracking) {
                $row->update(['awb_code' => $tracking]);
            }
        }
    }

    private function shippingInfo(array $booking): array
    {
        $carrier = ($booking['shipping_carrier'] ?? '') ?: null;
        $type = ShippingClassifier::fromNames(null, $carrier);
        $createdAt = (int) ($booking['create_time'] ?? 0) ?: null;

        return array_filter([
            'service_type' => $type,
            'shipping_courier' => ShippingClassifier::courier($carrier, null),
            'delivery_option' => $carrier ? mb_substr($carrier, 0, 120) : null,
            'ship_by_at' => ShippingClassifier::shopeeShipBy($type, (string) $carrier, (int) ($booking['ship_by_date'] ?? 0) ?: null, $createdAt),
            'ordered_at' => $createdAt ? Carbon::createFromTimestamp($createdAt) : null,
        ]);
    }
}
