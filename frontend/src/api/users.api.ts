import { client } from './client';
import type {
  CreateUserPayload,
  RoleListItem,
  UpdateUserPayload,
  UserListParams,
  UserListItem,
} from '@/types/user';
import type { PaginatedResponse } from '@/types/agency';

/** P15 : vendeur possible (tout le staff sauf super-admin et clients, toutes agences). */
export interface SellerOption {
  id: string;
  first_name: string | null;
  last_name: string | null;
  username: string | null;
  email: string | null;
  role: { name: string } | null;
  agency: string | null;
}

/** Fiche utilisateur (retour du 03/12). */
export interface UserOverviewInvoice {
  id: string;
  number: string;
  invoice_date: string | null;
  client: string | null;
  agency: string | null;
  total_amount: number;
  amount_paid: number;
  status: string;
  validation_status: string;
  cancelled: boolean;
  currency_code: string | null;
}

/** Liste paginée de la fiche (10 par page). */
export interface Paged<T> {
  data: T[];
  meta: { current_page: number; last_page: number; per_page: number; total: number };
}

export type UserOverviewPages = { sales_page?: number; created_page?: number; commissions_page?: number };

export interface UserOverview {
  user: {
    id: string;
    first_name: string | null;
    last_name: string | null;
    email: string | null;
    phone: string | null;
    role: string | null;
    agencies: string[];
    is_active: boolean;
    two_factor_enabled: boolean;
    last_login_at: string | null;
    created_at: string | null;
  };
  period: { from: string; to: string } | null;
  commercial: { id: string; agency: string | null; points_balance: number; is_active: boolean } | null;
  services_sold: { label: string; quantity: number; total: number }[];
  monthly: { month: string; count: number; total: number }[];
  sales: { count: number; revenue: number; collected: number; pending_validation: number; cancelled: number };
  sales_invoices: Paged<UserOverviewInvoice>;
  created_invoices: Paged<UserOverviewInvoice>;
  commissions: {
    total: number;
    by_status: Record<string, { count: number; amount: number }>;
    entries: Paged<{ id: string; date: string | null; invoice: string | null; category: string | null; base_amount: number; amount: number; status: string }>;
  };
}

export const usersApi = {
  async overview(id: string, period: { from: string; to: string } | null, pages: UserOverviewPages = {}): Promise<UserOverview> {
    const { data } = await client.get<UserOverview>(`/users/${id}/overview`, { params: { ...(period ?? {}), ...pages } });
    return data;
  },

  async sellers(search?: string, perPage = 30): Promise<SellerOption[]> {
    const { data } = await client.get<{ data: SellerOption[] }>('/users/sellers', { params: { search: search || undefined, per_page: perPage } });
    return data.data;
  },

  async list(params: UserListParams = {}): Promise<PaginatedResponse<UserListItem>> {
    const { data } = await client.get<PaginatedResponse<UserListItem>>('/users', { params });
    return data;
  },

  async create(payload: CreateUserPayload): Promise<UserListItem> {
    const { data } = await client.post<UserListItem>('/users', payload);
    return data;
  },

  async suggestUsername(params: { first_name?: string; last_name?: string }): Promise<string | null> {
    const { data } = await client.get<{ username: string | null }>('/users/username-suggestion', { params });
    return data.username;
  },

  async get(id: string): Promise<UserListItem> {
    const { data } = await client.get<UserListItem>(`/users/${id}`);
    return data;
  },

  async update(id: string, payload: UpdateUserPayload): Promise<UserListItem> {
    const { data } = await client.put<UserListItem>(`/users/${id}`, payload);
    return data;
  },

  async remove(id: string): Promise<void> {
    await client.delete(`/users/${id}`);
  },

  async resetPassword(id: string): Promise<void> {
    await client.post(`/users/${id}/reset-password`);
  },

  async listRoles(): Promise<RoleListItem[]> {
    const { data } = await client.get<RoleListItem[]>('/roles');
    return data;
  },

  async assignRole(userId: string, roleId: string): Promise<UserListItem> {
    const { data } = await client.put<UserListItem>(`/users/${userId}/role`, {
      role_id: roleId,
    });
    return data;
  },
};
