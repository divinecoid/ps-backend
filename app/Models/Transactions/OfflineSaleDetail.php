<?php

namespace App\Models\Transactions;

use App\Models\MasterData\Color;
use App\Models\MasterData\Product;
use App\Models\MasterData\ProductModel;
use App\Models\MasterData\Rack;
use App\Models\MasterData\Size;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class OfflineSaleDetail extends Model
{
    use SoftDeletes, HasUuids;

    public const DOZEN = 'DOZEN';
    public const PIECE = 'PIECE';

    protected $table = 'trx_offline_sale_details';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'offline_sale_id', 'type', 'rack_id', 'product_id', 'barcode', 'series',
        'model_id', 'color_id', 'size_id', 'qty_pieces', 'sell_price',
    ];

    public function sale()
    {
        return $this->belongsTo(OfflineSale::class, 'offline_sale_id');
    }

    public function rack()
    {
        return $this->belongsTo(Rack::class, 'rack_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id')->withTrashed();
    }

    public function model()
    {
        return $this->belongsTo(ProductModel::class, 'model_id');
    }

    public function color()
    {
        return $this->belongsTo(Color::class, 'color_id');
    }

    public function size()
    {
        return $this->belongsTo(Size::class, 'size_id');
    }
}
