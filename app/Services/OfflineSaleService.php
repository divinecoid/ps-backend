<?php

namespace App\Services;

use App\Models\MasterData\Inventory;
use App\Models\MasterData\InventoryDetail;
use App\Models\MasterData\Product;
use App\Models\MasterData\Rack;
use App\Models\Transactions\OfflineSaleDetail;
use App\Models\Transactions\RequestDetail;

/**
 * Offline sales ("Penjualan Offline"): stock leaves the warehouse without a
 * marketplace order.
 *
 *  - DOZEN lines come out of a BIG warehouse rack (Inventory/InventoryDetail,
 *    12 pcs per dozen barcode, or any number of dozens typed in).
 *  - PIECE lines come out of a SMALL warehouse rack: the scanned piece
 *    barcode must sit in that rack and its Product row is soft-deleted, the
 *    same way Outbound Manual takes stock out.
 *
 * Every rule failure is a \DomainException with a message ready to show.
 */
class OfflineSaleService
{
    public const DOZEN_QTY = LegacyStockService::DOZEN_QTY;

    public function __construct(private LegacyStockService $legacy)
    {
    }

    /** The rack a scanned QR code points to (rack code, or id as a fallback). */
    public function findRack(string $code): Rack
    {
        $rack = Rack::with(['warehouse', 'color'])->where('code', $code)->first()
            ?? Rack::with(['warehouse', 'color'])->find($code);
        if (!$rack) {
            throw new \DomainException('Rak tidak ditemukan');
        }

        return $rack;
    }

    public function assertRackType(Rack $rack, string $type): void
    {
        $actual = $rack->warehouse?->type;
        if ($actual !== $type) {
            $label = $type === 'BESAR' ? 'gudang besar (lusinan)' : 'gudang kecil (satuan)';
            throw new \DomainException("Rak {$rack->name} bukan rak {$label}.");
        }
    }

    /**
     * Big-warehouse stock of a rack, per model / color / size, in pieces.
     *
     * @return array<int,array<string,mixed>>
     */
    public function bigRackStock(Rack $rack): array
    {
        return Inventory::with(['model', 'color', 'size'])
            ->withSum('detail', 'quantity')
            ->where('rack_id', $rack->id)
            ->get()
            ->map(fn($i) => [
                'model_id' => $i->model_id,
                'color_id' => $i->color_id,
                'size_id' => $i->size_id,
                'model' => $i->model?->name ?: $i->model?->sku,
                'color' => $i->color?->name ?: $i->color?->code,
                'size' => $i->size?->name ?: $i->size?->code,
                'pieces' => (int) $i->detail_sum_quantity,
                'dozens' => intdiv((int) $i->detail_sum_quantity, self::DOZEN_QTY),
            ])
            ->filter(fn($i) => $i['pieces'] > 0)
            ->sortBy(fn($r) => [$r['model'], $r['color'], \App\Models\MasterData\Size::sortKey($r['size'])])
            ->values()
            ->all();
    }

    /**
     * Items that have stock in a BESAR or KECIL warehouse, with the pieces in
     * each, so the sale can start from "what the customer wants".
     *
     * @return array<int,array<string,mixed>>
     */
    public function itemsWithStock(?string $search = null, int $limit = 50, array $filters = []): array
    {
        $rows = collect($this->stockItems())
            ->filter(fn($r) => $this->matches($r, $filters))
            ->filter(fn($r) => $this->matchesSearch($r, $search));

        return $rows->sortBy('label', SORT_NATURAL | SORT_FLAG_CASE)->take($limit)->values()->all();
    }

