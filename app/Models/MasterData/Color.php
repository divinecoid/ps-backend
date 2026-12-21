<?php

namespace App\Models\MasterData;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Color extends Model
{
    /** @use HasFactory<\Database\Factories\MasterData\ColorFactory> */
    use HasFactory, SoftDeletes, HasUuids;

    protected $table = 'mdx_colors';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'code',
        'name',
        'low_stock_dozen',
    ];

    protected $casts = [
        'low_stock_dozen' => 'integer',
    ];

    // Define relationship with Product model
    public function product()
    {
        return $this->hasMany(Product::class, 'color_id');
    }
    public function models()
    {
        return $this->belongsToMany(Model::class, 'models_colors', 'color_id', 'model_id');
    }
}
