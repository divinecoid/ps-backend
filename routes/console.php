<?php

use App\Jobs\FetchShopeeOrdersJob;
use App\Jobs\RefreshShopeeTokenJob;
use App\Jobs\DetectFailedDeliveriesJob;
use App\Jobs\FetchTiktokOrdersJob;
use App\Jobs\RefreshTiktokTokenJob;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Mirror app (test): orders are copied from prod; only the app holding the marketplace
// tokens (prod) may talk to Shopee/TikTok, because refreshing rotates the tokens.
if (config('marketplace.mirror.source_url')) {
    Schedule::command('orders:mirror-pull')
        ->cron('*/20 * * * *')
        ->withoutOverlapping()
        ->name('orders-mirror-pull')
        ->onOneServer();
} else {
    // Fetch Shopee orders every hour via Queue Job
    Schedule::job(new FetchShopeeOrdersJob(days: 1))
        ->hourly()
        ->withoutOverlapping()
        ->name('shopee-fetch-orders')
        ->onOneServer();

    // Refresh Shopee access token every day at 00:30 via Queue Job
    Schedule::job(new RefreshShopeeTokenJob())
        ->dailyAt('00:30')
        ->withoutOverlapping()
        ->name('shopee-refresh-token')
        ->onOneServer();

    // Fetch TikTok Shop orders every hour via Queue Job
    Schedule::job(new FetchTiktokOrdersJob(days: 1))
        ->hourly()
        ->withoutOverlapping()
        ->name('tiktok-fetch-orders')
        ->onOneServer();

    // Refresh TikTok Shop access token every day at 00:30 via Queue Job
    Schedule::job(new RefreshTiktokTokenJob())
        ->dailyAt('00:30')
        ->withoutOverlapping()
        ->name('tiktok-refresh-token')
        ->onOneServer();

    // Instant / same-day orders must be arranged within about an hour of coming in,
    // so recent changes are also pulled every 5 minutes.
    Schedule::job(new FetchShopeeOrdersJob(minutes: 30))
        ->everyFiveMinutes()
        ->withoutOverlapping()
        ->name('shopee-fetch-recent-orders')
        ->onOneServer();

    Schedule::job(new FetchTiktokOrdersJob(minutes: 30))
        ->everyFiveMinutes()
        ->withoutOverlapping()
        ->name('tiktok-fetch-recent-orders')
        ->onOneServer();

    // Courier tracking of shipped orders -> Pengantaran Gagal
    Schedule::job(new DetectFailedDeliveriesJob())
        ->hourly()
        ->withoutOverlapping()
        ->name('failed-delivery-detect')
        ->onOneServer();
}

// Delete pre-generated barcode PDFs past their retention period (default 30 days)
Schedule::command('barcode:prune')
    ->dailyAt('02:00')
    ->withoutOverlapping()
    ->name('barcode-prune')
    ->onOneServer();
