<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Transactions\Order;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Read-only export of marketplace orders for a mirror app (see config marketplace.mirror).
 * Only marketplace-side data leaves; warehouse workflow state (scans, outbound,
 * checker, label flags) stays local to each app.
 */
class OrderMirrorController extends Controller
{
    private const MAX_LIMIT = 200;

    public function index(Request $request): JsonResponse
    {
        $token = (string) config('marketplace.mirror.token');
        $given = (string) $request->bearerToken();

        // Disabled (404) until a token is configured; constant-time compare after.
        if ($token === '') {
            abort(404);
        }
        if (!hash_equals($token, $given)) {
            abort(401);
        }

        $since = $request->query('since', '1970-01-01 00:00:00');
        $afterId = (string) $request->query('after_id', '');
        $limit = min(self::MAX_LIMIT, max(1, (int) $request->query('limit', 100)));

        $query = Order::query()
            ->with(['order_items', 'online_store.marketplace'])
            ->where(function ($q) use ($since, $afterId) {
                $q->where('updated_at', '>', $since)
                    ->orWhere(fn ($same) => $same->where('updated_at', $since)->where('id', '>', $afterId));
            })
            ->orderBy('updated_at')
            ->orderBy('id');

        $orders = $query->limit($limit + 1)->get();
        $more = $orders->count() > $limit;
        $orders = $orders->take($limit);
        $last = $orders->last();

        return response()->json([
            'data' => $orders->map(fn (Order $o) => $this->present($o))->values(),
            'more' => $more,
            'next' => $last ? ['since' => $last->updated_at->format('Y-m-d H:i:s'), 'after_id' => $last->id] : null,
        ]);
    }

    private function present(Order $order): array
    {
        $store = $order->online_store;
        $marketplace = $store?->marketplace;

        return [
            'order_sn' => $order->order_sn,
            'booking_sn' => $order->booking_sn,
            'status' => $order->status?->value,
            'awb_code' => $order->awb_code,
            'total_price' => $order->total_price,
            'total_shipping' => $order->total_shipping,
            'total_amount' => $order->total_amount,
            'customer_name' => $order->customer_name,
            'customer_phone' => $order->customer_phone,
            'customer_address' => $order->customer_address,
            'item_count' => $order->item_count,
            'unique_item_count' => $order->unique_item_count,
            'service_type' => $order->service_type,
            'shipping_courier' => $order->shipping_courier,
            'delivery_option' => $order->delivery_option,
            'ship_by_at' => $order->ship_by_at?->format('Y-m-d H:i:s'),
            'ordered_at' => $order->ordered_at?->format('Y-m-d H:i:s'),
            'store' => $store ? [
                'store_code' => $store->store_code,
                'store_name' => $store->store_name,
                'marketplace' => $marketplace ? $marketplace->only(['code', 'name', 'alias', 'base_api_url']) : null,
            ] : null,
            'items' => $order->order_items->map(fn ($i) => $i->only([
                'order_item_id', 'sku', 'item_name', 'color', 'size', 'price', 'discounted_price', 'quantity_purchased',
            ]))->values(),
        ];
    }
}
