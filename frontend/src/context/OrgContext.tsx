import { createContext, useCallback, useContext, useEffect, useMemo, useState } from 'react';
import { useAuth } from '@/hooks/useAuth';
import { scopeApi, type ScopeCountry, type ScopeAgency, type ScopeDepartment, type ContextSelection } from '@/api/scope.api';

const STORAGE_KEY = 'pekegno_context';

export interface OrgContextState {
  countries: ScopeCountry[];
  groupCurrency: string;
  selectedCountry: ScopeCountry | null;
  selectedAgency: ScopeAgency | null;
  selectedDepartment: ScopeDepartment | null;
  selection: ContextSelection;
  loading: boolean;
  error: string | null;
  setSelection: (sel: Partial<ContextSelection>) => void;
  refresh: () => Promise<void>;
}

const OrgContext = createContext<OrgContextState | null>(null);

function loadPersistedSelection(): ContextSelection {
  try {
    const raw = localStorage.getItem(STORAGE_KEY);
    if (raw) return JSON.parse(raw);
  } catch { /* ignore */ }
  return { countryId: null, agencyId: null, departmentId: null };
}

function persistSelection(sel: ContextSelection) {
  localStorage.setItem(STORAGE_KEY, JSON.stringify(sel));
}

export function OrgProvider({ children }: { children: React.ReactNode }) {
  const [countries, setCountries] = useState<ScopeCountry[]>([]);
  const [groupCurrency, setGroupCurrency] = useState('XAF');
  const [selection, setSelectionState] = useState<ContextSelection>(loadPersistedSelection);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);

  const fetchContext = useCallback(async () => {
    setLoading(true);
    setError(null);
    try {
      const res = await scopeApi.getContext();
      setCountries(res.countries);
      setGroupCurrency(res.group_currency || 'XAF');

      // Répare la sélection persistée contre le référentiel frais : tout id de
      // pays/agence/département qui n'existe plus (ex. après une réinitialisation
      // de la base) est retiré et remplacé par la première option disponible.
      // La barre d'accès rapide ne pointe donc plus vers des entités disparues.
      setSelectionState((prev) => {
        let next = { ...prev };

        const firstCountry = res.countries[0];
        const country = res.countries.find((c) => c.id === next.countryId);
        if (!country) {
          next.countryId = firstCountry?.id ?? null;
        }
        const sourceCountry = country ?? firstCountry;

        const agencies = sourceCountry?.agencies ?? [];
        const agency = agencies.find((a) => a.id === next.agencyId);
        if (!agency) {
          next.agencyId = agencies[0]?.id ?? null;
        }
        const sourceAgency = agency ?? agencies[0];

        const departments = sourceAgency?.departments ?? [];
        const department = departments.find((d) => d.id === next.departmentId);
        if (!department) {
          next.departmentId = departments[0]?.id ?? null;
        }

        persistSelection(next);
        return next;
      });
    } catch {
      setError('Impossible de charger le contexte organisationnel.');
    } finally {
      setLoading(false);
    }
  }, []);

  // Le périmètre dépend de l'utilisateur connecté : on le (re)charge à chaque
  // connexion / changement de compte. Charger une seule fois au montage de
  // l'app (avant le login) laissait les listes du header vides (401).
  const { user } = useAuth();
  const userId = user?.id ?? null;
  // Compte en attente de sécurisation (2FA à activer, mot de passe à changer) :
  // l'API refuse le périmètre (403). On le charge dès que le compte est sécurisé,
  // pour que le menu de l'espace apparaisse sans recharger la page.
  const restricted = Boolean(user?.two_factor_setup_required || user?.is_password_change_required);
  useEffect(() => {
    if (!userId || restricted) {
      setCountries([]);
      setLoading(false);
      return;
    }
    fetchContext();
  }, [fetchContext, userId, restricted]);

  const setSelection = useCallback((patch: Partial<ContextSelection>) => {
    setSelectionState((prev) => {
      let next = { ...prev, ...patch };

      // When country changes, reset agency/department — unless they were provided explicitly.
      if (patch.countryId !== undefined && patch.countryId !== prev.countryId) {
        if (patch.agencyId === undefined) next.agencyId = null;
        if (patch.departmentId === undefined) next.departmentId = null;
      }
      // When agency changes, reset department — unless it was provided explicitly.
      if (patch.agencyId !== undefined && patch.agencyId !== prev.agencyId) {
        if (patch.departmentId === undefined) next.departmentId = null;
      }

      const unchanged =
        next.countryId === prev.countryId &&
        next.agencyId === prev.agencyId &&
        next.departmentId === prev.departmentId;
      if (unchanged) return prev;

      persistSelection(next);
      return next;
    });
  }, []);

  const selectedCountry = useMemo(
    () => countries.find((c) => c.id === selection.countryId) ?? null,
    [countries, selection.countryId],
  );
  const selectedAgency = useMemo(
    () => selectedCountry?.agencies.find((a) => a.id === selection.agencyId) ?? null,
    [selectedCountry, selection.agencyId],
  );
  const selectedDepartment = useMemo(
    () => selectedAgency?.departments.find((d) => d.id === selection.departmentId) ?? null,
    [selectedAgency, selection.departmentId],
  );

  const value: OrgContextState = useMemo(
    () => ({
      countries,
      groupCurrency,
      selectedCountry,
      selectedAgency,
      selectedDepartment,
      selection,
      loading,
      error,
      setSelection,
      refresh: fetchContext,
    }),
    [countries, groupCurrency, selectedCountry, selectedAgency, selectedDepartment, selection, loading, error, setSelection, fetchContext],
  );

  return <OrgContext.Provider value={value}>{children}</OrgContext.Provider>;
}

export function useOrgContext(): OrgContextState {
  const ctx = useContext(OrgContext);
  if (!ctx) throw new Error('useOrgContext must be used within OrgProvider');
  return ctx;
}
