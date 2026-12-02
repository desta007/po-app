import { useQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { purchaseOrdersApi } from '@/api/purchase-orders';
import { settingsApi } from '@/api/settings';
import { ensurePrinterReady, connectPrinter, connectSerialPrinter, printReceipt, isBluetoothPrintingSupported, isSerialPrintingSupported, bluetoothUnsupportedReason, connectedTransport, describePrintError, runPrinterDiagnostics, getPaperWidth, setPaperWidth, type PaperWidth } from '@/lib/thermal-printer';
import { PageHeader } from '@/components/layout/page-header';
import { Button } from '@/components/ui/button';
import { Table, TableHeader, TableBody, TableRow, TableHead, TableCell } from '@/components/ui/table';
import { EmptyState } from '@/components/ui/empty-state';
import { Skeleton } from '@/components/ui/skeleton';
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger } from '@/components/ui/dropdown-menu';
import { Dialog, DialogHeader, DialogBody, DialogFooter } from '@/components/ui/dialog';
import { useNavigate, useSearchParams } from 'react-router-dom';
import { Download, Search, FileText, Eye, MessageCircle, Pencil, XCircle, Trash2, ArrowUpDown, ArrowUp, ArrowDown, ChevronLeft, ChevronRight, Printer, X, Loader2, Tag, Bluetooth, Usb, Check, MapPin, Stethoscope, Copy, ListChecks } from 'lucide-react';
import { PO_STATUS_CONFIG, PAYMENT_STATUS_CONFIG } from '@/lib/constants';
import { formatRupiah, formatDate, openBlankTab, fillPdfTab } from '@/lib/utils';
import { tryOpenPdfViaSignedUrl } from '@/api/print';
import { useState, useEffect } from 'react';
import { toast } from 'sonner';
import { useQuota } from '@/hooks/use-quota';
import { Crown } from 'lucide-react';
import type { PurchaseOrder } from '@/types/purchase-order';

