<?php

namespace App\Models\Transactions;

use App\Enums\FailedDeliveryStatus;
use App\Models\MasterData\Marketplace;
use App\Models\MasterData\OnlineStore;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class FailedDelivery extends Model
{
    use HasUuids;

    protected $table = 'trx_failed_deliveries';

    protected $fillable = [
        'order_id', 'marketplace_id', 'online_store_id', 'order_sn', 'awb_code', 'customer_name',
        'item_qty', 'status', 'note', 'failure_code', 'failure_reason', 'last_event',
        'failed_at', 'detected_at', 'appealed_at', 'resolved_at',
    ];

    protected $casts = [
        'status' => FailedDeliveryStatus::class,
        'last_event' => 'array',
        'item_qty' => 'integer',
        'failed_at' => 'datetime',
        'detected_at' => 'datetime',
        'appealed_at' => 'datetime',
        'resolved_at' => 'datetime',
    ];

    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function marketplace()
    {
        return $this->belongsTo(Marketplace::class, 'marketplace_id');
    }

    public function store()
    {
        return $this->belongsTo(OnlineStore::class, 'online_store_id');
    }
}
