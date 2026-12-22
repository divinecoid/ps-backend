<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use App\Models\MasterData\OnlineStore;
use App\Models\MasterData\Marketplace;
use Carbon\Carbon;

class ShopeeService
{
    /** How often to ask Shopee whether a label is ready, one second apart. */
    private const LABEL_ATTEMPTS = 15;

    protected ?OnlineStore $store = null;

    public function setStore(OnlineStore $store)
    {
        $this->store = $store;
    }

    protected function getStore(): OnlineStore
    {
        if (!$this->store) {
            // Try to find any Shopee store
            $this->store = OnlineStore::whereHas('marketplace', function ($q) {
                $q->where('name', 'Shopee')->orWhere('alias', 'shopee')->orWhere('alias', 'shopee_sandbox');
            })->first();

            if (!$this->store) {
                throw new \Exception("Shopee Store context not set and no default store found.");
            }
        }
        return $this->store;
    }

    /**
     * Generate Auth URL for Shopee Shop
     * 
     * @return string
     */
    public function generateAuthUrl()
    {
        $store = $this->getStore();
        // For Auth URL, we might need marketplace specific config if store is not fully setup
        // But assuming we have at least the marketplace/store record with credentials

        $host = $store->marketplace->base_api_url;
        $path = "/api/v2/shop/auth_partner";
        $partnerId = $store->client_id;
        $partnerKey = $store->client_secret;
        $redirectUrl = $store->redirect_uri;
        $timestamp = time();

        $baseString = sprintf("%s%s%s", $partnerId, $path, $timestamp);
        $sign = hash_hmac('sha256', $baseString, $partnerKey);

        $url = sprintf(
            "%s%s?partner_id=%s&timestamp=%s&sign=%s&redirect=%s",
            $host,
            $path,
            $partnerId,
            $timestamp,
            $sign,
            urlencode($redirectUrl . "?state=" . $this->makeAuthState($store)),
        );

        Log::info('Generated Shopee Auth URL', [
            'store_id' => $store->id,
            'store_name' => $store->store_name,
        ]);
        return $url;
    }

    /**
     * Common Request Handler with Auto-Refresh Token
     */
    private function request($method, $path, $params = [], $data = [])
    {
        $store = $this->getStore();

        $host = $store->marketplace->base_api_url;
        $partnerId = (int) $store->client_id;
        $partnerKey = $store->client_secret;
        $shopId = (int) ($store->shop_id ?? $store->store_code);

        // 1. Get Token & Prepare Params
        $accessToken = $store->access_token;
        if (!$accessToken) {
            throw new \Exception("Access token missing for store: " . $store->store_name);
        }

        $timestamp = time();

        // Base String Construction
        $baseString = sprintf("%s%s%s%s%s", $partnerId, $path, $timestamp, $accessToken, $shopId);
        $sign = hash_hmac('sha256', $baseString, $partnerKey);

        // Merge Common Params
        $commonParams = [
            'partner_id' => $partnerId,
            'timestamp' => $timestamp,
            'access_token' => $accessToken,
            'shop_id' => $shopId,
            'sign' => $sign
        ];
        $finalParams = array_merge($commonParams, $params);

        // 2. Execute Request
        $url = $host . $path;
        $response = null;

        try {
            if (strtoupper($method) === 'POST') {
                $response = Http::post($url . '?' . http_build_query($finalParams), $data);
            } else {
                $response = Http::get($url, $finalParams);
            }
        } catch (\Exception $e) {
            Log::error("Shopee API Exception: {$path}", ['message' => $e->getMessage()]);
            return ['error' => true, 'message' => $e->getMessage()];
        }

        // 3. Handle Token Expiration (Auto Refresh)
        // Shopee V2 typically returns "error": "error_auth" or similar for invalid token
        $json = $response->json();
        $isTokenError = false;

        // Check for common token errors
        if (isset($json['error']) && ($json['error'] === 'error_auth' || $json['error'] === 'invalid_access_token' || $json['error'] === 'invalid_acceess_token')) {
            $isTokenError = true;
        }
        // Also check if message contains "access_token" keywords just in case
        if (isset($json['message']) && stripos($json['message'], 'access_token') !== false) {
            $isTokenError = true;
        }

        if ($isTokenError) {
            Log::info("Shopee Token Expired/Invalid. Refreshing... Path: {$path}");
            try {
                $this->refreshAccessToken();

                // Retry with new token
                $store->refresh(); // Reload from DB
                $accessToken = $store->access_token;

                $timestamp = time();
                $baseString = sprintf("%s%s%s%s%s", $partnerId, $path, $timestamp, $accessToken, $shopId);
                $sign = hash_hmac('sha256', $baseString, $partnerKey);

                $finalParams['timestamp'] = $timestamp;
                $finalParams['access_token'] = $accessToken;
                $finalParams['sign'] = $sign;

                if (strtoupper($method) === 'POST') {
                    $response = Http::post($url . '?' . http_build_query($finalParams), $data);
                } else {
                    $response = Http::get($url, $finalParams);
                }

                return $response->json(); // Return retried response

            } catch (\Exception $e) {
                Log::error("Shopee Token Refresh & Retry Failed: {$path}", ['message' => $e->getMessage()]);
                return ['error' => true, 'message' => 'Token refresh failed: ' . $e->getMessage()];
            }
        }

        // 4. Handle General API Errors
        if ($response->failed()) {
            Log::error("Shopee API Failed: {$path}", ['body' => $response->body()]);
            return ['error' => true, 'message' => $response->body()];
        }

        return $json;
    }

