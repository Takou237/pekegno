import { useEffect, useState, useCallback, Suspense, type FormEvent } from 'react';
import { Save, Plus, Pencil, Trash2 } from 'lucide-react';
import { lazyWithRetry } from '@/utils/lazyWithRetry';
import { useTranslation } from 'react-i18next';
import { useParams } from 'react-router-dom';
import { settingsApi } from '@/api/settings.api';
import { accountingApi } from '@/api/accounting.api';
import { categoriesApi } from '@/api/categories.api';
import { extractErrorMessage, extractFieldErrors } from '@/api/errors';
import { useToast } from '@/hooks/useToast';
import { Alert } from '@/components/ui/Alert';
import { useOrgContext } from '@/context/OrgContext';
import { Button } from '@/components/ui/Button';
import { Input } from '@/components/ui/Input';
import { Select } from '@/components/ui/Select';
import { Modal } from '@/components/ui/Modal';
import { ConfirmDialog } from '@/components/ui/ConfirmDialog';
import { Checkbox } from '@/components/ui/Checkbox';
import { Badge } from '@/components/ui/Badge';
import { SkeletonDetail, SkeletonTable } from '@/components/ui/Skeleton';
import type { CommissionType } from '@/types/settings';
import type { AccountingCategory, AccountingType } from '@/types/accounting';
import type { Category } from '@/types/category';
import { GroupIdentitySettings } from '@/components/settings/GroupIdentitySettings';

const UserListPage = lazyWithRetry(() => import('@/pages/users/UserListPage'));
const RolesPrivilegesPage = lazyWithRetry(() => import('@/pages/RolesPrivilegesPage'));
const CommissionSettingsTab = lazyWithRetry(() =>
  import('@/components/commissions/CommissionSettingsTab').then((m) => ({ default: m.CommissionSettingsTab })),
);

type Tab = 'general' | 'identity' | 'commissions' | 'accounting-cats' | 'service-cats' | 'users' | 'privileges';

interface SettingsForm {
  sales_points_per_sale: string;
  prospect_points_per_add: string;
  prospect_points_per_conversion: string;
  inactivity_period_days: string;
  inactivity_penalty_points: string;
  default_commission_type: CommissionType;
  default_commission_value: string;
  invoice_prefix: string;
  group_currency: string;
  session_lifetime_hours: string;
  cash_auto_closing_enabled: boolean;
  cash_closing_time: string;
  cash_reopening_time: string;
}

const EMPTY_FORM: SettingsForm = {
  sales_points_per_sale: '',
  prospect_points_per_add: '',
  prospect_points_per_conversion: '',
  inactivity_period_days: '',
  inactivity_penalty_points: '',
  default_commission_type: 'percent',
  default_commission_value: '20',
  invoice_prefix: '',
  group_currency: 'XAF',
  session_lifetime_hours: '24',
  cash_auto_closing_enabled: true,
  cash_closing_time: '22:00',
  cash_reopening_time: '07:00',
};

