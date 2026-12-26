<?php

namespace App\Models\MasterData;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Size extends Model
{
    /** @use HasFactory<\Database\Factories\MasterData\SizeFactory> */
    use HasFactory, SoftDeletes, HasUuids;

    protected $table = 'mdx_sizes';
    public $incrementing = false;
    protected $keyType = 'string';

    protected $fillable = [
        'code',
        'name'
    ];

    private const ORDER = ['XXS', 'XS', 'S', 'M', 'L', 'XL', 'XXL', 'XXXL', '4XL', '5XL', '6XL'];

    /** Sort key that follows clothing sizes (S, M, L, XL...), not the alphabet. Unknown names go last. */
    public static function sortKey(?string $name): string
    {
        $upper = strtoupper(trim((string) $name));
        $upper = ['2XL' => 'XXL', '3XL' => 'XXXL'][$upper] ?? $upper;
        $rank = array_search($upper, self::ORDER, true);

        return sprintf('%02d|%s', $rank === false ? count(self::ORDER) : $rank, $upper);
    }

    // Define relationship with Product model
    public function product()
    {
        return $this->hasMany(Product::class, 'size_id');
    }

    public function models()
    {
        return $this->belongsToMany(Model::class, 'models_sizes', 'model_id', 'size_id');
    }
}
