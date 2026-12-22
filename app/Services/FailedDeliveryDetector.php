<?php

namespace App\Services;

use App\Enums\FailedDeliveryStatus;
use App\Enums\OrderStatus;
use App\Http\Services\TiktokShopService;
use App\Models\MasterData\OnlineStore;
use App\Models\Transactions\FailedDelivery;
use App\Models\Transactions\Order;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Finds orders the courier could not deliver ("Pengantaran Gagal") and records
 * them in trx_failed_deliveries. Neither marketplace has a "failed" order
 * status, so this reads the courier tracking of orders that are on the way.
 */
class FailedDeliveryDetector
{
    /**
     * TikTok tracking action_codes that mean the parcel will not reach the buyer.
     * Seen on production 2026-12-06: 40601 / 41801 / 41901 "can no longer be
     * delivered" (returned to seller), 70201 / 70202 return in progress.
     * Not included on purpose: 40801 (attempt failed, courier retries) and 20301
     * (failed pickup) can still recover.
     */
    public const TIKTOK_FAILURE_CODES = [40601, 41801, 41901, 70201, 70202];

    /** Shopee get_tracking_info logistics_status values (from Shopee docs; not yet seen on production). */
    public const SHOPEE_FAILURE_STATUSES = ['LOGISTICS_DELIVERY_FAILED'];

    private const LOOKBACK_DAYS = 30;
    private const BATCH_PER_STORE = 200;
    private const RECHECK_HOURS = 6;

    public function __construct(
        private readonly TiktokShopService $tiktok,
        private readonly ShopeeService $shopee,
    ) {
    }

    // ------------------------------------------------------------ classification

    /**
     * @param array $response Get Order Tracking response
     * @return array{code:string,reason:string,failed_at:Carbon,event:array}|null
     */
    public function classifyTiktok(array $response): ?array
    {
        $events = $response['data']['tracking'] ?? [];
        if (!is_array($events)) {
            return null;
        }

        $failures = array_values(array_filter(
            $events,
            fn($e) => is_array($e) && in_array((int) ($e['action_code'] ?? 0), self::TIKTOK_FAILURE_CODES, true),
        ));
        if (!$failures) {
            return null;
        }

        // The first failure is when delivery actually broke down.
        usort($failures, fn($a, $b) => ($a['update_time_millis'] ?? 0) <=> ($b['update_time_millis'] ?? 0));
        $first = $failures[0];

        return [
            'code' => (string) $first['action_code'],
            'reason' => (string) ($first['description'] ?? ''),
            'failed_at' => Carbon::createFromTimestampMs((int) ($first['update_time_millis'] ?? 0)),
            'event' => $first,
        ];
    }

    /**
     * @param array $response get_tracking_info response
     * @return array{code:string,reason:string,failed_at:Carbon,event:array}|null
     */
    public function classifyShopee(array $response): ?array
    {
        $body = $response['response'] ?? [];
        $status = (string) ($body['logistics_status'] ?? '');
        if (!in_array($status, self::SHOPEE_FAILURE_STATUSES, true)) {
            return null;
        }

        $events = array_values(array_filter($body['tracking_info'] ?? [], 'is_array'));
        usort($events, fn($a, $b) => ($b['update_time'] ?? 0) <=> ($a['update_time'] ?? 0));
        $latest = $events[0] ?? [];

        return [
            'code' => $status,
            'reason' => (string) ($latest['description'] ?? ''),
            'failed_at' => isset($latest['update_time']) ? Carbon::createFromTimestamp((int) $latest['update_time']) : now(),
            'event' => $latest,
        ];
    }

    // ------------------------------------------------------------------ scanning

