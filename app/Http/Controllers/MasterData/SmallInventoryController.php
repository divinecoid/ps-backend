<?php

namespace App\Http\Controllers\MasterData;

use App\Http\Controllers\Controller;
use App\Http\Traits\CrudTrait;
use App\Models\MasterData\Rack;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class SmallInventoryController extends Controller
{
    use CrudTrait;

    private function detailStructure()
    {
        return fn($data) => [
            'id' => $data->id,
            'code' => $data->code,
            'name' => $data->name,
            'warehouse_id' => $data->warehouse_id,
            'warehouse' => (object) [
                'name' => $data->warehouse->name
            ],
            'products' => $data->product?->groupBy('series')->map(function ($items, $series) {
                return [
                    'series' => $series,
                    'count' => $items->count(),
                    'items' => $items->map(fn($product) => [
                        'id' => $product->id,
                        'model_id' => $product->model_id,
                        'model' => (object) [
                            'name' => $product->model->name
                        ],
                        'color' => (object) [
                            'name' => $product->color->name
                        ],
                        'size' => (object) [
                            'name' => $product->size->name
                        ],
                        'barcode' => $product->barcode,
                        'series' => $product->series
                    ])->values()
                ];
            })->values()
        ];
    }

    private function overviewStructure()
    {
        return fn($data) => [
            'id' => $data->id,
            'code' => $data->code,
            'name' => $data->name,
            'warehouse_id' => $data->warehouse_id,
            'warehouse' => (object) [
                'name' => $data->warehouse->name
            ],
            'size' => (object) [
                'name' => $data->size?->name
            ],
            'color' => (object) [
                'name' => $data->color?->name
            ],
            'total' => (int) ($data->product_count ?? 0)
        ];
    }

    /**
     * Rak Gudang Kecil tetap tampil walau stoknya habis (Jumlah Produk 0),
     * supaya jejaknya tidak hilang.
     */
    private function listQuery(Builder $query, Request $request): void
    {
        $query->withCount('product')
            ->where(fn($q) => $q->has('product')
                ->orWhereHas('warehouse', fn($w) => $w->where('type', 'KECIL')));

        // Filter model_id / color_id: rak berisi dicocokkan dengan isinya; rak
        // kosong dengan pengaturan rak atau barang yang pernah ada di situ.
        foreach (['model_id', 'color_id'] as $column) {
            if (!$request->filled($column)) {
                continue;
            }
            $value = $request->input($column);
            $query->where(fn($q) => $q
                ->whereHas('product', fn($p) => $p->where($column, $value))
                ->orWhere(fn($empty) => $empty
                    ->doesntHave('product')
                    ->where(fn($trace) => $trace
                        ->where($column, $value)
                        ->orWhereHas('product', fn($p) => $p->withTrashed()->where($column, $value)))));
        }
    }

    public function index(Request $request)
    {
        return $this->baseIndex(
            $request,
            Rack::class,
            ['product', 'size', 'color'],
            ['id', 'code', 'name'],
            $this->overviewStructure(),
            fn(Builder $query) => $this->listQuery($query, $request)
        );
    }

    public function master(Request $request)
    {
        return $this->baseMaster(
            $request,
            Rack::class,
            ['product', 'size', 'color'],
            ['id', 'code', 'name'],
            $this->overviewStructure(),
            fn(Builder $query) => $this->listQuery($query, $request)
        );
    }
    public function show($id)
    {
        return $this->baseShow(
            Rack::class,
            $id,
            ['product', 'product.model', 'product.color', 'product.size'],
            $this->detailStructure()
        );
    }
}