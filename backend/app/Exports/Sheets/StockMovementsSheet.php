<?php

namespace App\Exports\Sheets;

use App\Models\StockMovement;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStrictNullComparison;
use Maatwebsite\Excel\Concerns\WithStyles;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class StockMovementsSheet implements FromCollection, ShouldAutoSize, WithHeadings, WithMapping, WithStrictNullComparison, WithStyles, WithTitle
{
    public function __construct(
        private Collection $movements,
        private string $periodLabel,
        private string $timezone,
    ) {}

    public function title(): string
    {
        return 'Riwayat Stok';
    }

    public function collection(): Collection
    {
        return $this->movements;
    }

    public function headings(): array
    {
        return [
            ["Riwayat Stok — {$this->periodLabel}"],
            ['Waktu', 'Produk', 'Satuan', 'Jenis', 'Masuk', 'Keluar', 'Saldo', 'No. PO', 'Keterangan', 'Oleh'],
        ];
    }

    /**
     * @param  StockMovement  $movement
     */
    public function map($movement): array
    {
        $qty = (float) $movement->quantity;

        return [
            $movement->created_at?->timezone($this->timezone)->format('d/m/Y H:i'),
            $movement->product?->name ?? '-',
            $movement->product?->unit ?? 'pcs',
            $movement->type->label(),
            $qty > 0 ? $qty : '',
            $qty < 0 ? abs($qty) : '',
            (float) $movement->balance_after,
            $movement->purchaseOrder?->po_number ?? '',
            $movement->reason ?? '',
            $movement->creator?->name ?? ($movement->po_id ? 'Katalog online' : 'Sistem'),
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => ['font' => ['bold' => true, 'size' => 12]],
            2 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F4E79']],
            ],
        ];
    }
}
