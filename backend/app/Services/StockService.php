<?php

namespace App\Services;

use App\Enums\PurchaseOrderStatus;
use App\Enums\StockMovementType;
use App\Models\Organization;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\StockMovement;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Satu-satunya pintu untuk mengubah products.stock_qty. Setiap perubahan dicatat
 * sebagai baris StockMovement, sehingga SUM(quantity) per produk = stock_qty.
 */
class StockService
{
    public const POLICY_ON_CREATE = 'on_create';

    public const POLICY_ON_COMPLETE = 'on_complete';

    /** Ambang "stok menipis" bila produk tidak punya low_stock_threshold sendiri. */
    public const DEFAULT_LOW_STOCK_THRESHOLD = 5;

    public function __construct(private StockAlertService $alerts) {}

    /**
     * Kebijakan potong stok untuk PO baru — disimpan di PO (snapshot) supaya
     * perubahan pengaturan toko tidak berlaku mundur ke PO yang sudah ada.
     */
    public function policyForNewOrder(Organization $org, string $source): ?string
    {
        if ($source === 'catalog') {
            return self::POLICY_ON_CREATE;
        }

        return match ($org->stockSettings()['deduction_mode']) {
            'on_create' => self::POLICY_ON_CREATE,
            'on_complete' => self::POLICY_ON_COMPLETE,
            default => null,
        };
    }

