<?php

namespace App\Exports;

use App\Exports\Sheets\StockMovementsSheet;
use App\Exports\Sheets\StockSummarySheet;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;

/**
 * Kartu stok: sheet 1 ringkasan stok per produk, sheet 2 riwayat pergerakan.
 */
class StockCardExport implements WithMultipleSheets
{
    public function __construct(
        private Collection $products,
        private Collection $movements,
        private string $periodLabel,
        private string $timezone = 'Asia/Jakarta',
    ) {}

    public function sheets(): array
    {
        return [
            new StockSummarySheet($this->products),
            new StockMovementsSheet($this->movements, $this->periodLabel, $this->timezone),
        ];
    }
}
