<?php

namespace App\Http\Controllers\Transaction;

use App\Http\Controllers\Controller;
use App\Http\Traits\CrudTrait;
use App\Models\Transactions\OfflineSale;
use App\Models\Transactions\OfflineSaleDetail;
use App\Services\OfflineSaleService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Penjualan Offline: dozens out of the big warehouse, pieces out of a small-warehouse rack. */
class OfflineSaleController extends Controller
{
    use CrudTrait;

    public function __construct(private OfflineSaleService $service)
    {
    }

    public function index(Request $request)
    {
        return $this->baseIndex(
            $request,
            OfflineSale::class,
            ['user', 'details'],
            [],
            fn(OfflineSale $sale) => [
                'id' => $sale->id,
                'sale_date' => $sale->sale_date?->utc()->toISOString(),
                'customer_name' => $sale->customer_name,
                'user' => $sale->user ? ['name' => $sale->user->name] : null,
                'total_dozens' => intdiv((int) $sale->details->where('type', OfflineSaleDetail::DOZEN)->sum('qty_pieces'), OfflineSaleService::DOZEN_QTY),
                'total_pieces' => (int) $sale->details->where('type', OfflineSaleDetail::PIECE)->sum('qty_pieces'),
                'total_price' => $sale->details->sum('sell_price'),
                'notes' => $sale->notes,
            ],
            fn($query) => $query->orderBy('created_at', 'desc')
        );
    }

    public function show($id)
    {
        return $this->baseShow(
            OfflineSale::class,
            $id,
            ['user', 'details.model', 'details.color', 'details.size', 'details.rack'],
            fn(OfflineSale $sale) => [
                'id' => $sale->id,
                'sale_date' => $sale->sale_date?->utc()->toISOString(),
                'customer_name' => $sale->customer_name,
                'notes' => $sale->notes,
                'user' => $sale->user ? ['id' => $sale->user->id, 'name' => $sale->user->name] : null,
                'total_price' => $sale->details->sum('sell_price'),
                'details' => $sale->details->map(fn(OfflineSaleDetail $d) => [
                    'id' => $d->id,
                    'type' => $d->type,
                    'barcode' => $d->barcode,
                    'rack' => $d->rack ? ['code' => $d->rack->code, 'name' => $d->rack->name] : null,
                    'model' => $d->model?->name ?: $d->model?->sku,
                    'color' => $d->color?->name ?: $d->color?->code,
                    'size' => $d->size?->name ?: $d->size?->code,
                    'qty_pieces' => $d->qty_pieces,
                    'dozens' => $d->type === OfflineSaleDetail::DOZEN ? intdiv($d->qty_pieces, OfflineSaleService::DOZEN_QTY) : null,
                    'sell_price' => $d->sell_price,
                ])->values(),
            ]
        );
    }

    /** Items with stock, searchable by model / color / size name, to start a sale from. */
    public function items(Request $request)
    {
        return $this->successResponse(
            $this->service->itemsWithStock($request->query('search'), min((int) $request->query('limit', 50), 200), $this->itemFilters($request))
        );
    }

    /** Choices for the Model / Warna / Ukuran filters of the item list. */
    public function itemFilterOptions(Request $request)
    {
        return $this->successResponse($this->service->itemFacets($this->itemFilters($request)));
    }

    private function itemFilters(Request $request): array
    {
        return array_filter($request->only(['model_id', 'color_id', 'size_id']), fn($v) => is_string($v) && $v !== '');
    }

    /** Racks that hold one model / color / size, each with its stock. */
    public function racks(Request $request)
    {
        return $this->baseValidate($request, [
            'model_id' => 'required|uuid',
            'color_id' => 'required|uuid',
            'size_id' => 'required|uuid',
        ], fn($data) => $this->successResponse(
            $this->service->racksWithItem($data['model_id'], $data['color_id'], $data['size_id'])
        ));
    }

