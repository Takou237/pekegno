import { useCallback, useEffect, useMemo, useState } from 'react';
import { Search, Pencil, Eye, Trash2, UserPlus, Download, KeyRound } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { Link, useParams, useSearchParams } from 'react-router-dom';
import { usersApi } from '@/api/users.api';
import { agenciesApi } from '@/api/agencies.api';
import { departmentsApi } from '@/api/departments.api';
import { client } from '@/api/client';
import { extractErrorMessage, extractFieldErrors } from '@/api/errors';
import { downloadExport } from '@/api/exports.api';
import { useAuth } from '@/hooks/useAuth';
import { useOrgContext } from '@/context/OrgContext';
import { useToast } from '@/hooks/useToast';
import { Input } from '@/components/ui/Input';
import { Button } from '@/components/ui/Button';
import { Badge } from '@/components/ui/Badge';
import { SkeletonTable } from '@/components/ui/Skeleton';
import { Pagination } from '@/components/ui/Pagination';
import { Modal } from '@/components/ui/Modal';
import { Select } from '@/components/ui/Select';
import { Autocomplete } from '@/components/ui/Autocomplete';
import { Alert } from '@/components/ui/Alert';
import { ConfirmDialog } from '@/components/ui/ConfirmDialog';
import { canExportData } from '@/utils/exportPermissions';
import type { CreateUserPayload, UserListItem, RoleListItem } from '@/types/user';
import type { Agency, AssignedUser, Department, PaginationMeta } from '@/types/agency';
import { isRoleAssignableToForm } from '@/utils/employeeRoles';
import { useUsernameSuggestion } from '@/hooks/useUsernameSuggestion';

interface AssignableUser {
  id: string;
  name: string | null;
  email: string;
  role?: { name?: string } | null;
}

