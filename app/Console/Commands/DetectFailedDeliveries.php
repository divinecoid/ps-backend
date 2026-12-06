<?php

namespace App\Console\Commands;

use App\Services\FailedDeliveryDetector;
use Illuminate\Console\Command;

class DetectFailedDeliveries extends Command
{
    protected $signature = 'failed-delivery:detect';

    protected $description = 'Find orders the courier failed to deliver (TikTok Shop and Shopee) and add them to Pengantaran Gagal';

    public function handle(FailedDeliveryDetector $detector): int
    {
        $r = $detector->scanAll();
        $this->info("Checked {$r['checked']} order(s), {$r['found']} new failed delivery, {$r['errors']} error(s).");

        return self::SUCCESS;
    }
}
