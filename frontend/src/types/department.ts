import type { Agency } from './agency';

export type DepartmentType = 'academy' | 'agency' | 'store' | 'studio';

export interface Department {
  id: string;
  name: string;
  type: DepartmentType;
  description: string | null;
  agency_id: string;
  agency?: Agency;
  agency_chief?: {
    id: string;
    name: string;
    email: string;
  } | null;
  department_chief?: {
    id: string;
    name: string;
    email: string;
  } | null;
  user_count?: number;
  created_at: string;
  updated_at: string;
  deleted_at: string | null;
  /** P10 : cachet et signature (PNG sans fond) imprimés sur les factures. */
  stamp_url?: string | null;
  signature_url?: string | null;
}

export interface DepartmentListParams {
  search?: string;
  agency_id?: string;
  type?: DepartmentType;
  per_page?: number;
  page?: number;
  with?: string;
}

export interface DepartmentPayload {
  agency_id: string;
  name: string;
  type: DepartmentType;
  description?: string;
  /** P10 : cachet et signature (PNG sans fond) imprimés sur les factures. */
  stamp_url?: string | null;
  signature_url?: string | null;
}
