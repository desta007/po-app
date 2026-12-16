import apiClient from './client';
import type { PaginatedResponse } from '@/types';
import type { Product } from '@/types/product';
import type { StockMovement, StockMovementType, StockMutationResult, StockSettings, StockSummary } from '@/types/stock';

export interface StockMovementFilters {
  product_id?: string;
  po_id?: string;
  type?: StockMovementType;
  from?: string;
  to?: string;
  page?: number;
  per_page?: number;
}

export const stockApi = {
  movements: (filters?: StockMovementFilters) =>
    apiClient.get<PaginatedResponse<StockMovement>>('/api/stock/movements', { params: filters }),

  summary: () =>
    apiClient.get<{ data: StockSummary }>('/api/stock/summary'),

  low: () =>
    apiClient.get<{ data: Product[] }>('/api/stock/low'),

  receive: (productId: string, data: { quantity: number; reason?: string }) =>
    apiClient.post<{ data: StockMutationResult; message: string }>(`/api/products/${productId}/stock/receive`, data),

  adjust: (productId: string, data: { new_quantity: number; reason: string; is_opname?: boolean }) =>
    apiClient.post<{ data: StockMutationResult; message: string }>(`/api/products/${productId}/stock/adjust`, data),

  /** Excel kartu stok (Premium). Tanpa from/to = 30 hari terakhir. */
  exportExcel: (filters?: Pick<StockMovementFilters, 'product_id' | 'from' | 'to'>) =>
    apiClient.get('/api/stock/export', { params: filters, responseType: 'blob' }),

  getSettings: () =>
    apiClient.get<{ data: StockSettings }>('/api/settings/stock'),

  updateSettings: (data: StockSettings) =>
    apiClient.put<{ data: StockSettings; message: string }>('/api/settings/stock', data),
};
