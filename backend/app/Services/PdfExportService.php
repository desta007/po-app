<?php

namespace App\Services;

use App\Enums\MemberRole;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\Product;
use App\Models\PurchaseOrder;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use setasign\Fpdi\Fpdi;

class PdfExportService
{
    public function generateInvoice(PurchaseOrder $po): \Barryvdh\DomPDF\PDF
    {
        $po->load('items', 'customer', 'organization');

        $paperHeight = $this->calculatePaperHeight($po);

        return Pdf::loadView('pdf.invoice', [
            'po' => $po,
            'organization' => $po->organization,
            'customer' => $po->customer,
            'items' => $po->items,
        ])->setPaper([0, 0, 226.77, $paperHeight], 'portrait');
    }

    /**
     * Calculate paper height in points based on content.
     * 1mm = 2.835 points
     */
    private function calculatePaperHeight(PurchaseOrder $po): float
    {
        $mmToPoints = 2.835;

        // Base heights in mm — adjusted for actual CSS rendering
        // @page margin: 5mm top + 5mm bottom, plus body padding
        $margin = 12;

        // Header: org name (15px bold) only + border-bottom padding (10px) + margin-bottom (10px)
        $header = 18;

        // Invoice info section: "INVOICE" title (14px bold) + PO number + table rows + borders/padding
        $invoiceInfo = 34;

        // Items table header row with border
        $tableHeader = 10;

        // Summary section: total qty + subtotal + grand total with border-top padding
        $summary = 29;

        // Footer: text + border-top + margin-top (15px) + padding
        $footer = 14;

        // Dynamic heights
        // Each item uses 1 <tr> with columns (Item | QTY | Unit Price | Total).
        // Long item names wrap to ~2 lines in the narrow Item column.
        $itemHeight = 16;
        $itemCount = $po->items->count();

        // Items with notes take extra space (additional <span> line)
        $itemsWithNotes = $po->items->filter(fn ($item) => ! empty($item->notes))->count();

        // Items with a product discount get an extra "Diskon" row below the item
        $itemsWithDiscount = $po->items->filter(fn ($item) => $item->discount_amount > 0)->count();

        // Conditional sections
        $hasDiscount = $po->discount > 0;
        $hasTax = $po->tax > 0;
        $hasShipping = $po->shipping_cost > 0;
        $hasNotes = ! empty($po->notes);
        $hasBankInfo = ! empty($po->organization->settings['bank_info']['bank_name'] ?? null);
        $hasLogo = ! empty($po->organization->logo_url);
        $hasPhone = ! empty($po->customer->phone);
        $hasPaymentMethod = ! empty($po->payment_method);

        $totalMm = $margin
            + $header
            + ($hasLogo ? 15 : 0)   // logo img (40px max) + margin
            + $invoiceInfo
            + ($hasPhone ? 5 : 0)
            + ($hasPaymentMethod ? 5 : 0)
            + $tableHeader
            + ($itemCount * $itemHeight)
            + ($itemsWithNotes * 5)
            + ($itemsWithDiscount * 6)
            + $summary
            + ($hasDiscount ? 5 : 0)
            + ($hasTax ? 5 : 0)
            + ($hasShipping ? 5 : 0)
            + ($hasNotes ? 16 : 0)   // notes section: border-top + padding + text
            + ($hasBankInfo ? 21 : 0) // bank info: border-top + 3 lines of text + padding
            + $footer;

        // Safety buffer to prevent content overflow causing a page break
        $totalMm += 8;

        return round($totalMm * $mmToPoints, 2);
    }

    /**
     * Generate corporate-style invoice (A4 paper).
     */
    public function generateCorporateInvoice(PurchaseOrder $po): \Barryvdh\DomPDF\PDF
    {
        $po->load('items', 'customer', 'organization');

        return Pdf::loadView('pdf.invoice-corporate', [
            'po' => $po,
            'organization' => $po->organization,
            'customer' => $po->customer,
            'items' => $po->items,
        ])->setPaper('a4', 'portrait');
    }

