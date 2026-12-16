<?php

namespace App\Http\Controllers;

use App\Enums\StockMovementType;
use App\Exports\StockCardExport;
use App\Http\Resources\ProductResource;
use App\Http\Resources\StockMovementResource;
use App\Models\Product;
use App\Models\StockMovement;
use App\Services\FreeTierLimitService;
use App\Services\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;

/**
 * Kelola stok: riwayat pergerakan (ledger), stok masuk, penyesuaian/opname,
 * ringkasan & daftar stok menipis, serta pengaturan potong stok organisasi.
 * Semua query otomatis ter-scope ke organisasi aktif lewat BelongsToOrganization.
 */
class StockController extends Controller
{
    public function __construct(
        private StockService $stockService,
        private FreeTierLimitService $limitService,
    ) {}

    public function movements(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'product_id' => ['nullable', 'uuid'],
            'po_id' => ['nullable', 'uuid'],
            'type' => ['nullable', Rule::enum(StockMovementType::class)],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
        ]);

        $query = StockMovement::with('product:id,name,unit', 'purchaseOrder:id,po_number', 'creator:id,name');

        foreach (['product_id', 'po_id', 'type'] as $field) {
            if ($value = $request->input($field)) {
                $query->where($field, $value);
            }
        }

        $this->applyDateRange($query, $request->input('from'), $request->input('to'), $this->timezone($request));

        $movements = $query->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($request->integer('per_page', 30));

        return StockMovementResource::collection($movements);
    }

    public function summary(): JsonResponse
    {
        $threshold = StockService::DEFAULT_LOW_STOCK_THRESHOLD;
        $tracked = Product::where('track_stock', true)->where('is_active', true);

        return response()->json([
            'data' => [
                'tracked_products' => (clone $tracked)->count(),
                'out_of_stock' => (clone $tracked)->where('stock_qty', '<=', 0)->count(),
                'low_stock' => (clone $tracked)->where('stock_qty', '>', 0)
                    ->whereRaw('stock_qty <= COALESCE(low_stock_threshold, ?)', [$threshold])
                    ->count(),
                // Nilai persediaan dengan harga modal (cost); stok minus tidak dihitung.
                'inventory_value' => round((float) (clone $tracked)->where('stock_qty', '>', 0)
                    ->sum(DB::raw('stock_qty * COALESCE(cost, 0)')), 2),
                'products_without_cost' => (clone $tracked)->where('stock_qty', '>', 0)
                    ->where(fn ($q) => $q->whereNull('cost')->orWhere('cost', 0))
                    ->count(),
                'default_low_stock_threshold' => $threshold,
            ],
        ]);
    }

    /** Produk aktif yang dilacak dengan stok di bawah/sama dengan ambang (termasuk habis). */
    public function low(): AnonymousResourceCollection
    {
        $products = Product::with('organization')
            ->where('track_stock', true)
            ->where('is_active', true)
            ->whereRaw('stock_qty <= COALESCE(low_stock_threshold, ?)', [StockService::DEFAULT_LOW_STOCK_THRESHOLD])
            ->orderBy('stock_qty')
            ->orderBy('name')
            ->get();

        return ProductResource::collection($products);
    }

    public function receive(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'quantity' => ['required', 'numeric', 'gt:0', 'max:9999999999'],
            'reason' => ['nullable', 'string', 'max:255'],
        ], [
            'quantity.gt' => 'Jumlah stok masuk harus lebih dari 0.',
        ]);

        if ($response = $this->ensureTracked($product)) {
            return $response;
        }

        $movement = $this->stockService->receive($product, (float) $data['quantity'], $data['reason'] ?? null);

        return response()->json([
            'data' => [
                'product' => new ProductResource($product->load('organization')),
                'movement' => new StockMovementResource($movement->load('creator:id,name')),
            ],
            'message' => 'Stok masuk berhasil dicatat.',
        ], 201);
    }

    public function adjust(Request $request, Product $product): JsonResponse
    {
        $data = $request->validate([
            'new_quantity' => ['required', 'numeric', 'min:0', 'max:9999999999'],
            'reason' => ['required', 'string', 'max:255'],
            'is_opname' => ['nullable', 'boolean'],
        ], [
            'reason.required' => 'Alasan penyesuaian wajib diisi.',
        ]);

        if ($response = $this->ensureTracked($product)) {
            return $response;
        }

        $movement = $this->stockService->adjust(
            $product,
            (float) $data['new_quantity'],
            $data['reason'],
            ($data['is_opname'] ?? false) ? StockMovementType::OPNAME : StockMovementType::ADJUSTMENT,
        );

        return response()->json([
            'data' => [
                'product' => new ProductResource($product->load('organization')),
                'movement' => $movement ? new StockMovementResource($movement->load('creator:id,name')) : null,
            ],
            'message' => $movement ? 'Stok berhasil disesuaikan.' : 'Stok tidak berubah.',
        ]);
    }

    /**
     * Ekspor Excel kartu stok (Premium): ringkasan stok produk dilacak + riwayat
     * pergerakan pada periode terpilih (default 30 hari terakhir), urut kronologis.
     */
    public function export(Request $request)
    {
        $request->validate([
            'product_id' => ['nullable', 'uuid'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);

        $user = $request->user();
        if (! $this->limitService->canBypass($user->currentOrganization, $user)) {
            return $this->limitService->premiumFeatureResponse(
                'Ekspor kartu stok hanya tersedia untuk paket Premium.',
                'stock_export',
            );
        }

        $tz = $this->timezone($request);
        $from = $request->filled('from') ? Carbon::parse($request->input('from'), $tz) : now($tz)->subDays(29);
        $to = $request->filled('to') ? Carbon::parse($request->input('to'), $tz) : now($tz);

        $products = Product::where('track_stock', true)
            ->when($request->input('product_id'), fn ($q, $id) => $q->whereKey($id))
            ->orderBy('category')->orderBy('name')
            ->get();

        $query = StockMovement::with('product:id,name,unit', 'purchaseOrder:id,po_number', 'creator:id,name')
            ->when($request->input('product_id'), fn ($q, $id) => $q->where('product_id', $id));
        $this->applyDateRange($query, $from->toDateString(), $to->toDateString(), $tz);
        $movements = $query->orderBy('created_at')->orderBy('id')->get();

        $period = $from->format('d/m/Y').' – '.$to->format('d/m/Y');
        $filename = 'Kartu-Stok-'.$from->format('Ymd').'-'.$to->format('Ymd').'.xlsx';

        return Excel::download(new StockCardExport($products, $movements, $period, $tz), $filename);
    }

    /**
     * Zona waktu organisasi (disimpan saat registrasi), default WIB. Waktu di DB
     * berupa UTC; batas hari filter & tampilan Excel harus mengikuti waktu toko.
     */
    private function timezone(Request $request): string
    {
        $tz = $request->user()->currentOrganization?->settings['timezone'] ?? null;

        return is_string($tz) && in_array($tz, timezone_identifiers_list(), true) ? $tz : 'Asia/Jakarta';
    }

    /** Filter created_at per hari kalender di zona waktu toko (inklusif). */
    private function applyDateRange($query, ?string $from, ?string $to, string $tz): void
    {
        if ($from) {
            $query->where('created_at', '>=', Carbon::parse($from, $tz)->startOfDay()->utc());
        }

        if ($to) {
            $query->where('created_at', '<', Carbon::parse($to, $tz)->addDay()->startOfDay()->utc());
        }
    }

    public function settings(Request $request): JsonResponse
    {
        return response()->json(['data' => $request->user()->currentOrganization->stockSettings()]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $data = $request->validate([
            'deduction_mode' => ['required', Rule::in(['off', 'on_create', 'on_complete'])],
            'allow_negative' => ['required', 'boolean'],
            'notify_whatsapp' => ['sometimes', 'boolean'],
        ]);

        $org = $request->user()->currentOrganization;
        $current = $org->stockSettings();
        $notifyWhatsapp = (bool) ($data['notify_whatsapp'] ?? $current['notify_whatsapp']);

        // Peringatan WhatsApp adalah fitur Premium; mematikannya selalu boleh.
        if ($notifyWhatsapp && ! $current['notify_whatsapp'] && ! $this->limitService->canBypass($org, $request->user())) {
            return $this->limitService->premiumFeatureResponse(
                'Peringatan stok via WhatsApp hanya tersedia untuk paket Premium.',
                'stock_whatsapp_alert',
            );
        }

        $settings = $org->settings ?? [];
        $settings['stock'] = [
            'deduction_mode' => $data['deduction_mode'],
            'allow_negative' => (bool) $data['allow_negative'],
            'notify_whatsapp' => $notifyWhatsapp,
        ];
        $org->update(['settings' => $settings]);

        return response()->json([
            'data' => $org->stockSettings(),
            'message' => 'Pengaturan stok berhasil diperbarui. Berlaku untuk pesanan baru.',
        ]);
    }

    private function ensureTracked(Product $product): ?JsonResponse
    {
        if ($product->track_stock) {
            return null;
        }

        return response()->json([
            'message' => 'Produk ini tidak melacak stok. Aktifkan "Lacak stok" di pengaturan produk terlebih dahulu.',
        ], 422);
    }
}
