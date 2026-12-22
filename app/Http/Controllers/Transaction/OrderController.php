<?php

namespace App\Http\Controllers\Transaction;

use App\Http\Controllers\Controller;
use App\Http\Traits\CrudTrait;
use App\Http\Traits\MarketplaceApiTrait;
use App\Models\MasterData\Marketplace;
use App\Models\MasterData\OnlineStore;
use App\Models\MasterData\User;
use App\Models\Transactions\Order;
use App\Models\Transactions\OrderItem;
use App\Support\ShippingClassifier;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OrderController extends Controller
{
    use CrudTrait, MarketplaceApiTrait;

    private function structure()
    {
        return fn($data) => [
            'id' => $data->id,
            'order_sn' => $data->order_sn,
            'booking_sn' => $data->booking_sn,
            'awb_code' => $data->awb_code,
            'read_at' => $data->read_at?->utc()->toISOString(),
            'prepared_at' => $data->prepared_at?->utc()->toISOString(),
            'prepare_duration' => $data->prepare_duration,
            'readytoship_at' => $data->readytoship_at?->utc()->toISOString(),
            'readytoship_marketplace' => $data->readytoship_marketplace,
            'online_store_id' => $data->online_store_id,
            'online_store' => $data->online_store,
            'item_count' => $data->item_count,
            'unique_item_count' => $data->unique_item_count,
            'status' => $data->status,
            'total_weight' => $data->total_weight,
            'total_price' => $data->total_price,
            'total_shipping' => $data->total_shipping,
            'total_amount' => $data->total_amount,
            'preparist_user_id' => $data->preparist_user_id,
            'preparist_user' => $data->user ? ['id' => $data->user->id, 'name' => $data->user->name] : null,
            'customer_name' => $data->customer_name,
            'customer_phone' => $data->customer_phone,
            'customer_address' => $data->customer_address,
            'marketplace_id' => $data->marketplace_id,
            'marketplace' => $data->marketplace,
            'is_outbounded' => (bool) $data->is_outbounded,
            'is_label_printed' => (bool) $data->is_label_printed,
            'service_type' => $data->service_type,
            'service_type_label' => ShippingClassifier::LABELS[$data->service_type] ?? null,
            'shipping_courier' => $data->shipping_courier,
            'delivery_option' => $data->delivery_option,
            'ship_by_at' => $data->ship_by_at?->utc()->toISOString(),
            'ordered_at' => ($data->ordered_at ?? $data->created_at)?->utc()->toISOString(),
            'created_at' => $data->created_at?->utc()->toISOString()
        ];
    }

    public function index(Request $request)
    {
        $request->validate([
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d',
        ]);

        return $this->baseIndex(
            $request,
            Order::class,
            ['user:id,name'],
            ["marketplace_id", "order_sn", "awb_code", "status", "online_store_id", "service_type", "shipping_courier"],
            $this->structure(),
            function ($query) use ($request) {
                // The user picks WIB dates; the database holds UTC.
                foreach (['date_from' => '>=', 'date_to' => '<='] as $field => $operator) {
                    if ($date = $request->input($field)) {
                        $day = Carbon::parse($date, 'Asia/Jakarta');
                        $moment = $field === 'date_from' ? $day->startOfDay() : $day->endOfDay();
                        $query->whereRaw("COALESCE(trx_orders.ordered_at, trx_orders.created_at) {$operator} ?", [$moment->utc()->format('Y-m-d H:i:s')]);
                    }
                }

                $this->applyColumnFilters($query, $request);

                // A column the user sorts by wins over the default order.
                if ($request->filled('sort')) {
                    return;
                }

                // Priority sorting:
                // 1. ready_to_ship and ready_to_pickup (highest priority),
                //    instant first, then same day, by nearest deadline
                // 2. Other active statuses (pending, read, prepared, shipped, retry_ship)
                // 3. Completed/cancelled statuses (delivered, cancelled, returned) at bottom
                $query->orderByRaw("
                    CASE 
                        WHEN status IN ('ready_to_ship', 'ready_to_pickup') THEN 1
                        WHEN status IN ('pending', 'read', 'prepared', 'shipped', 'retry_ship') THEN 2
                        WHEN status IN ('delivered', 'cancelled', 'returned') THEN 3
                        ELSE 4
                    END ASC
                ")
                ->orderByRaw("
                    CASE
                        WHEN status NOT IN ('ready_to_ship', 'retry_ship', 'ready_to_pickup') OR is_outbounded = 1 THEN 3
                        WHEN service_type = 'instant' THEN 1
                        WHEN service_type = 'sameday' THEN 2
                        ELSE 3
                    END ASC
                ")
                ->orderByRaw("
                    CASE WHEN status IN ('ready_to_ship', 'retry_ship') AND service_type IN ('instant', 'sameday') THEN ship_by_at END ASC
                ")
                ->orderByRaw('COALESCE(trx_orders.ordered_at, trx_orders.created_at) DESC');
            },
            null
        );
    }

    /**
     * Filters chosen in the table's column headers. Lists arrive comma separated
     * (couriers with "|", their names are free text) and match any of the values.
     */
    private function applyColumnFilters($query, Request $request): void
    {
        $list = fn(string $key, string $separator = ',') => array_values(array_filter(
            explode($separator, (string) $request->input($key, '')),
            fn($value) => $value !== ''
        ));

        foreach ([
            'statuses' => ['trx_orders.status', ','],
            'marketplace_ids' => ['trx_orders.marketplace_id', ','],
            'online_store_ids' => ['trx_orders.online_store_id', ','],
            'service_types' => ['trx_orders.service_type', ','],
            'couriers' => ['trx_orders.shipping_courier', '|'],
        ] as $key => [$column, $separator]) {
            if ($values = $list($key, $separator)) {
                $query->whereIn($column, $values);
            }
        }

        // "none" stands for orders nobody is responsible for yet.
        if ($pics = $list('pic_ids')) {
            $query->where(function ($q) use ($pics) {
                $q->whereIn('trx_orders.preparist_user_id', array_diff($pics, ['none']));
                if (in_array('none', $pics, true)) {
                    $q->orWhereNull('trx_orders.preparist_user_id');
                }
            });
        }

        foreach (['order_sn_like' => 'trx_orders.order_sn', 'awb_like' => 'trx_orders.awb_code'] as $key => $column) {
            if ($request->filled($key)) {
                $query->where($column, 'LIKE', '%' . addcslashes(trim($request->input($key)), '%_\\') . '%');
            }
        }

        foreach (['items' => 'trx_orders.item_count', 'unique_items' => 'trx_orders.unique_item_count'] as $key => $column) {
            if ($request->filled("{$key}_min")) {
                $query->where($column, '>=', (int) $request->input("{$key}_min"));
            }
            if ($request->filled("{$key}_max")) {
                $query->where($column, '<=', (int) $request->input("{$key}_max"));
            }
        }

        foreach (['outbounded' => 'trx_orders.is_outbounded', 'label_printed' => 'trx_orders.is_label_printed'] as $key => $column) {
            if (in_array($request->input($key), ['0', '1'], true)) {
                // Rows from before these flags existed hold NULL, shown as "Belum".
                $query->whereRaw("COALESCE({$column}, 0) = ?", [(int) $request->input($key)]);
            }
        }
    }

    /** The values that actually occur on orders, for the column filters. */
    public function filterOptions()
    {
        $used = fn(string $column) => Order::whereNotNull($column)->distinct()->pluck($column);

        return $this->successResponse([
            'marketplaces' => Marketplace::withTrashed()->whereIn('id', $used('marketplace_id'))->orderBy('name')->get(['id', 'name']),
            // The same shop name exists once per marketplace, so the marketplace is part of the label.
            'online_stores' => OnlineStore::withTrashed()->with(['marketplace' => fn($q) => $q->withTrashed()])
                ->whereIn('id', $used('online_store_id'))->orderBy('store_name')->get(['id', 'store_name', 'marketplace_id'])
                ->map(fn($store) => [
                    'id' => $store->id,
                    'name' => $store->marketplace ? "{$store->store_name} ({$store->marketplace->name})" : $store->store_name,
                ]),
            'couriers' => Order::whereNotNull('shipping_courier')->distinct()->orderBy('shipping_courier')->pluck('shipping_courier'),
            'pics' => User::withTrashed()->whereIn('id', $used('preparist_user_id'))->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /** Couriers that appear on orders, for the list filter. */
    public function couriers()
    {
        return $this->successResponse(
            Order::whereNotNull('shipping_courier')->distinct()->orderBy('shipping_courier')->pluck('shipping_courier')
        );
    }


    public function show($id)
    {
        return $this->baseShow(
            Order::class,
            $id,
            ['order_items', 'marketplace', 'user:id,name'],
            $this->structure()
        );
    }

    public function store(Request $request)
    {
        return $this->baseStore(
            $request,
            Order::class,
            [
                'awb_code' => 'nullable|string|unique:trx_orders,awb_code|max:255',
                'read_at' => 'nullable|date',
                'prepared_at' => 'nullable|date',
                'prepare_duration' => 'nullable|integer|min:0',
                'readytoship_at' => 'nullable|date',
                'readytoship_marketplace' => 'nullable|string|max:255',
                'online_store_id' => 'required|exists:mdx_online_stores,id',
                'item_count' => 'required|integer|min:1',
                'unique_item_count' => 'required|integer|min:1',
                'status' => 'required|in:pending,read,prepared,ready_to_ship,shipped,delivered,cancelled,returned',
                'total_weight' => 'nullable|numeric|min:0',
                'total_price' => 'required|numeric|min:0',
                'total_shipping' => 'required|numeric|min:0',
                'total_amount' => 'required|numeric|min:0',
                'preparist_user_id' => 'required|exists:users,id',
                'customer_name' => 'required|string|max:255',
                'customer_phone' => 'nullable|string|max:50',
                'customer_address' => 'nullable|string|max:500',
                'marketplace_id' => 'nullable|exists:mdx_marketplaces,id',
            ],
            null
        );
    }

    public function update(Request $request, $id)
    {
        return $this->baseUpdate(
            $request,
            Order::class,
            $id,
            [
                'awb_code' => [
                    'nullable',
                    'string',
                    'max:255',
                    Rule::unique('trx_orders', 'awb_code')->ignore($id)
                ],
                'read_at' => 'nullable|date',
                'prepared_at' => 'nullable|date',
                'prepare_duration' => 'nullable|integer|min:0',
                'readytoship_at' => 'nullable|date',
                'readytoship_marketplace' => 'nullable|string|max:255',
                'online_store_id' => 'required|exists:mdx_online_stores,id',
                'item_count' => 'required|integer|min:1',
                'unique_item_count' => 'required|integer|min:1',
                'status' => 'required|in:pending,read,prepared,ready_to_ship,shipped,delivered,cancelled,returned',
                'total_weight' => 'nullable|numeric|min:0',
                'total_price' => 'required|numeric|min:0',
                'total_shipping' => 'required|numeric|min:0',
                'total_amount' => 'required|numeric|min:0',
                'preparist_user_id' => 'required|exists:users,id',
                'customer_name' => 'required|string|max:255',
                'customer_phone' => 'nullable|string|max:50',
                'customer_address' => 'nullable|string|max:500',
                'marketplace_id' => 'nullable|exists:mdx_marketplaces,id',
            ],
            null
        );
    }

    public function destroy($id)
    {
        return $this->baseDelete(
            Order::class,
            $id
        );
    }

    public function restore($id)
    {
        return $this->baseRestore(Order::class, $id);
    }

    public function multiDestroy(Request $request)
    {
        return $this->baseDelete(
            Order::class,
            $request->all()
        );
    }

    public function getLazadaOrder($id)
    {
        // $token = config('marketplace.lazada.access_token');
        $access_token = '50000700931sNGv7jlNVPtDZZI0ipQDuQg9jDRBlSTF1fb7d45egGMiXDHpIoTos';
        $baseUrl = config('marketplace.lazada.base_url');
        $app_key = config('marketplace.lazada.app_key');
        $timestamp = (int) (microtime(true) * 1000);

        $signinmethod = 'sha256';
        $sign = '31BB8D408663C84BBE6D2431147CD98BEC909BB6F185F2ACC098C36BD5352846';

        $response = $this->getMarketplaceData(
            $baseUrl,
            '/order/get',
            ['order_id' => (int) $id, 'app_key' => $app_key, 'timestamp' => $timestamp, 'sign_method' => $signinmethod, 'sign' => $sign],
            // $token
        );

        return response()->json($response, $response['success'] ? 200 : 500);
    }

    /**
     * Submit order preparation with scanned products
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function submitPreparation(Request $request)
    {
        try {
            $request->validate([
                'order_id' => 'required|exists:trx_orders,id',
                'prepared_at' => 'required|date',
                'order_items' => 'required|array|min:1',
                'order_items.*.id' => 'required|exists:trx_order_items,id',
                'order_items.*.scanned_barcodes' => 'required|array|min:1',
                'order_items.*.scanned_barcodes.*' => 'string',
            ]);

            // All or nothing: a failure half way must not leave stock taken for part of an order.
            return DB::transaction(fn() => $this->prepareOrder($request));
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Internal Server Error: ' . $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
                'trace' => $e->getTraceAsString()
            ], 500);
        }
    }

    /** Takes the scanned pieces out of stock and marks the order ready. Runs inside a transaction. */
    private function prepareOrder(Request $request)
    {
        $orderId = $request->input('order_id');
        $preparedAt = $request->input('prepared_at');
        $orderItemsInput = $request->input('order_items');

        // Find order; the lock makes a second submit of the same order wait for this one.
        $order = Order::lockForUpdate()->find($orderId);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Order tidak ditemukan'
            ], 404);
        }

        // Validate all barcodes per order item (check for concurrent deletions)
        $conflictingBarcodes = [];
        $itemsToProcess = []; // [ ['order_item_id' => ..., 'products' => [...]] ]
        $totalProductsScanned = 0;
        $seenBarcodes = [];

        foreach ($orderItemsInput as $itemInput) {
            $orderItemId = $itemInput['id'];
            $scannedBarcodes = $itemInput['scanned_barcodes'];

            // Verify the order item belongs to this order
            $orderItem = OrderItem::where('id', $orderItemId)
                ->where('order_id', $orderId)
                ->first();

            if (!$orderItem) {
                return response()->json([
                    'success' => false,
                    'message' => "Order item tidak ditemukan atau bukan milik order ini: $orderItemId"
                ], 404);
            }

            // Preparing an item again would take a second set of pieces out of stock.
            if ($orderItem->item_prepared_at !== null) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order ini sudah disiapkan sebelumnya'
                ], 409);
            }

            $productsForItem = [];

            foreach ($scannedBarcodes as $barcode) {
                if (isset($seenBarcodes[$barcode])) {
                    return response()->json([
                        'success' => false,
                        'message' => "Barcode dipakai dua kali: $barcode"
                    ], 422);
                }
                $seenBarcodes[$barcode] = true;

                $product = \App\Models\MasterData\Product::pickForOutbound($barcode, lock: true);

                if (!$product) {
                    return response()->json([
                        'success' => false,
                        'message' => "Barcode tidak ditemukan: $barcode"
                    ], 404);
                }

                if ($product->deleted_at !== null) {
                    $conflictingBarcodes[] = [
                        'order_item_id' => $orderItemId,
                        'barcode' => $barcode,
                        'deleted_at' => $product->deleted_at
                    ];
                } elseif (!$product->isInSmallWarehouse()) {
                    return response()->json([
                        'success' => false,
                        'message' => "Barang belum ada di rak Gudang Kecil. Mutasi dulu, baru scan outbound: $barcode"
                    ], 422);
                } else {
                    $productsForItem[] = $product;
                }
            }

            $itemsToProcess[] = [
                'order_item_id' => $orderItemId,
                'order_item' => $orderItem,
                'products' => $productsForItem,
            ];
            $totalProductsScanned += count($productsForItem);
        }

        // If there are conflicting barcodes, return error
        if (count($conflictingBarcodes) > 0) {
            return response()->json([
                'success' => false,
                'message' => 'Terdapat produk yang sudah di-scan oleh user lain. Silakan refresh dan scan ulang.',
                'conflicting_barcodes' => $conflictingBarcodes
            ], 409);
        }

        // All validations passed, proceed with associating products to order items and soft-delete
        $readyToShipAt = now();

        foreach ($itemsToProcess as $item) {
            $orderItem = $item['order_item'];

            foreach ($item['products'] as $product) {
                // Associate product to order item
                $orderItem->product_id = $product->id;
                $orderItem->save();

                // Soft-delete the product
                $product->delete();
            }

            // Mark order item as prepared
            $orderItem->item_prepared_at = $readyToShipAt;
            $orderItem->save();
        }

        // Calculate prepare_duration in seconds
        $preparedAtCarbon = \Carbon\Carbon::parse($preparedAt);
        $readyToShipAtCarbon = \Carbon\Carbon::parse($readyToShipAt);
        $prepareDuration = $preparedAtCarbon->diffInSeconds($readyToShipAtCarbon);

        // Update order
        $order->prepared_at = $preparedAt;
        $order->readytoship_at = $readyToShipAt;
        $order->prepare_duration = $prepareDuration;
        $order->is_outbounded = true;
        // Without an assignment, whoever prepared it owns it (history and daily statistics).
        $order->preparist_user_id ??= auth()->id();
        $order->save();

        return response()->json([
            'success' => true,
            'message' => 'Order berhasil diproses dan siap dikirim',
            'data' => [
                'order_id' => $orderId,
                'prepared_at' => $order->prepared_at,
                'readytoship_at' => $order->readytoship_at,
                'prepare_duration' => $order->prepare_duration,
                'is_outbounded' => $order->is_outbounded,
                'products_scanned' => $totalProductsScanned,
                'order_items_processed' => count($itemsToProcess),
            ]
        ], 200);
    }

    /** Active users an admin can pick as the PIC of an order. */
    public function picOptions()
    {
        return $this->successResponse(
            \App\Models\MasterData\User::orderBy('name')->get(['id', 'name'])
        );
    }

    /**
     * Admin sets (or clears, with a null user_id) the PIC of an order.
     * Only the responsible person changes; status and timestamps stay as they are.
     */
    public function setPic(Request $request, $id)
    {
        $request->validate(['user_id' => 'nullable|exists:users,id']);

        $order = Order::findOrFail($id);
        $order->preparist_user_id = $request->input('user_id');
        $order->save();
        $order->load('user:id,name');

        return response()->json([
            'success' => true,
            'message' => $order->user ? "PIC diubah menjadi {$order->user->name}" : 'PIC dikosongkan',
            'data' => $this->structure()($order),
        ], 200);
    }

    /** Admin sets (or clears, with a null user_id) the PIC of several orders at once. */
    public function setPicBulk(Request $request)
    {
        $request->validate([
            'order_ids' => 'required|array|min:1|max:500',
            'order_ids.*' => 'required|uuid',
            'user_id' => 'nullable|exists:users,id',
        ]);

        $count = Order::whereIn('id', $request->input('order_ids'))
            ->update(['preparist_user_id' => $request->input('user_id')]);
        $name = $request->filled('user_id')
            ? \App\Models\MasterData\User::whereKey($request->input('user_id'))->value('name')
            : null;

        return response()->json([
            'success' => true,
            'message' => $name ? "PIC {$count} order diubah menjadi {$name}" : "PIC {$count} order dikosongkan",
            'data' => ['updated' => $count],
        ], 200);
    }

    /**
     * Assign the order to the currently authenticated user (preparist)
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function assignToMe(Request $request)
    {
        $request->validate([
            'order_id' => 'required|exists:trx_orders,id',
        ]);

        $orderId = $request->input('order_id');
        $user = auth()->user();

        $order = Order::find($orderId);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Order tidak ditemukan'
            ], 404);
        }

        // Check if already assigned to someone else
        if ($order->preparist_user_id && $order->preparist_user_id !== $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Order sudah di-assign ke user lain'
            ], 400);
        }

        $order->preparist_user_id = $user->id;
        $order->read_at = now();
        $order->status = \App\Enums\OrderStatus::READ;
        $order->save();

        return response()->json([
            'success' => true,
            'message' => 'Order berhasil di-assign ke Anda',
            'data' => $this->structure()($order)
        ], 200);
    }

    /**
     * Get orders assigned to the currently authenticated user
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function assignedOrders(Request $request)
    {
        $user = auth()->user();
        $isPrepared = $request->query('is_prepared');

        return $this->baseIndex(
            $request,
            Order::class,
            [],
            ["marketplace_id", "awb_code", "status", "online_store_id"],
            $this->structure(),
            function ($query) use ($user, $isPrepared) {
                $query->where('preparist_user_id', $user->id);
                if ($isPrepared === 'true') {
                    $query->whereNotNull('prepared_at');
                } elseif ($isPrepared === 'false') {
                    $query->whereNull('prepared_at');
                }
            }
        );
    }

    /**
     * Unassign the order from the currently authenticated user
     * 
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function unassignOrder(Request $request)
    {
        $request->validate([
            'order_id' => 'required|exists:trx_orders,id',
        ]);

        $orderId = $request->input('order_id');
        $user = auth()->user();

        $order = Order::find($orderId);

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Order tidak ditemukan'
            ], 404);
        }

        if ($order->preparist_user_id !== $user->id) {
            return response()->json([
                'success' => false,
                'message' => 'Anda tidak memiliki otoritas untuk melempar order ini'
            ], 403);
        }

        $order->preparist_user_id = null;
        $order->read_at = null;
        $order->status = \App\Enums\OrderStatus::PENDING;
        $order->save();

        return response()->json([
            'success' => true,
            'message' => 'Order berhasil dilepas',
            'data' => $this->structure()($order)
        ], 200);
    }

    /**
     * Mark the order's label as printed
     * 
     * @param string $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function markAsPrinted($id)
    {
        $order = Order::findOrFail($id);
        $order->update(['is_label_printed' => true]);

        return response()->json([
            'success' => true,
            'message' => 'Order label marked as printed successfully',
            'data' => $this->structure()($order)
        ]);
    }
}
