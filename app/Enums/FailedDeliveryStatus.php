<?php

namespace App\Enums;

enum FailedDeliveryStatus: string
{
    case PENDING = 'pending';
    case APPEALED = 'appealed';
    case RESOLVED = 'resolved';

    public function label(): string
    {
        return match ($this) {
            self::PENDING => 'Pending',
            self::APPEALED => 'Sudah Banding',
            self::RESOLVED => 'Sudah Selesai',
        };
    }
}