    /** Scanned rack QR: the rack, its warehouse type, and (big warehouse) what it holds. */
    public function validateRack(Request $request)
    {
        return $this->baseValidate($request, ['code' => 'required|string'], function ($data) {
            try {
                $rack = $this->service->findRack(trim($data['code']));
            } catch (\DomainException $e) {
                return $this->errorResponse(404, $e->getMessage());
            }
            $type = $rack->warehouse?->type;
            if (!in_array($type, ['BESAR', 'KECIL'], true)) {
                return $this->errorResponse(422, "Rak {$rack->name} tidak berada di gudang besar/kecil.");
            }

            return $this->successResponse([
                'rack' => [
                    'id' => $rack->id,
                    'code' => $rack->code,
                    'name' => $rack->name,
                    'warehouse' => $rack->warehouse?->name,
                    'type' => $type,
                ],
                'items' => $type === 'BESAR' ? $this->service->bigRackStock($rack) : [],
            ]);
        });
    }

    /** Scanned barcode against the chosen rack: D for a big rack, P for a small rack. */
    public function validateBarcode(Request $request)
    {
        return $this->baseValidate($request, [
            'barcode' => 'required|string',
            'rack_id' => ['required', Rule::exists('mdx_racks', 'id')->whereNull('deleted_at')],
        ], function ($data) {
            try {
                $rack = $this->service->findRack($data['rack_id']);
                $barcode = trim($data['barcode']);

                if ($rack->warehouse?->type === 'BESAR') {
                    $dozen = $this->service->resolveDozen($barcode, $rack);

                    return $this->successResponse([
                        'type' => OfflineSaleDetail::DOZEN,
                        'barcode' => $barcode,
                        'model_id' => $dozen['model_id'],
                        'color_id' => $dozen['color_id'],
                        'size_id' => $dozen['size_id'],
                        'model' => $dozen['model'],
                        'color' => $dozen['color'],
                        'size' => $dozen['size'],
                        'qty_pieces' => OfflineSaleService::DOZEN_QTY,
                    ]);
                }

                $product = $this->service->resolvePiece($barcode, $rack);

                return $this->successResponse([
                    'type' => OfflineSaleDetail::PIECE,
                    'barcode' => $barcode,
                    'model_id' => $product->model_id,
                    'color_id' => $product->color_id,
                    'size_id' => $product->size_id,
                    'model' => $product->model?->name ?: $product->model?->sku,
                    'color' => $product->color?->name ?: $product->color?->code,
                    'size' => $product->size?->name ?: $product->size?->code,
                    'qty_pieces' => 1,
                ]);
            } catch (\DomainException $e) {
                return $this->errorResponse(422, $e->getMessage());
            }
        });
    }