    /**
     * Invoice corporate versi 2 (A4) — layout header "INVOICE" + tabel merah + footer bar.
     */
    public function generateCorporateInvoiceV2(PurchaseOrder $po): \Barryvdh\DomPDF\PDF
    {
        return Pdf::loadView('pdf.invoice-corporate-v2', $this->corporateV2ViewData($po, false))
            ->setPaper('a4', 'portrait');
    }

    private function corporateV2ViewData(PurchaseOrder $po, bool $isHtml): array
    {
        $po->load('items', 'customer', 'organization', 'creator');

        // "Dibuat Oleh": pembuat PO + perannya di organisasi (bila masih anggota).
        $preparedBy = null;
        if ($po->creator) {
            $role = OrganizationMember::where('organization_id', $po->organization_id)
                ->where('user_id', $po->creator->id)
                ->value('role');
            $role = $role instanceof MemberRole ? $role : MemberRole::tryFrom((string) $role);

            $preparedBy = [
                'name' => $po->creator->full_name ?: $po->creator->name,
                'role' => $role?->label(),
            ];
        }

        return [
            'po' => $po,
            'organization' => $po->organization,
            'customer' => $po->customer,
            'items' => $po->items,
            'preparedBy' => $preparedBy,
            'is_html' => $isHtml,
        ];
    }

    private function generateInvoiceByFormat(PurchaseOrder $po, string $format): \Barryvdh\DomPDF\PDF
    {
        return match ($format) {
            'corporate' => $this->generateCorporateInvoice($po),
            'corporate_v2' => $this->generateCorporateInvoiceV2($po),
            default => $this->generateInvoice($po),
        };
    }

    /**
     * Generate merged PDF from multiple POs.
     *
     * @param  Collection<int, PurchaseOrder>  $purchaseOrders
     * @param  string  $format  'receipt', 'corporate' or 'corporate_v2'
     * @return string PDF binary content
     */
    public function generateBulkPdf(Collection $purchaseOrders, string $format): string
    {
        $tempFiles = [];

        try {
            // Generate individual PDFs and save to temp files
            foreach ($purchaseOrders as $po) {
                $pdf = $this->generateInvoiceByFormat($po, $format);

                $tempFile = tempnam(sys_get_temp_dir(), 'po_pdf_');
                file_put_contents($tempFile, $pdf->output());
                $tempFiles[] = $tempFile;
            }

            // Merge all PDFs using FPDI
            $merger = new Fpdi;

            foreach ($tempFiles as $file) {
                $pageCount = $merger->setSourceFile($file);
                for ($i = 1; $i <= $pageCount; $i++) {
                    $templateId = $merger->importPage($i);
                    $size = $merger->getTemplateSize($templateId);
                    $merger->AddPage($size['orientation'], [$size['width'], $size['height']]);
                    $merger->useTemplate($templateId);
                }
            }

            return $merger->Output('S');
        } finally {
            // Clean up temp files
            foreach ($tempFiles as $file) {
                if (file_exists($file)) {
                    @unlink($file);
                }
            }
        }
    }

    /**
     * Generate product labels PDF from multiple POs.
     *
     * @param  Collection<int, PurchaseOrder>  $purchaseOrders
     * @param  string  $size  '40x20' or '50x20'
     */
    public function generateLabels(Collection $purchaseOrders, string $size): \Barryvdh\DomPDF\PDF
    {
        $data = $this->labelsViewData($purchaseOrders, $size);

        $mmToPt = 2.835;
        $paperWidthPt = round($data['labelWidth'] * $mmToPt, 2);
        $paperHeightPt = round($data['labelHeight'] * $mmToPt, 2);

        return Pdf::loadView('pdf.labels', $data)
            ->setPaper([0, 0, $paperWidthPt, $paperHeightPt], 'portrait');
    }

