<?php

namespace App\Services;

use App\Enums\MemberRole;
use App\Jobs\SendWhatsAppNotification;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Peringatan stok menipis / habis. Dipicu hanya saat saldo MELINTASI ambang
 * (dari atas ke bawah), bukan setiap perubahan — dan di-dedupe per produk
 * supaya stok yang naik-turun di sekitar ambang tidak membanjiri notifikasi.
 */
class StockAlertService
{
    /** Jeda minimum antar peringatan yang sama untuk satu produk. */
    public const DEDUPE_HOURS = 6;

    public function __construct(private NotificationService $notifications) {}

    public function check(Product $product, float $before, float $after): void
    {
        if (! $product->track_stock || $after >= $before) {
            return;
        }

        $threshold = (float) ($product->low_stock_threshold ?? StockService::DEFAULT_LOW_STOCK_THRESHOLD);

        $type = match (true) {
            $before > 0 && $after <= 0 => 'out',
            $before > $threshold && $after <= $threshold && $after > 0 => 'low',
            default => null,
        };

        if ($type === null) {
            return;
        }

        // Kirim setelah transaksi commit: perubahan stok yang di-rollback (mis. PO
        // ditolak) tidak boleh memicu notifikasi. Di luar transaksi langsung jalan.
        $productId = $product->getKey();
        DB::afterCommit(fn () => $this->send($productId, $type, $after, $threshold));
    }

    private function send(string $productId, string $type, float $qty, float $threshold): void
    {
        if (! Cache::add("stock-alert:{$productId}:{$type}", true, now()->addHours(self::DEDUPE_HOURS))) {
            return;
        }

        $product = Product::withoutGlobalScope('organization')->withTrashed()->find($productId);
        $org = $product ? Organization::find($product->organization_id) : null;
        if (! $product || ! $org) {
            return;
        }

        $unit = $product->unit ?: 'pcs';
        $remaining = $this->formatQty($qty);

        [$title, $message] = $type === 'out'
            ? ["Stok habis: {$product->name}", "Stok {$product->name} sudah habis ({$remaining} {$unit}). Pesanan katalog untuk produk ini akan ditolak sampai stok ditambah."]
            : ["Stok menipis: {$product->name}", "Sisa stok {$product->name} tinggal {$remaining} {$unit} (batas {$this->formatQty($threshold)} {$unit}). Segera tambah stok."];

        $recipients = OrganizationMember::withoutGlobalScope('organization')->where('organization_id', $org->id)
            ->whereIn('role', [MemberRole::OWNER->value, MemberRole::ADMIN->value])
            ->pluck('user_id');

        foreach ($recipients as $userId) {
            $this->notifications->createInAppNotification($userId, $title, $message, null, $org->id);
        }

        if ($org->isPremium() && $org->stockSettings()['notify_whatsapp']) {
            $ownerId = OrganizationMember::withoutGlobalScope('organization')->where('organization_id', $org->id)
                ->where('role', MemberRole::OWNER->value)
                ->value('user_id');
            $phone = $org->phone ?: ($ownerId ? User::find($ownerId)?->phone : null);

            if ($phone) {
                $icon = $type === 'out' ? '🚫' : '⚠️';
                SendWhatsAppNotification::dispatch($phone, "{$icon} *{$title}*\n{$org->name}\n\n{$message}");
            }
        }
    }

    private function formatQty(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 2, ',', '.'), '0'), ',');
    }
}
