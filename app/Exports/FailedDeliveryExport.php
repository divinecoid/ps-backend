<?php

namespace App\Exports;

use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;

class FailedDeliveryExport implements FromArray, WithHeadings, ShouldAutoSize
{
    public function __construct(private readonly array $rows)
    {
    }

    public function array(): array
    {
        return array_map(fn($r) => [
            $r['awb_code'], $r['customer_name'], $r['item_qty'], $r['status_label'],
            $r['marketplace'], $r['store'], $r['order_sn'], $r['failure_reason'], $r['note'],
            $r['failed_at'], $r['appealed_at'], $r['resolved_at'],
        ], $this->rows);
    }

    public function headings(): array
    {
        return [
            'Nomor AWB', 'Nama Customer', 'Jumlah Barang', 'Status', 'Marketplace', 'Toko',
            'No. Pesanan', 'Alasan', 'Catatan', 'Gagal Pada', 'Banding Pada', 'Selesai Pada',
        ];
    }
}
