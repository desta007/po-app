import { useEffect, useState } from 'react';
import { useMutation, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Dialog, DialogContent, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Button } from '@/components/ui/button';
import { stockApi } from '@/api/stock';
import { formatQty, invalidateStockQueries } from '@/lib/stock';
import type { Product } from '@/types/product';

export type StockDialogMode = 'receive' | 'adjust';

interface StockAdjustDialogProps {
  product: Product | null;
  mode: StockDialogMode;
  onClose: () => void;
  /** Dipanggil dengan data produk terbaru dari server setelah berhasil. */
  onSaved?: (product: Product) => void;
}

const QUICK_REASONS: Record<StockDialogMode, string[]> = {
  receive: ['Produksi', 'Pembelian dari supplier', 'Retur pelanggan'],
  adjust: ['Stok opname', 'Barang rusak', 'Kedaluwarsa', 'Salah input'],
};

/**
 * Dialog stok masuk (menambah) atau penyesuaian (menyetel ke jumlah fisik).
 * Setiap perubahan tercatat di riwayat stok beserta alasannya.
 */
export function StockAdjustDialog({ product, mode, onClose, onSaved }: StockAdjustDialogProps) {
  const queryClient = useQueryClient();
  const [quantity, setQuantity] = useState('');
  const [reason, setReason] = useState('');
  const [isOpname, setIsOpname] = useState(false);

  useEffect(() => {
    if (!product) return;
    setQuantity(mode === 'adjust' ? String(product.stock_qty ?? 0) : '');
    setReason('');
    setIsOpname(false);
  }, [product, mode]);

  const save = useMutation({
    mutationFn: () => {
      const qty = Number(quantity);
      return mode === 'receive'
        ? stockApi.receive(product!.id, { quantity: qty, reason: reason.trim() || undefined })
        : stockApi.adjust(product!.id, { new_quantity: qty, reason: reason.trim(), is_opname: isOpname });
    },
    onSuccess: (res) => {
      invalidateStockQueries(queryClient);
      toast.success(res.data.message);
      onSaved?.(res.data.data.product);
      onClose();
    },
    onError: (err: any) => toast.error(err.response?.data?.message || 'Gagal menyimpan perubahan stok.'),
  });

  if (!product) return null;

  const current = Number(product.stock_qty ?? 0);
  const qty = Number(quantity);
  const validQty = quantity.trim() !== '' && Number.isFinite(qty) && (mode === 'receive' ? qty > 0 : qty >= 0);
  const after = mode === 'receive' ? current + (validQty ? qty : 0) : (validQty ? qty : current);
  const delta = after - current;
  const canSubmit = validQty && (mode === 'receive' || (reason.trim() !== '' && delta !== 0));
  const unit = product.unit || 'pcs';

  return (
    <Dialog open={!!product} onOpenChange={(open) => { if (!open) onClose(); }} size="sm">
      <DialogHeader onClose={onClose}>
        <DialogTitle>{mode === 'receive' ? 'Stok Masuk' : 'Sesuaikan Stok'}</DialogTitle>
      </DialogHeader>
      <DialogContent>
        <form
          onSubmit={(e) => { e.preventDefault(); if (canSubmit) save.mutate(); }}
          className="space-y-3.5"
        >
          <div className="flex items-center justify-between rounded-[6px] bg-gray-50 border border-gray-200 px-3 py-2.5">
            <div className="min-w-0">
              <div className="text-[13px] font-semibold text-gray-900 truncate">{product.name}</div>
              <div className="text-[11px] text-gray-500">Stok saat ini</div>
            </div>
            <div className="text-[18px] font-bold text-gray-900 tabular-nums">
              {formatQty(current)} <span className="text-[12px] font-medium text-gray-500">{unit}</span>
            </div>
          </div>

          <Input
            label={mode === 'receive' ? `Jumlah masuk (${unit}) *` : `Jumlah stok fisik sekarang (${unit}) *`}
            type="number"
            inputMode="decimal"
            step="any"
            min={mode === 'receive' ? 0.01 : 0}
            value={quantity}
            onChange={(e) => setQuantity(e.target.value)}
            autoFocus
            required
          />

          <div>
            <Input
              label={mode === 'receive' ? 'Keterangan' : 'Alasan *'}
              placeholder={mode === 'receive' ? 'Opsional, mis. hasil produksi pagi' : 'Wajib, mis. 2 pcs rusak'}
              value={reason}
              onChange={(e) => setReason(e.target.value)}
              maxLength={255}
              required={mode === 'adjust'}
            />
            <div className="flex flex-wrap gap-1.5 mt-2">
              {QUICK_REASONS[mode].map((r) => (
                <button
                  key={r}
                  type="button"
                  onClick={() => {
                    setReason(r);
                    if (mode === 'adjust') setIsOpname(r === 'Stok opname');
                  }}
                  className={`px-2.5 py-1 rounded-full text-[11px] font-semibold border transition-colors ${reason === r ? 'bg-primary text-white border-primary' : 'bg-white text-gray-600 border-gray-300 hover:bg-gray-50'}`}
                >
                  {r}
                </button>
              ))}
            </div>
          </div>

          {mode === 'adjust' && (
            <label className="flex items-start gap-2 text-[12px] text-gray-600 cursor-pointer">
              <input type="checkbox" className="mt-0.5" checked={isOpname} onChange={(e) => setIsOpname(e.target.checked)} />
              <span>Catat sebagai <strong>stok opname</strong> (hasil hitung fisik berkala)</span>
            </label>
          )}

          <div className="rounded-[6px] border border-dashed border-gray-300 px-3 py-2 text-[12px] text-gray-600 flex justify-between">
            <span>Stok setelah disimpan</span>
            <span className="font-semibold text-gray-900 tabular-nums">
              {formatQty(after)} {unit}
              {delta !== 0 && (
                <span className={delta > 0 ? 'text-accent' : 'text-danger'}> ({delta > 0 ? '+' : ''}{formatQty(delta)})</span>
              )}
            </span>
          </div>

          <div className="flex justify-end gap-2 pt-1">
            <Button variant="secondary" type="button" onClick={onClose}>Batal</Button>
            <Button type="submit" loading={save.isPending} disabled={!canSubmit}>Simpan</Button>
          </div>
        </form>
      </DialogContent>
    </Dialog>
  );
}