    /**
     * Common Request Handler with Auto-Refresh Token but returns status false on error
     */
    private function requestWithStatus($method, $path, $params = [], $data = [])
    {
        $store = $this->getStore();

        $host = $store->marketplace->base_api_url;
        $partnerId = (int) $store->client_id;
        $partnerKey = $store->client_secret;
        $shopId = (int) ($store->shop_id ?? $store->store_code);

        // 1. Get Token & Prepare Params
        $accessToken = $store->access_token;
        if (!$accessToken) {
            throw new \Exception("Access token missing for store: " . $store->store_name);
        }

        $timestamp = time();

        // Base String Construction
        $baseString = sprintf("%s%s%s%s%s", $partnerId, $path, $timestamp, $accessToken, $shopId);
        $sign = hash_hmac('sha256', $baseString, $partnerKey);

        // Merge Common Params
        $commonParams = [
            'partner_id' => $partnerId,
            'timestamp' => $timestamp,
            'access_token' => $accessToken,
            'shop_id' => $shopId,
            'sign' => $sign
        ];
        $finalParams = array_merge($commonParams, $params);

        // 2. Execute Request
        $url = $host . $path;
        $response = null;

        try {
            if (strtoupper($method) === 'POST') {
                $response = Http::post($url . '?' . http_build_query($finalParams), $data);
            } else {
                $response = Http::get($url, $finalParams);
            }
        } catch (\Exception $e) {
            Log::error("Shopee API Exception: {$path}", ['message' => $e->getMessage()]);
            throw $e;
        }

        // 3. Handle Token Expiration (Auto Refresh)
        $json = $response->json();
        $isTokenError = false;

        // Check for common token errors
        if (isset($json['error']) && ($json['error'] === 'error_auth' || $json['error'] === 'invalid_access_token' || $json['error'] === 'invalid_acceess_token')) {
            $isTokenError = true;
        }
        if (isset($json['message']) && stripos($json['message'], 'access_token') !== false) {
            $isTokenError = true;
        }

        if ($isTokenError) {
            Log::info("Shopee Token Expired/Invalid. Refreshing... Path: {$path}");
            try {
                $this->refreshAccessToken();

                // Retry with new token
                $store->refresh(); // Reload from DB
                $accessToken = $store->access_token;

                $timestamp = time();
                $baseString = sprintf("%s%s%s%s%s", $partnerId, $path, $timestamp, $accessToken, $shopId);
                $sign = hash_hmac('sha256', $baseString, $partnerKey);

                $finalParams['timestamp'] = $timestamp;
                $finalParams['access_token'] = $accessToken;
                $finalParams['sign'] = $sign;

                if (strtoupper($method) === 'POST') {
                    $response = Http::post($url . '?' . http_build_query($finalParams), $data);
                } else {
                    $response = Http::get($url, $finalParams);
                }



            } catch (\Exception $e) {
                Log::error("Shopee Token Refresh & Retry Failed: {$path}", ['message' => $e->getMessage()]);
                throw new \Exception('Token refresh failed: ' . $e->getMessage());
            }
        }

        return $response;
    }

