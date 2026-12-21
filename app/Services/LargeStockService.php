<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Stok gudang besar per model → warna → ukuran, plus ambang "stok menipis".
 *
 * Satuan stok adalah pcs (1 lusin = 12 pcs). Ambang berlaku per model + warna
 * + ukuran dan juga untuk total per model + warna. Nilainya diambil dari
 * mdx_colors.low_stock_dozen (default 5 lusin, bisa diubah per warna).
 */
class LargeStockService
{
    public const DOZEN = 12;
    public const DEFAULT_THRESHOLD_DOZEN = 5;

    public static function thresholdPieces($lowStockDozen): int
    {
        return (int) ($lowStockDozen ?? self::DEFAULT_THRESHOLD_DOZEN) * self::DOZEN;
    }

    /**
     * Flat rows: one per model + color + size with its total in pcs.
     * Racks and series are merged, soft-deleted rows ignored.
     */
    private function rows(?string $modelId = null): Collection
    {
        return DB::table('mdx_inventories as i')
            ->join('mdx_models as m', 'm.id', '=', 'i.model_id')
            ->join('mdx_colors as c', 'c.id', '=', 'i.color_id')
            ->join('mdx_sizes as s', 's.id', '=', 'i.size_id')
            ->leftJoin('mdx_inventory_details as d', function ($join) {
                $join->on('d.inventory_id', '=', 'i.id')->whereNull('d.deleted_at');
            })
            ->whereNull('i.deleted_at')
            ->when($modelId, fn($q) => $q->where('i.model_id', $modelId))
            ->groupBy('i.model_id', 'm.name', 'm.sku', 'i.color_id', 'c.name', 'c.code', 'c.low_stock_dozen', 'i.size_id', 's.name', 's.code')
            ->selectRaw('i.model_id, m.name as model_name, m.sku as model_sku,
                i.color_id, c.name as color_name, c.code as color_code, c.low_stock_dozen,
                i.size_id, s.name as size_name, s.code as size_code,
                COALESCE(SUM(d.quantity), 0) as quantity')
            ->orderBy('m.name')->orderBy('c.name')->orderBy('s.name')
            ->get();
    }

    private function cell($row): array
    {
        $threshold = self::thresholdPieces($row->low_stock_dozen);
        $qty = (int) $row->quantity;

        return [
            'size_id' => $row->size_id,
            'size_name' => $row->size_name,
            'quantity' => $qty,
            'dozen' => intdiv($qty, self::DOZEN),
            'piece' => $qty % self::DOZEN,
            'threshold' => $threshold,
            'is_low' => $qty <= $threshold,
        ];
    }

    /**
     * model → colors → sizes, with totals and low-stock flags at both levels.
     */
    public function matrix(?string $modelId = null): Collection
    {
        return $this->rows($modelId)->groupBy('model_id')->map(function ($modelRows) {
            $first = $modelRows->first();

            $colors = $modelRows->groupBy('color_id')->map(function ($colorRows) {
                $c = $colorRows->first();
                $threshold = self::thresholdPieces($c->low_stock_dozen);
                $total = (int) $colorRows->sum('quantity');

                return [
                    'color_id' => $c->color_id,
                    'color_name' => $c->color_name,
                    'threshold_dozen' => (int) $c->low_stock_dozen,
                    'total' => $total,
                    'total_dozen' => intdiv($total, self::DOZEN),
                    'threshold' => $threshold,
                    'is_low' => $total <= $threshold,
                    'sizes' => $colorRows->map(fn($r) => $this->cell($r))->values(),
                ];
            })->values();

            $total = (int) $colors->sum('total');

            return [
                'model_id' => $first->model_id,
                'model_name' => $first->model_name,
                'model_sku' => $first->model_sku,
                'total' => $total,
                'total_dozen' => intdiv($total, self::DOZEN),
                'low_count' => $colors->sum(fn($c) => $c['is_low'] ? 1 : 0)
                    + $colors->sum(fn($c) => collect($c['sizes'])->where('is_low', true)->count()),
                'colors' => $colors,
            ];
        })->values();
    }

    /**
     * Flat list of low-stock entries (per size and per color total) for notifications.
     */
    public function lowStockItems(): Collection
    {
        $items = collect();

        foreach ($this->matrix() as $model) {
            foreach ($model['colors'] as $color) {
                if ($color['is_low']) {
                    $items->push([
                        'unique_key' => "low_stock:large:{$model['model_id']}:{$color['color_id']}",
                        'model_id' => $model['model_id'],
                        'model_name' => $model['model_name'],
                        'color_id' => $color['color_id'],
                        'color_name' => $color['color_name'],
                        'size_id' => null,
                        'size_name' => null,
                        'quantity' => $color['total'],
                        'threshold' => $color['threshold'],
                        'warehouse_scope' => 'Gudang Besar',
                    ]);
                }
                foreach ($color['sizes'] as $size) {
                    if ($size['is_low']) {
                        $items->push([
                            'unique_key' => "low_stock:large:{$model['model_id']}:{$color['color_id']}:{$size['size_id']}",
                            'model_id' => $model['model_id'],
                            'model_name' => $model['model_name'],
                            'color_id' => $color['color_id'],
                            'color_name' => $color['color_name'],
                            'size_id' => $size['size_id'],
                            'size_name' => $size['size_name'],
                            'quantity' => $size['quantity'],
                            'threshold' => $size['threshold'],
                            'warehouse_scope' => 'Gudang Besar',
                        ]);
                    }
                }
            }
        }

        return $items;
    }

    /**
     * Rekap per model: gudang besar, gudang kecil, dan yang masih di CMT (pcs).
     */
    public function recap(): Collection
    {
        $large = DB::table('mdx_inventories as i')
            ->join('mdx_inventory_details as d', function ($join) {
                $join->on('d.inventory_id', '=', 'i.id')->whereNull('d.deleted_at');
            })
            ->whereNull('i.deleted_at')
            ->groupBy('i.model_id')
            ->selectRaw('i.model_id, SUM(d.quantity) as qty')
            ->pluck('qty', 'model_id');

        $small = DB::table('mdx_products')
            ->whereNull('deleted_at')
            ->whereNotNull('rack_id')
            ->groupBy('model_id')
            ->selectRaw('model_id, COUNT(*) as qty')
            ->pluck('qty', 'model_id');

        $cmt = DB::table('trx_request_details')
            ->selectRaw('model_id, SUM(GREATEST(req_qty - rec_qty - rec_bs_qty, 0)) as qty')
            ->groupBy('model_id')
            ->pluck('qty', 'model_id');

        return DB::table('mdx_models')
            ->whereNull('deleted_at')
            ->orderBy('name')
            ->get(['id', 'name', 'sku'])
            ->map(function ($m) use ($large, $small, $cmt) {
                $l = (int) ($large[$m->id] ?? 0);
                $s = (int) ($small[$m->id] ?? 0);
                $c = (int) ($cmt[$m->id] ?? 0);

                return [
                    'model_id' => $m->id,
                    'model_name' => $m->name,
                    'model_sku' => $m->sku,
                    'large' => $l,
                    'small' => $s,
                    'cmt' => $c,
                    'total' => $l + $s + $c,
                    'total_dozen' => intdiv($l + $s + $c, self::DOZEN),
                ];
            })
            ->filter(fn($r) => $r['total'] > 0)
            ->values();
    }
}
