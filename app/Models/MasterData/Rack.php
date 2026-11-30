<?php

namespace App\Models\MasterData;

use App\Models\Transactions\ScannedItem;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Rack extends Model
{
    /** @use HasFactory<\Database\Factories\MasterData\RackFactory> */
    use HasFactory, SoftDeletes, HasUuids;

    protected $table = 'mdx_racks';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = ['code', 'name', 'warehouse_id', 'model_id', 'color_id', 'size_id'];

    // Define relationship with Warehouse model
    public function warehouse()
    {
        return $this->belongsTo(Warehouse::class, 'warehouse_id');
    }

    // Define relationship with ProductModel (many racks -> 1 model)
    public function model()
    {
        return $this->belongsTo(ProductModel::class, 'model_id');
    }

    // Define relationship with Color model
    public function color()
    {
        return $this->belongsTo(Color::class, 'color_id');
    }

    // Define relationship with Size model (only used by small-warehouse racks)
    public function size()
    {
        return $this->belongsTo(Size::class, 'size_id');
    }

    /**
     * A small-warehouse (KECIL) rack may be tied to a model, color and/or size;
     * only items matching every filled field may be put there. Returns what
     * differs, or null when the item fits.
     */
    public function mismatchMessage($modelId, $colorId, $sizeId): ?string
    {
        if ($this->warehouse?->type !== 'KECIL') {
            return null;
        }

        $differences = [];
        foreach ([
            ['model', 'model', $modelId, ProductModel::class],
            ['warna', 'color', $colorId, Color::class],
            ['ukuran', 'size', $sizeId, Size::class],
        ] as [$label, $relation, $itemValue, $class]) {
            $rackValue = $this->{$relation . '_id'};
            if ($rackValue !== null && $rackValue !== $itemValue) {
                $differences[] = "{$label} rak " . ($this->{$relation}?->name ?? '-')
                    . ', barang ' . ($class::find($itemValue)?->name ?? '-');
            }
        }

        return $differences
            ? "Barang tidak sesuai rak {$this->name}: " . implode('; ', $differences)
            : null;
    }

    // Define relationship with Scanned Item model
    public function scanned_item()
    {
        return $this->hasMany(ScannedItem::class, 'rack_id');
    }

    // Define relationship with Inventory model
    public function inventories()
    {
        return $this->hasMany(Inventory::class, 'rack_id');
    }

    public function product()
    {
        return $this->hasMany(Product::class, 'rack_id');
    }
}