    /**
     * Get Order List from Shopee
     * 
     * @param int $timeFrom
     * @param int $timeTo
     * @param int $pageSize
     * @param string $cursor
     * @return array
     */
    public function getOrderList($timeFrom, $timeTo, $pageSize = 50, $cursor = "")
    {
        $path = "/api/v2/order/get_order_list";
        $params = [
            // update_time: perubahan status order lama ikut terambil, bukan hanya order baru
            'time_range_field' => 'update_time',
            'time_from' => $timeFrom,
            'time_to' => $timeTo,
            'page_size' => $pageSize,
        ];
        // Only include cursor if present to avoid invalid cursor errors
        if (!empty($cursor)) {
            $params['cursor'] = $cursor;
        }

        return $this->request('GET', $path, $params);
    }

    /** Bookings (advance fulfilment) changed in the period; at most 15 days at once. */
    public function getBookingList($timeFrom, $timeTo, $pageSize = 100, $cursor = '')
    {
        $params = [
            'time_range_field' => 'update_time',
            'time_from' => $timeFrom,
            'time_to' => $timeTo,
            'page_size' => $pageSize,
        ];
        if (!empty($cursor)) {
            $params['cursor'] = $cursor;
        }

        return $this->request('GET', '/api/v2/order/get_booking_list', $params);
    }

    /** @param string[] $bookingSnList at most 50 */
    public function getBookingDetail(array $bookingSnList)
    {
        return $this->request('GET', '/api/v2/order/get_booking_detail', [
            'booking_sn_list' => implode(',', $bookingSnList),
            'response_optional_fields' => 'item_list,recipient_address,shipping_carrier',
        ]);
    }

    /** Resi of a booking, or null when Shopee has none yet or the call fails. */
    public function fetchBookingTrackingNumber(string $bookingSn): ?string
    {
        try {
            $res = $this->request('GET', '/api/v2/logistics/get_booking_tracking_number', ['booking_sn' => $bookingSn]);
        } catch (\Throwable $e) {
            return null;
        }

        if (!empty($res['error'])) {
            return null;
        }

        $tracking = trim((string) ($res['response']['tracking_number'] ?? ''));

        return $tracking !== '' ? $tracking : null;
    }

    /**
     * Get Order Detail from Shopee
     * 
     * @param array $orderSnList
     * @return array
     */
    public function getOrderDetail(array $orderSnList)
    {
        $path = "/api/v2/order/get_order_detail";
        $params = [
            'order_sn_list' => implode(',', $orderSnList),
            'response_optional_fields' => 'item_list,message_to_seller,buyer_username,total_amount,recipient_address,estimated_shipping_fee,actual_shipping_fee,shipping_carrier,checkout_shipping_carrier,package_list,pay_time'
        ];

        return $this->request('GET', $path, $params);
    }

    /**
     * Get Shipping Parameter
     * 
     * @param string $orderSn
     * @return array
     */
    public function getShippingParameter($orderSn)
    {
        $path = "/api/v2/logistics/get_shipping_parameter";
        $params = ['order_sn' => $orderSn];

        try {
            $response = $this->requestWithStatus('GET', $path, $params);
            $json = $response->json() ?? [];

            $isSuccess = $response->successful() && empty($json['error']);

            return [
                'success' => $isSuccess,
                'data' => $json
            ];
        } catch (\Exception $e) {
            return [
                'success' => false,
                'data' => [
                    'error' => 'exception',
                    'message' => $e->getMessage()
                ]
            ];
        }
    }

    /**
     * Ship Order (Request Pickup)
     * 
     * @param string $orderSn
     * @param array $pickupData ['address_id' => ..., 'pickup_time_id' => ...]
     * @return array
     */
    public function shipOrder($orderSn, $pickupData)
    {
        \App\Support\MarketplaceGuard::assertWritable('Shopee ship_order');
        $path = "/api/v2/logistics/ship_order";
        $pickup = ['address_id' => (int) $pickupData['address_id']];
        // Instant couriers may offer no time slot: they come once the order is arranged.
        if (!empty($pickupData['pickup_time_id'])) {
            $pickup['pickup_time_id'] = $pickupData['pickup_time_id'];
        }
        $data = [
            'order_sn' => $orderSn,
            'pickup' => $pickup,
        ];

        return $this->request('POST', $path, [], $data);
    }

