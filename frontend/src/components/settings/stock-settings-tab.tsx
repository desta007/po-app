import { useEffect, useState } from 'react';
import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { toast } from 'sonner';
import { Card } from '@/components/ui/card';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { stockApi } from '@/api/stock';
import { useQuota } from '@/hooks/use-quota';
import { promptPremium } from '@/lib/stock';
import { Crown } from 'lucide-react';
import type { StockDeductionMode } from '@/types/stock';

const MODES: { value: StockDeductionMode; title: string; description: string }[] = [
  {
    value: 'off',
    title: 'Tidak memotong stok',
    description: 'PO yang dibuat di aplikasi tidak mengubah stok. Stok hanya berkurang dari pesanan katalog online.',
  },
  {
    value: 'on_create',
    title: 'Saat PO dibuat',
    description: 'Stok langsung dipesan begitu PO dibuat, dan dikembalikan bila PO dibatalkan atau dihapus. Cocok untuk barang yang sudah tersedia (ready stock).',
  },
  {
    value: 'on_complete',
    title: 'Saat PO selesai',
    description: 'Stok baru dipotong ketika PO ditandai Selesai. Cocok untuk pre-order yang diproduksi setelah pesanan masuk.',
  },
];

export function StockSettingsTab() {
  const queryClient = useQueryClient();
  const { data, isLoading } = useQuery({
    queryKey: ['stock', 'settings'],
    queryFn: () => stockApi.getSettings(),
  });
  const current = data?.data?.data;

  const { isPremiumOrAdmin } = useQuota();
  const [mode, setMode] = useState<StockDeductionMode>('off');
  const [allowNegative, setAllowNegative] = useState(false);
  const [notifyWhatsapp, setNotifyWhatsapp] = useState(false);

  useEffect(() => {
    if (current) {
      setMode(current.deduction_mode);
      setAllowNegative(current.allow_negative);
      setNotifyWhatsapp(current.notify_whatsapp);
    }
  }, [current]);

  const save = useMutation({
    mutationFn: () => stockApi.updateSettings({ deduction_mode: mode, allow_negative: allowNegative, notify_whatsapp: notifyWhatsapp }),
    onSuccess: (res) => {
      queryClient.invalidateQueries({ queryKey: ['stock'] });
      toast.success(res.data.message);
    },
    onError: (err: any) => toast.error(err.response?.data?.message || 'Gagal menyimpan pengaturan stok.'),
  });

  const toggleWhatsapp = (next: boolean) => {
    if (next && !isPremiumOrAdmin) {
      promptPremium('Peringatan stok via WhatsApp hanya tersedia untuk paket Premium.', 'stock_whatsapp_alert');
      return;
    }
    setNotifyWhatsapp(next);
  };

  const dirty = !!current && (
    current.deduction_mode !== mode
    || current.allow_negative !== allowNegative
    || current.notify_whatsapp !== notifyWhatsapp
  );

  return (
    <div className="space-y-4">
      <Card>
        <h3 className="text-[14px] font-bold text-gray-900 mb-1">Kapan stok dipotong untuk PO?</h3>
        <p className="text-[12px] text-gray-500 mb-4">
          Berlaku untuk PO yang dibuat setelah pengaturan disimpan. Pesanan dari katalog online selalu memotong stok saat checkout.
          Hanya produk yang mengaktifkan "Lacak Stok" yang terpengaruh.
        </p>

        {/* Jangan tampilkan pilihan sebelum data datang — default state 'off' bisa
            disangka pengaturan tersimpan. */}
        {isLoading || !current ? (
          <div className="space-y-2">
            {MODES.map((m) => <Skeleton key={m.value} className="h-[62px] w-full rounded-[8px]" />)}
          </div>
        ) : (
        <div className="space-y-2">
          {MODES.map((m) => (
            <label
              key={m.value}
              className={`flex items-start gap-3 rounded-[8px] border px-3.5 py-3 cursor-pointer transition-colors ${mode === m.value ? 'border-primary bg-primary-50' : 'border-gray-200 hover:bg-gray-50'}`}
            >
              <input
                type="radio"
                name="deduction_mode"
                className="mt-1"
                checked={mode === m.value}
                onChange={() => setMode(m.value)}
              />
              <div>
                <div className="text-[13px] font-semibold text-gray-900">{m.title}</div>
                <div className="text-[12px] text-gray-500 mt-0.5">{m.description}</div>
              </div>
            </label>
          ))}
        </div>
        )}

        {mode === 'on_create' && (
          <label className="flex items-start gap-3 mt-4 rounded-[8px] border border-gray-200 px-3.5 py-3 cursor-pointer">
            <input type="checkbox" className="mt-1" checked={allowNegative} onChange={(e) => setAllowNegative(e.target.checked)} />
            <div>
              <div className="text-[13px] font-semibold text-gray-900">Izinkan stok minus</div>
              <div className="text-[12px] text-gray-500 mt-0.5">
                Bila aktif, PO tetap bisa dibuat walau stok tidak cukup (stok menjadi minus). Bila nonaktif, PO ditolak saat stok kurang.
              </div>
            </div>
          </label>
        )}

        {mode === 'on_complete' && (
          <p className="mt-4 text-[12px] text-gray-500">
            Pada mode ini PO tidak pernah ditolak karena stok — saat PO selesai, stok dipotong sesuai jumlah pesanan (bisa menjadi minus).
          </p>
        )}

        <div className="mt-6 pt-5 border-t border-gray-200">
          <h3 className="text-[14px] font-bold text-gray-900 mb-1">Peringatan stok</h3>
          <p className="text-[12px] text-gray-500 mb-3">
            Owner dan admin selalu mendapat notifikasi di aplikasi (ikon lonceng) saat stok produk turun ke batas menipis atau habis.
          </p>
          <label className={`flex items-start gap-3 rounded-[8px] border border-gray-200 px-3.5 py-3 ${current ? 'cursor-pointer' : 'opacity-60'}`}>
            <input
              type="checkbox"
              className="mt-1"
              checked={notifyWhatsapp}
              disabled={!current}
              onChange={(e) => toggleWhatsapp(e.target.checked)}
            />
            <div>
              <div className="text-[13px] font-semibold text-gray-900 flex items-center gap-1.5">
                Kirim juga via WhatsApp
                {!isPremiumOrAdmin && (
                  <span className="inline-flex items-center gap-0.5 text-[10px] font-bold text-primary bg-primary-50 px-1.5 py-0.5 rounded">
                    <Crown size={10} /> Premium
                  </span>
                )}
              </div>
              <div className="text-[12px] text-gray-500 mt-0.5">
                Pesan dikirim ke nomor WhatsApp toko (atau nomor owner). Peringatan yang sama untuk satu produk paling sering sekali tiap 6 jam.
              </div>
            </div>
          </label>
        </div>

        <div className="flex justify-end mt-5">
          <Button onClick={() => save.mutate()} loading={save.isPending} disabled={!dirty}>Simpan Pengaturan Stok</Button>
        </div>
      </Card>
    </div>
  );
}
