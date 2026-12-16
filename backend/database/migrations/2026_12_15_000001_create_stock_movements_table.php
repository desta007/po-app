<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->uuid('organization_id');
            $table->uuid('product_id');
            $table->uuid('po_id')->nullable();
            $table->string('type', 20);
            // Bertanda: + menambah stok, − mengurangi stok.
            $table->decimal('quantity', 12, 2);
            $table->decimal('balance_after', 12, 2);
            $table->string('reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->foreign('organization_id')->references('id')->on('organizations')->cascadeOnDelete();
            $table->foreign('product_id')->references('id')->on('products')->cascadeOnDelete();
            $table->foreign('po_id')->references('id')->on('purchase_orders')->nullOnDelete();
            $table->index(['organization_id', 'product_id', 'created_at']);
            $table->index('po_id');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->decimal('stock_qty', 12, 2)->default(0)->change();
            $table->decimal('low_stock_threshold', 12, 2)->nullable()->after('track_stock');
        });

        Schema::table('purchase_orders', function (Blueprint $table) {
            // Snapshot kebijakan potong stok saat PO dibuat: null = tidak memotong
            // stok, 'on_create' = dipotong saat dibuat, 'on_complete' = saat selesai.
            $table->string('stock_policy', 20)->nullable()->after('source');
        });

        $this->backfill();
    }

    /**
     * Bangun ledger awal dari data lama sehingga SUM(quantity) per produk = stock_qty:
     * 1. PO katalog sudah memotong stok saat checkout (sebelum ada ledger) → tandai
     *    stock_policy 'on_create' dan catat movement `reserve` untuk yang masih aktif,
     *    agar pembatalan/penghapusan berikutnya mengembalikan stok dengan benar.
     * 2. Satu movement `opname` saldo awal per produk yang dilacak.
     * Tidak mengubah products.stock_qty.
     */
    public function backfill(): void
    {
        DB::table('purchase_orders')->where('source', 'catalog')->update(['stock_policy' => 'on_create']);

        $trackedProducts = DB::table('products')
            ->whereNull('deleted_at')
            ->where('track_stock', true)
            ->get(['id', 'organization_id', 'stock_qty'])
            ->keyBy('id');

        if ($trackedProducts->isEmpty()) {
            return;
        }

        $reserved = DB::table('purchase_order_items as i')
            ->join('purchase_orders as po', 'po.id', '=', 'i.po_id')
            ->where('po.source', 'catalog')
            ->whereNull('po.deleted_at')
            ->whereIn('po.status', ['draft', 'in_progress', 'completed'])
            ->whereNotNull('i.product_id')
            ->groupBy('i.po_id', 'i.product_id', 'po.created_at')
            ->select('i.po_id', 'i.product_id', 'po.created_at', DB::raw('SUM(i.quantity) as qty'))
            ->orderBy('po.created_at')
            ->get()
            ->filter(fn ($row) => $trackedProducts->has($row->product_id));

        $reservedPerProduct = [];
        $earliest = null;
        foreach ($reserved as $row) {
            $reservedPerProduct[$row->product_id] = ($reservedPerProduct[$row->product_id] ?? 0) + (float) $row->qty;
            $earliest = $earliest ?? Carbon::parse($row->created_at);
        }

        $now = now();
        $opnameAt = $earliest ? $earliest->copy()->subSecond() : $now;
        $rows = [];

        foreach ($trackedProducts as $product) {
            $initial = round((float) $product->stock_qty + ($reservedPerProduct[$product->id] ?? 0), 2);
            $rows[] = [
                'id' => (string) Str::uuid7(),
                'organization_id' => $product->organization_id,
                'product_id' => $product->id,
                'po_id' => null,
                'type' => 'opname',
                'quantity' => $initial,
                'balance_after' => $initial,
                'reason' => 'Saldo awal (migrasi ledger stok)',
                'created_by' => null,
                'created_at' => $opnameAt,
                'updated_at' => $opnameAt,
            ];
        }

        // Saldo berjalan untuk balance_after pada movement reserve hasil backfill.
        $running = [];
        foreach ($trackedProducts as $product) {
            $running[$product->id] = round((float) $product->stock_qty + ($reservedPerProduct[$product->id] ?? 0), 2);
        }

        foreach ($reserved as $row) {
            $qty = round((float) $row->qty, 2);
            $running[$row->product_id] = round($running[$row->product_id] - $qty, 2);
            $rows[] = [
                'id' => (string) Str::uuid7(),
                'organization_id' => $trackedProducts[$row->product_id]->organization_id,
                'product_id' => $row->product_id,
                'po_id' => $row->po_id,
                'type' => 'reserve',
                'quantity' => -$qty,
                'balance_after' => $running[$row->product_id],
                'reason' => 'Pesanan katalog (migrasi ledger stok)',
                'created_by' => null,
                'created_at' => $row->created_at,
                'updated_at' => $now,
            ];
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            DB::table('stock_movements')->insert($chunk);
        }
    }

    public function down(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->dropColumn('stock_policy');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn('low_stock_threshold');
            $table->integer('stock_qty')->default(0)->change();
        });

        Schema::dropIfExists('stock_movements');
    }
};