    /**
     * Ship Order (Dropoff)
     * 
     * @param string $orderSn
     * @param array $dropoffData
     * @return array
     */
    public function shipOrderDropoff($orderSn, $dropoffData)
    {
        \App\Support\MarketplaceGuard::assertWritable('Shopee ship_order (dropoff)');
        $path = "/api/v2/logistics/ship_order";
        $data = [
            'order_sn' => $orderSn,
            'dropoff' => $dropoffData
        ];

        return $this->request('POST', $path, [], $data);
    }

    /**
     * Get Tracking Number
     *
     * @param string $orderSn
     * @return array
     */
    public function getTrackingNumber($orderSn)
    {
        $path = "/api/v2/logistics/get_tracking_number";
        return $this->request('GET', $path, ['order_sn' => $orderSn]);
    }

    /**
     * Courier tracking of an order: response.logistics_status (e.g.
     * LOGISTICS_DELIVERY_FAILED) and response.tracking_info[] events.
     */
    public function getTrackingInfo($orderSn, ?string $packageNumber = null)
    {
        $params = ['order_sn' => $orderSn];
        if ($packageNumber) {
            $params['package_number'] = $packageNumber;
        }

        return $this->request('GET', '/api/v2/logistics/get_tracking_info', $params);
    }

    /**
     * The tracking number (nomor resi, same as the label barcode) or null when
     * Shopee has none yet (shipment not arranged) or the call fails.
     */
    public function fetchTrackingNumber($orderSn): ?string
    {
        try {
            $res = $this->getTrackingNumber($orderSn);
        } catch (\Throwable $e) {
            return null;
        }

        if (!empty($res['error'])) {
            return null;
        }

        $tracking = trim((string) ($res['response']['tracking_number'] ?? ''));

        return $tracking !== '' ? $tracking : null;
    }

    /**
     * The label format Shopee recommends for this order. It differs per courier,
     * e.g. NORMAL_AIR_WAYBILL or THERMAL_AIR_WAYBILL.
     */
    public function getShippingDocumentType($orderSn): string
    {
        $res = $this->request('POST', '/api/v2/logistics/get_shipping_document_parameter', [], [
            'order_list' => [['order_sn' => $orderSn]],
        ]);

        return $res['response']['result_list'][0]['suggest_shipping_document_type'] ?? 'NORMAL_AIR_WAYBILL';
    }

    /** Progress of a label Shopee is creating: status READY, PROCESSING or FAILED. */
    public function getShippingDocumentResult($orderSn, string $type): array
    {
        $res = $this->request('POST', '/api/v2/logistics/get_shipping_document_result', [], [
            'order_list' => [['order_sn' => $orderSn, 'shipping_document_type' => $type]],
        ]);

        return $res['response']['result_list'][0] ?? [];
    }

    /**
     * Create Shipping Document
     *
     * @param string $orderSn
     * @param string|null $shippingDocumentType null = the format Shopee recommends
     * @return array
     */
    public function createShippingDocument($orderSn, $shippingDocumentType = null)
    {
        $res = $this->getTrackingNumber($orderSn);
        if (isset($res['error']) && !empty($res['error'])) {
            return $res;
        }

        $response = $res['response'] ?? null;
        if (!$response || empty($response['tracking_number'])) {
            throw new \Exception("Gagal mendapatkan nomor resi/tracking untuk pesanan " . $orderSn . ". Harap pastikan Anda sudah melakukan \"Atur Pengiriman\" (Arrange Shipment) terlebih dahulu untuk pesanan ini di Shopee.");
        }

        $tracking_number = $response['tracking_number'];
        $path = "/api/v2/logistics/create_shipping_document";
        // Shopee reads the type per order; anywhere else it is ignored.
        $data = [
            'order_list' => [
                [
                    'order_sn' => $orderSn,
                    'tracking_number' => $tracking_number,
                    'shipping_document_type' => $shippingDocumentType ?: $this->getShippingDocumentType($orderSn),
                ]
            ]
        ];
        
        $res = $this->request('POST', $path, [], $data);
        
        // Parse Shopee specific errors in result_list
        if (isset($res['response']['result_list'][0]['fail_error']) && !empty($res['response']['result_list'][0]['fail_error'])) {
            $fail = $res['response']['result_list'][0];
            if ($fail['fail_error'] === 'logistics.package_can_not_print') {
                throw new \Exception("Gagal membuat dokumen resi Shopee: Resi belum bisa dicetak saat ini. Harap lakukan \"Atur Pengiriman\" (Arrange Shipment) terlebih dahulu untuk pesanan ini di Shopee.");
            }
            throw new \Exception("Gagal membuat dokumen resi Shopee: " . ($fail['fail_message'] ?? 'Error') . " (Kode: " . $fail['fail_error'] . ")");
        }

        return $res;
    }