    /**
     * Bangun data view label produk (dipakai versi PDF & HTML).
     *
     * @param  Collection<int, PurchaseOrder>  $purchaseOrders
     */
    private function labelsViewData(Collection $purchaseOrders, string $size): array
    {
        $dimensionsMap = [
            '25x15' => ['width' => 25, 'height' => 15],
            '30x15' => ['width' => 30, 'height' => 15],
            '30x20' => ['width' => 30, 'height' => 20],
            '50x30' => ['width' => 50, 'height' => 30],
        ];
        $dimensions = $dimensionsMap[$size] ?? $dimensionsMap['30x20'];

        // Build flat list of labels: one per quantity unit per product item per PO.
        // Page numbers are sequential across the whole PO (all products), e.g. 1/5..5/5.
        $labels = [];
        foreach ($purchaseOrders as $po) {
            $po->load('items', 'customer');
            $deliveryDate = $po->delivery_date ? Carbon::parse($po->delivery_date)->translatedFormat('d M y') : '-';

            // Total labels for this PO across all product items.
            $poTotal = 0;
            foreach ($po->items as $item) {
                $poTotal += max(1, (int) $item->quantity);
            }

            // Show only the sequence part of the PO number (e.g. "001" from
            // "PO-20260822-001"), matching the address labels.
            $poSeq = $po->po_number_seq;

            // Catatan internal PO (mis. "di vakum per 2 pcs") untuk petugas packing.
            $notes = trim((string) $po->notes);

            $pageIndex = 0;
            foreach ($po->items as $item) {
                $qty = max(1, (int) $item->quantity);
                for ($i = 0; $i < $qty; $i++) {
                    $pageIndex++;
                    $labels[] = [
                        'po_number' => $poSeq,
                        'delivery_date' => $deliveryDate,
                        'customer' => $po->customer->name ?? '-',
                        'product' => $item->product_name,
                        'notes' => $notes,
                        'page_index' => $pageIndex,
                        'page_total' => $poTotal,
                    ];
                }
            }
        }

        return [
            'labels' => $labels,
            'labelWidth' => $dimensions['width'],
            'labelHeight' => $dimensions['height'],
        ];
    }

    /**
     * Generate shipping address labels PDF from multiple POs.
     * One label per PO (recipient = customer address, sender = organization).
     *
     * @param  Collection<int, PurchaseOrder>  $purchaseOrders
     * @param  string  $size  '100x150', '100x100', '80x50', '60x50', or '50x50'
     */
    public function generateAddressLabels(Collection $purchaseOrders, string $size): \Barryvdh\DomPDF\PDF
    {
        $data = $this->addressLabelsViewData($purchaseOrders, $size);

        $mmToPt = 2.835;
        $paperWidthPt = round($data['labelWidth'] * $mmToPt, 2);
        $paperHeightPt = round($data['labelHeight'] * $mmToPt, 2);

        return Pdf::loadView('pdf.address-labels', $data)
            ->setPaper([0, 0, $paperWidthPt, $paperHeightPt], 'portrait');
    }

    /**
     * Bangun data view label alamat (dipakai versi PDF & HTML).
     *
     * @param  Collection<int, PurchaseOrder>  $purchaseOrders
     */
    private function addressLabelsViewData(Collection $purchaseOrders, string $size): array
    {
        $dimensionsMap = [
            '100x150' => ['width' => 100, 'height' => 150],
            '100x100' => ['width' => 100, 'height' => 100],
            '80x50' => ['width' => 80, 'height' => 50],
            '60x50' => ['width' => 60, 'height' => 50],
            '50x50' => ['width' => 50, 'height' => 50],
        ];
        $dimensions = $dimensionsMap[$size] ?? $dimensionsMap['100x150'];

        $labels = [];
        foreach ($purchaseOrders as $po) {
            $po->load('customer', 'organization');
            $deliveryDate = $po->delivery_date ? Carbon::parse($po->delivery_date)->translatedFormat('d M Y') : '-';

            // Show only the sequence part of the PO number (e.g. "001" from "PO-20260822-001").
            $poSeq = $po->po_number_seq;

            $labels[] = [
                'po_number' => $poSeq,
                'delivery_date' => $deliveryDate,
                'sender_name' => $po->organization->name ?? '-',
                'sender_phone' => $po->organization->phone ?? '',
                'sender_address' => $po->organization->address ?? '',
                'recipient_name' => $po->customer->name ?? '-',
                'recipient_phone' => $po->customer->phone ?? '',
                'recipient_address' => $po->customer->address ?? '',
            ];
        }

        return [
            'labels' => $labels,
            'labelWidth' => $dimensions['width'],
            'labelHeight' => $dimensions['height'],
        ];
    }

