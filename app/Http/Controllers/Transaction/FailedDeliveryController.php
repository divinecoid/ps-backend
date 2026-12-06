<?php

namespace App\Http\Controllers\Transaction;

use App\Enums\FailedDeliveryStatus;
use App\Exports\FailedDeliveryExport;
use App\Http\Controllers\Controller;
use App\Models\MasterData\Marketplace;
use App\Models\MasterData\OnlineStore;
use App\Models\Transactions\FailedDelivery;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

/** "Pengantaran Gagal": parcels the courier could not deliver, tracked through the appeal. */
class FailedDeliveryController extends Controller
{
    public function index(Request $request)
    {
        $filters = $this->filters($request);

        // Counts ignore the status filter so the tabs can show every status at once.
        $counts = $this->query($filters, withStatus: false)
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');

        $rows = $this->query($filters)->with(['marketplace:id,name', 'store:id,store_name'])
            ->orderByDesc('failed_at')->limit(1000)->get();

        return response()->json([
            'success' => true,
            'message' => 'OK',
            'data' => [
                'rows' => $rows->map(fn(FailedDelivery $f) => $this->present($f))->values(),
                'summary' => [
                    'total' => (int) $counts->sum(),
                    'pending' => (int) ($counts['pending'] ?? 0),
                    'appealed' => (int) ($counts['appealed'] ?? 0),
                    'resolved' => (int) ($counts['resolved'] ?? 0),
                ],
            ],
        ]);
    }

    public function update(Request $request, string $id)
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(FailedDeliveryStatus::class)],
            'note' => 'nullable|string|max:1000',
        ]);

        $failed = FailedDelivery::findOrFail($id);
        $status = FailedDeliveryStatus::from($data['status']);

        $failed->status = $status;
        if (array_key_exists('note', $data)) {
            $failed->note = $data['note'];
        }
        // Keep the date each stage was first reached; going back to pending clears nothing.
        if ($status === FailedDeliveryStatus::APPEALED && !$failed->appealed_at) {
            $failed->appealed_at = now();
        }
        if ($status === FailedDeliveryStatus::RESOLVED) {
            $failed->appealed_at ??= now();
            $failed->resolved_at ??= now();
        }
        $failed->save();

        return response()->json([
            'success' => true,
            'message' => 'Status diperbarui',
            'data' => $this->present($failed->load(['marketplace:id,name', 'store:id,store_name'])),
        ]);
    }

    public function export(Request $request)
    {
        $rows = $this->query($this->filters($request))->with(['marketplace:id,name', 'store:id,store_name'])
            ->orderByDesc('failed_at')->get()->map(fn(FailedDelivery $f) => $this->present($f))->all();

        return Excel::download(new FailedDeliveryExport($rows), 'pengantaran-gagal_' . now()->format('Ymd') . '.xlsx');
    }

    public function options()
    {
        return response()->json([
            'success' => true,
            'message' => 'OK',
            'data' => [
                'marketplaces' => Marketplace::orderBy('name')->get(['id', 'name']),
                'stores' => OnlineStore::orderBy('store_name')->get(['id', 'store_name', 'marketplace_id']),
            ],
        ]);
    }

    private function query(array $filters, bool $withStatus = true)
    {
        $q = FailedDelivery::query();

        if ($withStatus && !empty($filters['status'])) {
            $q->where('status', $filters['status']);
        }
        if (!empty($filters['marketplace_id'])) {
            $q->where('marketplace_id', $filters['marketplace_id']);
        }
        if (!empty($filters['online_store_id'])) {
            $q->where('online_store_id', $filters['online_store_id']);
        }
        if (!empty($filters['date_from'])) {
            $q->where('failed_at', '>=', $filters['date_from'] . ' 00:00:00');
        }
        if (!empty($filters['date_to'])) {
            $q->where('failed_at', '<=', $filters['date_to'] . ' 23:59:59');
        }
        if (!empty($filters['search'])) {
            $like = '%' . $filters['search'] . '%';
            $q->where(fn($w) => $w->where('awb_code', 'like', $like)
                ->orWhere('customer_name', 'like', $like)
                ->orWhere('order_sn', 'like', $like));
        }

        return $q;
    }

    private function present(FailedDelivery $f): array
    {
        return [
            'id' => $f->id,
            'awb_code' => $f->awb_code,
            'customer_name' => $f->customer_name,
            'item_qty' => $f->item_qty,
            'status' => $f->status->value,
            'status_label' => $f->status->label(),
            'order_sn' => $f->order_sn,
            'marketplace' => $f->marketplace?->name,
            'store' => $f->store?->store_name,
            'failure_reason' => $f->failure_reason,
            'note' => $f->note,
            'failed_at' => $f->failed_at?->toIso8601String(),
            'appealed_at' => $f->appealed_at?->toIso8601String(),
            'resolved_at' => $f->resolved_at?->toIso8601String(),
        ];
    }

    private function filters(Request $request): array
    {
        return $request->validate([
            'status' => ['nullable', Rule::enum(FailedDeliveryStatus::class)],
            'marketplace_id' => 'nullable|string',
            'online_store_id' => 'nullable|string',
            'date_from' => 'nullable|date_format:Y-m-d',
            'date_to' => 'nullable|date_format:Y-m-d',
            'search' => 'nullable|string|max:100',
        ]);
    }
}