    /**
     * Shopee creates labels in the background, so one can only be downloaded
     * after it reports READY. Creates the label first when there is none.
     */
    private function prepareShippingDocument($orderSn, string $type): void
    {
        $result = $this->getShippingDocumentResult($orderSn, $type);
        $status = $result['status'] ?? null;
        if ($status === 'READY') {
            return;
        }

        if ($status !== 'PROCESSING') {
            $created = $this->createShippingDocument($orderSn, $type);
            if (!empty($created['error'])) {
                throw new \Exception('Gagal membuat dokumen resi Shopee: ' . ($created['message'] ?? $created['error']));
            }
        }

        for ($attempt = 1; $attempt <= self::LABEL_ATTEMPTS; $attempt++) {
            Sleep::for(1)->second();

            $result = $this->getShippingDocumentResult($orderSn, $type);
            $status = $result['status'] ?? null;
            if ($status === 'READY') {
                return;
            }
            if ($status === 'FAILED') {
                $reason = $result['fail_message'] ?? $result['fail_error'] ?? 'tanpa keterangan';
                throw new \Exception("Shopee gagal membuat resi pesanan {$orderSn}: {$reason}");
            }
        }

        Log::warning('Shopee shipping document not ready in time', ['order_sn' => $orderSn, 'type' => $type, 'result' => $result]);
        throw new \Exception('Resi masih diproses Shopee. Coba cetak lagi beberapa saat lagi.');
    }

    /**
     * Download Shipping Document
     * 
     * @param string $orderSn
     * @param string|null $shippingDocumentType null = the format Shopee recommends
     * @return string (Binary content of the PDF)
     */
    public function downloadShippingDocument($orderSn, $shippingDocumentType = null)
    {
        $store = $this->getStore();
        $shippingDocumentType = $shippingDocumentType ?: $this->getShippingDocumentType($orderSn);
        $this->prepareShippingDocument($orderSn, $shippingDocumentType);

        $execute = function () use ($store, $orderSn, $shippingDocumentType) {
            $host = $store->marketplace->base_api_url;
            $path = "/api/v2/logistics/download_shipping_document";
            $partnerId = (int) $store->client_id;
            $partnerKey = $store->client_secret;
            $shopId = (int) ($store->shop_id ?? $store->store_code);
            $accessToken = $store->access_token;
            $timestamp = time();

            $baseString = sprintf("%s%s%s%s%s", $partnerId, $path, $timestamp, $accessToken, $shopId);
            $sign = hash_hmac('sha256', $baseString, $partnerKey);

            $params = [
                'partner_id' => (int) $partnerId,
                'timestamp' => $timestamp,
                'access_token' => $accessToken,
                'shop_id' => (int) $shopId,
                'sign' => $sign
            ];

            $data = [
                'shipping_document_type' => $shippingDocumentType,
                'order_list' => [
                    ['order_sn' => $orderSn]
                ]
            ];

            return Http::post($host . $path . '?' . http_build_query($params), $data);
        };

        try {
            $response = $execute();
            $body = $response->body();
            $contentType = $response->header('Content-Type');

            // Check if response is JSON (error) or Binary (PDF)
            $isJson = false;
            $json = [];

            if (strpos($contentType, 'application/json') !== false || substr(trim($body), 0, 1) === '{') {
                $json = $response->json();
                $isJson = true;
            }

            // Handle Token Error
            $isTokenError = false;
            if ($isJson) {
                $errorCode = $json['error'] ?? $json['err_code'] ?? null;
                if (in_array($errorCode, ['error_auth', 'invalid_access_token', 'invalid_acceess_token'])) {
                    $isTokenError = true;
                }
                if (isset($json['message']) && stripos($json['message'], 'access_token') !== false) {
                    $isTokenError = true;
                }
            }

            if ($isTokenError) {
                Log::info("Shopee Token Expired/Invalid during Download. Refreshing...");
                $this->refreshAccessToken();
                $store->refresh();

                // Retry
                $response = $execute();
                $body = $response->body();
                // Re-evaluate JSON after retry
                if (strpos($response->header('Content-Type'), 'application/json') !== false || substr(trim($body), 0, 1) === '{') {
                    $json = $response->json();
                    $isJson = true;
                }
            }

            if ($response->failed() || ($isJson && (isset($json['error']) || isset($json['err_code'])) && !empty($json['error'] ?? $json['err_code']))) {
                $errorBody = $isJson ? json_encode($json) : $body;
                Log::error('Shopee downloadShippingDocument failed', ['body' => $errorBody]);
                throw new \Exception("Shopee API Error: " . $errorBody);
            }

            return $body; // Return raw content (likely PDF)

        } catch (\Exception $e) {
            Log::error('Shopee downloadShippingDocument exception', ['message' => $e->getMessage()]);
            throw $e;
        }
    }