export default function UserListPage() {
  const { t } = useTranslation();
  const { user: currentUser } = useAuth();
  const { showToast } = useToast();
  const [searchParams, setSearchParams] = useSearchParams();
  // Ouverte depuis les paramètres d'un pays : seules ses agences sont proposées.
  const { countryId } = useParams<{ countryId?: string }>();

  const [users, setUsers] = useState<UserListItem[]>([]);
  const [roles, setRoles] = useState<RoleListItem[]>([]);
  const [meta, setMeta] = useState<PaginationMeta | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);

  const [search, setSearch] = useState('');
  const [page, setPage] = useState(1);

  const [agencies, setAgencies] = useState<Agency[]>([]);
  const [departments, setDepartments] = useState<Department[]>([]);
  const selectedAgencyId = searchParams.get('agency_id') ?? '';
  const selectedDepartmentId = searchParams.get('department_id') ?? '';
  const selectedRoleId = searchParams.get('role_id') ?? '';
  const { countries: scopeCountries } = useOrgContext();

  const [editUser, setEditUser] = useState<UserListItem | null>(null);
  const [editForm, setEditForm] = useState({
    username: '',
    first_name: '',
    last_name: '',
    email: '',
    phone: '',
    role_id: '',
    country_id: '',
    agency_id: '',
    department_id: '',
    is_active: true,
  });
  // Rattachement initial : n'est renvoyé à l'API que s'il a changé.
  const [editInitialAssignment, setEditInitialAssignment] = useState({ agency_id: '', department_id: '' });
  const [editErrors, setEditErrors] = useState<Record<string, string>>({});
  const [editSubmitting, setEditSubmitting] = useState(false);

  const [viewUser, setViewUser] = useState<UserListItem | null>(null);

  const [assignModalOpen, setAssignModalOpen] = useState(false);
  const [assignTargetType, setAssignTargetType] = useState<'agency' | 'department' | null>(null);
  const [assignedUsers, setAssignedUsers] = useState<AssignedUser[]>([]);
  const [availableUsers, setAvailableUsers] = useState<AssignableUser[]>([]);
  const [assignSelectedUserId, setAssignSelectedUserId] = useState('');
  const [assignResetKey, setAssignResetKey] = useState(0);
  const [assignSubmitting, setAssignSubmitting] = useState(false);
  const [assignLoading, setAssignLoading] = useState(false);
  const [assignError, setAssignError] = useState<string | null>(null);

  const [deleteTarget, setDeleteTarget] = useState<UserListItem | null>(null);
  const [deleteSubmitting, setDeleteSubmitting] = useState(false);
  const [resetPasswordTarget, setResetPasswordTarget] = useState<UserListItem | null>(null);
  const [resetPasswordSubmitting, setResetPasswordSubmitting] = useState(false);
  const [createOpen, setCreateOpen] = useState(false);
  const [isExporting, setIsExporting] = useState(false);
  const [createForm, setCreateForm] = useState<CreateUserPayload>({
    username: '',
    email: '',
    password: 'password',
    password_confirmation: 'password',
    first_name: '',
    last_name: '',
    phone: '',
    role_id: '',
    agency_id: '',
    department_id: '',
    country_id: '',
  });
  const setCreateUsername = useCallback((username: string) => setCreateForm((p) => ({ ...p, username })), []);
  useUsernameSuggestion(createForm.first_name ?? '', createForm.last_name ?? '', createForm.username, setCreateUsername);
  const [createErrors, setCreateErrors] = useState<Record<string, string>>({});
  const [createSubmitting, setCreateSubmitting] = useState(false);

  const canManageUsers = ['super-admin', 'direction-generale', 'directeur', 'responsable-agence', 'responsable-departement'].includes(
    currentUser?.role?.name ?? ''
  );

  const canCreateUsers = ['super-admin', 'direction-generale', 'directeur', 'responsable-agence', 'responsable-departement'].includes(
    currentUser?.role?.name ?? ''
  );

  // La direction générale ne peut pas réinitialiser un super-administrateur
  // (même règle que côté API), les chefs uniquement les comptes non-admin
  // de leur périmètre, et personne ne réinitialise son propre mot de passe
  // depuis cette page.
  function canResetPasswordOf(user: UserListItem): boolean {
    if (!canManageUsers || user.id === currentUser?.id) return false;
    const role = currentUser?.role?.name ?? '';
    if (['responsable-agence', 'responsable-departement'].includes(role)) {
      return !['super-admin', 'direction-generale', 'directeur'].includes(user.role?.name ?? '');
    }

    return user.role?.name !== 'super-admin' || role === 'super-admin';
  }

  const fetchUsers = useCallback(async (filters: {
    search?: string;
    role_id?: string;
    agency_id?: string;
    department_id?: string;
    page: number;
  }) => {
    setIsLoading(true);
    setLoadError(null);
    try {
      const response = await usersApi.list({
        search: filters.search || undefined,
        role_id: filters.role_id || undefined,
        agency_id: filters.agency_id || undefined,
        department_id: filters.department_id || undefined,
        // Vue d'un pays : uniquement les comptes de ses agences.
        country_id: countryId || undefined,
        page: filters.page,
        per_page: 15,
      });
      setUsers(response.data);
      setMeta(response.meta);
    } catch (error) {
      setLoadError(extractErrorMessage(error, t('users.loadFailed')));
    } finally {
      setIsLoading(false);
    }
  }, [countryId]);

  const fetchParams = useMemo(() => ({
    search: search || undefined,
    role_id: selectedRoleId || undefined,
    agency_id: selectedAgencyId || undefined,
    department_id: selectedDepartmentId || undefined,
    page,
  }), [search, selectedRoleId, selectedAgencyId, selectedDepartmentId, page]);

  useEffect(() => {
    fetchUsers(fetchParams);
  }, [fetchParams, fetchUsers]);

  useEffect(() => {
    const timeout = setTimeout(() => {
      setPage(1);
    }, 350);
    return () => clearTimeout(timeout);
  }, [search]);

  useEffect(() => {
    usersApi.listRoles().then(setRoles).catch(() => {});
  }, []);

  // Directeur : son espace commence au pays qui lui est attribué.
  const isDirectorRoleId = (roleId: string | null | undefined) =>
    roles.find((r) => r.id === roleId)?.name === 'directeur';

  const assignableRoles = roles.filter((r) =>
    isRoleAssignableToForm(r.name, currentUser?.role?.name)
  );

  function handleAgencyChange(agencyId: string) {
    const agency = agencies.find((a) => a.id === agencyId);
    setDepartments(agency?.departments ?? []);
    setPage(1);
    const params = new URLSearchParams(searchParams);
    if (agencyId) params.set('agency_id', agencyId);
    else params.delete('agency_id');
    params.delete('department_id');
    setSearchParams(params);
  }

  function handleDepartmentChange(departmentId: string) {
    setPage(1);
    const params = new URLSearchParams(searchParams);
    if (departmentId) params.set('department_id', departmentId);
    else params.delete('department_id');
    setSearchParams(params);
  }

  function handleRoleChange(roleId: string) {
    setPage(1);
    const params = new URLSearchParams(searchParams);
    if (roleId) params.set('role_id', roleId);
    else params.delete('role_id');
    setSearchParams(params);
  }

  function handlePageChange(newPage: number) {
    setPage(newPage);
  }

  useEffect(() => {
    agenciesApi.list({ per_page: 100, with: 'departments' }).then((res) => {
      setAgencies(res.data ?? []);
    }).catch(() => {});
  }, []);

  // Quand on arrive avec ?department_id=xxx sans ?agency_id, on déduit l'agence
  useEffect(() => {
    if (selectedDepartmentId && !selectedAgencyId && agencies.length > 0) {
      const found = agencies.find((a) =>
        a.departments?.some((d) => d.id === selectedDepartmentId)
      );
      if (found) {
        const params = new URLSearchParams(searchParams);
        params.set('agency_id', found.id);
        setSearchParams(params);
      }
    }
  }, [selectedDepartmentId, selectedAgencyId, agencies]);

  useEffect(() => {
    if (selectedAgencyId) {
      const agency = agencies.find((a) => a.id === selectedAgencyId);
      setDepartments(agency?.departments ?? []);
    } else if (currentUser?.role?.name === 'responsable-departement') {
      departmentsApi.list({ per_page: 100 }).then((res) => setDepartments(res.data)).catch(() => {});
    } else {
      setDepartments([]);
    }
  }, [selectedAgencyId, agencies, currentUser]);

  // Listes déroulantes du formulaire de création : agences (du pays courant
  // le cas échéant), puis départements de l'agence choisie.
  const createAgencyOptions = useMemo(
    () =>
      agencies
        .filter((a) => !countryId || a.country_id === countryId)
        .sort((a, b) => a.name.localeCompare(b.name)),
    [agencies, countryId],
  );
  // Agence obligatoire à la création, sauf pour les rôles globaux (le
  // directeur général est rattaché à un pays, pas à une agence).
  const createRoleName = roles.find((r) => r.id === createForm.role_id)?.name ?? '';
  const createAgencyRequired = !['super-admin', 'direction-generale', 'directeur'].includes(createRoleName);
  const createDepartmentRequired = createRoleName === 'responsable-departement';
  const createDepartmentOptions = useMemo(
    () =>
      (agencies.find((a) => a.id === createForm.agency_id)?.departments ?? [])
        .slice()
        .sort((a, b) => a.name.localeCompare(b.name)),
    [agencies, createForm.agency_id],
  );

  const editDepartmentOptions = useMemo(
    () =>
      (agencies.find((a) => a.id === editForm.agency_id)?.departments ?? [])
        .slice()
        .sort((a, b) => a.name.localeCompare(b.name)),
    [agencies, editForm.agency_id],
  );

  function openEdit(user: UserListItem) {
    // Rattachement simple en priorité (les affectations de chef se gèrent
    // depuis les écrans d'équipe), sinon la première affectation.
    // Vue d'un pays : on privilégie les affectations dans ses agences.
    const inScope = (user.assignments ?? []).filter(
      (a) => !countryId || createAgencyOptions.some((o) => o.id === a.id),
    );
    const candidates = inScope.length > 0 ? inScope : user.assignments ?? [];
    const assignment =
      candidates.find((a) => !a.pivot.is_primary && !a.pivot.is_department_chief) ?? candidates[0];
    const initialAssignment = {
      agency_id: assignment?.id ?? '',
      department_id: assignment?.pivot.department_id ?? '',
    };
    setEditUser(user);
    setEditInitialAssignment(initialAssignment);
    setEditForm({
      username: user.username ?? '',
      first_name: user.first_name ?? '',
      last_name: user.last_name ?? '',
      email: user.email,
      phone: user.phone ?? '',
      role_id: user.role_id ?? '',
      country_id: user.country_id ?? '',
      ...initialAssignment,
      is_active: user.is_active,
    });
    setEditErrors({});
  }

  function handleEditSubmitConfirm() {
    if (!editForm.role_id) {
      setEditErrors({ role_id: t('users.roleRequired') });
      return;
    }
    submitEdit();
  }

  async function submitEdit() {
    if (!editUser) return;
    setEditSubmitting(true);
    setEditErrors({});
    try {
      const { agency_id, department_id, ...rest } = editForm;
      const assignmentChanged =
        agency_id !== editInitialAssignment.agency_id ||
        department_id !== editInitialAssignment.department_id;
      await usersApi.update(
        editUser.id,
        assignmentChanged
          ? { ...rest, agency_id: agency_id || null, department_id: department_id || null }
          : rest,
      );
      showToast(t('users.updated'), 'success');
      setEditUser(null);
      fetchUsers(fetchParams);
    } catch (error) {
      setEditErrors(
        Object.fromEntries(
          Object.entries(
            (error as any).response?.data?.errors ?? {}
          ).map(([k, v]: [string, any]) => [k, v[0]])
        )
      );
    } finally {
      setEditSubmitting(false);
    }
  }

  const NON_ASSIGNABLE_ROLES = new Set(['super-admin', 'direction-generale', 'directeur']);

  function openAssignModal(type: 'agency' | 'department') {
    setAssignTargetType(type);
    setAssignModalOpen(true);
    setAssignLoading(true);
    setAssignError(null);
    setAssignSelectedUserId('');
    setAssignResetKey((k) => k + 1);

    if (type === 'agency') {
      client.get(`/agencies/${selectedAgencyId}`)
        .then((agencyRes) => {
          const data = agencyRes.data.data ?? agencyRes.data;
          setAssignedUsers(data.assigned_users ?? []);

          const assignedIds = new Set((data.assigned_users ?? []).map((u: any) => u.id));
          return client.get('/users', { params: { per_page: 100, country_id: countryId || undefined } }).then((usersRes) => {
            const available: UserListItem[] = (usersRes.data.data ?? usersRes.data).filter(
              (u: UserListItem) =>
                !assignedIds.has(u.id) &&
                !NON_ASSIGNABLE_ROLES.has(u.role?.name ?? '')
            );
            setAvailableUsers(available);
          });
        })
        .catch(() => setAssignError(t('users.dataLoadFailed')))
        .finally(() => setAssignLoading(false));
    } else {
      const dept = departments.find((d) => d.id === selectedDepartmentId);
      if (!dept) { setAssignLoading(false); return; }

      Promise.all([
        client.get(`/agencies/${dept.agency_id}`),
        client.get(`/departments/${selectedDepartmentId}/users`),
      ])
        .then(([agencyRes, deptRes]) => {
          const agencyData = agencyRes.data.data ?? agencyRes.data;
          const agencyUsers: AssignableUser[] = agencyData.assigned_users ?? [];
          const deptUsersRaw: any[] = deptRes.data.data ?? deptRes.data;
          const deptUserIds = new Set(deptUsersRaw.map((u: any) => u.id));

          setAssignedUsers(deptUsersRaw.map((u: any) => ({ ...u, pivot: u.pivot ?? null })));

          const available = agencyUsers.filter(
            (u) =>
              !deptUserIds.has(u.id) &&
              !NON_ASSIGNABLE_ROLES.has(u.role?.name ?? '')
          );
          setAvailableUsers(available);
        })
        .catch(() => setAssignError(t('users.dataLoadFailed')))
        .finally(() => setAssignLoading(false));
    }
  }

  async function handleAssignUser() {
    const userId = assignSelectedUserId;
    if (!userId) return;
    const targetId = assignTargetType === 'agency' ? selectedAgencyId : selectedDepartmentId;
    if (!targetId) return;
    const endpoint = assignTargetType === 'agency' ? `/agencies/${targetId}/users` : `/departments/${targetId}/users`;

    setAssignSubmitting(true);
    try {
      await client.post(endpoint, { user_id: userId });
      showToast(t('users.assigned'), 'success');
      setAssignSelectedUserId('');
      setAssignResetKey((k) => k + 1);
      fetchUsers(fetchParams);
      await reloadAssignData();
    } catch (err) {
      showToast(extractErrorMessage(err, t('users.assignFailed')), 'error');
      setAssignError(extractErrorMessage(err, t('users.assignFailed')));
    } finally {
      setAssignSubmitting(false);
    }
  }

  async function reloadAssignData() {
    if (assignTargetType === 'agency') {
      if (!selectedAgencyId) return;
      try {
        const [agencyRes, usersRes] = await Promise.all([
          client.get(`/agencies/${selectedAgencyId}`),
          client.get('/users', { params: { per_page: 100, country_id: countryId || undefined } }),
        ]);
        const data = agencyRes.data.data ?? agencyRes.data;
        setAssignedUsers(data.assigned_users ?? []);

        const assignedIds = new Set((data.assigned_users ?? []).map((u: any) => u.id));
        const available: UserListItem[] = (usersRes.data.data ?? usersRes.data).filter(
          (u: UserListItem) =>
            !assignedIds.has(u.id) &&
            !NON_ASSIGNABLE_ROLES.has(u.role?.name ?? '')
        );
        setAvailableUsers(available);
      } catch { /* silent */ }
    } else {
      if (!selectedDepartmentId) return;
      const dept = departments.find((d) => d.id === selectedDepartmentId);
      if (!dept) return;
      try {
        const [agencyRes, deptRes] = await Promise.all([
          client.get(`/agencies/${dept.agency_id}`),
          client.get(`/departments/${selectedDepartmentId}/users`),
        ]);
        const agencyData = agencyRes.data.data ?? agencyRes.data;
        const agencyUsers: AssignableUser[] = agencyData.assigned_users ?? [];
        const deptUsersRaw: any[] = deptRes.data.data ?? deptRes.data;
        const deptUserIds = new Set(deptUsersRaw.map((u: any) => u.id));

        setAssignedUsers(deptUsersRaw.map((u: any) => ({ ...u, pivot: u.pivot ?? null })));

        const available = agencyUsers.filter(
          (u) =>
            !deptUserIds.has(u.id) &&
            !NON_ASSIGNABLE_ROLES.has(u.role?.name ?? '')
        );
        setAvailableUsers(available);
      } catch { /* silent */ }
    }
  }

  async function handleDeleteUser() {
    if (!deleteTarget) return;
    setDeleteSubmitting(true);
    try {
      await usersApi.remove(deleteTarget.id);
      showToast(t('users.deleted'), 'success');
      setDeleteTarget(null);
      fetchUsers(fetchParams);
    } catch (err) {
      showToast(extractErrorMessage(err, t('users.deleteFailed')), 'error');
    } finally {
      setDeleteSubmitting(false);
    }
  }

  async function handleResetPassword() {
    if (!resetPasswordTarget) return;
    setResetPasswordSubmitting(true);
    try {
      await usersApi.resetPassword(resetPasswordTarget.id);
      showToast(t('users.passwordResetDone'), 'success');
      setResetPasswordTarget(null);
    } catch (err) {
      showToast(extractErrorMessage(err, t('users.passwordResetFailed')), 'error');
    } finally {
      setResetPasswordSubmitting(false);
    }
  }

  async function handleCreateUser() {
    if (!createForm.role_id) {
      setCreateErrors({ role_id: t('users.roleRequired') });
      return;
    }
    if (isDirectorRoleId(createForm.role_id) && !createForm.country_id) {
      setCreateErrors({ country_id: t('users.countryRequired') });
      return;
    }
    if (createAgencyRequired && !createForm.agency_id) {
      setCreateErrors({ agency_id: t('users.agencyRequired') });
      return;
    }
    setCreateErrors({});
    setCreateSubmitting(true);
    try {
      await usersApi.create(createForm);
      showToast(t('users.created'), 'success');
      setCreateOpen(false);
      setCreateForm({
        username: '',
        email: '',
        password: 'password',
        password_confirmation: 'password',
        first_name: '',
        last_name: '',
        phone: '',
        role_id: '',
        agency_id: '',
        department_id: '',
        country_id: '',
      });
      fetchUsers(fetchParams);
    } catch (err) {
      const msg = extractErrorMessage(err, t('users.saveFailed'));
      if (msg) showToast(msg, 'error');
      setCreateErrors(extractFieldErrors(err) as Record<string, string>);
    } finally {
      setCreateSubmitting(false);
    }
  }

  function getRoleBadge(roleName: string | null | undefined) {
    switch (roleName) {
      case 'super-admin':
        return <Badge variant="error">{t('roles.super-admin')}</Badge>;
      case 'direction-generale':
        return <Badge variant="brand">{t('roles.direction-generale')}</Badge>;
      case 'directeur':
        return <Badge variant="brand">{t('roles.directeur')}</Badge>;
      case 'responsable-agence':
        return <Badge variant="warning">{t('roles.responsable-agence')}</Badge>;
      case 'responsable-departement':
        return <Badge variant="warning">{t('roles.responsable-departement')}</Badge>;
      case 'commercial':
        return <Badge variant="success">{t('roles.commercial')}</Badge>;
      case 'caissier':
        return <Badge variant="neutral">{t('roles.caissier')}</Badge>;
      case 'comptable':
        return <Badge variant="neutral">{t('roles.comptable')}</Badge>;
      case 'formateur':
        return <Badge variant="brand">{t('roles.formateur')}</Badge>;
      case 'community-manager':
        return <Badge variant="brand">{t('roles.community-manager', { defaultValue: 'community-manager' })}</Badge>;
      default:
        return <Badge variant="neutral">{roleName ?? t('roles.none')}</Badge>;
    }
  }

  async function handleExport() {
    setIsExporting(true);
    try {
      await downloadExport('users');
    } catch (error) {
      showToast(extractErrorMessage(error, t('common.exportFailed')), 'error');
    } finally {
      setIsExporting(false);
    }
  }

  return (
    <div className="flex flex-col gap-6">
      <div className="flex flex-wrap items-center justify-between gap-4">
        <div>
          <h1 className="text-xl font-semibold text-gray-900 dark:text-white">{t('users.title')}</h1>
          <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
            {t('users.subtitle')}
          </p>
        </div>
        {canExportData(currentUser) && (
          <Button variant="outline" onClick={handleExport} isLoading={isExporting}>
            <Download className="h-4 w-4" />
            {t('users.export')}
          </Button>
        )}
      </div>

      <div className="flex flex-col gap-3 rounded-2xl border border-gray-100 bg-white p-4 dark:border-gray-800 dark:bg-gray-900 sm:flex-row sm:items-end">
        <div className="min-w-0 flex-1">
          <label className="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">
            {t('common.search')}
          </label>
          <div className="relative">
            <Search className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
            <input
              value={search}
              onChange={(e) => setSearch(e.target.value)}
              placeholder={t('users.searchPlaceholder')}
              className="w-full rounded-lg border border-gray-300 py-2.5 pl-10 pr-4 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/30 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100"
            />
          </div>
        </div>
        <div className="w-56">
          <Select
            label={t('users.role')}
            value={selectedRoleId}
            onChange={(e) => handleRoleChange(e.target.value)}
          >
            <option value="">{t('common.selectAll')}</option>
            {roles
              .filter((r) => r.name !== 'client')
              .map((r) => (
                <option key={r.id} value={r.id}>
                  {t(`roles.${r.name}`, { defaultValue: r.name })}
                </option>
              ))}
          </Select>
        </div>
        {currentUser?.role?.name !== 'responsable-departement' && (
          <div className="w-56">
            <Select
              label={t('users.agency')}
              value={selectedAgencyId}
              onChange={(e) => handleAgencyChange(e.target.value)}
            >
              <option value="">{t('common.selectAllAgencies')}</option>
              {createAgencyOptions.map((a) => (
                <option key={a.id} value={a.id}>
                  {a.name}
                </option>
              ))}
            </Select>
          </div>
        )}
        <div className="w-56">
          <Select
            label={t('users.department')}
            value={selectedDepartmentId}
            onChange={(e) => handleDepartmentChange(e.target.value)}
            disabled={!selectedAgencyId && currentUser?.role?.name !== 'responsable-departement'}
          >
            <option value="">{t('common.selectAllDepartments')}</option>
            {departments.map((d) => (
              <option key={d.id} value={d.id}>
                {d.name}
              </option>
            ))}
          </Select>
        </div>
        <div className="flex flex-wrap gap-3">
          {canCreateUsers && (
            <Button onClick={() => setCreateOpen(true)}>
              <UserPlus className="h-4 w-4" />
              {t('users.createUser')}
            </Button>
          )}
          {selectedAgencyId && !selectedDepartmentId && canManageUsers && (
            <Button onClick={() => openAssignModal('agency')}>
              <UserPlus className="h-4 w-4" />
              {t('users.assignUser')}
            </Button>
          )}
          {selectedDepartmentId && canManageUsers && (
            <Button onClick={() => openAssignModal('department')}>
              <UserPlus className="h-4 w-4" />
              {t('users.assignUser')}
            </Button>
          )}
        </div>
      </div>

      <div className="rounded-2xl border border-gray-100 bg-white dark:border-gray-800 dark:bg-gray-900">
        {isLoading ? (
          <SkeletonTable />
        ) : loadError ? (
          <p className="p-6 text-sm text-error-500">{loadError}</p>
        ) : users.length === 0 ? (
          <div className="flex flex-col items-center gap-3 p-6">
            <p className="text-sm text-gray-500 dark:text-gray-400">
              {t('users.empty')}
            </p>
          </div>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead className="border-b border-gray-100 text-xs uppercase text-gray-400 dark:border-gray-800">
                <tr>
                  <th className="px-5 py-3 font-medium">{t('users.colName')}</th>
                  <th className="px-5 py-3 font-medium">{t('users.colEmail')}</th>
                  <th className="px-5 py-3 font-medium">{t('users.colPhone')}</th>
                  <th className="px-5 py-3 font-medium">{t('users.colRole')}</th>
                  <th className="px-5 py-3 font-medium">{t('users.colAgency')}</th>
                  <th className="px-5 py-3 font-medium">{t('common.status')}</th>
                  <th className="px-5 py-3 font-medium text-right">{t('common.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
                {users.map((u) => (
                  <tr key={u.id} className="hover:bg-gray-50 dark:hover:bg-gray-800/50">
                    <td className="px-5 py-3 font-medium text-gray-800 dark:text-gray-100">
                      {canManageUsers ? (
                        <Link to={`/users/${u.id}`} className="hover:text-brand-600 hover:underline" title={t('userRecord.open')}>
                          {u.name}
                        </Link>
                      ) : (
                        u.name
                      )}
                    </td>
                    <td className="px-5 py-3 text-gray-600 dark:text-gray-300">{u.email}</td>
                    <td className="px-5 py-3 text-gray-600 dark:text-gray-300">
                      {u.phone ?? '—'}
                    </td>
                    <td className="px-5 py-3">{getRoleBadge(u.role?.name)}</td>
                    <td className="px-5 py-3 text-gray-600 dark:text-gray-300">
                      {u.assignments && u.assignments.length > 0
                        ? u.assignments.map((a) => a.name).join(', ')
                        : '—'}
                    </td>
                    <td className="px-5 py-3">
                      {u.is_active ? (
                        <Badge variant="success">{t('common.active')}</Badge>
                      ) : (
                        <Badge variant="error">{t('common.inactive')}</Badge>
                      )}
                    </td>
                    <td className="px-5 py-3">
                      {canManageUsers && (
                        <div className="flex justify-end gap-1.5">
                          <button
                            type="button"
                            onClick={() => setViewUser(u)}
                            className="rounded-lg p-1.5 text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-gray-800"
                            title={t('users.viewDetail')}
                          >
                            <Eye className="h-4 w-4" />
                          </button>
                          <button
                            type="button"
                            onClick={() => openEdit(u)}
                            className="rounded-lg p-1.5 text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-gray-800"
                            title={t('common.edit')}
                          >
                            <Pencil className="h-4 w-4" />
                          </button>
                          {canResetPasswordOf(u) && (
                            <button
                              type="button"
                              onClick={() => setResetPasswordTarget(u)}
                              className="rounded-lg p-1.5 text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-gray-800"
                              title={t('users.resetPassword')}
                            >
                              <KeyRound className="h-4 w-4" />
                            </button>
                          )}
                          <button
                            type="button"
                            onClick={() => setDeleteTarget(u)}
                            className="rounded-lg p-1.5 text-gray-400 hover:bg-gray-100 hover:text-error-600 dark:hover:bg-gray-800"
                            title={t('common.delete')}
                          >
                            <Trash2 className="h-4 w-4" />
                          </button>
                        </div>
                      )}
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}

        {meta && (
          <div className="border-t border-gray-100 p-4 dark:border-gray-800">
            <Pagination
              currentPage={meta.current_page}
              lastPage={meta.last_page}
              total={meta.total}
              perPage={meta.per_page}
              onPageChange={handlePageChange}
            />
          </div>
        )}
      </div>

      {/* Modal détail utilisateur */}
      <Modal
        isOpen={Boolean(viewUser)}
        onClose={() => setViewUser(null)}
        title={t('users.detailTitle')}
        maxWidth="max-w-md"
      >
        {viewUser && (
          <dl className="flex flex-col gap-3 text-sm">
            <div>
              <dt className="font-medium text-gray-500">{t('users.colName')}</dt>
              <dd className="text-gray-800 dark:text-gray-100">{viewUser.name}</dd>
            </div>
            <div>
              <dt className="font-medium text-gray-500">{t('users.colEmail')}</dt>
              <dd className="text-gray-800 dark:text-gray-100">{viewUser.email}</dd>
            </div>
            <div>
              <dt className="font-medium text-gray-500">{t('users.colPhone')}</dt>
              <dd className="text-gray-800 dark:text-gray-100">{viewUser.phone ?? '—'}</dd>
            </div>
            <div>
              <dt className="font-medium text-gray-500">{t('users.colRole')}</dt>
              <dd className="text-gray-800 dark:text-gray-100">{getRoleBadge(viewUser.role?.name)}</dd>
            </div>
            <div>
              <dt className="font-medium text-gray-500">{t('common.status')}</dt>
              <dd className="text-gray-800 dark:text-gray-100">
                {viewUser.is_active ? t('common.active') : t('common.inactive')}
              </dd>
            </div>
          </dl>
        )}
      </Modal>

      {/* Modal modification utilisateur */}
      <Modal
        isOpen={Boolean(editUser)}
        onClose={() => setEditUser(null)}
        title={t('users.editTitle')}
        maxWidth="max-w-lg"
      >
        <form onSubmit={(e) => { e.preventDefault(); handleEditSubmitConfirm(); }} className="flex flex-col gap-4">
          {Object.keys(editErrors).length > 0 && (
            <Alert variant="error">
              {Object.values(editErrors).join(' ')}
            </Alert>
          )}
          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Input
              label={t('users.username')}
              value={editForm.username}
              onChange={(e) => setEditForm((p) => ({ ...p, username: e.target.value }))}
              error={editErrors.username}
            />
            <Input
              label={t('users.firstName')}
              value={editForm.first_name}
              onChange={(e) => setEditForm((p) => ({ ...p, first_name: e.target.value }))}
            />
            <Input
              label={t('users.lastName')}
              value={editForm.last_name}
              onChange={(e) => setEditForm((p) => ({ ...p, last_name: e.target.value }))}
            />
          </div>
          <Input
            label={t('users.email')}
            type="email"
            required
            value={editForm.email}
            onChange={(e) => setEditForm((p) => ({ ...p, email: e.target.value }))}
            error={editErrors.email}
          />
          <Input
            label={t('users.phone')}
            value={editForm.phone}
            onChange={(e) => setEditForm((p) => ({ ...p, phone: e.target.value }))}
          />
          <Select
            label={t('users.role')}
            value={editForm.role_id}
            required
            onChange={(e) => setEditForm((p) => ({ ...p, role_id: e.target.value }))}
            error={editErrors.role_id}
          >
            <option value="">{t('users.selectRole')}</option>
            {assignableRoles.map((r) => (
              <option key={r.id} value={r.id}>
                {t(`roles.${r.name}`, { defaultValue: r.name })}
              </option>
            ))}
            {editUser?.role &&
              !assignableRoles.some((r) => r.id === editUser.role?.id) && (
                <option value={editUser.role.id}>{editUser.role.name}</option>
              )}
          </Select>
          {isDirectorRoleId(editForm.role_id) && (
            <Select
              label={t('users.directorCountry')}
              value={editForm.country_id ?? ''}
              required
              onChange={(e) => setEditForm((p) => ({ ...p, country_id: e.target.value }))}
              error={editErrors.country_id}
            >
              <option value="">{t('users.selectCountry')}</option>
              {scopeCountries.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </Select>
          )}
          <Select
            label={t('users.optionalAgency')}
            value={editForm.agency_id}
            onChange={(e) => setEditForm((p) => ({ ...p, agency_id: e.target.value, department_id: '' }))}
            error={editErrors.agency_id}
          >
            <option value="">{t('users.noAgencyOption')}</option>
            {createAgencyOptions.map((a) => (
              <option key={a.id} value={a.id}>
                {a.name}
              </option>
            ))}
            {/* Agence actuelle hors du pays affiché : on la garde visible
                plutôt que d'afficher « Aucune agence » à tort. */}
            {editForm.agency_id && !createAgencyOptions.some((a) => a.id === editForm.agency_id) && (
              <option value={editForm.agency_id}>
                {agencies.find((a) => a.id === editForm.agency_id)?.name ??
                  editUser?.assignments?.find((a) => a.id === editForm.agency_id)?.name ??
                  editForm.agency_id}
              </option>
            )}
          </Select>
          <Select
            label={t('users.optionalDepartment')}
            value={editForm.department_id}
            onChange={(e) => setEditForm((p) => ({ ...p, department_id: e.target.value }))}
            disabled={!editForm.agency_id}
            error={editErrors.department_id}
          >
            <option value="">
              {editForm.agency_id ? t('users.noDepartmentOption') : t('users.selectAgencyFirst')}
            </option>
            {editDepartmentOptions.map((d) => (
              <option key={d.id} value={d.id}>
                {d.name}
              </option>
            ))}
          </Select>
          <div className="flex justify-end gap-3">
            <Button type="button" variant="outline" onClick={() => setEditUser(null)} className="flex-1">
              {t('common.cancel')}
            </Button>
            <Button type="submit" isLoading={editSubmitting} className="flex-1">
              {t('common.save')}
            </Button>
          </div>
        </form>
      </Modal>

      {/* Modal assignation */}
      <Modal
        isOpen={assignModalOpen}
        onClose={() => setAssignModalOpen(false)}
        title={
          assignTargetType === 'agency'
            ? t('users.assignTitle', { name: agencies.find((a) => a.id === selectedAgencyId)?.name ?? '' })
            : t('users.assignTitle', { name: departments.find((d) => d.id === selectedDepartmentId)?.name ?? '' })
        }
        maxWidth="max-w-lg"
      >
        <div className="flex flex-col gap-4">
          {assignError && <Alert variant="error">{assignError}</Alert>}

          {assignLoading ? (
            <SkeletonTable rows={3} />
          ) : (
            <>
              <p className="text-sm text-gray-500 dark:text-gray-400">
                {t('users.assignedCount', { count: assignedUsers.length })}
              </p>

              <div>
                <p className="mb-2 text-xs font-medium uppercase text-gray-400">
                  {t('users.add')}
                </p>
                <Autocomplete
                  key={assignResetKey}
                  placeholder={availableUsers.length === 0 ? t('users.noAvailableUsers') : t('users.searchByNameEmail')}
                  value=""
                  onChange={setAssignSelectedUserId}
                  fetchOptions={async (query) => {
                    const q = query.toLowerCase();
                    return availableUsers
                      .filter(
                        (u) =>
                          u.name?.toLowerCase().includes(q) ||
                          u.email.toLowerCase().includes(q)
                      )
                      .slice(0, 20)
                      .map((u) => ({
                        id: u.id,
                        label: u.name ?? u.email,
                        subtitle: u.role?.name ? `${u.email} — ${u.role.name}` : u.email,
                      }));
                  }}
                  disabled={availableUsers.length === 0}
                />
                <Button
                  className="mt-3 w-full"
                  onClick={handleAssignUser}
                  disabled={!assignSelectedUserId || assignSubmitting || availableUsers.length === 0}
                >
                  <UserPlus className="h-4 w-4" />
                  {assignSubmitting ? t('common.loading') : t('users.add')}
                </Button>
              </div>
            </>
          )}

          <div className="flex justify-end">
            <Button variant="outline" onClick={() => setAssignModalOpen(false)}>
              {t('common.close')}
            </Button>
          </div>
        </div>
      </Modal>

      {/* Confirmation suppression */}
      <ConfirmDialog
        isOpen={Boolean(deleteTarget)}
        title={t('users.deleteUserTitle')}
        message={
          deleteTarget
            ? t('users.deleteUserMessage', { name: deleteTarget.name })
            : ''
        }
        confirmLabel={t('users.yesDelete')}
        variant="danger"
        isLoading={deleteSubmitting}
        onConfirm={handleDeleteUser}
        onCancel={() => setDeleteTarget(null)}
      />

      {/* Confirmation réinitialisation du mot de passe */}
      <ConfirmDialog
        isOpen={Boolean(resetPasswordTarget)}
        title={t('users.resetPasswordTitle')}
        message={
          resetPasswordTarget
            ? t('users.resetPasswordMessage', { name: resetPasswordTarget.name })
            : ''
        }
        confirmLabel={t('users.resetPasswordConfirm')}
        variant="danger"
        isLoading={resetPasswordSubmitting}
        onConfirm={handleResetPassword}
        onCancel={() => setResetPasswordTarget(null)}
      />

      {/* Modal création utilisateur */}
      <Modal
        isOpen={createOpen}
        onClose={() => setCreateOpen(false)}
        title={t('users.createTitle')}
        maxWidth="max-w-lg"
      >
        <form
          onSubmit={(e) => { e.preventDefault(); handleCreateUser(); }}
          className="flex flex-col gap-4"
        >
          {Object.keys(createErrors).length > 0 && (
            <Alert variant="error">{Object.values(createErrors).join(' ')}</Alert>
          )}

          <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
            <Input
              label={t('users.firstName')}
              name="first_name"
              value={createForm.first_name ?? ''}
              onChange={(e) => setCreateForm((p) => ({ ...p, first_name: e.target.value }))}
              error={createErrors.first_name}
            />
            <Input
              label={t('users.lastName')}
              name="last_name"
              value={createForm.last_name ?? ''}
              onChange={(e) => setCreateForm((p) => ({ ...p, last_name: e.target.value }))}
              error={createErrors.last_name}
            />
          </div>

          <Input
            label={t('users.username')}
            name="username"
            required
            value={createForm.username}
            onChange={(e) => setCreateForm((p) => ({ ...p, username: e.target.value }))}
            error={createErrors.username}
          />

          <Input
            label={t('users.email')}
            type="email"
            name="email"
            required
            value={createForm.email}
            onChange={(e) => setCreateForm((p) => ({ ...p, email: e.target.value }))}
            error={createErrors.email}
          />

          <Input
            label={t('users.phone')}
            name="phone"
            value={createForm.phone ?? ''}
            onChange={(e) => setCreateForm((p) => ({ ...p, phone: e.target.value }))}
            error={createErrors.phone}
          />

          <Select
            label={t('users.role')}
            value={createForm.role_id ?? ''}
            required
            onChange={(e) => setCreateForm((p) => ({ ...p, role_id: e.target.value }))}
            error={createErrors.role_id}
          >
            <option value="">{t('users.selectRole')}</option>
            {assignableRoles.map((r) => (
              <option key={r.id} value={r.id}>
                {t(`roles.${r.name}`, { defaultValue: r.name })}
              </option>
            ))}
          </Select>

          {isDirectorRoleId(createForm.role_id) && (
            <Select
              label={t('users.directorCountry')}
              value={createForm.country_id ?? ''}
              required
              onChange={(e) => setCreateForm((p) => ({ ...p, country_id: e.target.value }))}
              error={createErrors.country_id}
            >
              <option value="">{t('users.selectCountry')}</option>
              {scopeCountries.map((c) => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </Select>
          )}

          <Select
            label={createAgencyRequired ? t('users.agency') : t('users.optionalAgency')}
            value={createForm.agency_id ?? ''}
            required={createAgencyRequired}
            onChange={(e) =>
              setCreateForm((p) => ({ ...p, agency_id: e.target.value, department_id: '' }))
            }
            error={createErrors.agency_id}
          >
            <option value="">{t('users.noAgencyOption')}</option>
            {createAgencyOptions.map((a) => (
              <option key={a.id} value={a.id}>
                {a.name}
              </option>
            ))}
          </Select>

          <Select
            label={createDepartmentRequired ? t('users.department') : t('users.optionalDepartment')}
            value={createForm.department_id ?? ''}
            required={createDepartmentRequired}
            onChange={(e) => setCreateForm((p) => ({ ...p, department_id: e.target.value }))}
            disabled={!createForm.agency_id}
            error={createErrors.department_id}
          >
            <option value="">
              {createForm.agency_id ? t('users.noDepartmentOption') : t('users.selectAgencyFirst')}
            </option>
            {createDepartmentOptions.map((d) => (
              <option key={d.id} value={d.id}>
                {d.name}
              </option>
            ))}
          </Select>

          <div className="flex justify-end gap-3">
            <Button type="button" variant="outline" onClick={() => setCreateOpen(false)} className="flex-1">
              {t('common.cancel')}
            </Button>
            <Button type="submit" isLoading={createSubmitting} className="flex-1">
              {t('common.create')}
            </Button>
          </div>
        </form>
      </Modal>
    </div>
  );
}