export default function PurchaseOrderListPage() {
  const navigate = useNavigate();
  const { poUsage, isPremiumOrAdmin } = useQuota();
  const [searchParams, setSearchParams] = useSearchParams();
  const [search, setSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState('');
  const [paymentFilter, setPaymentFilter] = useState('');
  const [sourceFilter, setSourceFilter] = useState('');
  const [sortBy, setSortBy] = useState<string>('created_at');
  const [sortDir, setSortDir] = useState<'asc' | 'desc'>('desc');
  const [selectedIds, setSelectedIds] = useState<Set<string>>(new Set());
  const [bulkPrinting, setBulkPrinting] = useState(false);
  const [exporting, setExporting] = useState(false);

  const page = Number(searchParams.get('page') || '1');
  const queryClient = useQueryClient();

  const { data, isLoading } = useQuery({
    queryKey: ['purchase-orders', { search, status: statusFilter, payment_status: paymentFilter, source: sourceFilter, page, sort_by: sortBy, sort_dir: sortDir }],
    queryFn: () => purchaseOrdersApi.list({
      search,
      status: statusFilter as any,
      payment_status: paymentFilter as any,
      source: (sourceFilter || undefined) as any,
      page,
      per_page: 20,
      sort_by: sortBy,
      sort_dir: sortDir,
    }),
  });

  const updateStatus = useMutation({
    mutationFn: ({ id, status, reason }: { id: string; status: string; reason?: string }) =>
      purchaseOrdersApi.updateStatus(id, status, reason),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['purchase-orders'] });
      toast.success('Status PO berhasil diperbarui.');
    },
    onError: (err: any) => toast.error(err.response?.data?.message || 'Gagal mengubah status PO.'),
  });

  const updatePayment = useMutation({
    mutationFn: ({ id, payment_status, paid_amount, payment_method }: { id: string; payment_status: string; paid_amount: number; payment_method?: string | null }) =>
      purchaseOrdersApi.updatePayment(id, { payment_status: payment_status as any, paid_amount, payment_method }),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['purchase-orders'] });
      toast.success('Status pembayaran berhasil diperbarui.');
    },
    onError: (err: any) => toast.error(err.response?.data?.message || 'Gagal mengubah status pembayaran.'),
  });

  // Klik badge pada kolom "Status" untuk memajukan status PO secara berurutan:
  // Baru (draft) -> Diproses (in_progress) -> Selesai (completed). Status "Selesai"
  // dan "Dibatalkan" bersifat final. Untuk membatalkan, gunakan menu ⋯.
  const NEXT_STATUS: Record<string, string> = {
    draft: 'in_progress',
    in_progress: 'completed',
  };
  const advanceStatus = (po: PurchaseOrder) => {
    if (updateStatus.isPending) return;
    const next = NEXT_STATUS[po.status];
    if (!next) return;
    updateStatus.mutate({ id: po.id, status: next });
  };

  // Klik badge pada kolom "Bayar" untuk toggle cepat: Belum Bayar/DP -> Lunas,
  // Lunas -> Belum Bayar. Untuk nominal DP yang presisi, gunakan halaman detail.
  const togglePayment = (po: PurchaseOrder) => {
    if (updatePayment.isPending) return;
    if (po.payment_status === 'paid') {
      updatePayment.mutate({ id: po.id, payment_status: 'unpaid', paid_amount: 0, payment_method: null });
    } else {
      updatePayment.mutate({ id: po.id, payment_status: 'paid', paid_amount: po.total, payment_method: po.payment_method || null });
    }
  };

  const deletePo = useMutation({
    mutationFn: (id: string) => purchaseOrdersApi.delete(id),
    onSuccess: () => {
      queryClient.invalidateQueries({ queryKey: ['purchase-orders'] });
      toast.success('PO berhasil dihapus.');
    },
    onError: (err: any) => toast.error(err.response?.data?.message || 'Gagal menghapus PO.'),
  });

  const handleDownloadImage = async (po: PurchaseOrder) => {
    try {
      const response = await purchaseOrdersApi.exportImage(po.id) as any;
      const blob = new Blob([response.data], { type: 'image/png' });
      const url = window.URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.setAttribute('download', `Invoice-${po.po_number}.png`);
      document.body.appendChild(link);
      link.click();
      link.remove();
      window.URL.revokeObjectURL(url);
    } catch (err) {
      toast.error('Gagal mengunduh gambar invoice');
    }
  };

  const handlePrintCorporatePdf = async (po: PurchaseOrder, version: 'v1' | 'v2' = 'v1') => {
    try {
      // iOS/Bluefy: buka lewat URL bertanda-tangan (blob/data tak dirender WKWebView).
      const type = version === 'v2' ? 'po-corporate-v2' : 'po-corporate';
      if (await tryOpenPdfViaSignedUrl({ type, id: po.id })) return;
    } catch {
      toast.error('Gagal mencetak PDF Corporate');
      return;
    }
    const win = openBlankTab();
    try {
      const response = (version === 'v2'
        ? await purchaseOrdersApi.exportCorporatePdfV2(po.id)
        : await purchaseOrdersApi.exportCorporatePdf(po.id)) as any;
      fillPdfTab(win, response.data, `Invoice-${po.po_number}.pdf`);
    } catch (err) {
      win?.close();
      toast.error('Gagal mencetak PDF Corporate');
    }
  };

  const handleKirimWA = (po: PurchaseOrder) => {
    if (po.customer?.phone) {
      let phone = po.customer.phone.replace(/[^0-9]/g, '');
      if (phone.startsWith('0')) phone = '62' + phone.substring(1);
      window.open(`https://wa.me/${phone}`, '_blank');
    } else {
      toast.error('Nomor HP pelanggan tidak tersedia');
    }
  };

  const goToPage = (p: number) => {
    const params = new URLSearchParams(searchParams);
    params.set('page', String(p));
    setSearchParams(params);
  };

  const toggleSort = (field: string) => {
    if (sortBy === field) {
      setSortDir(prev => prev === 'desc' ? 'asc' : 'desc');
    } else {
      setSortBy(field);
      setSortDir('desc');
    }
    // Reset to page 1 when sort changes
    goToPage(1);
  };

  const getSortIcon = (field: string) => {
    if (sortBy !== field) return <ArrowUpDown size={13} className="text-gray-400" />;
    return sortDir === 'desc'
      ? <ArrowDown size={13} className="text-primary" />
      : <ArrowUp size={13} className="text-primary" />;
  };

  // Clear selection when filters, sort, or page changes
  useEffect(() => {
    setSelectedIds(new Set());
  }, [search, statusFilter, paymentFilter, page, sortBy, sortDir]);

  const toggleSelectAll = () => {
    if (selectedIds.size === pos.length) {
      setSelectedIds(new Set());
    } else {
      setSelectedIds(new Set(pos.map((po) => po.id)));
    }
  };

  const toggleSelect = (id: string) => {
    setSelectedIds((prev) => {
      const next = new Set(prev);
      if (next.has(id)) {
        next.delete(id);
      } else {
        next.add(id);
      }
      return next;
    });
  };

  const { data: orgData } = useQuery({
    queryKey: ['organization'],
    queryFn: () => settingsApi.getOrganization(),
  });
  const organization = orgData?.data?.data;

  const [paperWidth, setPaperWidthState] = useState<PaperWidth>(getPaperWidth());
  const changePaperWidth = (w: PaperWidth) => {
    setPaperWidth(w);
    setPaperWidthState(w);
  };

  // Diagnosa printer — dijalankan langsung dari HP user (mis. iPhone/Bluefy)
  // untuk melihat apakah printer terlihat sebagai BLE (ada service) atau tidak.
  const [diagOpen, setDiagOpen] = useState(false);
  const [diagText, setDiagText] = useState('');
  const [diagRunning, setDiagRunning] = useState(false);
  const handleDiagnostics = async () => {
    setDiagText('Menjalankan diagnosa… pilih printer di dialog bila muncul.');
    setDiagRunning(true);
    setDiagOpen(true);
    try {
      // requestDevice butuh gesture: jangan `await` apa pun sebelum ini.
      const report = await runPrinterDiagnostics();
      setDiagText(report);
    } catch (err: any) {
      setDiagText(describePrintError(err));
    } finally {
      setDiagRunning(false);
    }
  };
  const copyDiagnostics = async () => {
    try {
      await navigator.clipboard.writeText(diagText);
      toast.success('Hasil diagnosa disalin.');
    } catch {
      toast.error('Gagal menyalin — salin manual dari teks di atas.');
    }
  };

  const handleConnectPrinter = async () => {
    if (!isBluetoothPrintingSupported()) {
      toast.error(bluetoothUnsupportedReason());
      return;
    }
    try {
      const name = await connectPrinter();
      toast.success(`Terhubung ke ${name}.`);
    } catch (err: any) {
      if (err?.name === 'NotFoundError') return; // user membatalkan dialog
      toast.error(`Gagal menghubungkan printer${err?.name ? ` (${err.name})` : ''}: ${err?.message || 'pastikan printer menyala & tidak sedang terhubung ke perangkat lain.'}`);
    }
  };

  const handleConnectSerial = async () => {
    if (!isSerialPrintingSupported()) {
      toast.error('Browser tidak mendukung Web Serial. Gunakan Chrome atau Edge di laptop/PC.');
      return;
    }
    try {
      await connectSerialPrinter();
      toast.success('Printer USB/COM terhubung.');
    } catch (err: any) {
      if (err?.name === 'NotFoundError') return;
      toast.error(err?.message || 'Gagal menghubungkan printer USB/COM.');
    }
  };

  // Cetak struk satu PO ke printer thermal. Detail (termasuk item) diambil ulang
  // via show() karena data list tidak selalu memuat item.
  const handlePrintThermal = async (po: PurchaseOrder) => {
    if (connectedTransport() === null && !isBluetoothPrintingSupported() && !isSerialPrintingSupported()) {
      toast.error(bluetoothUnsupportedReason());
      return;
    }
    try {
      await ensurePrinterReady(); // pairing butuh gesture — panggil sebelum fetch
      const full = (await purchaseOrdersApi.show(po.id)).data.data;
      await printReceipt(full, organization, paperWidth);
      toast.success('Struk terkirim ke printer.');
    } catch (err: any) {
      if (err?.name === 'NotFoundError') return;
      toast.error(describePrintError(err));
    }
  };

  const handleBulkPrintThermal = async () => {
    if (selectedIds.size === 0) return;
    if (connectedTransport() === null && !isBluetoothPrintingSupported() && !isSerialPrintingSupported()) {
      toast.error(bluetoothUnsupportedReason());
      return;
    }
    setBulkPrinting(true);
    try {
      await ensurePrinterReady();
      for (const id of Array.from(selectedIds)) {
        const full = (await purchaseOrdersApi.show(id)).data.data;
        await printReceipt(full, organization, paperWidth);
      }
      toast.success(`${selectedIds.size} struk terkirim ke printer.`);
    } catch (err: any) {
      if (err?.name !== 'NotFoundError') {
        toast.error(describePrintError(err));
      }
    } finally {
      setBulkPrinting(false);
    }
  };

  const handleBulkPrint = async (format: 'receipt' | 'corporate' | 'corporate_v2') => {
    if (selectedIds.size === 0) return;
    const ids = Array.from(selectedIds);
    setBulkPrinting(true);
    try {
      // iOS/Bluefy: buka lewat URL bertanda-tangan (blob/data tak dirender WKWebView).
      if (await tryOpenPdfViaSignedUrl({ type: 'po-bulk', ids, format })) return;
      const win = openBlankTab();
      try {
        const response = await purchaseOrdersApi.bulkExportPdf(ids, format) as any;
        fillPdfTab(win, response.data, `PO-${format}-${ids.length}.pdf`);
      } catch (err: any) {
        win?.close();
        throw err;
      }
    } catch (err: any) {
      toast.error(err.response?.data?.message || 'Gagal mencetak PDF');
    } finally {
      setBulkPrinting(false);
    }
  };

  const handleBulkPrintLabels = async (size: '25x15' | '30x15' | '30x20' | '50x30') => {
    if (selectedIds.size === 0) return;
    const ids = Array.from(selectedIds);
    setBulkPrinting(true);
    try {
      if (await tryOpenPdfViaSignedUrl({ type: 'po-labels', ids, size })) return;
      const win = openBlankTab();
      try {
        const response = await purchaseOrdersApi.bulkExportLabels(ids, size) as any;
        fillPdfTab(win, response.data, `Label-${size}-${ids.length}.pdf`);
      } catch (err: any) {
        win?.close();
        throw err;
      }
    } catch (err: any) {
      toast.error(err.response?.data?.message || 'Gagal mencetak label');
    } finally {
      setBulkPrinting(false);
    }
  };

  const handleBulkPrintAddressLabels = async (size: '100x150' | '100x100' | '80x50' | '60x50' | '50x50') => {
    if (selectedIds.size === 0) return;
    const ids = Array.from(selectedIds);
    setBulkPrinting(true);
    try {
      if (await tryOpenPdfViaSignedUrl({ type: 'po-address-labels', ids, size })) return;
      const win = openBlankTab();
      try {
        const response = await purchaseOrdersApi.bulkExportAddressLabels(ids, size) as any;
        fillPdfTab(win, response.data, `LabelAlamat-${size}-${ids.length}.pdf`);
      } catch (err: any) {
        win?.close();
        throw err;
      }
    } catch (err: any) {
      toast.error(err.response?.data?.message || 'Gagal mencetak label alamat');
    } finally {
      setBulkPrinting(false);
    }
  };

  // Cetak label alamat untuk satu PO (memakai endpoint bulk dengan satu id).
  const handlePrintAddressLabel = async (po: PurchaseOrder, size: '100x150' | '100x100' | '80x50' | '60x50' | '50x50' = '100x150') => {
    try {
      if (await tryOpenPdfViaSignedUrl({ type: 'po-address-labels', ids: [po.id], size })) return;
    } catch (err: any) {
      toast.error(err.response?.data?.message || 'Gagal mencetak label alamat');
      return;
    }
    const win = openBlankTab();
    try {
      const response = await purchaseOrdersApi.bulkExportAddressLabels([po.id], size) as any;
      fillPdfTab(win, response.data, `LabelAlamat-${po.po_number}.pdf`);
    } catch (err: any) {
      win?.close();
      toast.error(err.response?.data?.message || 'Gagal mencetak label alamat');
    }
  };

  const handleExportExcel = async () => {
    setExporting(true);
    try {
      const response = await purchaseOrdersApi.exportExcel({
        search: search || undefined,
        status: (statusFilter || undefined) as any,
        payment_status: (paymentFilter || undefined) as any,
        sort_by: sortBy,
        sort_dir: sortDir,
      }) as any;
      const blob = new Blob([response.data], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
      const url = window.URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.setAttribute('download', `PurchaseOrders-${new Date().toISOString().slice(0, 10)}.xlsx`);
      document.body.appendChild(link);
      link.click();
      link.remove();
      window.URL.revokeObjectURL(url);
      toast.success('Export Excel berhasil!');
    } catch (err) {
      toast.error('Gagal export Excel');
    } finally {
      setExporting(false);
    }
  };

  const pos: PurchaseOrder[] = data?.data?.data || [];
  const meta: any = data?.data?.meta;

  // Rekap produk dari PO yang diceklis: jumlahkan qty per nama produk.
  // Item sudah ikut di response list, dan pilihan direset tiap ganti halaman,
  // jadi semua PO terpilih pasti ada di `pos`.
  const [recapOpen, setRecapOpen] = useState(false);
  const productRecap = (() => {
    const map = new Map<string, { name: string; qty: number }>();
    for (const po of pos) {
      if (!selectedIds.has(po.id)) continue;
      for (const item of po.items ?? []) {
        const key = item.product_name.trim().toLowerCase();
        const entry = map.get(key) ?? { name: item.product_name.trim(), qty: 0 };
        entry.qty += Number(item.quantity) || 0;
        map.set(key, entry);
      }
    }
    return Array.from(map.values()).sort((a, b) => a.name.localeCompare(b.name, 'id'));
  })();
  const recapTotalQty = productRecap.reduce((s, r) => s + r.qty, 0);
  const copyRecap = async () => {
    const text = productRecap.map((r) => `${r.name} ${r.qty}`).join('\n');
    try {
      await navigator.clipboard.writeText(text);
      toast.success('Rekap produk disalin.');
    } catch {
      toast.error('Gagal menyalin — salin manual dari daftar.');
    }
  };

  // Build pagination page numbers with ellipsis
  const buildPageNumbers = () => {
    if (!meta || meta.last_page <= 1) return [];
    const pages: (number | 'ellipsis')[] = [];
    const total = meta.last_page;
    const current = meta.current_page;

    // Always show first page
    pages.push(1);

    if (current > 3) pages.push('ellipsis');

    // Pages around current
    for (let i = Math.max(2, current - 1); i <= Math.min(total - 1, current + 1); i++) {
      pages.push(i);
    }

    if (current < total - 2) pages.push('ellipsis');

    // Always show last page (if > 1)
    if (total > 1) pages.push(total);

    return pages;
  };


  return (
    <div>
      <PageHeader
        title="Purchase Order"
        description={meta ? `${meta.total} PO · Total ${formatRupiah(pos.reduce((s, p) => s + (p.total || 0), 0))}` : 'Kelola semua purchase order'}
        actions={
          <div className="flex gap-2">
            <Button variant="secondary" onClick={handleExportExcel} disabled={exporting}>
              {exporting ? <Loader2 size={15} className="animate-spin" /> : <Download size={15} />} Export
            </Button>
            <Button onClick={() => navigate('/pesanan/baru')}>+ PO Baru</Button>
          </div>
        }
      />

      {/* Quota banner for free users */}
      {!isPremiumOrAdmin && poUsage && (
        <div className="mb-4 flex items-center justify-between bg-amber-50 border border-amber-200 rounded-xl px-4 py-2.5">
          <span className="text-sm text-amber-800">
            PO bulan ini: <strong>{poUsage.current}/{poUsage.limit}</strong>
          </span>
          {poUsage.current >= (poUsage.limit ?? Infinity) && (
            <span className="inline-flex items-center gap-1 text-xs font-semibold text-primary">
              <Crown size={12} /> Upgrade Premium
            </span>
          )}
        </div>
      )}

      {/* Filter bar */}
      <div className="flex gap-2.5 mb-4 flex-wrap">
        <div className="flex-1 min-w-[240px] relative">
          <Search className="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" size={16} />
          <input
            className="w-full pl-10 pr-3 py-2.5 border border-gray-300 rounded-[6px] text-[14px] bg-white text-gray-900 placeholder:text-gray-400 focus:outline-none focus:border-primary focus:ring-3 focus:ring-primary-50"
            placeholder="Cari PO, customer, atau produk..."
            value={search}
            onChange={(e) => { setSearch(e.target.value); goToPage(1); }}
          />
        </div>
        <select
          className="px-3 py-2.5 border border-gray-300 rounded-[6px] text-[14px] bg-white text-gray-900 focus:outline-none focus:border-primary"
          value={statusFilter}
          onChange={(e) => { setStatusFilter(e.target.value); goToPage(1); }}
        >
          <option value="">Status: Semua</option>
          {Object.entries(PO_STATUS_CONFIG).map(([k, v]) => (
            <option key={k} value={k}>{v.label}</option>
          ))}
        </select>
        <select
          className="px-3 py-2.5 border border-gray-300 rounded-[6px] text-[14px] bg-white text-gray-900 focus:outline-none focus:border-primary"
          value={paymentFilter}
          onChange={(e) => { setPaymentFilter(e.target.value); goToPage(1); }}
        >
          <option value="">Bayar: Semua</option>
          {Object.entries(PAYMENT_STATUS_CONFIG).map(([k, v]) => (
            <option key={k} value={k}>{v.label}</option>
          ))}
        </select>
        <select
          className="px-3 py-2.5 border border-gray-300 rounded-[6px] text-[14px] bg-white text-gray-900 focus:outline-none focus:border-primary"
          value={sourceFilter}
          onChange={(e) => { setSourceFilter(e.target.value); goToPage(1); }}
        >
          <option value="">Sumber: Semua</option>
          <option value="catalog">Order Katalog</option>
          <option value="internal">Manual</option>
        </select>

        {/* Sort control */}
        <div className="flex items-center border border-gray-300 rounded-[6px] bg-white overflow-hidden">
          <select
            className="px-3 py-2.5 text-[14px] bg-transparent text-gray-900 focus:outline-none border-none"
            value={sortBy}
            onChange={(e) => { setSortBy(e.target.value); goToPage(1); }}
          >
            <option value="created_at">Urut: Terbaru</option>
            <option value="delivery_date">Urut: Tgl Kirim</option>
            <option value="order_date">Urut: Tgl Order</option>
          </select>
          <button
            type="button"
            className="px-2.5 py-2.5 border-l border-gray-300 hover:bg-gray-50 transition-colors flex items-center gap-1 text-[13px] font-medium text-gray-600"
            onClick={() => setSortDir(prev => prev === 'desc' ? 'asc' : 'desc')}
            title={sortDir === 'desc' ? 'Descending (terbaru/terbesar di atas)' : 'Ascending (terlama/terkecil di atas)'}
          >
            {sortDir === 'desc' ? <ArrowDown size={14} /> : <ArrowUp size={14} />}
            {sortDir === 'desc' ? 'DESC' : 'ASC'}
          </button>
        </div>
      </div>

      {isLoading ? (
        <div className="space-y-3">{[1,2,3].map(i => <Skeleton key={i} className="h-16 w-full rounded-[10px]" />)}</div>
      ) : pos.length === 0 ? (
        <EmptyState icon={<FileText size={48} />} title="Belum ada pesanan" description="Buat PO pertama Anda" />
      ) : (
        <>
          <Table>
            <TableHeader>
              <tr>
                <TableHead style={{ width: 30 }}>
                  <input
                    type="checkbox"
                    checked={pos.length > 0 && selectedIds.size === pos.length}
                    ref={(el) => { if (el) el.indeterminate = selectedIds.size > 0 && selectedIds.size < pos.length; }}
                    onChange={toggleSelectAll}
                  />
                </TableHead>
                <TableHead>No. PO</TableHead>
                <TableHead>Customer</TableHead>
                <TableHead>
                  <button
                    type="button"
                    className="inline-flex items-center gap-1 hover:text-primary transition-colors"
                    onClick={() => toggleSort('order_date')}
                  >
                    Tgl Order {getSortIcon('order_date')}
                  </button>
                </TableHead>
                <TableHead>
                  <button
                    type="button"
                    className="inline-flex items-center gap-1 hover:text-primary transition-colors"
                    onClick={() => toggleSort('delivery_date')}
                  >
                    Tgl Kirim {getSortIcon('delivery_date')}
                  </button>
                </TableHead>
                <TableHead>Items</TableHead>
                <TableHead className="text-right">Total</TableHead>
                <TableHead>Status</TableHead>
                <TableHead>Bayar</TableHead>
                <TableHead style={{ width: 60 }}></TableHead>
              </tr>
            </TableHeader>
            <TableBody>
              {pos.map((po) => {
                const sc = PO_STATUS_CONFIG[po.status as keyof typeof PO_STATUS_CONFIG];
                const pc = PAYMENT_STATUS_CONFIG[po.payment_status as keyof typeof PAYMENT_STATUS_CONFIG];
                return (
                  <TableRow key={po.id} className="cursor-pointer" onClick={() => navigate(`/pesanan/${po.id}`)}>
                    <TableCell onClick={(e) => e.stopPropagation()}>
                      <input
                        type="checkbox"
                        checked={selectedIds.has(po.id)}
                        onChange={() => toggleSelect(po.id)}
                      />
                    </TableCell>
                    <TableCell className="font-mono-po text-xs text-primary font-semibold">
                      <div className="flex items-center gap-1.5">
                        {po.po_number}
                        {po.source === 'catalog' && (
                          <span className="inline-flex items-center rounded-full bg-violet-100 text-violet-700 px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-wide">Katalog</span>
                        )}
                      </div>
                    </TableCell>
                    <TableCell>
                      <strong className="text-gray-900">{po.customer?.name}</strong>
                      {po.customer?.phone && <div className="text-[11px] text-gray-500">{po.customer.phone}</div>}
                    </TableCell>
                    <TableCell>{formatDate(po.order_date)}</TableCell>
                    <TableCell>{formatDate(po.delivery_date)}</TableCell>
                    <TableCell>{po.items?.length ?? 0} item</TableCell>
                    <TableCell className="text-right font-semibold tabular-nums">{formatRupiah(po.total)}</TableCell>
                    <TableCell onClick={(e) => e.stopPropagation()}>
                      {NEXT_STATUS[po.status] ? (
                        <button
                          type="button"
                          onClick={() => advanceStatus(po)}
                          disabled={updateStatus.isPending}
                          title={`Klik untuk ubah status menjadi "${PO_STATUS_CONFIG[NEXT_STATUS[po.status] as keyof typeof PO_STATUS_CONFIG].label}"`}
                          className="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold transition-opacity hover:opacity-80 disabled:opacity-50 cursor-pointer"
                          style={{ backgroundColor: sc.bgColor, color: sc.color }}
                        >
                          <span className="h-1.5 w-1.5 rounded-full" style={{ backgroundColor: sc.color }} />
                          {sc.label}
                        </button>
                      ) : (
                        <span className="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold" style={{ backgroundColor: sc.bgColor, color: sc.color }}>
                          <span className="h-1.5 w-1.5 rounded-full" style={{ backgroundColor: sc.color }} />
                          {sc.label}
                        </span>
                      )}
                    </TableCell>
                    <TableCell onClick={(e) => e.stopPropagation()}>
                      <button
                        type="button"
                        onClick={() => togglePayment(po)}
                        disabled={updatePayment.isPending}
                        title={po.payment_status === 'paid' ? 'Klik untuk tandai Belum Bayar' : 'Klik untuk tandai Lunas'}
                        className="inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[11px] font-semibold transition-opacity hover:opacity-80 disabled:opacity-50 cursor-pointer"
                        style={{ backgroundColor: pc.bgColor, color: pc.color }}
                      >
                        <span className="h-1.5 w-1.5 rounded-full" style={{ backgroundColor: pc.color }} />
                        {pc.label}
                      </button>
                    </TableCell>
                    <TableCell onClick={(e) => e.stopPropagation()}>
                      <DropdownMenu>
                        <DropdownMenuTrigger asChild>
                          <Button variant="secondary" size="sm">⋯</Button>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" className="w-48">
                          <DropdownMenuItem onClick={() => navigate(`/pesanan/${po.id}`)}>
                            <Eye className="mr-2" /> Lihat Detail
                          </DropdownMenuItem>
                          <DropdownMenuItem onClick={() => handleKirimWA(po)}>
                            <MessageCircle className="mr-2" /> Kirim WA
                          </DropdownMenuItem>
                          <DropdownMenuItem onClick={() => handleDownloadImage(po)}>
                            <Download className="mr-2" /> Download Image (Struk)
                          </DropdownMenuItem>
                          <DropdownMenuItem onClick={() => handlePrintThermal(po)}>
                            <Printer className="mr-2" /> Cetak Struk (Thermal)
                          </DropdownMenuItem>
                          <DropdownMenuItem onClick={() => handlePrintCorporatePdf(po)}>
                            <FileText className="mr-2" /> Invoice Corporate (A4)
                          </DropdownMenuItem>
                          <DropdownMenuItem onClick={() => handlePrintCorporatePdf(po, 'v2')}>
                            <FileText className="mr-2" /> Invoice Corporate V2 (A4)
                          </DropdownMenuItem>
                          <DropdownMenuItem onClick={() => handlePrintAddressLabel(po)}>
                            <MapPin className="mr-2" /> Print Label Alamat
                          </DropdownMenuItem>
                          <DropdownMenuItem onClick={() => navigate(`/pesanan/${po.id}/edit`)}>
                            <Pencil className="mr-2" /> Edit PO
                          </DropdownMenuItem>
                          {po.status !== 'cancelled' && (
                            <>
                              <DropdownMenuSeparator />
                              <DropdownMenuItem
                                className="text-danger focus:text-danger focus:bg-red-50"
                                onClick={() => {
                                  const r = prompt('Alasan pembatalan:');
                                  if (r !== null) updateStatus.mutate({ id: po.id, status: 'cancelled', reason: r });
                                }}
                              >
                                <XCircle className="mr-2" /> Batalkan PO
                              </DropdownMenuItem>
                            </>
                          )}
                          <DropdownMenuSeparator />
                          <DropdownMenuItem
                            className="text-danger focus:text-danger focus:bg-red-50"
                            onClick={() => {
                              if (window.confirm('Yakin ingin menghapus PO ini? Data tidak dapat dikembalikan.')) {
                                deletePo.mutate(po.id);
                              }
                            }}
                          >
                            <Trash2 className="mr-2" /> Delete PO
                          </DropdownMenuItem>
                        </DropdownMenuContent>
                      </DropdownMenu>
                    </TableCell>
                  </TableRow>
                );
              })}
            </TableBody>
            <tfoot className="bg-gray-50 border-t-2 border-gray-200">
              <tr>
                <td colSpan={6} className="px-3.5 py-3 text-right font-bold text-gray-700 uppercase text-[11px] tracking-wider">
                  Grand Total{meta && meta.last_page > 1 ? ' (halaman ini)' : ''}
                </td>
                <td className="px-3.5 py-3 text-right font-extrabold tabular-nums text-[13px] text-gray-900">
                  {formatRupiah(pos.reduce((s, p) => s + (p.total || 0), 0))}
                </td>
                <td colSpan={3} />
              </tr>
            </tfoot>
          </Table>

          {/* Pagination */}
          {meta && meta.last_page > 1 && (
            <div className="flex items-center justify-between mt-4">
              <div className="text-xs text-gray-500">
                Menampilkan {meta.from}–{meta.to} dari {meta.total} PO
              </div>
              <div className="flex items-center gap-1">
                {/* Previous */}
                <button
                  onClick={() => goToPage(Math.max(1, page - 1))}
                  disabled={page <= 1}
                  className="px-2 py-1.5 rounded-[6px] text-xs font-semibold bg-white text-gray-700 border border-gray-300 hover:bg-gray-50 disabled:opacity-40 disabled:cursor-not-allowed flex items-center"
                >
                  <ChevronLeft size={14} />
                </button>

                {buildPageNumbers().map((p, idx) =>
                  p === 'ellipsis' ? (
                    <span key={`e-${idx}`} className="px-1.5 text-xs text-gray-400">…</span>
                  ) : (
                    <button
                      key={p}
                      onClick={() => goToPage(p)}
                      className={`px-2.5 py-1.5 rounded-[6px] text-xs font-semibold ${
                        meta.current_page === p
                          ? 'bg-primary text-white'
                          : 'bg-white text-gray-700 border border-gray-300 hover:bg-gray-50'
                      }`}
                    >
                      {p}
                    </button>
                  )
                )}

                {/* Next */}
                <button
                  onClick={() => goToPage(Math.min(meta.last_page, page + 1))}
                  disabled={page >= meta.last_page}
                  className="px-2 py-1.5 rounded-[6px] text-xs font-semibold bg-white text-gray-700 border border-gray-300 hover:bg-gray-50 disabled:opacity-40 disabled:cursor-not-allowed flex items-center"
                >
                  <ChevronRight size={14} />
                </button>
              </div>
            </div>
          )}
        </>
      )}

      {/* Bulk action bar */}
      {selectedIds.size > 0 && (
        <div className="fixed z-50 bg-gray-900 text-white rounded-xl shadow-2xl px-3 py-3 flex flex-col items-stretch gap-2 right-2 top-1/2 -translate-y-1/2 max-h-[90vh] overflow-y-auto animate-in slide-in-from-right-4 duration-200 sm:px-5 sm:flex-row sm:items-center sm:gap-4 sm:left-1/2 sm:right-auto sm:top-auto sm:bottom-6 sm:translate-y-0 sm:-translate-x-1/2 sm:max-h-none sm:overflow-visible">
          <span className="text-sm font-medium whitespace-nowrap text-center sm:text-left">
            {selectedIds.size} PO dipilih
          </span>
          <div className="hidden sm:block w-px h-6 bg-gray-600" />
          <Button
            variant="secondary"
            size="sm"
            className="bg-white/10 hover:bg-white/20 text-white border-0 w-full justify-start sm:w-auto sm:justify-center"
            onClick={() => setRecapOpen(true)}
          >
            <ListChecks size={14} />
            Rekap Produk
          </Button>
          <Button
            variant="secondary"
            size="sm"
            className="bg-white/10 hover:bg-white/20 text-white border-0 w-full justify-start sm:w-auto sm:justify-center"
            disabled={bulkPrinting}
            onClick={() => handleBulkPrint('receipt')}
          >
            {bulkPrinting ? <Loader2 size={14} className="animate-spin" /> : <Printer size={14} />}
            Print Struk
          </Button>
          <Button
            variant="secondary"
            size="sm"
            className="bg-white/10 hover:bg-white/20 text-white border-0 w-full justify-start sm:w-auto sm:justify-center"
            disabled={bulkPrinting}
            onClick={() => handleBulkPrint('corporate')}
          >
            {bulkPrinting ? <Loader2 size={14} className="animate-spin" /> : <FileText size={14} />}
            Print Corporate (A4)
          </Button>
          <Button
            variant="secondary"
            size="sm"
            className="bg-white/10 hover:bg-white/20 text-white border-0 w-full justify-start sm:w-auto sm:justify-center"
            disabled={bulkPrinting}
            onClick={() => handleBulkPrint('corporate_v2')}
          >
            {bulkPrinting ? <Loader2 size={14} className="animate-spin" /> : <FileText size={14} />}
            Print Corporate V2 (A4)
          </Button>
          <div className="hidden sm:block w-px h-6 bg-gray-600" />
          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <Button
                variant="secondary"
                size="sm"
                className="bg-white/10 hover:bg-white/20 text-white border-0 w-full justify-start sm:w-auto sm:justify-center"
                disabled={bulkPrinting}
              >
                {bulkPrinting ? <Loader2 size={14} className="animate-spin" /> : <Printer size={14} />}
                Struk Thermal
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="center" side="top" className="w-64">
              <DropdownMenuItem onClick={handleBulkPrintThermal}>
                <Printer className="mr-2" size={14} /> Cetak {selectedIds.size} struk
              </DropdownMenuItem>
              <DropdownMenuSeparator />
              <DropdownMenuLabel>Hubungkan printer</DropdownMenuLabel>
              <DropdownMenuItem onClick={handleConnectPrinter}>
                <Bluetooth className="mr-2" size={14} /> Bluetooth (BLE){connectedTransport() === 'bluetooth' ? ' ✓' : ''}
              </DropdownMenuItem>
              <DropdownMenuItem onClick={handleConnectSerial}>
                <Usb className="mr-2" size={14} /> USB / COM (Serial){connectedTransport() === 'serial' ? ' ✓' : ''}
              </DropdownMenuItem>
              <DropdownMenuItem onClick={handleDiagnostics}>
                <Stethoscope className="mr-2" size={14} /> Diagnosa printer
              </DropdownMenuItem>
              <DropdownMenuSeparator />
              <DropdownMenuLabel>Lebar kertas</DropdownMenuLabel>
              <DropdownMenuItem onClick={() => changePaperWidth('58')}>
                <Check size={14} className={`mr-2 ${paperWidth === '58' ? 'opacity-100' : 'opacity-0'}`} /> 58 mm
              </DropdownMenuItem>
              <DropdownMenuItem onClick={() => changePaperWidth('80')}>
                <Check size={14} className={`mr-2 ${paperWidth === '80' ? 'opacity-100' : 'opacity-0'}`} /> 80 mm
              </DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenu>
          <div className="hidden sm:block w-px h-6 bg-gray-600" />
          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <Button
                variant="secondary"
                size="sm"
                className="bg-white/10 hover:bg-white/20 text-white border-0 w-full justify-start sm:w-auto sm:justify-center"
                disabled={bulkPrinting}
              >
                {bulkPrinting ? <Loader2 size={14} className="animate-spin" /> : <Tag size={14} />}
                Print Label
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="center" side="top" className="w-44">
              <DropdownMenuItem onClick={() => handleBulkPrintLabels('25x15')}>
                <Tag className="mr-2" size={14} /> Label 25 x 15 mm
              </DropdownMenuItem>
              <DropdownMenuItem onClick={() => handleBulkPrintLabels('30x15')}>
                <Tag className="mr-2" size={14} /> Label 30 x 15 mm
              </DropdownMenuItem>
              <DropdownMenuItem onClick={() => handleBulkPrintLabels('30x20')}>
                <Tag className="mr-2" size={14} /> Label 30 x 20 mm
              </DropdownMenuItem>
              <DropdownMenuItem onClick={() => handleBulkPrintLabels('50x30')}>
                <Tag className="mr-2" size={14} /> Label 50 x 30 mm
              </DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenu>
          <div className="hidden sm:block w-px h-6 bg-gray-600" />
          <DropdownMenu>
            <DropdownMenuTrigger asChild>
              <Button
                variant="secondary"
                size="sm"
                className="bg-white/10 hover:bg-white/20 text-white border-0 w-full justify-start sm:w-auto sm:justify-center"
                disabled={bulkPrinting}
              >
                {bulkPrinting ? <Loader2 size={14} className="animate-spin" /> : <MapPin size={14} />}
                Label Alamat
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="center" side="top" className="w-52">
              <DropdownMenuLabel>Label Alamat Pengiriman</DropdownMenuLabel>
              <DropdownMenuItem onClick={() => handleBulkPrintAddressLabels('100x150')}>
                <MapPin className="mr-2" size={14} /> 100 x 150 mm (A6)
              </DropdownMenuItem>
              <DropdownMenuItem onClick={() => handleBulkPrintAddressLabels('100x100')}>
                <MapPin className="mr-2" size={14} /> 100 x 100 mm
              </DropdownMenuItem>
              <DropdownMenuItem onClick={() => handleBulkPrintAddressLabels('80x50')}>
                <MapPin className="mr-2" size={14} /> 80 x 50 mm
              </DropdownMenuItem>
              <DropdownMenuItem onClick={() => handleBulkPrintAddressLabels('60x50')}>
                <MapPin className="mr-2" size={14} /> 60 x 50 mm
              </DropdownMenuItem>
              <DropdownMenuItem onClick={() => handleBulkPrintAddressLabels('50x50')}>
                <MapPin className="mr-2" size={14} /> 50 x 50 mm
              </DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenu>
          <div className="hidden sm:block w-px h-6 bg-gray-600" />
          <button
            className="text-gray-400 hover:text-white transition-colors self-center sm:self-auto"
            onClick={() => setSelectedIds(new Set())}
            title="Batal pilih"
          >
            <X size={18} />
          </button>
        </div>
      )}

      <Dialog open={recapOpen} onClose={() => setRecapOpen(false)}>
        <DialogHeader onClose={() => setRecapOpen(false)}>Rekap Produk Dipesan</DialogHeader>
        <DialogBody>
          <p className="text-[13px] text-gray-500 mb-3">
            Total produk dari {selectedIds.size} PO yang dipilih.
          </p>
          {productRecap.length === 0 ? (
            <p className="text-[13px] text-gray-500">Tidak ada item pada PO yang dipilih.</p>
          ) : (
            <div className="border border-gray-200 rounded-lg overflow-hidden max-h-[55vh] overflow-y-auto">
              <table className="w-full text-[14px]">
                <thead className="bg-gray-50 text-[11px] uppercase tracking-wider text-gray-500 sticky top-0">
                  <tr>
                    <th className="text-left px-3 py-2 font-semibold">Produk</th>
                    <th className="text-right px-3 py-2 font-semibold w-24">Qty</th>
                  </tr>
                </thead>
                <tbody>
                  {productRecap.map((r) => (
                    <tr key={r.name} className="border-t border-gray-100">
                      <td className="px-3 py-2 text-gray-900">{r.name}</td>
                      <td className="px-3 py-2 text-right font-semibold tabular-nums">{r.qty}</td>
                    </tr>
                  ))}
                </tbody>
                <tfoot className="bg-gray-50 border-t-2 border-gray-200">
                  <tr>
                    <td className="px-3 py-2 font-bold text-gray-700">Total</td>
                    <td className="px-3 py-2 text-right font-extrabold tabular-nums">{recapTotalQty}</td>
                  </tr>
                </tfoot>
              </table>
            </div>
          )}
        </DialogBody>
        <DialogFooter>
          <Button variant="outline" size="sm" onClick={copyRecap} disabled={productRecap.length === 0}>
            <Copy size={14} className="mr-1.5" /> Salin
          </Button>
          <Button size="sm" onClick={() => setRecapOpen(false)}>Tutup</Button>
        </DialogFooter>
      </Dialog>

      <Dialog open={diagOpen}onClose={() => setDiagOpen(false)} size="lg">
        <DialogHeader onClose={() => setDiagOpen(false)}>Diagnosa Printer Thermal</DialogHeader>
        <DialogBody>
          <p className="text-[13px] text-gray-500 mb-3">
            Kirim hasil ini ke pengembang untuk membantu mendiagnosa masalah cetak.
          </p>
          <pre className="text-[12px] leading-relaxed text-gray-800 bg-gray-50 border border-gray-200 rounded-lg p-3 whitespace-pre-wrap break-words max-h-[50vh] overflow-y-auto">
            {diagText}
          </pre>
        </DialogBody>
        <DialogFooter>
          <Button variant="outline" size="sm" onClick={copyDiagnostics} disabled={diagRunning || !diagText}>
            <Copy size={14} className="mr-1.5" /> Salin
          </Button>
          <Button size="sm" onClick={() => setDiagOpen(false)}>Tutup</Button>
        </DialogFooter>
      </Dialog>
    </div>
  );
}
