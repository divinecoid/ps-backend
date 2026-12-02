<?php

namespace App\Models\MasterData;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

class SkuAlias extends Model
{
    public const TYPES = ['sku', 'color', 'size'];

    protected $table = 'mdx_sku_aliases';

    protected $fillable = ['type', 'alias_key', 'alias', 'target'];

    /** Case, spaces and punctuation never matter: "WPE ( PANJANG )" == "wpe(panjang)". */
    public static function normalize(string $value): string
    {
        return strtolower(preg_replace('/[^\p{L}\p{N}]+/u', '', $value));
    }

    /** @return array{sku:array<string,string>,color:array<string,string>,size:array<string,string>} alias_key => target */
    public static function map(): array
    {
        $map = ['sku' => [], 'color' => [], 'size' => []];
        if (!Schema::hasTable((new static)->getTable())) {
            return $map;
        }
        foreach (static::query()->get(['type', 'alias_key', 'target']) as $row) {
            $map[$row->type][$row->alias_key] = $row->target;
        }

        return $map;
    }

    /** The master value for an order value, or the order value itself when there is no alias. */
    public static function resolve(string $type, string $value, ?array $map = null): string
    {
        $map ??= static::map();

        return $map[$type][static::normalize($value)] ?? $value;
    }
}
