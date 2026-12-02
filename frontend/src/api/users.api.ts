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

export const usersApi = {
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
