<?php

namespace App\Console\Commands;

use App\Models\Transactions\Order;
use App\Services\ShopeeService;
use Illuminate\Console\Command;

/**
 * Isi ulang awb_code order Shopee dengan nomor resi asli (barcode label).
 * Sebelumnya awb_code berisi order_sn, sehingga scan resi di mobile gagal.
 *
 * Default dry-run; pakai --apply untuk menyimpan.
 */
class BackfillShopeeAwb extends Command
{
    protected $signature = 'shopee:backfill-awb
        {--apply : Simpan perubahan (tanpa ini hanya dry-run)}
        {--days=14 : Hanya order yang dibuat dalam N hari terakhir}
        {--limit=500 : Maksimal order yang diproses}';

    protected $description = 'Backfill awb_code order Shopee dengan tracking number asli';

    public function handle(ShopeeService $shopeeService)
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'Mode: APPLY' : 'Mode: DRY-RUN (tambahkan --apply untuk menyimpan)');

        $orders = Order::with(['online_store', 'marketplace'])
            ->whereHas('marketplace', fn ($q) => $q->where('code', 'shopee'))
            ->whereIn('status', ['ready_to_pickup', 'wait_courier', 'shipped'])
            ->withoutUnmatchedBookings()
            ->where('created_at', '>=', now()->subDays(max(1, (int) $this->option('days'))))
            ->where(fn ($q) => $q->whereNull('awb_code')
                ->orWhere('awb_code', '')
                ->orWhereColumn('awb_code', 'order_sn'))
            ->limit((int) $this->option('limit'))
            ->get();

        $this->info("Order kandidat: {$orders->count()}");

        $updated = $skipped = 0;

        foreach ($orders as $order) {
            $store = $order->online_store;
            if (!$store) {
                $skipped++;
                continue;
            }

            try {
                if ($store->isTokenExpired()) {
                    $shopeeService->setStore($store);
                    $shopeeService->refreshAccessToken();
                    $store->refresh();
                }
                $shopeeService->setStore($store);
                $tracking = $shopeeService->fetchTrackingNumber($order->order_sn);
            } catch (\Throwable $e) {
                $this->warn("{$order->order_sn}: {$e->getMessage()}");
                $skipped++;
                continue;
            }

            if (!$tracking) {
                $this->line("{$order->order_sn}: resi belum tersedia");
                $skipped++;
                continue;
            }

            $this->line("{$order->order_sn}: {$order->awb_code} -> {$tracking}");

            if ($apply) {
                $order->update(['awb_code' => $tracking]);
            }
            $updated++;
        }

        $this->info(($apply ? 'Diperbarui' : 'Akan diperbarui') . ": {$updated}, dilewati: {$skipped}");

        return 0;
    }
}