    /**
     * Choices for the Model / Warna / Ukuran filters. Each list only holds what
     * still has stock under the other two filters, so no choice leads to an empty list.
     *
     * @return array{models:array,colors:array,sizes:array}
     */
    public function itemFacets(array $filters = []): array
    {
        $all = collect($this->stockItems());
        $facet = function (string $idKey, string $nameKey) use ($all, $filters) {
            $others = array_diff_key($filters, [$idKey => true]);

            return $all->filter(fn($r) => $this->matches($r, $others))
                ->unique($idKey)
                ->map(fn($r) => ['id' => $r[$idKey], 'name' => $r[$nameKey]])
                ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
                ->values()
                ->all();
        };

        return [
            'models' => $facet('model_id', 'model'),
            'colors' => $facet('color_id', 'color'),
            'sizes' => $facet('size_id', 'size'),
        ];
    }

    private function matches(array $row, array $filters): bool
    {
        foreach (['model_id', 'color_id', 'size_id'] as $key) {
            if (!empty($filters[$key]) && $row[$key] !== $filters[$key]) {
                return false;
            }
        }

        return true;
    }

    private function matchesSearch(array $row, ?string $search): bool
    {
        $needle = $search !== null ? mb_strtolower(trim($search)) : '';

        return $needle === '' || str_contains(mb_strtolower($row['label']), $needle);
    }

    /** Every item that has stock in a big or small warehouse. */
    private function stockItems(): array
    {
        $key = fn($m, $c, $s) => "$m|$c|$s";
        $items = [];

        Inventory::with(['model', 'color', 'size'])
            ->withSum('detail', 'quantity')
            ->whereHas('rack.warehouse', fn($q) => $q->where('type', 'BESAR'))
            ->get()
            ->each(function ($i) use (&$items, $key) {
                $pieces = (int) $i->detail_sum_quantity;
                if ($pieces <= 0) {
                    return;
                }
                $k = $key($i->model_id, $i->color_id, $i->size_id);
                $items[$k] ??= $this->itemRow($i->model_id, $i->color_id, $i->size_id, $i->model, $i->color, $i->size);
                $items[$k]['big_pieces'] += $pieces;
            });

        Product::with(['model', 'color', 'size'])
            ->selectRaw('model_id, color_id, size_id, COUNT(*) as pieces')
            ->whereNotNull('rack_id')
            ->where('barcode', 'like', '%|P|%') // only pieces can be scanned out of a small rack
            ->whereHas('rack.warehouse', fn($q) => $q->where('type', 'KECIL'))
            ->groupBy('model_id', 'color_id', 'size_id')
            ->get()
            ->each(function ($p) use (&$items, $key) {
                $k = $key($p->model_id, $p->color_id, $p->size_id);
                $items[$k] ??= $this->itemRow($p->model_id, $p->color_id, $p->size_id, $p->model, $p->color, $p->size);
                $items[$k]['small_pieces'] += (int) $p->pieces;
            });

        return array_values($items);
    }

    private function itemRow($modelId, $colorId, $sizeId, $model, $color, $size): array
    {
        $names = [
            $model?->name ?: $model?->sku,
            $color?->name ?: $color?->code,
            $size?->name ?: $size?->code,
        ];

        return [
            'model_id' => $modelId,
            'color_id' => $colorId,
            'size_id' => $sizeId,
            'model' => $names[0],
            'color' => $names[1],
            'size' => $names[2],
            'label' => implode(' / ', array_filter($names)),
            'big_pieces' => 0,
            'small_pieces' => 0,
        ];
    }

