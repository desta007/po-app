<?php

namespace App\Http\Controllers;

use App\Enums\PurchaseOrderStatus;
use App\Http\Requests\PurchaseOrder\CancelPurchaseOrderRequest;
use App\Http\Requests\PurchaseOrder\StorePurchaseOrderRequest;
use App\Http\Requests\PurchaseOrder\UpdatePurchaseOrderRequest;
use App\Http\Requests\PurchaseOrder\UpdateStatusRequest;
use App\Http\Resources\PurchaseOrderResource;
use App\Models\PurchaseOrder;
use App\Exports\PurchaseOrdersExport;
use App\Services\FreeTierLimitService;
use App\Services\PdfExportService;
use App\Services\PurchaseOrderService;
use App\Services\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

class PurchaseOrderController extends Controller
{
    public function __construct(
        private PurchaseOrderService $poService,
        private PdfExportService $pdfService,
        private FreeTierLimitService $limitService,
        private StockService $stockService,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $query = PurchaseOrder::with('customer', 'items');

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('po_number', 'ilike', "%{$search}%")
                  ->orWhereHas('customer', function ($cq) use ($search) {
                      $cq->where('name', 'ilike', "%{$search}%")
                         ->orWhere('phone', 'ilike', "%{$search}%");
                  })
                  ->orWhereHas('items', function ($iq) use ($search) {
                      $iq->where('product_name', 'ilike', "%{$search}%");
                  });
            });
        }

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        if ($paymentStatus = $request->input('payment_status')) {
            $query->where('payment_status', $paymentStatus);
        }

        if ($source = $request->input('source')) {
            $query->where('source', $source);
        }

        if ($customerId = $request->input('customer_id')) {
            $query->where('customer_id', $customerId);
        }

        if ($from = $request->input('from_date')) {
            $query->where('delivery_date', '>=', $from);
        }

        if ($to = $request->input('to_date')) {
            $query->where('delivery_date', '<=', $to);
        }

        $sortBy = $request->input('sort_by', 'created_at');
        $sortDir = $request->input('sort_dir', 'desc');
        $allowedSorts = ['created_at', 'delivery_date', 'order_date', 'po_number', 'total'];
        if (!in_array($sortBy, $allowedSorts)) {
            $sortBy = 'created_at';
        }

        $pos = $query->orderBy($sortBy, $sortDir === 'asc' ? 'asc' : 'desc')
            ->paginate($request->input('per_page', 20));

        return PurchaseOrderResource::collection($pos);
    }

    public function store(StorePurchaseOrderRequest $request): JsonResponse
    {
        $user = $request->user();
        $org = $user->currentOrganization;
        if (!$this->limitService->canBypass($org, $user)) {
            if ($response = $this->limitService->checkPoLimit($user->current_org_id)) {
                return $response;
            }
        }

        $data = $this->withoutNulls($request->except('items'));
        $items = $request->input('items');

        $po = $this->poService->create($data, $items);

        return response()->json([
            'data' => new PurchaseOrderResource($po->load('items', 'customer', 'statusHistory')),
            'message' => 'Purchase Order berhasil dibuat.',
        ], 201);
    }

    public function show(PurchaseOrder $purchaseOrder): PurchaseOrderResource
    {
        return new PurchaseOrderResource(
            $purchaseOrder->load('items', 'customer', 'statusHistory', 'creator')
        );
    }

    public function update(UpdatePurchaseOrderRequest $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $data = $this->withoutNulls($request->except('items'));
        $items = $request->input('items', []);

        $po = $this->poService->update($purchaseOrder, $data, $items);

        return response()->json([
            'data' => new PurchaseOrderResource($po->load('items', 'customer', 'statusHistory')),
            'message' => 'Purchase Order berhasil diperbarui.',
        ]);
    }

    /**
     * Buang entri bernilai null dari payload PO. Kolom numerik seperti
     * `dp_amount`/`paid_amount` bersifat NOT NULL DEFAULT 0, sehingga klien yang
     * mengirim null (mis. field yang tidak diisi) akan memicu error DB. Dengan
     * menghapus key null, kolom memakai nilai default / nilai lama saat update.
     */
    private function withoutNulls(array $data): array
    {
        return array_filter($data, fn ($value) => !is_null($value));
    }

    public function destroy(PurchaseOrder $purchaseOrder): JsonResponse
    {
        DB::transaction(function () use ($purchaseOrder) {
            // Kembalikan statistik pelanggan jika PO sempat dihitung (status completed),
            // agar counter total_orders/total_revenue tidak menjadi basi setelah dihapus.
            if ($purchaseOrder->status === PurchaseOrderStatus::COMPLETED && $purchaseOrder->customer) {
                $customer = $purchaseOrder->customer;
                $customer->decrement('total_orders');
                $customer->decrement('total_revenue', $purchaseOrder->total);
            }

            $purchaseOrder->delete();

            // Lepas stok yang ditahan PO yang masih berjalan. PO selesai tidak
            // dikembalikan (barang sudah keluar); PO batal sudah dikembalikan.
            $this->stockService->syncOrder($purchaseOrder);
        });

        return response()->json(['message' => 'Purchase Order berhasil dihapus.']);
    }

    public function updateStatus(UpdateStatusRequest $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $newStatus = PurchaseOrderStatus::from($request->status);
        $po = $this->poService->updateStatus($purchaseOrder, $newStatus, $request->reason);

        return response()->json([
            'data' => new PurchaseOrderResource($po),
            'message' => "Status berhasil diubah menjadi {$newStatus->label()}.",
        ]);
    }

    public function cancel(CancelPurchaseOrderRequest $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $po = $this->poService->cancel($purchaseOrder, $request->reason);

        return response()->json([
            'data' => new PurchaseOrderResource($po),
            'message' => 'Purchase Order berhasil dibatalkan.',
        ]);
    }

    public function updatePayment(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $request->validate([
            'payment_status' => ['required', 'in:unpaid,dp,paid'],
            'paid_amount' => ['required', 'numeric', 'min:0'],
            'payment_method' => ['nullable', 'string', 'max:100'],
        ]);

        $purchaseOrder->update([
            'payment_status' => $request->payment_status,
            'paid_amount' => $request->paid_amount,
            'payment_method' => $request->payment_method,
        ]);

        return response()->json([
            'data' => new PurchaseOrderResource($purchaseOrder->fresh('items', 'customer', 'statusHistory')),
            'message' => 'Status pembayaran berhasil diperbarui.',
        ]);
    }

    public function updateTracking(Request $request, PurchaseOrder $purchaseOrder): JsonResponse
    {
        $request->validate([
            'tracking_number' => ['nullable', 'string', 'max:100'],
        ]);

        $purchaseOrder->update(['tracking_number' => $request->input('tracking_number')]);

        return response()->json([
            'data' => new PurchaseOrderResource($purchaseOrder->fresh('items', 'customer', 'statusHistory')),
            'message' => 'Nomor resi berhasil diperbarui.',
        ]);
    }

    public function duplicate(PurchaseOrder $purchaseOrder): JsonResponse
    {
        $user = auth()->user();
        $org = $user->currentOrganization;
        if (!$this->limitService->canBypass($org, $user)) {
            if ($response = $this->limitService->checkPoLimit($user->current_org_id)) {
                return $response;
            }
        }

        $newPo = $this->poService->duplicate($purchaseOrder);

        return response()->json([
            'data' => new PurchaseOrderResource($newPo->load('items', 'customer')),
            'message' => 'Purchase Order berhasil diduplikasi.',
        ], 201);
    }

    public function bulkExportPdf(Request $request)
    {
        $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:50'],
            'ids.*' => ['required', 'uuid'],
            'format' => ['required', 'in:receipt,corporate,corporate_v2'],
        ]);

        $pos = PurchaseOrder::whereIn('id', $request->ids)
            ->with('items', 'customer', 'organization')
            ->get();

        if ($pos->isEmpty()) {
            return response()->json(['message' => 'Tidak ada PO yang ditemukan.'], 404);
        }

        // Maintain the order from request
        $ordered = collect($request->ids)
            ->map(fn($id) => $pos->firstWhere('id', $id))
            ->filter();

        $pdfContent = $this->pdfService->generateBulkPdf($ordered, $request->format);

        $filename = 'Bulk-Invoice-' . now()->format('Ymd-His') . '.pdf';

        return response($pdfContent, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"{$filename}\"",
        ]);
    }

    public function bulkExportLabels(Request $request)
    {
        $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:50'],
            'ids.*' => ['required', 'uuid'],
            'size' => ['required', 'in:25x15,30x15,30x20,50x30'],
        ]);

        $pos = PurchaseOrder::whereIn('id', $request->ids)
            ->with('items', 'customer')
            ->get();

        if ($pos->isEmpty()) {
            return response()->json(['message' => 'Tidak ada PO yang ditemukan.'], 404);
        }

        $ordered = collect($request->ids)
            ->map(fn($id) => $pos->firstWhere('id', $id))
            ->filter();

        $pdf = $this->pdfService->generateLabels($ordered, $request->size);

        $filename = 'Labels-' . now()->format('Ymd-His') . '.pdf';

        return $pdf->stream($filename);
    }

    public function bulkExportAddressLabels(Request $request)
    {
        $request->validate([
            'ids' => ['required', 'array', 'min:1', 'max:50'],
            'ids.*' => ['required', 'uuid'],
            'size' => ['required', 'in:100x150,100x100,80x50,60x50,50x50'],
        ]);

        $pos = PurchaseOrder::whereIn('id', $request->ids)
            ->with('customer', 'organization')
            ->get();

        if ($pos->isEmpty()) {
            return response()->json(['message' => 'Tidak ada PO yang ditemukan.'], 404);
        }

        $ordered = collect($request->ids)
            ->map(fn($id) => $pos->firstWhere('id', $id))
            ->filter();

        $pdf = $this->pdfService->generateAddressLabels($ordered, $request->size);

        $filename = 'AddressLabels-' . now()->format('Ymd-His') . '.pdf';

        return $pdf->stream($filename);
    }

    public function exportPdf(PurchaseOrder $purchaseOrder)
    {
        $pdf = $this->pdfService->generateInvoice($purchaseOrder);

        return $pdf->download("Invoice-{$purchaseOrder->po_number}.pdf");
    }

    public function exportCorporatePdf(PurchaseOrder $purchaseOrder)
    {
        $pdf = $this->pdfService->generateCorporateInvoice($purchaseOrder);

        return $pdf->download("Invoice-{$purchaseOrder->po_number}.pdf");
    }

    public function exportCorporatePdfV2(PurchaseOrder $purchaseOrder)
    {
        $pdf = $this->pdfService->generateCorporateInvoiceV2($purchaseOrder);

        return $pdf->download("Invoice-{$purchaseOrder->po_number}.pdf");
    }

    public function exportImage(PurchaseOrder $purchaseOrder)
    {
        try {
            $imageBlob = $this->pdfService->generateInvoiceImage($purchaseOrder);

            return response($imageBlob, 200, [
                'Content-Type' => 'image/png',
                'Content-Disposition' => "inline; filename=\"Invoice-{$purchaseOrder->po_number}.png\"",
            ]);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 500);
        }
    }

    public function exportHtml(PurchaseOrder $purchaseOrder)
    {
        $purchaseOrder->load('items', 'customer', 'organization');

        // Pass a flag so the view can use URL instead of local path for the logo
        $html = view('pdf.invoice', [
            'po' => $purchaseOrder,
            'organization' => $purchaseOrder->organization,
            'customer' => $purchaseOrder->customer,
            'items' => $purchaseOrder->items,
            'is_html' => true,
        ])->render();

        return response($html);
    }

    public function exportExcel(Request $request)
    {
        $query = PurchaseOrder::with('customer', 'items');

        if ($search = $request->input('search')) {
            $query->where(function ($q) use ($search) {
                $q->where('po_number', 'ilike', "%{$search}%")
                  ->orWhereHas('customer', function ($cq) use ($search) {
                      $cq->where('name', 'ilike', "%{$search}%")
                         ->orWhere('phone', 'ilike', "%{$search}%");
                  })
                  ->orWhereHas('items', function ($iq) use ($search) {
                      $iq->where('product_name', 'ilike', "%{$search}%");
                  });
            });
        }

        if ($status = $request->input('status')) {
            $query->where('status', $status);
        }

        if ($paymentStatus = $request->input('payment_status')) {
            $query->where('payment_status', $paymentStatus);
        }

        $sortBy = $request->input('sort_by', 'created_at');
        $sortDir = $request->input('sort_dir', 'desc');
        $allowedSorts = ['created_at', 'delivery_date', 'order_date', 'po_number', 'total'];
        if (!in_array($sortBy, $allowedSorts)) {
            $sortBy = 'created_at';
        }

        $pos = $query->orderBy($sortBy, $sortDir === 'asc' ? 'asc' : 'desc')->get();

        $filename = 'PurchaseOrders-' . now()->format('Ymd-His') . '.xlsx';

        return Excel::download(new PurchaseOrdersExport($pos), $filename);
    }
}
