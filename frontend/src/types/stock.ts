import type { Product } from './product';

export type StockMovementType = 'in' | 'reserve' | 'release' | 'adjustment' | 'opname';

export interface StockMovement {
  id: string;
  product_id: string;
  product_name?: string | null;
  product_unit?: string | null;
  po_id: string | null;
  po_number?: string | null;
  type: StockMovementType;
  type_label: string;
  /** Bertanda: + menambah stok, − mengurangi stok. */
  quantity: number;
  balance_after: number;
  reason: string | null;
  created_by: number | null;
  created_by_name?: string | null;
  created_at: string;
}

export interface StockSummary {
  tracked_products: number;
  out_of_stock: number;
  low_stock: number;
  inventory_value: number;
  products_without_cost: number;
  default_low_stock_threshold: number;
}

export type StockDeductionMode = 'off' | 'on_create' | 'on_complete';

export interface StockSettings {
  deduction_mode: StockDeductionMode;
  allow_negative: boolean;
  /** Peringatan stok menipis/habis via WhatsApp ke owner (Premium). */
  notify_whatsapp: boolean;
}

export interface StockMutationResult {
  product: Product;
  movement: StockMovement | null;
}
