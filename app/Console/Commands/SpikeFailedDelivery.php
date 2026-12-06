<?php

namespace App\Console\Commands;

use App\Models\MasterData\OnlineStore;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Phase 0 spike for the "Pengantaran Gagal" tracking feature.
 *
 * READ-ONLY by design:
 *  - never refreshes or saves a token (refresh tokens rotate; refreshing here could break the live sync),
 *  - never writes to the database,
 *  - only GET calls (plus TikTok's order *search*, which is a read),
 *  - recipient / buyer personal data is redacted before printing or saving.
 *
 * Usage:
 *   php artisan marketplace:spike-failed-delivery --tiktok=5764... --tiktok=5765...
 *   php artisan marketplace:spike-failed-delivery --shopee=2409177JCSRTEU
 *   php artisan marketplace:spike-failed-delivery --tiktok-scan-days=14
 */
class SpikeFailedDelivery extends Command
{
    protected $signature = 'marketplace:spike-failed-delivery
        {--tiktok=* : TikTok order ID(s) to inspect}
        {--shopee=* : Shopee order_sn(s) to inspect}
        {--store= : Online store id to use (default: first usable TikTok / Shopee store)}
        {--tiktok-scan-days= : Also list orders updated in the last N days (status overview, max 3 pages)}
        {--out= : File to save the raw (redacted) JSON to (default: storage/app/spike/failed-delivery-<time>.json)}';

    protected $description = 'Read-only spike: dump raw tracking/package data from TikTok Shop and Shopee for failed-delivery orders';

    /** Keys whose values are personal data and must not leave the server. */
    private const REDACT = [
        'recipient_address', 'buyer_email', 'buyer_message', 'buyer_username', 'buyer_user_id',
        'phone_number', 'phone', 'full_address', 'address_detail', 'address_line1', 'address_line2',
        'message_to_seller', 'user_id',
    ];

    private array $result = [];

    public function handle(): int
    {
        $tiktokIds = array_filter((array) $this->option('tiktok'));
        $shopeeIds = array_filter((array) $this->option('shopee'));
        $scanDays = (int) $this->option('tiktok-scan-days');

        if (!$tiktokIds && !$shopeeIds && !$scanDays) {
            $this->error('Give at least one of --tiktok=, --shopee= or --tiktok-scan-days=.');

            return self::FAILURE;
        }

        $exit = self::SUCCESS;

        if ($tiktokIds || $scanDays) {
            $exit = $this->runTiktok($tiktokIds, $scanDays) ?: $exit;
        }
        if ($shopeeIds) {
            $exit = $this->runShopee($shopeeIds) ?: $exit;
        }

        $this->save();

        return $exit;
    }

    // ------------------------------------------------------------------ TikTok

    private function runTiktok(array $orderIds, int $scanDays): int
    {
        $store = $this->pickStore('tiktok');
        if (!$store) {
            $this->error('TikTok: no usable store found.');

            return self::FAILURE;
        }
        if ($this->tokenExpired($store)) {
            $this->error("TikTok [{$store->store_name}]: access token expired. Not refreshing on purpose; run the normal sync/refresh first, then retry.");

            return self::FAILURE;
        }
        $this->info("TikTok store: {$store->store_name}");

        $cipher = (string) $store->shop_cipher;
        if ($cipher === '') {
            $shops = $this->tiktok($store, 'GET', '/authorization/202309/shops', []);
            $cipher = (string) ($shops['data']['shops'][0]['cipher'] ?? '');
            $this->result['tiktok']['shops_lookup'] = $shops;
            if ($cipher === '') {
                $this->error('TikTok: could not resolve shop_cipher.');

                return self::FAILURE;
            }
        }

        foreach ($orderIds as $id) {
            $this->line("--- TikTok order {$id}");
            $detail = $this->tiktok($store, 'GET', '/order/202507/orders', ['ids' => $id, 'shop_cipher' => $cipher]);
            $tracking = $this->tiktok($store, 'GET', "/fulfillment/202309/orders/{$id}/tracking", ['shop_cipher' => $cipher]);

            $packages = [];
            foreach (($detail['data']['orders'][0]['packages'] ?? []) as $pkg) {
                $pid = (string) ($pkg['id'] ?? '');
                if ($pid !== '') {
                    $packages[$pid] = $this->tiktok($store, 'GET', "/fulfillment/202309/packages/{$pid}", ['shop_cipher' => $cipher]);
                }
            }

            $this->result['tiktok']['orders'][$id] = [
                'order_detail' => $detail,
                'tracking' => $tracking,
                'packages' => $packages,
            ];
            $o = $detail['data']['orders'][0] ?? [];
            $this->line('status=' . ($o['status'] ?? '?') . ' | cancel_reason=' . ($o['cancel_reason'] ?? '-')
                . ' | tracking events=' . count($tracking['data']['tracking'] ?? $tracking['data']['events'] ?? []));
        }

        if ($scanDays > 0) {
            $this->scanTiktok($store, $cipher, $scanDays);
        }

        return self::SUCCESS;
    }

    private function scanTiktok(OnlineStore $store, string $cipher, int $days): void
    {
        $this->line("--- TikTok scan, last {$days} day(s)");
        $now = time();
        $body = ['update_time_ge' => $now - $days * 86400, 'update_time_lt' => $now];
        $token = null;
        $counts = [];
        $rows = [];

        for ($page = 0; $page < 3; $page++) {
            $params = ['shop_cipher' => $cipher, 'page_size' => 100, 'sort_field' => 'create_time', 'sort_order' => 'DESC'];
            if ($token) {
                $params['page_token'] = $token;
            }
            $res = $this->tiktok($store, 'POST', '/order/202309/orders/search', $params, $body);
            foreach (($res['data']['orders'] ?? []) as $o) {
                $key = ($o['status'] ?? '?') . ' / ' . ($o['cancel_reason'] ?? '-');
                $counts[$key] = ($counts[$key] ?? 0) + 1;
                if (count($rows) < 300) {
                    $rows[] = [
                        'id' => $o['id'] ?? null,
                        'status' => $o['status'] ?? null,
                        'cancel_reason' => $o['cancel_reason'] ?? null,
                        'cancellation_initiator' => $o['cancellation_initiator'] ?? null,
                        'tracking_number' => $o['tracking_number'] ?? null,
                        'shipping_provider' => $o['shipping_provider'] ?? null,
                        'update_time' => $o['update_time'] ?? null,
                    ];
                }
            }
            $token = $res['data']['next_page_token'] ?? null;
            if (!$token) {
                break;
            }
        }

        arsort($counts);
        $this->result['tiktok']['scan'] = ['status_counts' => $counts, 'rows' => $rows];
        foreach ($counts as $k => $n) {
            $this->line(sprintf('%5d  %s', $n, $k));
        }
    }

    /** Signed TikTok call with the stored token. Returns decoded JSON or an error array. */
    private function tiktok(OnlineStore $store, string $method, string $path, array $query, ?array $body = null): array
    {
        $secret = (string) ($store->client_secret ?: config('marketplace.tiktok_shop.app_secret'));
        $params = array_merge([
            'app_key' => (string) ($store->api_key ?: config('marketplace.tiktok_shop.app_key')),
            'timestamp' => time(),
        ], $query);

        $signParams = $params;
        ksort($signParams);
        $str = '';
        foreach ($signParams as $k => $v) {
            $str .= $k . $v;
        }
        $payload = $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $params['sign'] = hash_hmac('sha256', $secret . $path . $str . $payload . $secret, $secret);

        $url = rtrim((string) config('marketplace.tiktok_shop.base_url'), '/') . $path;
        try {
            $client = Http::timeout(30)->withHeaders([
                'x-tts-access-token' => (string) $store->access_token,
                'Content-Type' => 'application/json',
            ]);
            $response = $method === 'POST'
                ? $client->post($url . '?' . http_build_query($params), $body ?? [])
                : $client->get($url, $params);

            return $response->json() ?? ['http_status' => $response->status(), 'body' => $response->body()];
        } catch (Throwable $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    // ------------------------------------------------------------------ Shopee

    private function runShopee(array $orderSns): int
    {
        $store = $this->pickStore('shopee');
        if (!$store) {
            $this->error('Shopee: no usable store found.');

            return self::FAILURE;
        }
        if ($this->tokenExpired($store)) {
            $this->error("Shopee [{$store->store_name}]: access token expired. Not refreshing on purpose; run the normal sync/refresh first, then retry.");

            return self::FAILURE;
        }
        $this->info("Shopee store: {$store->store_name}");

        foreach ($orderSns as $sn) {
            $this->line("--- Shopee order {$sn}");
            $detail = $this->shopee($store, '/api/v2/order/get_order_detail', [
                'order_sn_list' => $sn,
                'response_optional_fields' => 'item_list,package_list,shipping_carrier,checkout_shipping_carrier,recipient_address',
            ]);

            $packageNumbers = [];
            foreach (($detail['response']['order_list'][0]['package_list'] ?? []) as $pkg) {
                if (!empty($pkg['package_number'])) {
                    $packageNumbers[] = (string) $pkg['package_number'];
                }
            }

            $tracking = [];
            foreach ($packageNumbers ?: [null] as $pn) {
                $q = ['order_sn' => $sn];
                if ($pn) {
                    $q['package_number'] = $pn;
                }
                $tracking[$pn ?? 'order'] = $this->shopee($store, '/api/v2/logistics/get_tracking_info', $q);
            }
            $trackingNumber = $this->shopee($store, '/api/v2/logistics/get_tracking_number', ['order_sn' => $sn]);

            $this->result['shopee']['orders'][$sn] = [
                'order_detail' => $detail,
                'tracking_info' => $tracking,
                'tracking_number' => $trackingNumber,
            ];
            $first = reset($tracking);
            $this->line('order_status=' . ($detail['response']['order_list'][0]['order_status'] ?? '?')
                . ' | logistics_status=' . ($first['response']['logistics_status'] ?? ($first['error'] ?? '?')));
        }

        return self::SUCCESS;
    }

    /** Signed Shopee GET with the stored token; never refreshes. */
    private function shopee(OnlineStore $store, string $path, array $query): array
    {
        $partnerId = (int) $store->client_id;
        $shopId = (int) ($store->shop_id ?: $store->store_code);
        $ts = time();
        $token = (string) $store->access_token;
        $sign = hash_hmac('sha256', $partnerId . $path . $ts . $token . $shopId, (string) $store->client_secret);

        $params = array_merge([
            'partner_id' => $partnerId,
            'timestamp' => $ts,
            'access_token' => $token,
            'shop_id' => $shopId,
            'sign' => $sign,
        ], $query);

        try {
            $response = Http::timeout(30)->get($store->marketplace->base_api_url . $path, $params);

            return $response->json() ?? ['http_status' => $response->status(), 'body' => $response->body()];
        } catch (Throwable $e) {
            return ['error' => true, 'message' => $e->getMessage()];
        }
    }

    // ----------------------------------------------------------------- helpers

    private function pickStore(string $kind): ?OnlineStore
    {
        if ($id = $this->option('store')) {
            return OnlineStore::with('marketplace')->find($id);
        }

        $query = OnlineStore::with('marketplace')->where('is_active', true)
            ->whereNotNull('access_token')->where('access_token', '!=', '');

        if ($kind === 'tiktok') {
            return $query->whereHas('marketplace', fn ($m) => $m->where('code', 'tiktok_shop')
                ->orWhereIn('alias', ['tiktok_shop', 'tiktok-shop']))->latest()->first();
        }

        // Shopee production only (skip sandbox).
        return $query->whereHas('marketplace', fn ($m) => $m->where('alias', 'shopee')
            ->orWhere('name', 'Shopee'))->latest()->first();
    }

    private function tokenExpired(OnlineStore $store): bool
    {
        return $store->access_token_expires_at && $store->access_token_expires_at->isPast();
    }

    private function redact(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $k => $v) {
            $out[$k] = is_string($k) && in_array($k, self::REDACT, true) ? '[redacted]' : $this->redact($v);
        }

        return $out;
    }

    private function save(): void
    {
        $path = $this->option('out') ?: storage_path('app/spike/failed-delivery-' . date('Ymd-His') . '.json');
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }
        file_put_contents($path, json_encode($this->redact($this->result), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $this->info("Saved (personal data redacted): {$path}");
    }
}
