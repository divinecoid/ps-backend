<?php

namespace App\Support;

use RuntimeException;

/**
 * Refuses calls that change anything on Shopee/TikTok Shop when this app is a
 * mirror (config marketplace.read_only), so a test app can never ship a real
 * order or rotate the production tokens.
 */
class MarketplaceGuard
{
    public static function assertWritable(string $action): void
    {
        if (config('marketplace.read_only')) {
            throw new RuntimeException("Marketplace is read-only on this app (mirror mode); blocked: {$action}.");
        }
    }
}