    /**
     * Generate a product-catalog PDF (A4) for an organization.
     *
     * Only active products flagged for the catalog are included, grouped by
     * category. Product photos are embedded from the local public disk when the
     * file exists; otherwise a "Tanpa Foto" placeholder is shown (never errors).
     *
     * @param  Collection<int, Product>  $products
     */
    public function generateCatalog(Organization $organization, Collection $products): \Barryvdh\DomPDF\PDF
    {
        return Pdf::loadView('pdf.catalog', $this->catalogViewData($organization, $products, false))
            ->setPaper('a4', 'portrait');
    }

    /**
     * Data untuk view katalog. $isHtml=true memakai URL gambar (untuk cetak di
     * browser); false memakai path lokal disk (untuk DomPDF).
     */
    private function catalogViewData(Organization $organization, Collection $products, bool $isHtml): array
    {
        $groups = [];
        foreach ($products as $product) {
            $product->setRelation('organization', $organization);
            $category = $product->category ?: 'Lainnya';
            $groups[$category][] = [
                'name' => $product->name,
                'price' => $product->finalPrice(),
                'original_price' => $product->hasActiveDiscount() ? (float) $product->price : null,
                'unit' => $product->unit ?: 'pcs',
                'description' => $product->description,
                'out_of_stock' => $product->track_stock && (float) $product->stock_qty <= 0,
                'image_path' => $isHtml
                    ? $this->resolveImageUrl($product->image_url)
                    : $this->resolveLocalImagePath($product->image_url),
            ];
        }

        return [
            'organization' => $organization,
            'groups' => $groups,
            'logoPath' => $isHtml
                ? $this->resolveImageUrl($organization->logo_url)
                : $this->resolveLocalImagePath($organization->logo_url),
            'generatedAt' => Carbon::now()->translatedFormat('d M Y'),
        ];
    }

    /*
     |-------------------------------------------------------------------------
     | Render HTML (untuk cetak via window.print() di iOS/Bluefy — WKWebView
     | tak bisa memberi opsi Print pada PDF, tapi window.print() halaman HTML
     | memicu AirPrint). Blade PDF sudah berupa dokumen HTML lengkap; di sini
     | kita render dengan is_html=true agar gambar memakai URL, bukan path disk.
     |-------------------------------------------------------------------------
     */

    public function htmlInvoice(PurchaseOrder $po): string
    {
        $po->load('items', 'customer', 'organization');

        return view('pdf.invoice', [
            'po' => $po,
            'organization' => $po->organization,
            'customer' => $po->customer,
            'items' => $po->items,
            'is_html' => true,
        ])->render();
    }

    public function htmlCorporateInvoice(PurchaseOrder $po): string
    {
        $po->load('items', 'customer', 'organization');

        return view('pdf.invoice-corporate', [
            'po' => $po,
            'organization' => $po->organization,
            'customer' => $po->customer,
            'items' => $po->items,
            'is_html' => true,
        ])->render();
    }

    public function htmlCorporateInvoiceV2(PurchaseOrder $po): string
    {
        return view('pdf.invoice-corporate-v2', $this->corporateV2ViewData($po, true))->render();
    }

    /** @param  Collection<int, PurchaseOrder>  $purchaseOrders */
    public function htmlLabels(Collection $purchaseOrders, string $size): string
    {
        return view('pdf.labels', $this->labelsViewData($purchaseOrders, $size))->render();
    }

    /** @param  Collection<int, PurchaseOrder>  $purchaseOrders */
    public function htmlAddressLabels(Collection $purchaseOrders, string $size): string
    {
        return view('pdf.address-labels', $this->addressLabelsViewData($purchaseOrders, $size))->render();
    }

    public function htmlCatalog(Organization $organization, Collection $products): string
    {
        return view('pdf.catalog', $this->catalogViewData($organization, $products, true))->render();
    }

