import type { TFunction } from 'i18next';
import { usersApi } from '@/api/users.api';
import { commercialsApi } from '@/api/commercials.api';
import type { AutocompleteOption } from '@/components/ui/Autocomplete';

export type SellerAutocompleteOption = AutocompleteOption & { isTrainer?: boolean; userId?: string };

/**
 * P15 (retour client du 01/12) : « tout le monde doit pouvoir vendre ». Options
 * du champ « Vendeur » : tous les comptes du staff, toutes agences, sauf le
 * super-admin (et les clients). Un formateur est désigné par son compte
 * utilisateur (seller_user_id), comme avant.
 */
export async function fetchSellerOptions(query: string, t: TFunction): Promise<SellerAutocompleteOption[]> {
  const [users, coms] = await Promise.all([
    usersApi.sellers(query.trim() || undefined, 50).catch(() => []),
    commercialsApi.list({ include_trainers: true, per_page: 100 }).catch(() => ({ data: [] })),
  ]);

  const trainerProfileByUserId = new Map<string, string>();
  for (const c of coms.data ?? []) {
    if (c.is_trainer && c.user_id) trainerProfileByUserId.set(c.user_id, c.id);
  }

  return users.map((u) => {
    const label = [u.first_name, u.last_name].filter(Boolean).join(' ') || u.username || u.email || '—';
    const role = u.role?.name ? t(`roles.${u.role.name}`, { defaultValue: u.role.name }) : '';
    const subtitle = [role, u.agency].filter(Boolean).join(' • ') || u.email || undefined;
    const trainerProfileId = trainerProfileByUserId.get(u.id);

    return trainerProfileId
      ? { id: trainerProfileId, userId: u.id, isTrainer: true, label, subtitle }
      : { id: u.id, label, subtitle };
  });
}

/** Vendeur au format des écrans Academy (inscriptions) : compte utilisateur + nature. */
export interface StaffSellerEntry {
  user_id: string;
  name: string;
  email: string;
  kind: 'commercial' | 'employe' | 'trainer';
}

/** P15 : tout le staff (sauf super-admin), toutes agences, pour les inscriptions. */
export async function fetchStaffSellers(query: string): Promise<StaffSellerEntry[]> {
  const users = await usersApi.sellers(query.trim() || undefined, 100).catch(() => []);
  return users.map((u) => ({
    user_id: u.id,
    name: [u.first_name, u.last_name].filter(Boolean).join(' ').trim() || u.username || u.email || '—',
    email: u.email ?? '',
    kind: u.role?.name === 'formateur' ? 'trainer' : ['commercial', 'community-manager'].includes(u.role?.name ?? '') ? 'commercial' : 'employe',
  }));
}