    public function getChannelList()
    {
        $path = "/api/v2/logistics/get_channel_list";
        return $this->request('GET', $path);
    }

    /** How long a seller has to finish logging in and approving. */
    private const AUTH_STATE_TTL = 3600;

    /**
     * State sent through Shopee and back: names the store that started the
     * authorization, with an expiry, signed so that it cannot be forged.
     */
    public function makeAuthState(OnlineStore $store): string
    {
        $payload = $store->id . '.' . (now()->timestamp + self::AUTH_STATE_TTL);

        return $payload . '.' . $this->signAuthState($payload);
    }

    /**
     * Returns the store named by a state we issued, or null if it is forged or expired.
     */
    public function storeFromAuthState(string $state): ?OnlineStore
    {
        $parts = explode('.', $state);
        if (count($parts) !== 3) {
            return null;
        }

        [$storeId, $expires, $signature] = $parts;

        if (!hash_equals($this->signAuthState($storeId . '.' . $expires), $signature) || (int) $expires < now()->timestamp) {
            return null;
        }

        return OnlineStore::find($storeId);
    }

    private function signAuthState(string $payload): string
    {
        return hash_hmac('sha256', 'shopee-auth-state|' . $payload, (string) config('app.key'));
    }

    public function refreshAccessToken()
    {
        \App\Support\MarketplaceGuard::assertWritable('Shopee token refresh');
        $store = $this->getStore();

        $host = $store->marketplace->base_api_url;
        $path = "/api/v2/auth/access_token/get";
        $partnerId = (int) $store->client_id;
        $partnerKey = $store->client_secret;
        $shopId = (int) ($store->shop_id ?? $store->store_code);

        $refreshToken = $store->refresh_token;
        $timestamp = time();

        if (!$refreshToken) {
            throw new \Exception("No refresh token available");
        }

        $baseString = sprintf("%s%s%s", $partnerId, $path, $timestamp);
        $sign = hash_hmac('sha256', $baseString, $partnerKey);

        $params = [
            'partner_id' => (int) $partnerId,
            'timestamp' => $timestamp,
            'sign' => $sign
        ];

        $data = [
            'refresh_token' => $refreshToken,
            'partner_id' => (int) $partnerId,
            'shop_id' => $shopId
        ];

        $response = Http::post($host . $path . '?' . http_build_query($params), $data);
        if ($response->failed()) {
            Log::error('Shopee refreshAccessToken failed', ['body' => $response->body()]);
            // Attempt fallback via auth_code if refresh token expired
            $body = $response->body();
            if (stripos($body, 'refresh_token_expired') !== false) {
                $code = $store->auth_code ?? null;
                if ($code && $store->shop_id) {
                    try {
                        Log::warning('Refresh token expired. Attempting exchange via auth_code fallback...');
                        return $this->exchangeAuthCodeForToken($code, (int) $store->shop_id);
                    } catch (\Exception $e) {
                        throw new \Exception("Shopee API Error: refresh_token_expired; exchange via auth_code failed: " . $e->getMessage());
                    }
                }
            }
            throw new \Exception("Shopee API Error: " . $body);
        }

        $json = $response->json();
        if (isset($json['error']) && !empty($json['error'])) {
            // Handle explicit refresh_token_expired with fallback via auth_code
            if ($json['error'] === 'refresh_token_expired') {
                $code = $store->auth_code ?? null;
                if ($code && $store->shop_id) {
                    try {
                        Log::warning('Refresh token expired. Attempting exchange via auth_code fallback (JSON error path)...');
                        return $this->exchangeAuthCodeForToken($code, (int) $store->shop_id);
                    } catch (\Exception $e) {
                        throw new \Exception("refresh_token_expired; exchange via auth_code failed: " . $e->getMessage());
                    }
                }
            }
            throw new \Exception($json['message'] ?? 'Refresh token failed');
        }

        $store->update([
            'access_token' => $json['access_token'] ?? $store->access_token,
            'refresh_token' => $json['refresh_token'] ?? $store->refresh_token,
            'access_token_expires_at' => isset($json['expire_in']) ? now()->addSeconds($json['expire_in']) : $store->access_token_expires_at,
        ]);

        return $json;
    }

