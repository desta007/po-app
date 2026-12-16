import { useMemo, useState } from 'react';
import { Link, useSearchParams } from 'react-router-dom';
import { useQuery } from '@tanstack/react-query';
import { AlertTriangle, Boxes, Crown, FileSpreadsheet, History, PackageX, Search, Wallet, X } from 'lucide-react';
import { toast } from 'sonner';
import { useQuota } from '@/hooks/use-quota';
import { PageHeader } from '@/components/layout/page-header';
import { Card } from '@/components/ui/card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { EmptyState } from '@/components/ui/empty-state';
import { Skeleton } from '@/components/ui/skeleton';
import { SearchableSelect } from '@/components/ui/searchable-select';
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table';
import { StockAdjustDialog, type StockDialogMode } from '@/components/stock/stock-adjust-dialog';
import { productsApi } from '@/api/products';
import { stockApi } from '@/api/stock';
import { useAuth } from '@/contexts/auth-context';
import { ROUTES } from '@/lib/constants';
import { formatRupiah } from '@/lib/utils';
import { STOCK_STATUS_LABEL, STOCK_STATUS_VARIANT, formatQty, lowStockThreshold, promptPremium, stockStatus, type StockStatus } from '@/lib/stock';
import type { Product } from '@/types/product';
import type { StockMovement, StockMovementType } from '@/types/stock';

type Tab = 'daftar' | 'riwayat';
type StatusFilter = 'all' | 'low' | 'out';

const MOVEMENT_TYPES: { value: StockMovementType; label: string }[] = [
  { value: 'in', label: 'Stok Masuk' },
  { value: 'reserve', label: 'Dipakai Pesanan' },
  { value: 'release', label: 'Dikembalikan dari Pesanan' },
  { value: 'adjustment', label: 'Penyesuaian' },
  { value: 'opname', label: 'Stok Opname' },
];

const MOVEMENT_VARIANT: Record<StockMovementType, 'success' | 'primary' | 'secondary' | 'warning' | 'default'> = {
  in: 'success',
  reserve: 'primary',
  release: 'secondary',
  adjustment: 'warning',
  opname: 'default',
};

const STATUS_ORDER: Record<StockStatus, number> = { out: 0, low: 1, ok: 2, untracked: 3 };

/** Unduh Excel kartu stok; non-Premium diarahkan ke modal upgrade tanpa memanggil API. */
function useStockExport() {
  const { isPremiumOrAdmin } = useQuota();
  const [exporting, setExporting] = useState(false);

  const run = async (filters: { product_id?: string; from?: string; to?: string } = {}) => {
    if (!isPremiumOrAdmin) {
      promptPremium('Ekspor kartu stok ke Excel hanya tersedia untuk paket Premium.', 'stock_export');
      return;
    }
    setExporting(true);
    try {
      const response = await stockApi.exportExcel(filters) as any;
      const disposition: string = response.headers?.['content-disposition'] ?? '';
      const filename = /filename="?([^";]+)"?/.exec(disposition)?.[1] ?? `Kartu-Stok-${new Date().toISOString().slice(0, 10)}.xlsx`;
      const blob = new Blob([response.data], { type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' });
      const url = window.URL.createObjectURL(blob);
      const link = document.createElement('a');
      link.href = url;
      link.setAttribute('download', filename);
      document.body.appendChild(link);
      link.click();
      link.remove();
      window.URL.revokeObjectURL(url);
      toast.success('Kartu stok berhasil diekspor.');
    } catch {
      toast.error('Gagal mengekspor kartu stok.');
    } finally {
      setExporting(false);
    }
  };

  return { run, exporting, isPremium: isPremiumOrAdmin };
}

function ExportButton({ onClick, loading, isPremium, label }: { onClick: () => void; loading: boolean; isPremium: boolean; label: string }) {
  return (
    <Button variant="secondary" onClick={onClick} loading={loading}>
      <FileSpreadsheet size={15} /> {label}
      {!isPremium && <Crown size={12} className="text-amber-500" />}
    </Button>
  );
}

