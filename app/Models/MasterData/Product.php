<?php

namespace App\Models\MasterData;

use App\Models\Transactions\OrderItem;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Product extends Model
{
    /** @use HasFactory<\Database\Factories\MasterData\ProductFactory> */
    use HasFactory, SoftDeletes, HasUuids;

    protected $table = 'mdx_products';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'model_id',
        'rack_id',
        'color_id',
        'size_id',
        'series',
        'barcode',
        'stock_batch_id',
    ];

    // Define relationship with Order Item model
    public function order_item()
    {
        return $this->hasMany(OrderItem::class, 'product_id');
    }

    // Define relationship with Product Model model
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

    public function rack()
    {
        return $this->belongsTo(Rack::class, 'rack_id');
    }

    /**
     * Online orders are packed from the small warehouse only. A piece that is
     * still in the big warehouse has no small rack, so taking it would leave
     * both stock counts wrong until it is moved through Mutasi.
     */
    public function isInSmallWarehouse(): bool
    {
        return $this->rack_id !== null
            && Rack::withTrashed()
                ->whereKey($this->rack_id)
                ->whereHas('warehouse', fn($q) => $q->withTrashed()->where('type', 'KECIL'))
                ->exists();
    }

    /**
     * Old-stock batches can share barcodes, so one printed label may match
     * several rows. Take the one that is in stock in the small warehouse,
     * otherwise any that is still in stock.
     */
    public static function pickForOutbound(string $barcode, bool $lock = false): ?self
    {
        $rows = static::withTrashed()->where('barcode', $barcode)
            ->when($lock, fn($q) => $q->lockForUpdate())
            ->orderBy('created_at')->orderBy('id')
            ->get();
        $inStock = $rows->reject->trashed();

        return $inStock->first(fn(self $p) => $p->isInSmallWarehouse())
            ?? $inStock->first()
            ?? $rows->first();
    }

    public function cost()
    {
        return $this->hasOne(ProductCost::class, 'product_id');
    }
}