export default function SettingsPage() {
  const { t } = useTranslation();
  // Ouvert depuis l'espace d'un pays (/countries/:countryId/settings).
  const { countryId } = useParams<{ countryId?: string }>();
  const [activeTab, setActiveTab] = useState<Tab>('general');

  const isWideTab = activeTab === 'users' || activeTab === 'privileges' || activeTab === 'commissions';

  return (
    <div className={`mx-auto flex w-full flex-col gap-6 ${isWideTab ? '' : 'max-w-4xl'}`}>
      <div>
        <h1 className="text-xl font-semibold text-gray-900 dark:text-white">{t('settingsPage.title')}</h1>
        <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">{t('settingsPage.subtitle')}</p>
      </div>

      <div className="flex gap-1 overflow-x-auto rounded-xl border border-gray-200 bg-gray-50 p-1 dark:border-gray-700 dark:bg-gray-800">
        {([
          ['general', t('settingsPage.tabGeneral')],
          ['identity', t('groupIdentity.tab')],
          ['commissions', t('settingsPage.tabCommissions')],
          ['accounting-cats', t('settingsPage.tabAccountingCategories')],
          ['service-cats', t('settingsPage.tabServiceCategories')],
          ['users', t('settingsPage.tabUsers')],
          ['privileges', t('settingsPage.tabPrivileges')],
        ] as const).map(([key, label]) => (
          <button
            key={key}
            onClick={() => setActiveTab(key)}
            className={`flex-1 whitespace-nowrap rounded-lg px-4 py-2 text-sm font-medium transition-colors ${
              activeTab === key
                ? 'bg-white text-brand-700 shadow-sm dark:bg-gray-900 dark:text-brand-300'
                : 'text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200'
            }`}
          >
            {label}
          </button>
        ))}
      </div>

      {activeTab === 'general' && <GeneralSettingsTab />}
      {/* Espace d'un pays : l'identité de CE pays ; sinon celle du groupe (08/12). */}
      {activeTab === 'identity' && <GroupIdentitySettings countryId={countryId} />}
      {activeTab === 'commissions' && (
        <Suspense fallback={<SkeletonTable rows={5} />}>
          <CommissionSettingsTab />
        </Suspense>
      )}
      {activeTab === 'accounting-cats' && <AccountingCategoriesTab />}
      {activeTab === 'service-cats' && <ServiceCategoriesTab />}
      {activeTab === 'users' && (
        <Suspense fallback={<SkeletonTable rows={5} />}>
          <UserListPage />
        </Suspense>
      )}
      {activeTab === 'privileges' && (
        <Suspense fallback={<SkeletonTable rows={5} />}>
          <RolesPrivilegesPage />
        </Suspense>
      )}
    </div>
  );
}

