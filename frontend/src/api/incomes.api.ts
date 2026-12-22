import { client } from './client';
import type { Income, IncomeCreatePayload, IncomeListParams, IncomeListResponse } from '@/types/income';

export const incomesApi = {
  list(params?: IncomeListParams): Promise<IncomeListResponse> {
    return client.get('/incomes', { params }).then((r) => r.data);
  },

  get(id: string): Promise<Income> {
    return client.get(`/incomes/${id}`).then((r) => r.data);
  },

  create(payload: IncomeCreatePayload): Promise<Income> {
    return client.post('/incomes', payload).then((r) => r.data);
  },

  update(id: string, payload: Partial<IncomeCreatePayload>): Promise<Income> {
    return client.put(`/incomes/${id}`, payload).then((r) => r.data);
  },

  remove(id: string): Promise<void> {
    return client.delete(`/incomes/${id}`).then((r) => r.data);
  },

  submit(id: string): Promise<Income> {
    return client.post(`/incomes/${id}/submit`).then((r) => r.data);
  },

  approve(id: string): Promise<Income> {
    return client.post(`/incomes/${id}/approve`).then((r) => r.data);
  },

  reject(id: string, reason: string): Promise<Income> {
    return client.post(`/incomes/${id}/reject`, { reason }).then((r) => r.data);
  },

  // Justificatif (photo ou PDF du reçu remis).
  uploadJustification(id: string, file: File): Promise<Income> {
    const form = new FormData();
    form.append('file', file);
    return client.post(`/incomes/${id}/justification`, form, { headers: { 'Content-Type': 'multipart/form-data' } }).then((r) => r.data);
  },

  receive(id: string, treasury_account_id: string): Promise<Income> {
    return client.post(`/incomes/${id}/receive`, { treasury_account_id }).then((r) => r.data);
  },

  close(id: string): Promise<Income> {
    return client.post(`/incomes/${id}/close`).then((r) => r.data);
  },

  reopen(id: string): Promise<Income> {
    return client.post(`/incomes/${id}/reopen`).then((r) => r.data);
  },

  cancel(id: string): Promise<Income> {
    return client.post(`/incomes/${id}/cancel`).then((r) => r.data);
  },
};