    /**
     * Samakan stok yang ditahan PO dengan kondisi PO saat ini (item, status,
     * terhapus). Dipanggil setelah PO dibuat, diedit, berubah status, atau dihapus.
     * Selisihnya dihitung dari ledger, jadi aman dipanggil berulang (idempoten).
     */
    public function syncOrder(PurchaseOrder $po): void
    {
        if (! $po->stock_policy) {
            return;
        }

        DB::transaction(function () use ($po) {
            $held = $this->heldByOrder($po);
            $desired = $this->desiredForOrder($po);

            $productIds = array_values(array_unique(array_merge(array_keys($held), array_keys($desired))));
            if (empty($productIds)) {
                return;
            }

            $products = Product::withoutGlobalScope('organization')
                ->withTrashed()
                ->where('organization_id', $po->organization_id)
                ->whereIn('id', $productIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $deltas = [];
            foreach ($productIds as $pid) {
                $product = $products->get($pid);
                if (! $product) {
                    continue;
                }

                $current = $held[$pid] ?? 0.0;
                // Produk yang tidak dilacak: jangan ubah apa pun yang sudah ditahan.
                $target = $product->track_stock ? ($desired[$pid] ?? 0.0) : $current;
                $delta = round($target - $current, 2);

                if (abs($delta) >= 0.01) {
                    $deltas[$pid] = $delta;
                }
            }

            $this->assertAvailable($po, $products, $deltas);

            foreach ($deltas as $pid => $delta) {
                $this->move(
                    $products->get($pid),
                    -$delta,
                    $delta > 0 ? StockMovementType::RESERVE : StockMovementType::RELEASE,
                    $po,
                );
            }
        });
    }

    /**
     * Catat saldo awal produk baru sebagai movement opname (stock_qty sudah terisi).
     */
    public function recordInitial(Product $product): void
    {
        $qty = round((float) $product->stock_qty, 2);
        if (! $product->track_stock || $qty == 0.0) {
            return;
        }

        StockMovement::create([
            'organization_id' => $product->organization_id,
            'product_id' => $product->id,
            'type' => StockMovementType::OPNAME,
            'quantity' => $qty,
            'balance_after' => $qty,
            'reason' => 'Stok awal',
            'created_by' => auth()->id(),
        ]);
    }

    /**
     * Setel stok ke jumlah tertentu (stok opname / koreksi). Null bila tidak berubah.
     */
    public function adjust(Product $product, float $newQty, ?string $reason = null, StockMovementType $type = StockMovementType::ADJUSTMENT): ?StockMovement
    {
        return DB::transaction(function () use ($product, $newQty, $reason, $type) {
            $locked = $this->lock($product);
            $delta = round($newQty - (float) $locked->stock_qty, 2);

            if (abs($delta) < 0.01) {
                return null;
            }

            $movement = $this->move($locked, $delta, $type, null, $reason);
            $product->stock_qty = $locked->stock_qty;

            return $movement;
        });
    }

    /**
     * Stok masuk (restock / hasil produksi).
     */
    public function receive(Product $product, float $qty, ?string $reason = null): StockMovement
    {
        return DB::transaction(function () use ($product, $qty, $reason) {
            $locked = $this->lock($product);
            $movement = $this->move($locked, round($qty, 2), StockMovementType::IN, null, $reason);
            $product->stock_qty = $locked->stock_qty;

            return $movement;
        });
    }

    /**
     * Jumlah yang sedang ditahan PO per produk, dari ledger (reserve − release).
     *
     * @return array<string, float>
     */
    private function heldByOrder(PurchaseOrder $po): array
    {
        return StockMovement::withoutGlobalScope('organization')
            ->where('organization_id', $po->organization_id)
            ->where('po_id', $po->id)
            ->whereIn('type', [StockMovementType::RESERVE->value, StockMovementType::RELEASE->value])
            ->groupBy('product_id')
            ->selectRaw('product_id, SUM(quantity) as total')
            ->pluck('total', 'product_id')
            ->map(fn ($total) => round(-(float) $total, 2))
            ->all();
    }

    /**
     * Jumlah yang seharusnya ditahan PO per produk menurut status & kebijakannya.
     *
     * @return array<string, float>
     */
    private function desiredForOrder(PurchaseOrder $po): array
    {
        $status = $po->status;
        $completed = $status === PurchaseOrderStatus::COMPLETED;

        // Batal → kembalikan semua. Dihapus → kembalikan, kecuali PO selesai
        // (barang sudah keluar, penghapusan hanya merapikan data).
        if ($status === PurchaseOrderStatus::CANCELLED || ($po->trashed() && ! $completed)) {
            return [];
        }

        if ($po->stock_policy === self::POLICY_ON_COMPLETE && ! $completed) {
            return [];
        }

        $desired = [];
        foreach ($po->items()->whereNotNull('product_id')->get(['product_id', 'quantity']) as $item) {
            $desired[$item->product_id] = round(($desired[$item->product_id] ?? 0) + (float) $item->quantity, 2);
        }

        return $desired;
    }

    /**
     * Tolak pemotongan yang melebihi sisa stok. Kebijakan 'on_complete' tidak
     * diblokir (barang sudah dibuat/dikirim — ledger mencatat kenyataan), begitu
     * juga bila toko mengizinkan stok minus.
     *
     * @param  array<string, float>  $deltas
     */
    private function assertAvailable(PurchaseOrder $po, $products, array $deltas): void
    {
        if ($po->stock_policy === self::POLICY_ON_COMPLETE) {
            return;
        }

        $org = $po->relationLoaded('organization') ? $po->organization : Organization::find($po->organization_id);
        if ($po->source !== 'catalog' && $org?->stockSettings()['allow_negative']) {
            return;
        }

        $errors = [];
        foreach ($deltas as $pid => $delta) {
            $product = $products->get($pid);
            if ($delta > 0 && $delta > (float) $product->stock_qty) {
                $remaining = $this->formatQty((float) $product->stock_qty);
                $errors[] = "Stok \"{$product->name}\" tidak mencukupi (tersisa {$remaining}).";
            }
        }

        if (! empty($errors)) {
            throw ValidationException::withMessages(['items' => $errors]);
        }
    }

    private function lock(Product $product): Product
    {
        return Product::withoutGlobalScope('organization')
            ->withTrashed()
            ->whereKey($product->getKey())
            ->lockForUpdate()
            ->firstOrFail();
    }

    /**
     * Ubah saldo produk (harus sudah di-lock) dan catat movement-nya.
     */
    private function move(Product $product, float $quantity, StockMovementType $type, ?PurchaseOrder $po = null, ?string $reason = null): StockMovement
    {
        $before = round((float) $product->stock_qty, 2);
        $balance = round($before + $quantity, 2);

        $product->stock_qty = $balance;
        $product->save();

        $this->alerts->check($product, $before, $balance);

        return StockMovement::create([
            // Diisi eksplisit: alur publik (checkout katalog) tidak punya user login.
            'organization_id' => $product->organization_id,
            'product_id' => $product->id,
            'po_id' => $po?->id,
            'type' => $type,
            'quantity' => round($quantity, 2),
            'balance_after' => $balance,
            'reason' => $reason,
            'created_by' => auth()->id(),
        ]);
    }

    private function formatQty(float $qty): string
    {
        return rtrim(rtrim(number_format($qty, 2, ',', '.'), '0'), ',');
    }
}
