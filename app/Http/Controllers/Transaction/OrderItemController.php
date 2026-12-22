<?php

namespace App\Http\Controllers\Transaction;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Models\Transactions\Order;
use App\Models\Transactions\OrderItem;
use Illuminate\Http\Request;

class OrderItemController extends Controller
{
    /**
     * Validate AWB code and return order details
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function validateAwb(Request $request)
    {
        $request->validate([
            'awb_code' => 'required|string'
        ]);

        $awbCode = trim($request->input('awb_code'));

        // Find order by AWB code; fall back to order_sn for labels whose barcode is the order number.
        // Some labels carry a combined barcode such as "XXXX(QIY)(SPXID...)", and the
        // scanner sends the longest code it sees, so try each part of the scan as well.
        $order = null;
        foreach (self::scanCandidates($awbCode) as $candidate) {
            $order = Order::where('awb_code', $candidate)
                ->with(['marketplace', 'online_store'])
                ->first()
                ?? Order::where('order_sn', $candidate)
                    ->with(['marketplace', 'online_store'])
                    ->first()
                ?? self::findByReservation($candidate);

            if ($order) {
                break;
            }
        }

        // Check if order exists
        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'AWB code tidak ditemukan dalam sistem'
            ], 404);
        }

        // The mobile app shows this message as is; on success it assumes anything
        // but ready_to_pickup was already prepared, so every refusal must happen here.
        $refusal = match (true) {
            in_array($order->status, [OrderStatus::CANCELLED, OrderStatus::RETURNED], true) =>
                "Order dengan status '{$order->status->value}' tidak bisa disiapkan.",
            (bool) $order->is_outbounded => 'Resi ini sudah disiapkan sebelumnya',
            $order->status === OrderStatus::READY_TO_SHIP && $order->booking_sn !== null =>
                'Pengiriman booking ini belum diatur. Atur dulu di Shopee Seller Center.',
            $order->status === OrderStatus::READY_TO_SHIP =>
                'Pengiriman order ini belum diatur. Atur dulu di menu Pesanan.',
            $order->status !== OrderStatus::READY_TO_PICKUP =>
                "Order dengan status '{$order->status->value}' tidak bisa disiapkan.",
            default => null,
        };

        if ($refusal !== null) {
            return response()->json([
                'success' => false,
                'message' => $refusal,
                'current_status' => $order->status->value
            ], 400);
        }

        // Return order details
        return response()->json([
            'success' => true,
            'message' => 'Order ditemukan dan valid',
            'data' => [
                'order' => [
                    'id' => $order->id,
                    'order_sn' => $order->order_sn,
                    'awb_code' => $order->awb_code,
                    'status' => $order->status,
                    'is_outbounded' => (bool) $order->is_outbounded,
                    'item_count' => $order->item_count,
                    'unique_item_count' => $order->unique_item_count,
                    'total_weight' => $order->total_weight,
                    'total_price' => $order->total_price,
                    'total_shipping' => $order->total_shipping,
                    'total_amount' => $order->total_amount,
                    'customer_name' => $order->customer_name,
                    'customer_phone' => $order->customer_phone,
                    'customer_address' => $order->customer_address,
                    'readytoship_at' => $order->readytoship_at,
                    'marketplace' => $order->marketplace ? [
                        'id' => $order->marketplace->id,
                        'name' => $order->marketplace->name,
                    ] : null,
                    'online_store' => $order->online_store ? [
                        'id' => $order->online_store->id,
                        'name' => $order->online_store->name,
                    ] : null,
                ]
            ]
        ], 200);
    }

    /**
     * Shopee "Pengiriman Kilat" labels print the booking number as "Reservasi",
     * sometimes without its last three characters.
     */
    private static function findByReservation(string $scan): ?Order
    {
        if (!preg_match('/^\d{6}[A-Z0-9]{10,}$/i', $scan)) {
            return null;
        }

        return Order::where(fn ($q) => $q->where('booking_sn', $scan)
                ->when(strlen($scan) === 16, fn ($q) => $q->orWhere('booking_sn', 'like', $scan . '___')))
            ->with(['marketplace', 'online_store'])
            ->first();
    }

    /**
     * The scanned value first, then (only if it holds separators) its parts:
     * the part that looks like a courier tracking number comes first, the rest
     * longest first. Parts shorter than 8 characters are ignored.
     *
     * @return string[]
     */
    private static function scanCandidates(string $scan): array
    {
        $candidates = [$scan];

        $parts = preg_split('/[^A-Za-z0-9]+/', $scan, -1, PREG_SPLIT_NO_EMPTY);
        if (count($parts) > 1) {
            $parts = array_values(array_unique(array_filter($parts, fn ($p) => strlen($p) >= 8)));
            usort($parts, function ($a, $b) {
                $aSpx = (int) preg_match('/^SPX[A-Z]{2}\d/i', $a);
                $bSpx = (int) preg_match('/^SPX[A-Z]{2}\d/i', $b);

                return [$bSpx, strlen($b)] <=> [$aSpx, strlen($a)];
            });
            $candidates = array_merge($candidates, $parts);
        }

        return array_values(array_unique($candidates));
    }