    /**
     * Gabungkan beberapa invoice jadi satu dokumen HTML dengan page-break antar-PO.
     * Blade invoice adalah dokumen HTML utuh, jadi kita ekstrak <style> + isi <body>
     * lalu susun ulang menjadi satu dokumen valid.
     *
     * @param  Collection<int, PurchaseOrder>  $purchaseOrders
     */
    public function htmlBulk(Collection $purchaseOrders, string $format): string
    {
        $styles = [];
        $bodies = [];

        foreach ($purchaseOrders as $po) {
            $html = match ($format) {
                'corporate' => $this->htmlCorporateInvoice($po),
                'corporate_v2' => $this->htmlCorporateInvoiceV2($po),
                default => $this->htmlInvoice($po),
            };

            [$style, $body] = $this->splitHtmlDocument($html);
            if ($style !== '' && ! in_array($style, $styles, true)) {
                $styles[] = $style;
            }
            $bodies[] = $body;
        }

        $break = '<div style="page-break-before: always;"></div>';
        $inner = implode($break, $bodies);
        $styleTag = '<style>'.implode("\n", $styles).'</style>';

        return '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1">'
            .$styleTag.'</head><body>'.$inner.'</body></html>';
    }

    /**
     * Pecah dokumen HTML utuh menjadi [gabungan isi <style>, isi <body>].
     */
    private function splitHtmlDocument(string $html): array
    {
        $styles = '';
        if (preg_match_all('/<style\b[^>]*>(.*?)<\/style>/is', $html, $m)) {
            $styles = implode("\n", $m[1]);
        }

        $body = $html;
        if (preg_match('/<body\b[^>]*>(.*)<\/body>/is', $html, $bm)) {
            $body = $bm[1];
        }

        return [trim($styles), $body];
    }

    /**
     * Resolve URL gambar untuk cetak HTML di browser. Mengembalikan URL asset
     * lokal (same-origin, lolos CSP img-src 'self') bila file ada; null untuk
     * gambar remote/hilang (jatuh ke placeholder, konsisten dengan versi PDF).
     */
    private function resolveImageUrl(?string $imageUrl): ?string
    {
        if (! $imageUrl) {
            return null;
        }

        if (str_starts_with($imageUrl, 'http://') || str_starts_with($imageUrl, 'https://')) {
            return null;
        }

        $relative = ltrim(str_replace('/storage/', '', $imageUrl), '/');

        return is_file(storage_path('app/public/'.$relative))
            ? asset('storage/'.$relative)
            : null;
    }

    /**
     * Resolve a stored image URL (e.g. "/storage/products/x.jpg") to an absolute
     * local filesystem path DomPDF can embed. Returns null when the value is empty,
     * points at a remote/non-local location, or the file does not exist on disk.
     */
    private function resolveLocalImagePath(?string $imageUrl): ?string
    {
        if (! $imageUrl) {
            return null;
        }

        // Remote images (e.g. S3 absolute URLs) can't be embedded because DomPDF
        // has remote loading disabled — fall back to the placeholder instead.
        if (str_starts_with($imageUrl, 'http://') || str_starts_with($imageUrl, 'https://')) {
            return null;
        }

        $relative = ltrim(str_replace('/storage/', '', $imageUrl), '/');
        $path = storage_path('app/public/'.$relative);

        return is_file($path) ? $path : null;
    }

    /**
     * Generate receipt-style invoice as PNG image.
     */
    public function generateInvoiceImage(PurchaseOrder $po): string
    {
        $pdf = $this->generateInvoice($po);
        $pdfContent = $pdf->output();

        if (! extension_loaded('imagick')) {
            throw new \RuntimeException('Imagick extension is required for image export.');
        }

        $imagick = new \Imagick;
        $imagick->setResolution(200, 200);
        $imagick->readImageBlob($pdfContent);
        $imagick->setImageFormat('png');
        $imagick->setImageBackgroundColor('white');
        $imagick->setImageAlphaChannel(\Imagick::ALPHACHANNEL_REMOVE);
        $imagick->mergeImageLayers(\Imagick::LAYERMETHOD_FLATTEN);

        $imageBlob = $imagick->getImageBlob();
        $imagick->clear();
        $imagick->destroy();

        return $imageBlob;
    }
}