function GeneralSettingsTab() {
  const { refresh: refreshOrg } = useOrgContext();
  const { t } = useTranslation();
  const { showToast } = useToast();
  const [form, setForm] = useState<SettingsForm>(EMPTY_FORM);
  const [isLoading, setIsLoading] = useState(true);
  const [isSaving, setIsSaving] = useState(false);
  const [formErrors, setFormErrors] = useState<Record<string, string>>({});
  const [loadError, setLoadError] = useState<string | null>(null);

  useEffect(() => {
    settingsApi
      .list()
      .then((settings) => {
        const map = new Map(settings.map((s) => [s.key, s.value]));
        // Avant la migration 20 % la base contient encore l'ancien défaut
        // (none / 0) : on l'affiche comme le nouveau défaut (percent / 20).
        // La migration met ensuite la base à jour au `php artisan migrate`.
        const rawType = map.get('default_commission_type') as CommissionType | undefined;
        const rawValue = map.get('default_commission_value');
        const isLegacyDefault =
          (rawType === undefined || rawType === 'none') &&
          (rawValue === undefined || Number(rawValue) === 0);
        // Le réglage est stocké en minutes ; l'écran le présente en heures. Une
        // valeur par rôle (tableau) n'est pas éditable ici : on affiche le défaut.
        const rawLifetime = map.get('session_lifetime_minutes');
        const lifetimeMinutes = typeof rawLifetime === 'number' ? rawLifetime : 1440;
        setForm({
          sales_points_per_sale: String(map.get('sales_points_per_sale') ?? 3),
          prospect_points_per_add: String(map.get('prospect_points_per_add') ?? 2),
          prospect_points_per_conversion: String(map.get('prospect_points_per_conversion') ?? 5),
          inactivity_period_days: String(map.get('inactivity_period_days') ?? 14),
          inactivity_penalty_points: String(map.get('inactivity_penalty_points') ?? 5),
          default_commission_type: isLegacyDefault ? 'percent' : (rawType ?? 'percent'),
          default_commission_value: String(isLegacyDefault ? 20 : (rawValue ?? 20)),
          invoice_prefix: String(map.get('invoice_prefix') ?? 'PK'),
          group_currency: String(map.get('group_currency') ?? 'XAF'),
          session_lifetime_hours: String(Math.round((lifetimeMinutes / 60) * 100) / 100),
          cash_auto_closing_enabled: map.get('cash_auto_closing_enabled') !== false,
          cash_closing_time: String(map.get('cash_closing_time') ?? '22:00'),
          cash_reopening_time: String(map.get('cash_reopening_time') ?? '07:00'),
        });
      })
      .catch((error) => setLoadError(extractErrorMessage(error, t('settingsPage.loadFailed'))))
      .finally(() => setIsLoading(false));
  }, [t]);

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    setIsSaving(true);
    setFormErrors({});
    try {
      await settingsApi.update({
        sales_points_per_sale: Number(form.sales_points_per_sale),
        prospect_points_per_add: Number(form.prospect_points_per_add),
        prospect_points_per_conversion: Number(form.prospect_points_per_conversion),
        inactivity_period_days: Number(form.inactivity_period_days),
        inactivity_penalty_points: Number(form.inactivity_penalty_points),
        invoice_prefix: form.invoice_prefix.trim() || 'PK',
        group_currency: form.group_currency.trim().toUpperCase() || 'XAF',
        session_lifetime_minutes: Math.round(Number(form.session_lifetime_hours) * 60),
        cash_auto_closing_enabled: form.cash_auto_closing_enabled,
        cash_closing_time: form.cash_closing_time,
        cash_reopening_time: form.cash_reopening_time,
      });
      void refreshOrg();
      showToast(t('settingsPage.saved'), 'success');
    } catch (error) {
      setFormErrors(extractFieldErrors(error));
      const msg = extractErrorMessage(error, t('settingsPage.saveFailed'));
      if (msg) showToast(msg, 'error');
    } finally {
      setIsSaving(false);
    }
  }

  if (isLoading) return <SkeletonDetail />;

  return (
    <>
      {loadError && <Alert variant="error">{loadError}</Alert>}
      {Object.keys(formErrors).length > 0 && (
        <Alert variant="error">{Object.values(formErrors).join(' ')}</Alert>
      )}
      <form onSubmit={handleSubmit} className="flex flex-col gap-6">
        <div className="rounded-2xl border border-gray-100 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
          <h2 className="mb-4 text-sm font-semibold text-gray-500 uppercase tracking-wide">{t('settingsPage.sales')}</h2>
          <Input label={t('settingsPage.salesPointsPerSale')} hint={t('settingsPage.salesPointsPerSaleHint')} type="number" min="0" max="1000" required value={form.sales_points_per_sale} onChange={(e) => setForm((p) => ({ ...p, sales_points_per_sale: e.target.value }))} />
        </div>
        <div className="rounded-2xl border border-gray-100 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
          <h2 className="mb-4 text-sm font-semibold text-gray-500 uppercase tracking-wide">{t('settingsPage.prospects')}</h2>
          <div className="grid gap-4 sm:grid-cols-2">
            <Input label={t('settingsPage.prospectPointsPerAdd')} hint={t('settingsPage.prospectPointsPerAddHint')} type="number" min="0" max="1000" required value={form.prospect_points_per_add} onChange={(e) => setForm((p) => ({ ...p, prospect_points_per_add: e.target.value }))} />
            <Input label={t('settingsPage.prospectPointsPerConversion')} hint={t('settingsPage.prospectPointsPerConversionHint')} type="number" min="0" max="1000" required value={form.prospect_points_per_conversion} onChange={(e) => setForm((p) => ({ ...p, prospect_points_per_conversion: e.target.value }))} />
          </div>
        </div>
        <div className="rounded-2xl border border-gray-100 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
          <h2 className="mb-4 text-sm font-semibold text-gray-500 uppercase tracking-wide">{t('settingsPage.inactivity')}</h2>
          <div className="grid gap-4 sm:grid-cols-2">
            <Input label={t('settingsPage.inactivityPeriodDays')} hint={t('settingsPage.inactivityPeriodDaysHint')} type="number" min="1" max="365" required value={form.inactivity_period_days} onChange={(e) => setForm((p) => ({ ...p, inactivity_period_days: e.target.value }))} />
            <Input label={t('settingsPage.inactivityPenaltyPoints')} hint={t('settingsPage.inactivityPenaltyPointsHint')} type="number" min="0" max="1000" required value={form.inactivity_penalty_points} onChange={(e) => setForm((p) => ({ ...p, inactivity_penalty_points: e.target.value }))} />
          </div>
        </div>
        <div className="rounded-2xl border border-gray-100 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
          <h2 className="mb-4 text-sm font-semibold text-gray-500 uppercase tracking-wide">{t('settingsPage.invoicePrefix')}</h2>
          <Input label={t('settingsPage.invoicePrefix')} hint={t('settingsPage.invoicePrefixHint')} maxLength={5} required value={form.invoice_prefix} onChange={(e) => setForm((p) => ({ ...p, invoice_prefix: e.target.value.toUpperCase() }))} />
        </div>
        <div className="rounded-2xl border border-gray-100 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
          <h2 className="mb-4 text-sm font-semibold text-gray-500 uppercase tracking-wide">{t('settingsPage.groupCurrency')}</h2>
          <Input label={t('settingsPage.groupCurrency')} hint={t('settingsPage.groupCurrencyHint')} minLength={3} maxLength={10} required value={form.group_currency} onChange={(e) => setForm((p) => ({ ...p, group_currency: e.target.value.toUpperCase() }))} />
        </div>
        <div className="rounded-2xl border border-gray-100 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
          <h2 className="mb-4 text-sm font-semibold text-gray-500 uppercase tracking-wide">{t('settingsPage.security')}</h2>
          <Input label={t('settingsPage.sessionLifetimeHours')} hint={t('settingsPage.sessionLifetimeHoursHint')} type="number" min="0.5" max="168" step="0.5" required value={form.session_lifetime_hours} onChange={(e) => setForm((p) => ({ ...p, session_lifetime_hours: e.target.value }))} />
        </div>
        <div className="rounded-2xl border border-gray-100 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
          <h2 className="mb-4 text-sm font-semibold text-gray-500 uppercase tracking-wide">{t('settingsPage.cashAutomation')}</h2>
          <div className="flex flex-col gap-4">
            <Checkbox
              label={t('settingsPage.cashAutoClosingEnabled')}
              checked={form.cash_auto_closing_enabled}
              onChange={(e) => setForm((p) => ({ ...p, cash_auto_closing_enabled: e.target.checked }))}
            />
            <div className="grid gap-4 sm:grid-cols-2">
              <Input label={t('settingsPage.cashClosingTime')} hint={t('settingsPage.cashClosingTimeHint')} type="time" required value={form.cash_closing_time} onChange={(e) => setForm((p) => ({ ...p, cash_closing_time: e.target.value }))} />
              <Input label={t('settingsPage.cashReopeningTime')} hint={t('settingsPage.cashReopeningTimeHint')} type="time" required value={form.cash_reopening_time} onChange={(e) => setForm((p) => ({ ...p, cash_reopening_time: e.target.value }))} />
            </div>
          </div>
        </div>
        <div className="flex justify-end">
          <Button type="submit" isLoading={isSaving}><Save className="h-4 w-4" />{t('settingsPage.save')}</Button>
        </div>
      </form>
    </>
  );
}

