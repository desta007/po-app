<?php

namespace App\Exports\Sheets;

use App\Models\Product;
use App\Services\StockService;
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

class StockSummarySheet implements FromCollection, ShouldAutoSize, WithHeadings, WithMapping, WithStrictNullComparison, WithStyles, WithTitle
{
    private int $row = 0;

    public function __construct(private Collection $products) {}

    public function title(): string
    {
        return 'Ringkasan Stok';
    }

    public function collection(): Collection
    {
        return $this->products;
    }

    public function headings(): array
    {
        return ['No', 'Produk', 'SKU', 'Kategori', 'Satuan', 'Stok', 'Batas Menipis', 'Status', 'Harga Pokok', 'Nilai Persediaan'];
    }

    /**
     * @param  Product  $product
     */
    public function map($product): array
    {
        $qty = (float) $product->stock_qty;
        $threshold = (float) ($product->low_stock_threshold ?? StockService::DEFAULT_LOW_STOCK_THRESHOLD);
        $cost = (float) ($product->cost ?? 0);

        $status = match (true) {
            $qty <= 0 => 'Habis',
            $qty <= $threshold => 'Menipis',
            default => 'Aman',
        };

        return [
            ++$this->row,
            $product->name,
            $product->sku ?? '',
            $product->category ?? '',
            $product->unit ?? 'pcs',
            $qty,
            $threshold,
            $status,
            $cost,
            $qty > 0 ? round($qty * $cost, 2) : 0,
        ];
    }

    public function styles(Worksheet $sheet): array
    {
        return [
            1 => [
                'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F4E79']],
            ],
        ];
    }
}
