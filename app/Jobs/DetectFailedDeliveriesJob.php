<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;

class DetectFailedDeliveriesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 900;

    public function handle(): void
    {
        Artisan::call('failed-delivery:detect');
        Log::info('[DetectFailedDeliveriesJob] ' . trim(Artisan::output()));
    }

    public function failed(\Throwable $e): void
    {
        Log::error('[DetectFailedDeliveriesJob] Failed: ' . $e->getMessage());
    }
}