function AccountingCategoriesTab() {
  const { t } = useTranslation();
  const { showToast } = useToast();
  const [categories, setCategories] = useState<AccountingCategory[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [modalOpen, setModalOpen] = useState(false);
  const [editTarget, setEditTarget] = useState<AccountingCategory | null>(null);
  const [deleteTarget, setDeleteTarget] = useState<AccountingCategory | null>(null);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [formErrors, setFormErrors] = useState<Record<string, string>>({});

  const [name, setName] = useState('');
  const [type, setType] = useState<AccountingType>('income');

  const fetchCategories = useCallback(async () => {
    setIsLoading(true);
    try {
      const data = await accountingApi.categories();
      setCategories(data);
    } catch (error) {
      showToast(extractErrorMessage(error, t('settingsPage.loadFailed')), 'error');
    } finally {
      setIsLoading(false);
    }
  }, [t, showToast]);

  useEffect(() => { fetchCategories(); }, [fetchCategories]);

  function openCreate() {
    setEditTarget(null);
    setName('');
    setType('income');
    setFormErrors({});
    setModalOpen(true);
  }

  function openEdit(c: AccountingCategory) {
    setEditTarget(c);
    setName(c.name);
    setType(c.type);
    setFormErrors({});
    setModalOpen(true);
  }

  async function handleSubmit(e: FormEvent) {
    e.preventDefault();
    setIsSubmitting(true);
    setFormErrors({});
    try {
      if (editTarget) {
        await accountingApi.updateCategory(editTarget.id, { name: name.trim(), type });
        showToast(t('settingsPage.categoryUpdated'), 'success');
      } else {
        await accountingApi.createCategory({ name: name.trim(), type });
        showToast(t('settingsPage.categoryCreated'), 'success');
      }
      setModalOpen(false);
      fetchCategories();
    } catch (error) {
      setFormErrors(extractFieldErrors(error));
      const msg = extractErrorMessage(error, '');
      if (msg) showToast(msg, 'error');
    } finally {
      setIsSubmitting(false);
    }
  }

  async function handleDelete() {
    if (!deleteTarget) return;
    setIsSubmitting(true);
    try {
      await accountingApi.removeCategory(deleteTarget.id);
      showToast(t('settingsPage.categoryDeleted'), 'success');
      setDeleteTarget(null);
      fetchCategories();
    } catch (error) {
      showToast(extractErrorMessage(error, ''), 'error');
    } finally {
      setIsSubmitting(false);
    }
  }

  if (isLoading) return <SkeletonDetail />;

  return (
    <>
      <div className="flex justify-end">
        <Button onClick={openCreate}><Plus className="h-4 w-4" />{t('settingsPage.newCategory')}</Button>
      </div>

      <div className="rounded-2xl border border-gray-100 bg-white dark:border-gray-800 dark:bg-gray-900">
        <div className="overflow-x-auto">
          <table className="w-full text-left text-sm">
            <thead className="border-b border-gray-100 text-xs uppercase text-gray-400 dark:border-gray-800">
              <tr>
                <th className="px-5 py-3 font-medium">{t('settingsPage.colName')}</th>
                <th className="px-5 py-3 font-medium">{t('settingsPage.colType')}</th>
                <th className="px-5 py-3 text-right font-medium">{t('common.actions')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
              {categories.map((c) => (
                <tr key={c.id} className="hover:bg-gray-50 dark:hover:bg-gray-800/50">
                  <td className="px-5 py-3 font-medium text-gray-800 dark:text-gray-100">{c.name}</td>
                  <td className="px-5 py-3">
                    <Badge variant={c.type === 'income' ? 'success' : 'error'}>
                      {c.type === 'income' ? t('accounting.typeIncome') : t('accounting.typeExpense')}
                    </Badge>
                  </td>
                  <td className="px-5 py-3 text-right">
                    <div className="flex items-center justify-end gap-2">
                      <button type="button" onClick={() => openEdit(c)} className="text-gray-400 hover:text-gray-600"><Pencil className="h-4 w-4" /></button>
                      <button type="button" onClick={() => setDeleteTarget(c)} className="text-gray-400 hover:text-error-600"><Trash2 className="h-4 w-4" /></button>
                    </div>
                  </td>
                </tr>
              ))}
              {categories.length === 0 && (
                <tr><td colSpan={3} className="px-5 py-8 text-center text-sm text-gray-400">{t('settingsPage.noCategories')}</td></tr>
              )}
            </tbody>
          </table>
        </div>
      </div>

      <Modal isOpen={modalOpen} onClose={() => setModalOpen(false)} title={editTarget ? t('settingsPage.editCategory') : t('settingsPage.newCategory')} maxWidth="max-w-md">
        <form onSubmit={handleSubmit} className="flex flex-col gap-4">
          {Object.keys(formErrors).length > 0 && <Alert variant="error">{Object.values(formErrors).join(' ')}</Alert>}
          <Input label={t('settingsPage.colName')} required value={name} onChange={(e) => setName(e.target.value)} error={formErrors.name} />
          <Select label={t('settingsPage.colType')} required value={type} onChange={(e) => setType(e.target.value as AccountingType)}>
            <option value="income">{t('accounting.typeIncome')}</option>
            <option value="expense">{t('accounting.typeExpense')}</option>
          </Select>
          <div className="flex justify-end gap-3">
            <Button type="button" variant="outline" onClick={() => setModalOpen(false)} className="flex-1">{t('common.cancel')}</Button>
            <Button type="submit" isLoading={isSubmitting} className="flex-1">{t('common.save')}</Button>
          </div>
        </form>
      </Modal>

      <ConfirmDialog
        isOpen={Boolean(deleteTarget)}
        title={t('settingsPage.deleteCategoryTitle')}
        message={t('settingsPage.deleteCategoryMessage', { name: deleteTarget?.name ?? '' })}
        confirmLabel={t('common.deletePermanently')}
        variant="danger"
        isLoading={isSubmitting}
        onConfirm={handleDelete}
        onCancel={() => setDeleteTarget(null)}
      />
    </>
  );
}

function ServiceCategoriesTab() {
  const { t } = useTranslation();
  const { showToast } = useToast();
  const [categories, setCategories] = useState<Category[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [modalOpen, setModalOpen] = useState(false);
  const [editTarget, setEditTarget] = useState<Category | null>(null);
  const [deleteTarget, setDeleteTarget] = useState<Category | null>(null);
  const [isSubmitting, setIsSubmitting] = useState(false);
  const [formErrors, setFormErrors] = useState<Record<string, string>>({});

  const [name, setName] = useState('');
  const [description, setDescription] = useState('');
  const [color, setColor] = useState('');

  const fetchCategories = useCallback(async () => {
    setIsLoading(true);
    try {
      const res = await categoriesApi.list({ per_page: 200 });
      setCategories(res.data);
    } catch (error) {
      showToast(extractErrorMessage(error, t('settingsPage.loadFailed')), 'error');
    } finally {
      setIsLoading(false);
    }
  }, [t, showToast]);

  useEffect(() => { fetchCategories(); }, [fetchCategories]);

  function openCreate() {
    setEditTarget(null);
    setName('');
    setDescription('');
    setColor('');
    setFormErrors({});
    setModalOpen(true);
  }

  function openEdit(c: Category) {
    setEditTarget(c);
    setName(c.name);
    setDescription(c.description ?? '');
    setColor(c.color ?? '');
    setFormErrors({});
    setModalOpen(true);
  }

  async function handleSubmit(e: FormEvent) {
    e.preventDefault();
    setIsSubmitting(true);
    setFormErrors({});
    try {
      const payload = { name: name.trim(), description: description.trim() || undefined, color: color.trim() || undefined };
      if (editTarget) {
        await categoriesApi.update(editTarget.id, payload);
        showToast(t('settingsPage.categoryUpdated'), 'success');
      } else {
        await categoriesApi.create(payload);
        showToast(t('settingsPage.categoryCreated'), 'success');
      }
      setModalOpen(false);
      fetchCategories();
    } catch (error) {
      setFormErrors(extractFieldErrors(error));
      const msg = extractErrorMessage(error, '');
      if (msg) showToast(msg, 'error');
    } finally {
      setIsSubmitting(false);
    }
  }

  async function handleDelete() {
    if (!deleteTarget) return;
    setIsSubmitting(true);
    try {
      await categoriesApi.remove(deleteTarget.id);
      showToast(t('settingsPage.categoryDeleted'), 'success');
      setDeleteTarget(null);
      fetchCategories();
    } catch (error) {
      showToast(extractErrorMessage(error, ''), 'error');
    } finally {
      setIsSubmitting(false);
    }
  }

  if (isLoading) return <SkeletonDetail />;

  return (
    <>
      <div className="flex justify-end">
        <Button onClick={openCreate}><Plus className="h-4 w-4" />{t('settingsPage.newCategory')}</Button>
      </div>

      <div className="rounded-2xl border border-gray-100 bg-white dark:border-gray-800 dark:bg-gray-900">
        <div className="overflow-x-auto">
          <table className="w-full text-left text-sm">
            <thead className="border-b border-gray-100 text-xs uppercase text-gray-400 dark:border-gray-800">
              <tr>
                <th className="px-5 py-3 font-medium">{t('settingsPage.colName')}</th>
                <th className="px-5 py-3 font-medium">{t('settingsPage.colDescription')}</th>
                <th className="px-5 py-3 font-medium">{t('settingsPage.colServices')}</th>
                <th className="px-5 py-3 text-right font-medium">{t('common.actions')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
              {categories.map((c) => (
                <tr key={c.id} className="hover:bg-gray-50 dark:hover:bg-gray-800/50">
                  <td className="px-5 py-3 font-medium text-gray-800 dark:text-gray-100">
                    <div className="flex items-center gap-2">
                      {c.color && <span className="inline-block h-3 w-3 rounded-full" style={{ backgroundColor: c.color }} />}
                      {c.name}
                    </div>
                  </td>
                  <td className="px-5 py-3 text-gray-500 dark:text-gray-400">{c.description ?? '—'}</td>
                  <td className="px-5 py-3 text-gray-600 dark:text-gray-300">{c.services_count ?? 0}</td>
                  <td className="px-5 py-3 text-right">
                    <div className="flex items-center justify-end gap-2">
                      <button type="button" onClick={() => openEdit(c)} className="text-gray-400 hover:text-gray-600"><Pencil className="h-4 w-4" /></button>
                      <button type="button" onClick={() => setDeleteTarget(c)} className="text-gray-400 hover:text-error-600"><Trash2 className="h-4 w-4" /></button>
                    </div>
                  </td>
                </tr>
              ))}
              {categories.length === 0 && (
                <tr><td colSpan={4} className="px-5 py-8 text-center text-sm text-gray-400">{t('settingsPage.noCategories')}</td></tr>
              )}
            </tbody>
          </table>
        </div>
      </div>

      <Modal isOpen={modalOpen} onClose={() => setModalOpen(false)} title={editTarget ? t('settingsPage.editCategory') : t('settingsPage.newCategory')} maxWidth="max-w-md">
        <form onSubmit={handleSubmit} className="flex flex-col gap-4">
          {Object.keys(formErrors).length > 0 && <Alert variant="error">{Object.values(formErrors).join(' ')}</Alert>}
          <Input label={t('settingsPage.colName')} required value={name} onChange={(e) => setName(e.target.value)} error={formErrors.name} />
          <Input label={t('settingsPage.colDescription')} value={description} onChange={(e) => setDescription(e.target.value)} />
          <Input label={t('settingsPage.colColor')} type="color" value={color || '#6366f1'} onChange={(e) => setColor(e.target.value)} />
          <div className="flex justify-end gap-3">
            <Button type="button" variant="outline" onClick={() => setModalOpen(false)} className="flex-1">{t('common.cancel')}</Button>
            <Button type="submit" isLoading={isSubmitting} className="flex-1">{t('common.save')}</Button>
          </div>
        </form>
      </Modal>

      <ConfirmDialog
        isOpen={Boolean(deleteTarget)}
        title={t('settingsPage.deleteCategoryTitle')}
        message={t('settingsPage.deleteCategoryMessage', { name: deleteTarget?.name ?? '' })}
        confirmLabel={t('common.deletePermanently')}
        variant="danger"
        isLoading={isSubmitting}
        onConfirm={handleDelete}
        onCancel={() => setDeleteTarget(null)}
      />
    </>
  );
}