    /**
     * Saves the sale and takes the stock out, all or nothing.
     *
     * Each item is either a scanned barcode (`barcode`) or, for a big-warehouse
     * rack only, a quantity of dozens of one model / color / size (`dozens`).
     */
    public function submit(Request $request)
    {
        $exists = fn(string $table) => ['required', Rule::exists($table, 'id')->whereNull('deleted_at')];

        return $this->baseValidate($request, [
            'customer_name' => 'nullable|string|max:255',
            'notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1',
            'items.*.rack_id' => $exists('mdx_racks'),
            'items.*.barcode' => 'nullable|string|distinct',
            'items.*.dozens' => 'nullable|integer|min:1|max:100000',
            'items.*.model_id' => 'nullable|required_without:items.*.barcode|exists:mdx_models,id',
            'items.*.color_id' => 'nullable|required_without:items.*.barcode|exists:mdx_colors,id',
            'items.*.size_id' => 'nullable|required_without:items.*.barcode|exists:mdx_sizes,id',
            'items.*.sell_price' => 'nullable|numeric|min:0',
        ], function ($data) {
            foreach ($data['items'] as $item) {
                if (empty($item['barcode']) && empty($item['dozens'])) {
                    return $this->errorResponse(422, 'Setiap item harus berisi barcode atau jumlah lusin.');
                }
            }

            try {
                $sale = DB::transaction(function () use ($data) {
                    $sale = OfflineSale::create([
                        'user_id' => Auth::id(),
                        'sale_date' => now(),
                        'customer_name' => $data['customer_name'] ?? null,
                        'notes' => $data['notes'] ?? null,
                    ]);

                    foreach ($data['items'] as $item) {
                        $this->process($sale, $item);
                    }

                    return $sale;
                });
            } catch (\DomainException $e) {
                return $this->errorResponse(422, $e->getMessage());
            } catch (\Throwable $e) {
                report($e);

                return $this->errorResponse(500, 'Gagal menyimpan penjualan offline: ' . $e->getMessage());
            }

            $sale->load('details');
            $dozens = intdiv((int) $sale->details->where('type', OfflineSaleDetail::DOZEN)->sum('qty_pieces'), OfflineSaleService::DOZEN_QTY);
            $pieces = (int) $sale->details->where('type', OfflineSaleDetail::PIECE)->sum('qty_pieces');

            return $this->successResponse(
                ['id' => $sale->id, 'total_dozens' => $dozens, 'total_pieces' => $pieces],
                "Penjualan offline tersimpan: {$dozens} lusin, {$pieces} pcs. Stok telah dikurangi."
            );
        });
    }

    private function process(OfflineSale $sale, array $item): void
    {
        $rack = $this->service->findRack($item['rack_id']);
        $base = [
            'offline_sale_id' => $sale->id,
            'rack_id' => $rack->id,
            'sell_price' => $item['sell_price'] ?? null,
        ];

        if ($rack->warehouse?->type === 'BESAR') {
            if (!empty($item['barcode'])) {
                $dozen = $this->service->resolveDozen($item['barcode'], $rack);
                $this->service->takeDozens($dozen['model_id'], $dozen['color_id'], $dozen['size_id'], $rack, 1, $dozen['series']);
                if ($dozen['product']) {
                    $this->service->retireDozenProduct($dozen['product']);
                }
                OfflineSaleDetail::create($base + [
                    'type' => OfflineSaleDetail::DOZEN,
                    'barcode' => $item['barcode'],
                    'product_id' => $dozen['product']?->id,
                    'series' => $dozen['series'],
                    'model_id' => $dozen['model_id'],
                    'color_id' => $dozen['color_id'],
                    'size_id' => $dozen['size_id'],
                    'qty_pieces' => OfflineSaleService::DOZEN_QTY,
                ]);

                return;
            }

            $dozens = (int) $item['dozens'];
            $this->service->takeDozens($item['model_id'], $item['color_id'], $item['size_id'], $rack, $dozens);
            OfflineSaleDetail::create($base + [
                'type' => OfflineSaleDetail::DOZEN,
                'model_id' => $item['model_id'],
                'color_id' => $item['color_id'],
                'size_id' => $item['size_id'],
                'qty_pieces' => $dozens * OfflineSaleService::DOZEN_QTY,
            ]);

            return;
        }

        // Small warehouse: pieces are always scanned.
        if (empty($item['barcode'])) {
            throw new \DomainException("Barang satuan dari rak {$rack->name} harus di-scan.");
        }
        $product = $this->service->resolvePiece($item['barcode'], $rack, lock: true);
        foreach (['model_id', 'color_id', 'size_id'] as $field) {
            if (!empty($item[$field]) && $item[$field] !== $product->{$field}) {
                throw new \DomainException("Barang {$item['barcode']} bukan barang yang dipilih.");
            }
        }
        OfflineSaleDetail::create($base + [
            'type' => OfflineSaleDetail::PIECE,
            'barcode' => $item['barcode'],
            'product_id' => $product->id,
            'series' => $product->series,
            'model_id' => $product->model_id,
            'color_id' => $product->color_id,
            'size_id' => $product->size_id,
            'qty_pieces' => 1,
        ]);
        $product->delete();
    }
}