function formatDateTime(iso: string) {
  return new Date(iso).toLocaleString('id-ID', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' });
}

export default function StockPage() {
  const [searchParams, setSearchParams] = useSearchParams();
  const tab: Tab = searchParams.get('tab') === 'riwayat' ? 'riwayat' : 'daftar';
  const { role, isSuperAdmin } = useAuth();
  const canWrite = isSuperAdmin || role === 'owner' || role === 'admin' || role === 'staff';
  const canAdjust = isSuperAdmin || role === 'owner' || role === 'admin';
  const [stockDialog, setStockDialog] = useState<{ product: Product; mode: StockDialogMode } | null>(null);
  const stockExport = useStockExport();

  const setTab =(next: Tab, productId?: string) => {
    const params = new URLSearchParams();
    if (next === 'riwayat') params.set('tab', 'riwayat');
    if (productId) params.set('product', productId);
    setSearchParams(params);
  };

  const { data: summaryRes, isLoading: loadingSummary } = useQuery({
    queryKey: ['stock', 'summary'],
    queryFn: () => stockApi.summary(),
  });
  const summary = summaryRes?.data?.data;

  const { data: settingsRes } = useQuery({
    queryKey: ['stock', 'settings'],
    queryFn: () => stockApi.getSettings(),
  });
  const settings = settingsRes?.data?.data;

  // Semua produk (dipakai daftar stok & filter riwayat). Key diawali 'products'
  // agar ikut disegarkan setiap kali stok berubah.
  const { data: productsRes, isLoading: loadingProducts } = useQuery({
    queryKey: ['products', 'stock-page'],
    queryFn: () => productsApi.list({ per_page: 500 }),
  });
  const products: Product[] = productsRes?.data?.data || [];

  const summaryCards = [
    { label: 'Produk Dilacak', value: summary ? String(summary.tracked_products) : '–', icon: Boxes, cls: 'bg-primary-50 text-primary' },
    { label: 'Stok Menipis', value: summary ? String(summary.low_stock) : '–', icon: AlertTriangle, cls: 'bg-warning-light text-amber-700' },
    { label: 'Stok Habis', value: summary ? String(summary.out_of_stock) : '–', icon: PackageX, cls: 'bg-danger-light text-danger' },
    {
      label: 'Nilai Persediaan',
      value: summary ? formatRupiah(summary.inventory_value) : '–',
      icon: Wallet,
      cls: 'bg-accent-light text-accent',
      note: summary && summary.products_without_cost > 0 ? `${summary.products_without_cost} produk belum ada harga pokok` : 'Stok × harga pokok',
    },
  ];

  return (
    <div>
      <PageHeader
        title="Stok"
        description="Pantau stok produk, catat stok masuk, dan lihat riwayat pergerakannya"
        actions={
          <div className="flex gap-2 flex-wrap">
            <ExportButton
              label="Ekspor Excel"
              onClick={() => stockExport.run()}
              loading={stockExport.exporting}
              isPremium={stockExport.isPremium}
            />
            <Link to={ROUTES.PRODUCTS}><Button variant="secondary">Kelola Produk</Button></Link>
          </div>
        }
      />

      {/* Ringkasan */}
      <div className="grid grid-cols-2 lg:grid-cols-4 gap-4 mb-5">
        {summaryCards.map((c) => (
          <Card key={c.label} padding="none" className="p-4">
            <div className={`w-9 h-9 rounded-[8px] flex items-center justify-center mb-2.5 ${c.cls}`}>
              <c.icon size={18} />
            </div>
            <div className="text-[12px] text-gray-500 font-medium">{c.label}</div>
            {loadingSummary ? <Skeleton className="h-7 w-20 mt-1" /> : (
              <div className="text-[20px] font-bold text-gray-900 tabular-nums break-all">{c.value}</div>
            )}
            {c.note && <div className="text-[11px] text-gray-400 mt-0.5">{c.note}</div>}
          </Card>
        ))}
      </div>

      {settings?.deduction_mode === 'off' && (
        <div className="mb-5 rounded-[10px] border border-blue-200 bg-blue-50 px-4 py-3 text-[13px] text-blue-900">
          Stok saat ini hanya berkurang dari <strong>pesanan katalog online</strong>. PO yang dibuat di aplikasi belum memotong stok.
          {canAdjust && (
            <> {' '}<Link to={`${ROUTES.SETTINGS}?tab=stok`} className="font-semibold underline">Atur di Pengaturan → Stok</Link></>
          )}
        </div>
      )}

      {/* Tab */}
      <div className="flex gap-1 mb-5 bg-gray-100 p-1 rounded-[10px] max-w-fit">
        {([['daftar', 'Daftar Stok', Boxes], ['riwayat', 'Riwayat', History]] as const).map(([id, label, Icon]) => (
          <button
            key={id}
            onClick={() => setTab(id)}
            className={`flex items-center gap-1.5 px-4 py-2 rounded-[8px] text-[13px] font-semibold transition-all ${tab === id ? 'bg-white text-gray-900 shadow-sm' : 'text-gray-500 hover:text-gray-700'}`}
          >
            <Icon size={14} /> {label}
          </button>
        ))}
      </div>

      {tab === 'daftar' ? (
        <StockListTab
          products={products}
          loading={loadingProducts}
          canWrite={canWrite}
          canAdjust={canAdjust}
          onAction={(product, mode) => setStockDialog({ product, mode })}
          onHistory={(product) => setTab('riwayat', product.id)}
        />
      ) : (
        <MovementHistoryTab
          products={products}
          productId={searchParams.get('product') || ''}
          onProductChange={(id) => setTab('riwayat', id || undefined)}
        />
      )}

      <StockAdjustDialog
        product={stockDialog?.product ?? null}
        mode={stockDialog?.mode ?? 'receive'}
        onClose={() => setStockDialog(null)}
      />
    </div>
  );
}

function StockListTab({ products, loading, canWrite, canAdjust, onAction, onHistory }: {
  products: Product[];
  loading: boolean;
  canWrite: boolean;
  canAdjust: boolean;
  onAction: (product: Product, mode: StockDialogMode) => void;
  onHistory: (product: Product) => void;
}) {
  const [search, setSearch] = useState('');
  const [statusFilter, setStatusFilter] = useState<StatusFilter>('all');

  const tracked = useMemo(
    () => products
      .filter((p) => p.track_stock && p.is_active !== false)
      .sort((a, b) => STATUS_ORDER[stockStatus(a)] - STATUS_ORDER[stockStatus(b)] || a.name.localeCompare(b.name, 'id')),
    [products],
  );
  const untrackedCount = products.filter((p) => !p.track_stock).length;

  const rows = tracked.filter((p) => {
    const status = stockStatus(p);
    if (statusFilter === 'low' && status !== 'low') return false;
    if (statusFilter === 'out' && status !== 'out') return false;
    const q = search.trim().toLowerCase();
    return !q || p.name.toLowerCase().includes(q) || (p.sku ?? '').toLowerCase().includes(q);
  });

  if (!loading && tracked.length === 0) {
    return (
      <EmptyState
        icon={<Boxes size={40} />}
        title="Belum ada produk yang dilacak stoknya"
        description='Aktifkan "Lacak Stok" di form produk untuk mulai memantau stok.'
      />
    );
  }

  return (
    <div>
      <div className="flex gap-2.5 mb-4 flex-wrap">
        <div className="flex-1 min-w-[220px] relative">
          <Search className="absolute left-3 top-1/2 -translate-y-1/2 text-gray-400" size={16} />
          <input
            className="w-full pl-10 pr-3 py-2.5 border border-gray-300 rounded-[6px] text-[14px] bg-white text-gray-900 placeholder:text-gray-400 focus:outline-none focus:border-primary focus:ring-3 focus:ring-primary-50"
            placeholder="Cari produk atau SKU..."
            value={search}
            onChange={(e) => setSearch(e.target.value)}
          />
        </div>
        <div className="flex gap-1.5">
          {([['all', 'Semua'], ['low', 'Menipis'], ['out', 'Habis']] as const).map(([id, label]) => (
            <button
              key={id}
              onClick={() => setStatusFilter(id)}
              className={`px-3 py-2 rounded-[6px] text-[13px] font-semibold border transition-colors ${statusFilter === id ? 'bg-primary text-white border-primary' : 'bg-white text-gray-600 border-gray-300 hover:bg-gray-50'}`}
            >
              {label}
            </button>
          ))}
        </div>
      </div>

      {/* HP: kartu */}
      <div className="md:hidden space-y-2">
        {loading && Array.from({ length: 3 }).map((_, i) => <Skeleton key={i} className="h-24 w-full rounded-[10px]" />)}
        {!loading && rows.map((p) => {
          const status = stockStatus(p);
          return (
            <Card key={p.id} padding="sm">
              <div className="flex items-start justify-between gap-2">
                <div className="min-w-0">
                  <div className="font-semibold text-[14px] text-gray-900">{p.name}</div>
                  <div className="text-[11px] text-gray-500">
                    {[p.sku, p.category].filter(Boolean).join(' · ') || '—'} · batas {formatQty(lowStockThreshold(p))}
                  </div>
                </div>
                <div className="text-right flex-shrink-0">
                  <div className="text-[18px] font-bold tabular-nums text-gray-900">
                    {formatQty(p.stock_qty)} <span className="text-[11px] font-medium text-gray-500">{p.unit}</span>
                  </div>
                  <Badge variant={STOCK_STATUS_VARIANT[status]} dot>{STOCK_STATUS_LABEL[status]}</Badge>
                </div>
              </div>
              <div className="flex gap-1.5 mt-2.5">
                {canWrite && <Button size="sm" variant="secondary" className="flex-1" onClick={() => onAction(p, 'receive')}>+ Masuk</Button>}
                {canAdjust && <Button size="sm" variant="secondary" className="flex-1" onClick={() => onAction(p, 'adjust')}>Sesuaikan</Button>}
                <Button size="sm" variant="ghost" onClick={() => onHistory(p)} title="Riwayat stok"><History size={14} /></Button>
              </div>
            </Card>
          );
        })}
        {!loading && rows.length === 0 && <p className="text-center text-[13px] text-gray-500 py-8">Tidak ada produk yang cocok.</p>}
      </div>

      {/* Desktop: tabel */}
      <div className="hidden md:block">
      <Table>
        <TableHeader>
          <TableRow>
            <TableHead>Produk</TableHead>
            <TableHead className="text-right">Stok</TableHead>
            <TableHead className="text-right">Batas Menipis</TableHead>
            <TableHead>Status</TableHead>
            <TableHead className="text-right">Aksi</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {loading && Array.from({ length: 4 }).map((_, i) => (
            <TableRow key={i}><TableCell colSpan={5}><Skeleton className="h-5 w-full" /></TableCell></TableRow>
          ))}
          {!loading && rows.map((p) => {
            const status = stockStatus(p);
            return (
              <TableRow key={p.id}>
                <TableCell>
                  <div className="font-semibold">{p.name}</div>
                  <div className="text-[11px] text-gray-500">{[p.sku, p.category].filter(Boolean).join(' · ') || '—'}</div>
                </TableCell>
                <TableCell className="text-right tabular-nums font-semibold whitespace-nowrap">
                  {formatQty(p.stock_qty)} <span className="text-[11px] font-normal text-gray-500">{p.unit}</span>
                </TableCell>
                <TableCell className="text-right tabular-nums text-gray-500 whitespace-nowrap">
                  {formatQty(lowStockThreshold(p))}{p.low_stock_threshold == null && <span className="text-[10px]"> (default)</span>}
                </TableCell>
                <TableCell><Badge variant={STOCK_STATUS_VARIANT[status]} dot>{STOCK_STATUS_LABEL[status]}</Badge></TableCell>
                <TableCell className="text-right whitespace-nowrap">
                  <div className="inline-flex gap-1.5">
                    {canWrite && <Button size="sm" variant="secondary" onClick={() => onAction(p, 'receive')}>+ Masuk</Button>}
                    {canAdjust && <Button size="sm" variant="secondary" onClick={() => onAction(p, 'adjust')}>Sesuaikan</Button>}
                    <Button size="sm" variant="ghost" onClick={() => onHistory(p)} title="Riwayat stok"><History size={14} /></Button>
                  </div>
                </TableCell>
              </TableRow>
            );
          })}
          {!loading && rows.length === 0 && (
            <TableRow><TableCell colSpan={5} className="text-center text-gray-500 py-8">Tidak ada produk yang cocok.</TableCell></TableRow>
          )}
        </TableBody>
      </Table>
      </div>

      {untrackedCount > 0 && (
        <p className="text-[12px] text-gray-500 mt-3">{untrackedCount} produk lain tidak dilacak stoknya dan tidak ditampilkan di sini.</p>
      )}
    </div>
  );
}

function MovementHistoryTab({ products, productId, onProductChange }: {
  products: Product[];
  productId: string;
  onProductChange: (id: string) => void;
}) {
  const [type, setType] = useState<StockMovementType | ''>('');
  const [from, setFrom] = useState('');
  const [to, setTo] = useState('');
  const [page, setPage] = useState(1);

  const filters = { product_id: productId || undefined, type: type || undefined, from: from || undefined, to: to || undefined, page, per_page: 30 };
  const { data, isLoading, isFetching } = useQuery({
    queryKey: ['stock', 'movements', filters],
    queryFn: () => stockApi.movements(filters),
    placeholderData: (prev) => prev,
  });
  const movements: StockMovement[] = data?.data?.data || [];
  const meta = data?.data?.meta;

  const resetPage = <T,>(setter: (v: T) => void) => (v: T) => { setter(v); setPage(1); };
  const hasFilter = !!(productId || type || from || to);
  const stockExport = useStockExport();

  return (
    <div>
      <div className="grid sm:grid-cols-2 lg:grid-cols-4 gap-2.5 mb-4">
        <div className="flex gap-1.5 items-center">
          <SearchableSelect
            className="flex-1"
            options={products.map((p) => ({ value: p.id, label: p.name }))}
            value={productId}
            onChange={(id) => { onProductChange(id); setPage(1); }}
            placeholder="Semua produk"
          />
          {productId && (
            <button onClick={() => { onProductChange(''); setPage(1); }} className="p-2 text-gray-400 hover:text-gray-700" title="Hapus filter produk"><X size={16} /></button>
          )}
        </div>
        <select
          className="px-3 py-2.5 border border-gray-300 rounded-[6px] text-[14px] bg-white text-gray-900 focus:outline-none focus:border-primary"
          value={type}
          onChange={(e) => resetPage(setType)(e.target.value as StockMovementType | '')}
        >
          <option value="">Semua jenis</option>
          {MOVEMENT_TYPES.map((t) => <option key={t.value} value={t.value}>{t.label}</option>)}
        </select>
        <input type="date" aria-label="Dari tanggal" className="px-3 py-2.5 border border-gray-300 rounded-[6px] text-[14px] bg-white" value={from} onChange={(e) => resetPage(setFrom)(e.target.value)} />
        <input type="date" aria-label="Sampai tanggal" className="px-3 py-2.5 border border-gray-300 rounded-[6px] text-[14px] bg-white" value={to} onChange={(e) => resetPage(setTo)(e.target.value)} />
      </div>
      <div className="flex items-center justify-between gap-2 flex-wrap mb-3">
        <p className="text-[12px] text-gray-500">
          {from || to ? 'Ekspor mengikuti filter produk & tanggal di atas.' : 'Tanpa filter tanggal, ekspor berisi 30 hari terakhir.'}
        </p>
        <ExportButton
          label="Ekspor riwayat ini"
          onClick={() => stockExport.run({ product_id: productId || undefined, from: from || undefined, to: to || undefined })}
          loading={stockExport.exporting}
          isPremium={stockExport.isPremium}
        />
      </div>

      {/* HP: kartu */}
      <div className={`md:hidden space-y-2 ${isFetching && !isLoading ? 'opacity-60' : ''}`}>
        {isLoading && Array.from({ length: 4 }).map((_, i) => <Skeleton key={i} className="h-20 w-full rounded-[10px]" />)}
        {!isLoading && movements.map((m) => (
          <Card key={m.id} padding="sm">
            <div className="flex items-start justify-between gap-2">
              <div className="min-w-0">
                <div className="font-semibold text-[14px] text-gray-900">{m.product_name ?? '—'}</div>
                <Badge variant={MOVEMENT_VARIANT[m.type]} className="mt-1">{m.type_label}</Badge>
              </div>
              <div className="text-right flex-shrink-0">
                <div className={`text-[16px] font-bold tabular-nums ${m.quantity > 0 ? 'text-accent' : m.quantity < 0 ? 'text-danger' : ''}`}>
                  {m.quantity > 0 ? '+' : ''}{formatQty(m.quantity)}
                </div>
                <div className="text-[11px] text-gray-500 tabular-nums">saldo {formatQty(m.balance_after)} {m.product_unit}</div>
              </div>
            </div>
            {(m.po_number || m.reason) && (
              <div className="text-[12px] text-gray-600 mt-1.5">
                {m.po_id && m.po_number && <Link to={ROUTES.PO_DETAIL(m.po_id)} className="text-primary font-semibold hover:underline mr-1.5">{m.po_number}</Link>}
                {m.reason}
              </div>
            )}
            <div className="text-[11px] text-gray-400 mt-1">
              {formatDateTime(m.created_at)} · {m.created_by_name ?? (m.po_id ? 'Katalog online' : 'Sistem')}
            </div>
          </Card>
        ))}
        {!isLoading && movements.length === 0 && (
          <p className="text-center text-[13px] text-gray-500 py-8">{hasFilter ? 'Tidak ada riwayat untuk filter ini.' : 'Belum ada riwayat stok.'}</p>
        )}
      </div>

      {/* Desktop: tabel */}
      <div className="hidden md:block">
      <Table className={isFetching && !isLoading ? 'opacity-60' : undefined}>
        <TableHeader>
          <TableRow>
            <TableHead>Waktu</TableHead>
            <TableHead>Produk</TableHead>
            <TableHead>Jenis</TableHead>
            <TableHead className="text-right">Jumlah</TableHead>
            <TableHead className="text-right">Saldo</TableHead>
            <TableHead>Keterangan</TableHead>
            <TableHead>Oleh</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          {isLoading && Array.from({ length: 5 }).map((_, i) => (
            <TableRow key={i}><TableCell colSpan={7}><Skeleton className="h-5 w-full" /></TableCell></TableRow>
          ))}
          {!isLoading && movements.map((m) => (
            <TableRow key={m.id}>
              <TableCell className="whitespace-nowrap text-gray-600">{formatDateTime(m.created_at)}</TableCell>
              <TableCell className="font-semibold">{m.product_name ?? '—'}</TableCell>
              <TableCell><Badge variant={MOVEMENT_VARIANT[m.type]}>{m.type_label}</Badge></TableCell>
              <TableCell className={`text-right tabular-nums font-semibold whitespace-nowrap ${m.quantity > 0 ? 'text-accent' : m.quantity < 0 ? 'text-danger' : ''}`}>
                {m.quantity > 0 ? '+' : ''}{formatQty(m.quantity)}
              </TableCell>
              <TableCell className="text-right tabular-nums whitespace-nowrap">{formatQty(m.balance_after)} <span className="text-[11px] text-gray-500">{m.product_unit}</span></TableCell>
              <TableCell className="text-gray-600">
                {m.po_id && m.po_number ? (
                  <Link to={ROUTES.PO_DETAIL(m.po_id)} className="text-primary font-semibold hover:underline">{m.po_number}</Link>
                ) : null}
                {m.reason && <div className="text-[12px]">{m.reason}</div>}
                {!m.po_number && !m.reason && '—'}
              </TableCell>
              <TableCell className="text-gray-600 whitespace-nowrap">{m.created_by_name ?? (m.po_id ? 'Katalog online' : 'Sistem')}</TableCell>
            </TableRow>
          ))}
          {!isLoading && movements.length === 0 && (
            <TableRow>
              <TableCell colSpan={7} className="text-center text-gray-500 py-8">
                {hasFilter ? 'Tidak ada riwayat untuk filter ini.' : 'Belum ada riwayat stok.'}
              </TableCell>
            </TableRow>
          )}
        </TableBody>
      </Table>
      </div>

      {meta && meta.last_page > 1 && (
        <div className="flex items-center justify-between mt-3 text-[13px] text-gray-600">
          <span>Halaman {meta.current_page} dari {meta.last_page} · {meta.total} catatan</span>
          <div className="flex gap-1.5">
            <Button size="sm" variant="secondary" disabled={page <= 1} onClick={() => setPage(page - 1)}>← Sebelumnya</Button>
            <Button size="sm" variant="secondary" disabled={page >= meta.last_page} onClick={() => setPage(page + 1)}>Berikutnya →</Button>
          </div>
        </div>
      )}
    </div>
  );
}