    public function exchangeAuthCodeForToken(string $code, ?int $shopId = null): array
    {
        \App\Support\MarketplaceGuard::assertWritable('Shopee token exchange');
        $store = $this->getStore();

        $host = $store->marketplace->base_api_url;
        $path = "/api/v2/auth/token/get";
        $partnerId = (int) $store->client_id;
        $partnerKey = $store->client_secret;
        $shopId = $shopId ?? (int) ($store->shop_id ?? $store->store_code);

        $timestamp = time();

        $baseString = sprintf("%s%s%s", $partnerId, $path, $timestamp);
        $sign = hash_hmac('sha256', $baseString, $partnerKey);

        $params = [
            'partner_id' => $partnerId,
            'timestamp' => $timestamp,
            'sign' => $sign,
        ];

        $data = [
            'code' => $code,
            'shop_id' => $shopId,
            'partner_id' => $partnerId,
        ];

        Log::info('Initiating Shopee exchangeAuthCodeForToken', [
            'store_id' => $store->id,
            'shop_id' => $shopId,
            'partner_id' => $partnerId,
        ]);

        $response = Http::post($host . $path . '?' . http_build_query($params), $data);

        // The response body holds the tokens, so only the status is logged
        Log::info('Shopee exchangeAuthCodeForToken HTTP response status', [
            'status' => $response->status(),
        ]);

        if ($response->failed()) {
            Log::error('Shopee exchangeAuthCodeForToken failed', ['body' => $response->body()]);
            throw new \Exception("Shopee API Error: " . $response->body());
        }

        $json = $response->json();
        if (!empty($json['error']) || empty($json['access_token'])) {
            throw new \Exception(($json['message'] ?? '') ?: 'Exchange auth code failed');
        }

        $accessExpireIn = isset($json['expire_in']) ? (int) $json['expire_in'] : null;
        $refreshExpireIn = isset($json['refresh_token_expire_in']) ? (int) $json['refresh_token_expire_in'] : null;

        $updated = $store->update([
            'access_token' => $json['access_token'] ?? $store->access_token,
            'refresh_token' => $json['refresh_token'] ?? $store->refresh_token,
            'access_token_expires_at' => $accessExpireIn ? Carbon::now()->addSeconds($accessExpireIn) : $store->access_token_expires_at,
            'refresh_token_expires_at' => $refreshExpireIn ? Carbon::now()->addSeconds($refreshExpireIn) : $store->refresh_token_expires_at,
        ]);

        $store->refresh();

        Log::info('Successfully exchanged Shopee auth code for tokens', [
            'store_id' => $store->id,
            'shop_id' => $shopId,
            'db_update_result' => $updated,
            'access_token_expires_at' => $store->access_token_expires_at,
            'refresh_token_expires_at' => $store->refresh_token_expires_at,
        ]);

        return $json;
    }
}
