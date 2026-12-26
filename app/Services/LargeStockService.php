<?php

namespace App\Services;

use App\Models\MasterData\Size;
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
            ->orderBy('m.name')->orderBy('c.name')
            ->get()
            ->sortBy(fn($r) => [$r->model_name, $r->color_name, Size::sortKey($r->size_name)])
            ->values();
    }

    /**
     * Barang yang belum masuk gudang besar, per model + warna + ukuran (pcs):
     *  - cmt: sudah diminta ke CMT tapi belum diterima (req - rec - rec_bs)
     *  - cut: hasil potong yang sudah diterima tapi belum dibagi ke CMT (avl_qty)
     * Warna diambil dari kain pertama pada pemotongan (sama seperti saat membuat permintaan CMT).
     */
    private function pipelineRows(?string $modelId = null): Collection
    {
        $cuttingColor = DB::table('trx_fabric_cutting_fabrics as ff')
            ->join('mdx_clothes as cl', 'cl.id', '=', 'ff.fabric_id')
            ->selectRaw('ff.fabric_cutting_id, SUBSTRING_INDEX(GROUP_CONCAT(cl.color_id ORDER BY ff.created_at, ff.id), \',\', 1) as color_id')
            ->groupBy('ff.fabric_cutting_id');

        $cmt = DB::table('trx_request_details as rd')
            ->joinSub($cuttingColor, 'cc', 'cc.fabric_cutting_id', '=', 'rd.cloth_id')
            ->join('trx_requests as r', 'r.id', '=', 'rd.request_id')
            ->leftJoin('mdx_cmts as cm', 'cm.id', '=', 'r.cmt_id')
            ->when($modelId, fn($q) => $q->where('rd.model_id', $modelId))
            ->groupBy('rd.model_id', 'cc.color_id', 'rd.size_id', 'r.cmt_id', 'cm.name')
            ->selectRaw('rd.model_id, cc.color_id, rd.size_id, r.cmt_id, cm.name as cmt_name,
                SUM(GREATEST(rd.req_qty - rd.rec_qty - rd.rec_bs_qty, 0)) as qty')
            ->get()->map(fn($r) => (object) (['type' => 'cmt'] + (array) $r));

        $cut = DB::table('trx_fabric_cutting_details as cd')
            ->joinSub($cuttingColor, 'cc', 'cc.fabric_cutting_id', '=', 'cd.fabric_cutting_id')
            ->where('cd.avl_qty', '>', 0)
            ->when($modelId, fn($q) => $q->where('cd.model_id', $modelId))
            ->groupBy('cd.model_id', 'cc.color_id', 'cd.size_id')
            ->selectRaw('cd.model_id, cc.color_id, cd.size_id, SUM(cd.avl_qty) as qty')
            ->get()->map(fn($r) => (object) (['type' => 'cut'] + (array) $r));

        return $cmt->concat($cut)->filter(fn($r) => (int) $r->qty > 0)->values();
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
     * Gabungkan baris stok dengan CMT/potongan: kombinasi yang hanya ada di CMT atau
     * potongan (stok gudang 0) tetap muncul supaya tidak dikira belum pernah dibuat.
     */
    private function rowsWithPipeline(?string $modelId): Collection
    {
        $rows = $this->rows($modelId)->map(function ($r) {
            $r->cmt = 0;
            $r->cut = 0;
            $r->cmt_by = [];
            return $r;
        });
        $pipeline = $this->pipelineRows($modelId);
        if ($pipeline->isEmpty()) {
            return $rows;
        }

        $key = fn($r) => "{$r->model_id}|{$r->color_id}|{$r->size_id}";
        $byKey = $rows->keyBy($key);

        $models = DB::table('mdx_models')->whereIn('id', $pipeline->pluck('model_id')->unique())->get(['id', 'name', 'sku'])->keyBy('id');
        $colors = DB::table('mdx_colors')->whereIn('id', $pipeline->pluck('color_id')->unique())->get(['id', 'name', 'code', 'low_stock_dozen'])->keyBy('id');
        $sizes = DB::table('mdx_sizes')->whereIn('id', $pipeline->pluck('size_id')->unique())->get(['id', 'name', 'code'])->keyBy('id');

        foreach ($pipeline as $p) {
            $k = $key($p);
            if (!$byKey->has($k)) {
                $m = $models[$p->model_id] ?? null;
                $c = $colors[$p->color_id] ?? null;
                $z = $sizes[$p->size_id] ?? null;
                if (!$m || !$c || !$z) {
                    continue;
                }
                $byKey[$k] = (object) [
                    'model_id' => $p->model_id, 'model_name' => $m->name, 'model_sku' => $m->sku,
                    'color_id' => $p->color_id, 'color_name' => $c->name, 'color_code' => $c->code,
                    'low_stock_dozen' => $c->low_stock_dozen,
                    'size_id' => $p->size_id, 'size_name' => $z->name, 'size_code' => $z->code,
                    'quantity' => 0, 'cmt' => 0, 'cut' => 0, 'cmt_by' => [],
                ];
            }
            $byKey[$k]->{$p->type} += (int) $p->qty;
            if ($p->type === 'cmt') {
                $by = $byKey[$k]->cmt_by;
                $name = $p->cmt_name ?: 'CMT tanpa nama';
                $by[$name] = ($by[$name] ?? 0) + (int) $p->qty;
                $byKey[$k]->cmt_by = $by;
            }
        }

        return $byKey->values()->sortBy(fn($r) => [$r->model_name, $r->color_name, Size::sortKey($r->size_name)])->values();
    }

    /**
     * model → colors → sizes, with totals and low-stock flags at both levels.
     * Dengan $withPipeline, tiap ukuran/warna/model juga membawa jumlah di CMT dan potongan.
     */
    public function matrix(?string $modelId = null, bool $withPipeline = false): Collection
    {
        $source = $withPipeline ? $this->rowsWithPipeline($modelId) : $this->rows($modelId);

        return $source->groupBy('model_id')->map(function ($modelRows) use ($withPipeline) {
            $first = $modelRows->first();

            $colors = $modelRows->groupBy('color_id')->map(function ($colorRows) use ($withPipeline) {
                $c = $colorRows->first();
                $threshold = self::thresholdPieces($c->low_stock_dozen);
                $total = (int) $colorRows->sum('quantity');

                $color = [
                    'color_id' => $c->color_id,
                    'color_name' => $c->color_name,
                    'threshold_dozen' => (int) $c->low_stock_dozen,
                    'total' => $total,
                    'total_dozen' => intdiv($total, self::DOZEN),
                    'threshold' => $threshold,
                    'is_low' => $total <= $threshold,
                    'sizes' => $colorRows->map(function ($r) use ($withPipeline) {
                        $cell = $this->cell($r);
                        return $withPipeline ? $cell + $this->pipelineCell((int) $r->cmt, (int) $r->cut, $r->cmt_by) : $cell;
                    })->values(),
                ];

                return $withPipeline
                    ? $color + $this->pipelineCell((int) $colorRows->sum('cmt'), (int) $colorRows->sum('cut'), $this->mergeCmtBy($colorRows->pluck('cmt_by')))
                    : $color;
            })->values();

            $total = (int) $colors->sum('total');

            $model = [
                'model_id' => $first->model_id,
                'model_name' => $first->model_name,
                'model_sku' => $first->model_sku,
                'total' => $total,
                'total_dozen' => intdiv($total, self::DOZEN),
                'low_count' => $colors->sum(fn($c) => $c['is_low'] ? 1 : 0)
                    + $colors->sum(fn($c) => collect($c['sizes'])->where('is_low', true)->count()),
                'colors' => $colors,
            ];

            return $withPipeline
                ? $model + $this->pipelineCell((int) $colors->sum('cmt'), (int) $colors->sum('cut'), $this->mergeCmtBy($colors->pluck('cmt_detail')))
                : $model;
        })->values();
    }

    private function pipelineCell(int $cmt, int $cut, array $cmtBy = []): array
    {
        $detail = [];
        foreach ($cmtBy as $name => $qty) {
            $detail[] = ['name' => (string) $name, 'qty' => (int) $qty];
        }
        usort($detail, fn($a, $b) => $b['qty'] <=> $a['qty']);

        return [
            'cmt' => $cmt,
            'cut' => $cut,
            'cmt_detail' => $detail,
        ];
    }

    /**
     * Jumlahkan rincian per CMT ([nama => pcs]) dari beberapa baris/ukuran.
     * Menerima daftar array [nama => pcs] atau daftar rincian ([['name','qty']]) dari level bawah.
     */
    private function mergeCmtBy(Collection $lists): array
    {
        $out = [];
        foreach ($lists as $list) {
            foreach ((array) $list as $k => $v) {
                if (is_array($v)) {
                    $out[$v['name']] = ($out[$v['name']] ?? 0) + (int) $v['qty'];
                } else {
                    $out[$k] = ($out[$k] ?? 0) + (int) $v;
                }
            }
        }
        return $out;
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