    /** @return array{checked:int,found:int,errors:int} */
    public function scanAll(): array
    {
        $total = ['checked' => 0, 'found' => 0, 'errors' => 0];

        $stores = OnlineStore::with('marketplace')->where('is_active', true)
            ->whereNotNull('access_token')->where('access_token', '!=', '')->get();

        foreach ($stores as $store) {
            $name = strtolower(($store->marketplace->name ?? '') . ' ' . ($store->marketplace->alias ?? '') . ' ' . ($store->marketplace->code ?? ''));
            $kind = str_contains($name, 'tiktok') ? 'tiktok' : (str_contains($name, 'shopee') ? 'shopee' : null);
            if ($kind === null || str_contains($name, 'sandbox')) {
                continue;
            }

            try {
                $result = $this->scanStore($store, $kind);
            } catch (Throwable $e) {
                Log::error('[FailedDelivery] store scan failed', ['store_id' => $store->id, 'error' => $e->getMessage()]);
                $total['errors']++;
                continue;
            }
            foreach ($result as $key => $value) {
                $total[$key] += $value;
            }
        }

        return $total;
    }

    /** @return array{checked:int,found:int,errors:int} */
    public function scanStore(OnlineStore $store, string $kind): array
    {
        $result = ['checked' => 0, 'found' => 0, 'errors' => 0];
        $tiktok = $kind === 'tiktok' ? $this->tiktok->forStore($store) : null;
        if ($kind === 'shopee') {
            $this->shopee->setStore($store);
        }

        $orders = Order::where('online_store_id', $store->id)
            ->withoutUnmatchedBookings()
            ->whereIn('status', [OrderStatus::SHIPPED->value, OrderStatus::CANCELLED->value])
            ->whereNotNull('awb_code')->where('awb_code', '!=', '')
            ->whereRaw('COALESCE(ordered_at, created_at) >= ?', [now()->subDays(self::LOOKBACK_DAYS)])
            ->whereNotIn('id', fn($q) => $q->select('order_id')->from('trx_failed_deliveries'))
            ->orderByRaw('COALESCE(ordered_at, created_at)')
            ->cursor();

        foreach ($orders as $order) {
            if ($result['checked'] >= self::BATCH_PER_STORE) {
                break;
            }
            // Orders checked recently are skipped, so every run moves on to the next ones.
            $key = 'failed-delivery-check:' . $order->id;
            if (!Cache::add($key, 1, now()->addHours(self::RECHECK_HOURS))) {
                continue;
            }

            $result['checked']++;
            try {
                $failure = $kind === 'tiktok'
                    ? $this->classifyTiktok($tiktok->getOrderTracking((string) $order->order_sn))
                    : $this->classifyShopeeResponse($this->shopee->getTrackingInfo($order->order_sn));
            } catch (Throwable $e) {
                Cache::forget($key);
                $result['errors']++;
                Log::warning('[FailedDelivery] tracking call failed', ['order_sn' => $order->order_sn, 'error' => $e->getMessage()]);
                continue;
            }

            if ($failure) {
                $this->record($order, $failure);
                $result['found']++;
            }
        }

        return $result;
    }

    /** A Shopee call that came back as an error is reported, not silently treated as "fine". */
    private function classifyShopeeResponse(array $response): ?array
    {
        if (!empty($response['error']) && $response['error'] !== '-') {
            throw new \RuntimeException('Shopee: ' . ($response['message'] ?? $response['error']));
        }

        return $this->classifyShopee($response);
    }

    public function record(Order $order, array $failure): FailedDelivery
    {
        return FailedDelivery::firstOrCreate(
            ['order_id' => $order->id],
            [
                'marketplace_id' => $order->marketplace_id,
                'online_store_id' => $order->online_store_id,
                'order_sn' => $order->order_sn,
                'awb_code' => $order->awb_code,
                'customer_name' => $order->customer_name,
                'item_qty' => (int) $order->order_items()->sum('quantity_purchased'),
                'status' => FailedDeliveryStatus::PENDING,
                'failure_code' => $failure['code'],
                'failure_reason' => $failure['reason'],
                'last_event' => $failure['event'],
                'failed_at' => $failure['failed_at'],
                'detected_at' => now(),
            ],
        );
    }
}
