import type { QueryClient } from '@tanstack/react-query';
import type { Product } from '@/types/product';

/** Sama dengan StockService::DEFAULT_LOW_STOCK_THRESHOLD di backend. */
export const DEFAULT_LOW_STOCK_THRESHOLD = 5;

export type StockStatus = 'untracked' | 'out' | 'low' | 'ok';

const qtyFormatter = new Intl.NumberFormat('id-ID', { maximumFractionDigits: 2 });

/** 12 → "12", 2.5 → "2,5" */
export function formatQty(qty: number | null | undefined): string {
  return qtyFormatter.format(Number(qty ?? 0));
}

export function lowStockThreshold(product: Pick<Product, 'low_stock_threshold'>): number {
  return product.low_stock_threshold ?? DEFAULT_LOW_STOCK_THRESHOLD;
}

export function stockStatus(product: Pick<Product, 'track_stock' | 'stock_qty' | 'low_stock_threshold'>): StockStatus {
  if (product.track_stock === false) return 'untracked';
  const qty = Number(product.stock_qty ?? 0);
  if (qty <= 0) return 'out';
  if (qty <= lowStockThreshold(product)) return 'low';
  return 'ok';
}

export const STOCK_STATUS_LABEL: Record<StockStatus, string> = {
  untracked: 'Tidak dilacak',
  out: 'Habis',
  low: 'Menipis',
  ok: 'Aman',
};

export const STOCK_STATUS_VARIANT = {
  untracked: 'default',
  out: 'danger',
  low: 'warning',
  ok: 'success',
} as const;

/** Opsi dropdown produk dengan sisa stok di sisi kanan (form PO). */
export function productStockOption(product: Product) {
  const status = stockStatus(product);
  return {
    value: product.id,
    label: product.name,
    hint: status === 'untracked' ? undefined : status === 'out' ? 'Stok habis' : `Stok ${formatQty(product.stock_qty)}`,
    hintClassName: status === 'out' ? 'text-danger' : status === 'low' ? 'text-amber-600' : undefined,
  };
}

/** Buka modal upgrade (dipakai fitur Premium sebelum memanggil API). */
export function promptPremium(message: string, resource: string) {
  window.dispatchEvent(new CustomEvent('upgrade-required', { detail: { message, resource } }));
}

/** Segarkan semua data yang menampilkan stok setelah stok berubah. */
export function invalidateStockQueries(queryClient: QueryClient) {
  queryClient.invalidateQueries({ queryKey: ['products'] });
  queryClient.invalidateQueries({ queryKey: ['products-all'] });
  queryClient.invalidateQueries({ queryKey: ['stock'] });
}
