<?php

namespace App\Models\Transactions;

use App\Models\MasterData\User;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class OfflineSale extends Model
{
    use SoftDeletes, HasUuids;

    protected $table = 'trx_offline_sales';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = ['user_id', 'sale_date', 'customer_name', 'notes'];

    protected $casts = ['sale_date' => 'datetime'];

    public function user()
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function details()
    {
        return $this->hasMany(OfflineSaleDetail::class, 'offline_sale_id');
    }
}
