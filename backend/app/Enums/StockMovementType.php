<?php

namespace App\Enums;

enum StockMovementType: string
{
    case IN = 'in';
    case RESERVE = 'reserve';
    case RELEASE = 'release';
    case ADJUSTMENT = 'adjustment';
    case OPNAME = 'opname';

    public function label(): string
    {
        return match ($this) {
            self::IN => 'Stok Masuk',
            self::RESERVE => 'Dipakai Pesanan',
            self::RELEASE => 'Dikembalikan dari Pesanan',
            self::ADJUSTMENT => 'Penyesuaian',
            self::OPNAME => 'Stok Opname',
        };
    }
}