    /**
     * Racks that hold one item, with the pieces in each. Big racks count the
     * inventory quantity; small racks count the piece rows that sit on them.
     *
     * @return array<int,array<string,mixed>>
     */
    public function racksWithItem(string $modelId, string $colorId, string $sizeId): array
    {
        $where = ['model_id' => $modelId, 'color_id' => $colorId, 'size_id' => $sizeId];
        $rows = [];

        Inventory::with('rack.warehouse')
            ->withSum('detail', 'quantity')
            ->where($where)
            ->get()
            ->each(function ($i) use (&$rows) {
                $pieces = (int) $i->detail_sum_quantity;
                if ($pieces <= 0 || $i->rack?->warehouse?->type !== 'BESAR') {
                    return;
                }
                $rows[$i->rack_id] = $this->rackRow($i->rack, 'BESAR', ($rows[$i->rack_id]['pieces'] ?? 0) + $pieces);
            });

        Product::whereNotNull('rack_id')
            ->where('barcode', 'like', '%|P|%')
            ->where($where)
            ->selectRaw('rack_id, COUNT(*) as pieces')
            ->groupBy('rack_id')
            ->get()
            ->each(function ($p) use (&$rows) {
                $rack = Rack::with('warehouse')->find($p->rack_id);
                if ($rack?->warehouse?->type === 'KECIL') {
                    $rows[$rack->id] = $this->rackRow($rack, 'KECIL', (int) $p->pieces);
                }
            });

        return collect($rows)->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    private function rackRow(Rack $rack, string $type, int $pieces): array
    {
        return [
            'rack_id' => $rack->id,
            'code' => $rack->code,
            'name' => $rack->name,
            'warehouse' => $rack->warehouse?->name,
            'type' => $type,
            'pieces' => $pieces,
            'dozens' => $type === 'BESAR' ? intdiv($pieces, self::DOZEN_QTY) : null,
        ];
    }

    /**
     * Checks a dozen (D) barcode against a big-warehouse rack.
     *
     * @return array{barcode:string,series:?string,model_id:string,color_id:string,size_id:string,
     *               model:?string,color:?string,size:?string,product:?Product}
     */
    public function resolveDozen(string $barcode, Rack $rack): array
    {
        $parts = explode('|', $barcode);
        if (count($parts) !== 7 || $parts[5] !== 'D' || !ctype_digit($parts[6]) || (int) $parts[6] < 1) {
            throw new \DomainException('Barcode bukan barcode lusinan (D).');
        }
        $this->assertRackType($rack, 'BESAR');

        if (OfflineSaleDetail::where('barcode', $barcode)->exists()) {
            throw new \DomainException('Barcode lusinan ini sudah pernah dijual offline.');
        }

        $pieces = $this->legacy->pieceBarcodesOf($barcode);
        $product = Product::with(['model', 'color', 'size'])->where('barcode', $barcode)->first();

        if ($product) {
            // Old stock: the dozen has its own Product row, no rack while it is in the big warehouse.
            if ($product->rack_id !== null) {
                throw new \DomainException('Barcode lusinan ini tidak berada di gudang besar.');
            }
            $touched = Product::withTrashed()->whereIn('barcode', $pieces)
                ->where(fn($q) => $q->whereNotNull('rack_id')->orWhereNotNull('deleted_at'))
                ->exists();
            $series = $product->series;
            [$modelId, $colorId, $sizeId] = [$product->model_id, $product->color_id, $product->size_id];
            [$model, $color, $size] = [$product->model, $product->color, $product->size];
        } else {
            if (Product::withTrashed()->where('barcode', $barcode)->exists()) {
                throw new \DomainException('Barcode lusinan ini sudah keluar dari stok.');
            }
            $prefix = implode('|', array_slice($parts, 0, 5));
            $detail = RequestDetail::with(['model', 'size', 'cutting.clothes.color'])->where('barcode', $prefix)->first();
            if (!$detail) {
                throw new \DomainException('Barcode tidak ditemukan dalam sistem.');
            }
            if ((int) $parts[6] > (int) ceil($detail->req_qty / self::DOZEN_QTY)) {
                throw new \DomainException('Nomor urut barcode lusinan di luar jangkauan.');
            }
            $touched = Product::withTrashed()->whereIn('barcode', $pieces)->exists();
            $series = $parts[1] ?? null;
            $color = $detail->cutting->clothes->color;
            [$modelId, $colorId, $sizeId] = [$detail->model_id, $color->id, $detail->size_id];
            [$model, $size] = [$detail->model, $detail->size];
        }

        if ($touched) {
            throw new \DomainException('Sebagian barang dari lusinan ini sudah dimutasi/keluar. Lusinan tidak bisa dijual utuh.');
        }

        $inRack = Inventory::where(['model_id' => $modelId, 'color_id' => $colorId, 'size_id' => $sizeId, 'rack_id' => $rack->id])->exists();
        if (!$inRack) {
            throw new \DomainException("Barang tidak berada di rak {$rack->name}.");
        }

        return [
            'barcode' => $barcode,
            'series' => $series,
            'model_id' => $modelId,
            'color_id' => $colorId,
            'size_id' => $sizeId,
            'model' => $model?->name ?: $model?->sku,
            'color' => $color?->name ?: $color?->code,
            'size' => $size?->name ?: $size?->code,
            'product' => $product,
        ];
    }

    /** Checks a piece (P) barcode against a small-warehouse rack. */
    public function resolvePiece(string $barcode, Rack $rack, bool $lock = false): Product
    {
        $parts = explode('|', $barcode);
        if (count($parts) !== 7 || $parts[5] !== 'P') {
            throw new \DomainException('Barcode bukan barcode satuan (piece).');
        }
        $this->assertRackType($rack, 'KECIL');

        $query = Product::with(['model', 'color', 'size'])->where('barcode', $barcode);
        $product = ($lock ? $query->lockForUpdate() : $query)->first();
        if (!$product) {
            $gone = Product::onlyTrashed()->where('barcode', $barcode)->exists();
            throw new \DomainException($gone ? 'Barang ini sudah keluar dari stok.' : 'Barcode tidak ditemukan dalam sistem.');
        }
        if ($product->rack_id !== $rack->id) {
            throw new \DomainException("Barang tidak berada di rak {$rack->name}.");
        }

        return $product;
    }

    /** Takes whole dozens of one item out of a big-warehouse rack. */
    public function takeDozens(string $modelId, string $colorId, string $sizeId, Rack $rack, int $dozens, ?string $series = null): void
    {
        $this->assertRackType($rack, 'BESAR');
        $pieces = $dozens * self::DOZEN_QTY;

        $inventoryIds = Inventory::where(['model_id' => $modelId, 'color_id' => $colorId, 'size_id' => $sizeId, 'rack_id' => $rack->id])->pluck('id');
        $details = InventoryDetail::whereIn('inventory_id', $inventoryIds)
            ->where('quantity', '>', 0)
            ->orderBy('created_at')
            ->lockForUpdate()
            ->get();
        if ($series !== null) {
            // The barcode's own series first, then the oldest ones.
            $details = $details->sortBy(fn($d) => $d->series === $series ? 0 : 1)->values();
        }

        $available = (int) $details->sum('quantity');
        if ($available < $pieces) {
            throw new \DomainException("Stok di rak {$rack->name} tidak cukup: butuh {$pieces} pcs, tersedia {$available} pcs.");
        }

        $left = $pieces;
        foreach ($details as $detail) {
            if ($left <= 0) {
                break;
            }
            $take = min($left, (int) $detail->quantity);
            $detail->decrement('quantity', $take);
            $left -= $take;
        }
    }

    /**
     * Old-stock dozen: remove its Product row and the 12 piece rows that
     * only exist as its registry, so none of them can be scanned again.
     */
    public function retireDozenProduct(Product $dozen): void
    {
        Product::whereIn('barcode', $this->legacy->pieceBarcodesOf($dozen->barcode))->delete();
        $dozen->delete();
    }

    /** True when a piece barcode belongs to a dozen already sold offline. */
    public function pieceInSoldDozen(string $pieceBarcode): bool
    {
        $parts = explode('|', $pieceBarcode);
        if (count($parts) !== 7 || $parts[5] !== 'P' || !ctype_digit($parts[6]) || (int) $parts[6] < 1) {
            return false;
        }
        $parts[5] = 'D';
        $parts[6] = intdiv((int) $parts[6] - 1, self::DOZEN_QTY) + 1;

        return OfflineSaleDetail::where('barcode', implode('|', $parts))->exists();
    }
}