    /**
     * Get order items expanded by quantity
     * 
     * @param string $orderId
     * @return \Illuminate\Http\JsonResponse
     */
    public function getOrderItems($orderId)
    {
        // Find order
        $order = Order::find($orderId);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Order tidak ditemukan'
            ], 404);
        }

        // Get all order items
        $orderItems = OrderItem::where('order_id', $orderId)
            ->with('product')
            ->get()
            ->unique('id');

        // Expand items by quantity
        $expandedItems = [];

        foreach ($orderItems as $item) {
            // Create individual items based on quantity
            for ($i = 1; $i <= $item->quantity_purchased; $i++) {
                $expandedItems[] = [
                    'id' => $item->id,
                    'order_item_id' => $item->order_item_id,
                    'sku' => $item->sku,
                    'item_name' => $item->item_name,
                    'color' => $item->color,
                    'size' => $item->size,
                    'price' => $item->price,
                    'discounted_price' => $item->discounted_price,
                    'item_index' => $i,
                    'total_quantity' => $item->quantity_purchased,
                    'product' => $item->product ? [
                        'id' => $item->product->id,
                        'name' => $item->product->name,
                    ] : null,
                ];
            }
        }

        return response()->json([
            'success' => true,
            'message' => 'Order items berhasil diambil',
            'data' => [
                'order_id' => $orderId,
                'total_items' => count($expandedItems),
                'unique_items' => $orderItems->count(),
                'items' => $expandedItems,
                // Order name => barcode value, keyed by SkuAlias::normalize(); the app applies it after splitting bundles.
                'aliases' => \App\Models\MasterData\SkuAlias::map(),
            ]
        ], 200);
    }

    /**
     * Validate product barcode during scanning
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function validateProductBarcode(Request $request)
    {
        $request->validate([
            'barcode' => 'required|string'
        ]);

        $barcode = $request->input('barcode');

        // Parse barcode format: {code_cmt}|{timestamp}|{sku}|{code_color}|{code_size}|{dozen_numbering}|{piece_numbering}
        $parts = explode('|', $barcode);

        if (count($parts) !== 7) {
            return response()->json([
                'success' => false,
                'message' => 'Format barcode tidak valid. Expected format: CMT|timestamp|SKU|COLOR|SIZE|dozen|piece'
            ], 400);
        }

        // Find product by barcode
        $product = \App\Models\MasterData\Product::pickForOutbound($barcode);

        // Check if product exists
        if (!$product) {
            return response()->json([
                'success' => false,
                'message' => 'Barcode tidak ditemukan dalam sistem'
            ], 404);
        }

        // Check if product is already soft-deleted (already scanned)
        if ($product->deleted_at !== null) {
            return response()->json([
                'success' => false,
                'message' => 'Produk dengan barcode ini sudah pernah di-scan sebelumnya',
                'scanned_at' => $product->deleted_at
            ], 400);
        }

        if (!$product->isInSmallWarehouse()) {
            return response()->json([
                'success' => false,
                'message' => 'Barang ini belum ada di rak Gudang Kecil. Mutasi dulu, baru scan outbound.'
            ], 400);
        }

        // Return product details
        return response()->json([
            'success' => true,
            'message' => 'Barcode valid dan produk tersedia',
            'data' => [
                'product' => [
                    'id' => $product->id,
                    'barcode' => $product->barcode,
                    'model_id' => $product->model_id,
                    'rack_id' => $product->rack_id,
                    'series' => $product->series,
                ],
                // Saran FIFO: seri yang lebih lama dari barcode ini dan masih ada stok.
                // Hanya informasi, tidak memblokir pengambilan.
                'older_series' => $this->olderSeriesInStock($product),
            ]
        ], 200);
    }

    /**
     * Seri yang lebih lama (untuk model + warna + size yang sama) dan masih ada stok,
     * diurutkan dari yang paling lama.
     */
    private function olderSeriesInStock(\App\Models\MasterData\Product $product): array
    {
        if ($product->series === null || $product->series === '') {
            return [];
        }

        $rows = \App\Models\MasterData\Product::query()
            ->with('rack:id,code')
            ->where('model_id', $product->model_id)
            ->where('color_id', $product->color_id)
            ->where('size_id', $product->size_id)
            ->whereNotNull('series')
            ->where('series', '<>', $product->series)
            ->selectRaw('series, rack_id, COUNT(*) as qty')
            ->groupBy('series', 'rack_id')
            ->get();

        $isOlder = fn($series) => is_numeric($series) && is_numeric($product->series)
            ? (float) $series < (float) $product->series
            : strcmp((string) $series, (string) $product->series) < 0;

        return $rows
            ->filter(fn($row) => $isOlder($row->series))
            ->groupBy('series')
            ->map(fn($group, $series) => [
                'series' => (string) $series,
                'qty' => (int) $group->sum('qty'),
                'racks' => $group->map(fn($r) => $r->rack?->code)->filter()->unique()->values()->all(),
            ])
            ->sortBy(fn($item) => is_numeric($item['series']) ? (float) $item['series'] : $item['series'])
            ->values()
            ->all();
    }
}
