import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { RefreshCw, Plus, Send, CheckCircle, XCircle, Banknote, Lock, Undo2, Trash2, Eye, Camera, Paperclip, Pencil, Ban } from 'lucide-react';
import { incomesApi } from '@/api/incomes.api';
import { accountingApi } from '@/api/accounting.api';
import { scopeApi, type ScopeCountry } from '@/api/scope.api';
import { treasuryApi } from '@/api/treasury.api';
import { extractErrorMessage } from '@/api/errors';
import { useAuth } from '@/hooks/useAuth';
import { useToast } from '@/hooks/useToast';
import { formatCurrency } from '@/utils/number';
import { Spinner } from '@/components/ui/Spinner';
import { Button } from '@/components/ui/Button';
import { Select } from '@/components/ui/Select';
import { Input } from '@/components/ui/Input';
import { Modal } from '@/components/ui/Modal';
import { Alert } from '@/components/ui/Alert';
import { Pagination } from '@/components/ui/Pagination';
import type { Income, IncomeStatus } from '@/types/income';
import type { AccountingCategory } from '@/types/accounting';
import type { TreasuryAccount } from '@/types/treasury';
import type { PaginationMeta } from '@/types/agency';

/** Rôles qui saisissent les entrées de l'Administration d'un pays. */
const ADMINISTRATION_ROLES = ['super-admin', 'direction-generale', 'directeur', 'comptable'];

const STATUS_BADGES: Record<IncomeStatus, string> = {
  draft: 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-300',
  submitted: 'bg-blue-100 text-blue-700 dark:bg-blue-900/30 dark:text-blue-300',
  approved: 'bg-green-100 text-green-700 dark:bg-green-900/30 dark:text-green-300',
  rejected: 'bg-red-100 text-red-700 dark:bg-red-900/30 dark:text-red-300',
  received: 'bg-purple-100 text-purple-700 dark:bg-purple-900/30 dark:text-purple-300',
  closed: 'bg-gray-100 text-gray-500 dark:bg-gray-800 dark:text-gray-400',
};

const STATUS_KEYS: Record<IncomeStatus, string> = {
  draft: 'incomes.statusDraft',
  submitted: 'incomes.statusSubmitted',
  approved: 'incomes.statusApproved',
  rejected: 'incomes.statusRejected',
  received: 'incomes.statusReceived',
  closed: 'incomes.statusClosed',
};

interface IncomeListPageProps {
  /** Affichée dans un onglet de la Comptabilité (sans grand titre de page). */
  embedded?: boolean;
  /** Change de valeur pour ouvrir le formulaire d'entrée (depuis « Nouvelle transaction »). */
  createSignal?: number;
  /** Pré-remplissage venant du formulaire de transaction. */
  prefill?: { amount?: string; income_date?: string; note?: string; category_id?: string };
}

/**
 * Entrées d'argent hors facture : brouillon → soumise → validée → encaissée
 * dans une caisse (justificatif obligatoire). La caisse n'est créditée et
 * l'écriture comptable créée qu'à l'encaissement.
 */
export default function IncomeListPage({ embedded = false, createSignal, prefill }: IncomeListPageProps = {}) {
  const { t } = useTranslation();
  const { showToast } = useToast();
  const { user } = useAuth();

  const can = (action: string) =>
    ['super-admin', 'direction-generale'].includes(user?.role?.name ?? '') || Boolean(user?.permissions?.includes(`entrees.${action}`));
  const canAdministration = ADMINISTRATION_ROLES.includes(user?.role?.name ?? '');

  const [incomes, setIncomes] = useState<Income[]>([]);
  const [meta, setMeta] = useState<PaginationMeta | null>(null);
  const [loading, setLoading] = useState(true);
  const [filterStatus, setFilterStatus] = useState<IncomeStatus | ''>('');
  const [filterSearch, setFilterSearch] = useState('');
  const [page, setPage] = useState(1);

  const [createOpen, setCreateOpen] = useState(false);
  // Cible : « agency:<uuid> » ou « country:<uuid> » (Administration du pays).
  const [form, setForm] = useState({ target: '', category_id: '', amount: '', income_date: '', payer: '', note: '' });
  const [scopeCountries, setScopeCountries] = useState<ScopeCountry[]>([]);
  const [categories, setCategories] = useState<AccountingCategory[]>([]);
  const [formErrors, setFormErrors] = useState<Record<string, string>>({});
  const [submitting, setSubmitting] = useState(false);
  const [createFile, setCreateFile] = useState<File | null>(null);

  const [detail, setDetail] = useState<Income | null>(null);
  const [uploadingId, setUploadingId] = useState<string | null>(null);

  const [rejectTarget, setRejectTarget] = useState<string | null>(null);
  const [rejectReason, setRejectReason] = useState('');

  const [receiveTarget, setReceiveTarget] = useState<Income | null>(null);
  const [receiveAccounts, setReceiveAccounts] = useState<TreasuryAccount[]>([]);
  const [receiveAccount, setReceiveAccount] = useState('');
  const [receiving, setReceiving] = useState(false);

  const [editTarget, setEditTarget] = useState<Income | null>(null);
  const [editForm, setEditForm] = useState({ category_id: '', amount: '', income_date: '', payer: '', note: '' });
  const [editErrors, setEditErrors] = useState<Record<string, string>>({});
  const [editSubmitting, setEditSubmitting] = useState(false);
  const [cancelTarget, setCancelTarget] = useState<Income | null>(null);
  const [cancelSubmitting, setCancelSubmitting] = useState(false);

  const load = useCallback(() => {
    setLoading(true);
    incomesApi
      .list({ status: filterStatus || undefined, search: filterSearch || undefined, page, per_page: 15 })
      .then((res) => {
        setIncomes(res.data);
        setMeta({ current_page: res.current_page, last_page: res.last_page, total: res.total, per_page: res.per_page });
      })
      .catch(() => {})
      .finally(() => setLoading(false));
  }, [filterStatus, filterSearch, page]);

  useEffect(() => { load(); }, [load]);

  useEffect(() => {
    if (!createOpen && !editTarget) return;
    scopeApi
      .getContext()
      .then((ctx) => setScopeCountries(ctx.countries))
      .catch(() => setScopeCountries([]));
    accountingApi
      .categories({ silentForbidden: true })
      .then(setCategories)
      .catch(() => setCategories([]));
  }, [createOpen, editTarget]);

  const selectedAgencyId = form.target.startsWith('agency:') ? form.target.slice('agency:'.length) : null;
  const categoryOptions = categories.filter(
    (c) => c.type === 'income' && (c.agency_id === null || c.agency_id === selectedAgencyId),
  );
  const editCategoryOptions = categories.filter(
    (c) => c.type === 'income' && (c.agency_id === null || c.agency_id === editTarget?.agency_id),
  );
  const agencyOptions = scopeCountries.flatMap((country) => country.agencies.map((a) => ({ ...a, country: country.name })));

  function openCreate() {
    // Une seule agence (la caissière) : présélectionnée.
    const onlyAgency = agencyOptions.length === 1 && !canAdministration ? `agency:${agencyOptions[0].id}` : '';
    setForm({
      target: onlyAgency,
      category_id: prefill?.category_id ?? '',
      amount: prefill?.amount ?? '',
      income_date: prefill?.income_date ?? '',
      payer: '',
      note: prefill?.note ?? '',
    });
    setCreateFile(null);
    setFormErrors({});
    setCreateOpen(true);
  }

  useEffect(() => {
    if (createOpen && !form.target && agencyOptions.length === 1 && !canAdministration) {
      setForm((f) => ({ ...f, target: `agency:${agencyOptions[0].id}` }));
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [createOpen, scopeCountries]);

  // Ouverture demandée depuis « Nouvelle transaction » de type Entrée.
  useEffect(() => {
    if (createSignal) openCreate();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [createSignal]);

  async function attachJustification(income: Income, file: File | undefined) {
    if (!file) return;
    setUploadingId(income.id);
    try {
      const updated = await incomesApi.uploadJustification(income.id, file);
      setIncomes((prev) => prev.map((i) => (i.id === updated.id ? { ...i, ...updated } : i)));
      setReceiveTarget((current) => (current?.id === updated.id ? { ...current, ...updated } : current));
      showToast(t('incomes.justificationSaved'), 'success');
    } catch (error) {
      showToast(extractErrorMessage(error, t('common.error')), 'error');
    } finally {
      setUploadingId(null);
    }
  }

  async function handleCreate(e: FormEvent) {
    e.preventDefault();
    setSubmitting(true);
    setFormErrors({});
    try {
      const isAdministration = form.target.startsWith('country:');
      const created = await incomesApi.create({
        ...(isAdministration
          ? { country_id: form.target.slice('country:'.length) }
          : { agency_id: form.target.slice('agency:'.length) }),
        category_id: form.category_id,
        amount: Number(form.amount),
        income_date: form.income_date,
        payer: form.payer || undefined,
        note: form.note || undefined,
      });
      if (createFile) {
        await incomesApi.uploadJustification(created.id, createFile).catch(() => {
          showToast(t('incomes.justificationFailed'), 'error');
        });
      }
      showToast(t('incomes.created'), 'success');
      setCreateOpen(false);
      load();
    } catch (error) {
      setFormErrors(extractFieldErrors(error, t('common.error')));
    } finally {
      setSubmitting(false);
    }
  }

  async function handleAction(action: 'submit' | 'approve' | 'reject' | 'close' | 'reopen' | 'delete', id: string) {
    try {
      switch (action) {
        case 'submit':
          await incomesApi.submit(id);
          showToast(t('incomes.submitted'), 'success');
          break;
        case 'approve':
          await incomesApi.approve(id);
          showToast(t('incomes.approved'), 'success');
          break;
        case 'reject':
          await incomesApi.reject(id, rejectReason);
          showToast(t('incomes.rejected'), 'success');
          setRejectTarget(null);
          setRejectReason('');
          break;
        case 'close':
          await incomesApi.close(id);
          showToast(t('incomes.closed'), 'success');
          break;
        case 'reopen':
          await incomesApi.reopen(id);
          showToast(t('incomes.reopened'), 'success');
          break;
        case 'delete':
          await incomesApi.remove(id);
          showToast(t('incomes.deleted'), 'success');
          break;
      }
      load();
      setDetail(null);
    } catch (error) {
      showToast(extractErrorMessage(error, t('common.error')), 'error');
    }
  }

  /** Caisses visibles de l'agence de l'entrée, ou de l'Administration de son pays. */
  function openReceive(income: Income) {
    setReceiveTarget(income);
    setReceiveAccount('');
    setReceiveAccounts([]);
    treasuryApi
      .listAccounts(
        income.agency_id
          ? { agency_id: income.agency_id }
          : { administration: true, country_id: income.country_id ?? undefined },
      )
      .then((accounts) => {
        setReceiveAccounts(accounts);
        if (accounts.length === 1) setReceiveAccount(accounts[0].id);
      })
      .catch(() => setReceiveAccounts([]));
  }

  async function handleReceive() {
    if (!receiveTarget) return;
    setReceiving(true);
    try {
      await incomesApi.receive(receiveTarget.id, receiveAccount);
      showToast(t('incomes.received'), 'success');
      setReceiveTarget(null);
      load();
      setDetail(null);
    } catch (error) {
      showToast(extractErrorMessage(error, t('common.error')), 'error');
    } finally {
      setReceiving(false);
    }
  }

  function openEdit(income: Income) {
    setEditTarget(income);
    setEditForm({
      category_id: income.category_id,
      amount: String(income.amount),
      income_date: income.income_date.slice(0, 10),
      payer: income.payer ?? '',
      note: income.note ?? '',
    });
    setEditErrors({});
  }

  async function handleEdit(e: FormEvent) {
    e.preventDefault();
    if (!editTarget) return;
    setEditSubmitting(true);
    setEditErrors({});
    try {
      await incomesApi.update(editTarget.id, {
        category_id: editForm.category_id,
        amount: Number(editForm.amount),
        income_date: editForm.income_date,
        payer: editForm.payer || undefined,
        note: editForm.note || undefined,
      });
      showToast(t('incomes.updated'), 'success');
      setEditTarget(null);
      load();
      setDetail(null);
    } catch (error) {
      setEditErrors(extractFieldErrors(error, t('common.error')));
    } finally {
      setEditSubmitting(false);
    }
  }

  async function handleCancel() {
    if (!cancelTarget) return;
    setCancelSubmitting(true);
    try {
      await incomesApi.cancel(cancelTarget.id);
      showToast(t('incomes.cancelDone'), 'success');
      setCancelTarget(null);
      load();
      setDetail(null);
    } catch (error) {
      showToast(extractErrorMessage(error, t('common.error')), 'error');
    } finally {
      setCancelSubmitting(false);
    }
  }

  const statusBadge = (income: Income) =>
    income.is_cancelled ? (
      <span className="inline-flex rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-700 dark:bg-red-900/30 dark:text-red-300">
        {t('incomes.statusCancelled')}
      </span>
    ) : (
      <span className={`inline-flex rounded-full px-2 py-0.5 text-xs font-medium ${STATUS_BADGES[income.status]}`}>
        {t(STATUS_KEYS[income.status])}
      </span>
    );

  const targetLabel = (income: Income) =>
    income.agency?.name ?? (income.country ? t('incomes.administrationOption', { country: income.country.name }) : '—');

  const personName = (p?: { first_name: string; last_name: string } | null) => (p ? `${p.first_name} ${p.last_name}` : '—');

  return (
    <div className="flex flex-col gap-6">
      <div className="flex items-center justify-between">
        <div>
          {embedded ? (
            <p className="text-sm text-gray-500 dark:text-gray-400">{t('incomes.embeddedSubtitle')}</p>
          ) : (
            <>
              <h1 className="text-xl font-semibold text-gray-900 dark:text-white">{t('incomes.title')}</h1>
              <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">{t('incomes.embeddedSubtitle')}</p>
            </>
          )}
        </div>
        <div className="flex flex-wrap gap-3">
          <Button variant="outline" onClick={load}><RefreshCw className="h-4 w-4" /></Button>
          {can('creer') && (
            <Button onClick={openCreate}>
              <Plus className="h-4 w-4" />
              {t('incomes.newIncome')}
            </Button>
          )}
        </div>
      </div>

      <div className="rounded-2xl border border-gray-100 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
        <div className="mb-4 flex flex-wrap items-end gap-3">
          <Select
            label={t('incomes.filterByStatus')}
            value={filterStatus}
            onChange={(e) => { setFilterStatus(e.target.value as IncomeStatus | ''); setPage(1); }}
          >
            <option value="">{t('common.all')}</option>
            {(Object.keys(STATUS_KEYS) as IncomeStatus[]).map((s) => (
              <option key={s} value={s}>{t(STATUS_KEYS[s])}</option>
            ))}
          </Select>
          <Input
            label={t('common.search')}
            placeholder={t('incomes.searchPlaceholder')}
            value={filterSearch}
            onChange={(e) => { setFilterSearch(e.target.value); setPage(1); }}
          />
        </div>

        {loading ? (
          <div className="flex justify-center py-8"><Spinner /></div>
        ) : incomes.length === 0 ? (
          <p className="py-6 text-center text-sm text-gray-500 dark:text-gray-400">{t('incomes.noIncomes')}</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead className="border-b border-gray-100 text-xs uppercase text-gray-400 dark:border-gray-800">
                <tr>
                  <th className="py-2 pr-3 font-medium">{t('incomes.number')}</th>
                  <th className="py-2 pr-3 font-medium">{t('incomes.date')}</th>
                  <th className="py-2 pr-3 font-medium">{t('incomes.target')}</th>
                  <th className="py-2 pr-3 font-medium">{t('incomes.category')}</th>
                  <th className="py-2 pr-3 font-medium">{t('incomes.payer')}</th>
                  <th className="py-2 pr-3 font-medium">{t('common.status')}</th>
                  <th className="py-2 pr-3 font-medium">{t('incomes.justification')}</th>
                  <th className="py-2 text-right font-medium">{t('incomes.amount')}</th>
                  <th className="py-2 text-right font-medium">{t('common.actions')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
                {incomes.map((inc) => {
                  const active = !inc.is_cancelled;
                  return (
                    <tr key={inc.id}>
                      <td className="py-2 pr-3 font-medium text-gray-800 dark:text-gray-100">{inc.number}</td>
                      <td className="py-2 pr-3 text-gray-600 dark:text-gray-300">{new Date(inc.income_date).toLocaleDateString()}</td>
                      <td className="py-2 pr-3 text-gray-600 dark:text-gray-300">{targetLabel(inc)}</td>
                      <td className="py-2 pr-3 text-gray-600 dark:text-gray-300">{inc.category?.name ?? '—'}</td>
                      <td className="py-2 pr-3 text-gray-600 dark:text-gray-300">{inc.payer || '—'}</td>
                      <td className="py-2 pr-3">{statusBadge(inc)}</td>
                      <td className="py-2 pr-3">
                        <div className="flex items-center gap-2">
                          {inc.justification_url && (
                            <a href={inc.justification_url} target="_blank" rel="noreferrer" className="inline-flex items-center gap-1 text-xs font-medium text-brand-600 hover:underline dark:text-brand-300">
                              <Paperclip className="h-3.5 w-3.5" />
                              {t('incomes.viewJustification')}
                            </a>
                          )}
                          {active && ['creer', 'modifier', 'valider', 'encaisser'].some(can) && (
                            <label className={`inline-flex cursor-pointer items-center gap-1 rounded p-1 text-xs text-gray-500 hover:bg-gray-100 dark:hover:bg-gray-800 ${uploadingId === inc.id ? 'opacity-50' : ''}`} title={t('incomes.attachJustification')}>
                              {uploadingId === inc.id ? <Spinner /> : <Camera className="h-4 w-4" />}
                              {!inc.justification_url && <span>{t('incomes.attachJustification')}</span>}
                              <input
                                type="file"
                                accept="image/*,application/pdf"
                                className="hidden"
                                disabled={uploadingId === inc.id}
                                onChange={(e) => { attachJustification(inc, e.target.files?.[0]); e.target.value = ''; }}
                              />
                            </label>
                          )}
                        </div>
                      </td>
                      <td className="py-2 text-right font-medium text-success-600">{formatCurrency(inc.amount)}</td>
                      <td className="py-2 text-right">
                        <div className="flex items-center justify-end gap-1">
                          <button onClick={() => incomesApi.get(inc.id).then(setDetail).catch(() => setDetail(inc))} className="rounded p-1 text-gray-400 hover:bg-gray-100 hover:text-gray-600 dark:hover:bg-gray-800" title={t('common.view')}>
                            <Eye className="h-4 w-4" />
                          </button>
                          {active && can('modifier') && ['draft', 'submitted', 'rejected'].includes(inc.status) && (
                            <button onClick={() => openEdit(inc)} className="rounded p-1 text-gray-500 hover:bg-gray-100 hover:text-gray-700 dark:hover:bg-gray-800 dark:hover:text-gray-200" title={t('incomes.edit')}>
                              <Pencil className="h-4 w-4" />
                            </button>
                          )}
                          {active && can('supprimer') && (
                            <button onClick={() => setCancelTarget(inc)} className="rounded p-1 text-red-400 hover:bg-red-50 dark:hover:bg-red-900/20" title={t('incomes.cancelIncome')}>
                              <Ban className="h-4 w-4" />
                            </button>
                          )}
                          {active && inc.status === 'draft' && can('creer') && (
                            <button onClick={() => handleAction('submit', inc.id)} className="inline-flex items-center gap-1 rounded-lg border border-blue-200 px-2 py-1 text-xs font-medium text-blue-600 hover:bg-blue-50 dark:border-blue-500/30 dark:text-blue-300 dark:hover:bg-blue-900/20">
                              <Send className="h-3.5 w-3.5" /><span>{t('incomes.submit')}</span>
                            </button>
                          )}
                          {active && inc.status === 'submitted' && can('valider') && (
                            <>
                              <button onClick={() => handleAction('approve', inc.id)} className="inline-flex items-center gap-1 rounded-lg border border-green-200 px-2 py-1 text-xs font-medium text-green-700 hover:bg-green-50 dark:border-green-500/30 dark:text-green-300 dark:hover:bg-green-900/20">
                                <CheckCircle className="h-3.5 w-3.5" /><span>{t('incomes.approve')}</span>
                              </button>
                              <button onClick={() => { setRejectTarget(inc.id); setRejectReason(''); }} className="inline-flex items-center gap-1 rounded-lg border border-red-200 px-2 py-1 text-xs font-medium text-red-600 hover:bg-red-50 dark:border-red-500/30 dark:text-red-300 dark:hover:bg-red-900/20">
                                <XCircle className="h-3.5 w-3.5" /><span>{t('incomes.reject')}</span>
                              </button>
                            </>
                          )}
                          {active && inc.status === 'approved' && can('encaisser') && (
                            <button onClick={() => openReceive(inc)} className="inline-flex items-center gap-1 rounded-lg border border-purple-200 px-2 py-1 text-xs font-medium text-purple-700 hover:bg-purple-50 dark:border-purple-500/30 dark:text-purple-300 dark:hover:bg-purple-900/20">
                              <Banknote className="h-3.5 w-3.5" /><span>{t('incomes.receive')}</span>
                            </button>
                          )}
                          {active && inc.status === 'received' && can('modifier') && (
                            <button onClick={() => handleAction('close', inc.id)} className="inline-flex items-center gap-1 rounded-lg border border-gray-200 px-2 py-1 text-xs font-medium text-gray-600 hover:bg-gray-100 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-gray-800">
                              <Lock className="h-3.5 w-3.5" /><span>{t('incomes.close')}</span>
                            </button>
                          )}
                          {active && inc.status === 'rejected' && can('modifier') && (
                            <button onClick={() => handleAction('reopen', inc.id)} className="inline-flex items-center gap-1 rounded-lg border border-amber-200 px-2 py-1 text-xs font-medium text-amber-700 hover:bg-amber-50 dark:border-amber-500/30 dark:text-amber-300 dark:hover:bg-amber-900/20">
                              <Undo2 className="h-3.5 w-3.5" /><span>{t('incomes.reopen')}</span>
                            </button>
                          )}
                          {active && (inc.status === 'draft' || inc.status === 'rejected') && can('supprimer') && (
                            <button onClick={() => handleAction('delete', inc.id)} className="rounded p-1 text-red-400 hover:bg-red-50 dark:hover:bg-red-900/20" title={t('common.delete')}>
                              <Trash2 className="h-4 w-4" />
                            </button>
                          )}
                        </div>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}

        {meta && meta.last_page > 1 && (
          <div className="border-t border-gray-100 p-4 dark:border-gray-800">
            <Pagination currentPage={meta.current_page} lastPage={meta.last_page} total={meta.total} perPage={meta.per_page} onPageChange={setPage} />
          </div>
        )}
      </div>

      {/* Saisie */}
      <Modal isOpen={createOpen} onClose={() => setCreateOpen(false)} title={t('incomes.newIncome')} maxWidth="max-w-lg">
        <form onSubmit={handleCreate} className="flex flex-col gap-4">
          {formErrors.general && <Alert variant="error">{formErrors.general}</Alert>}
          <div>
            <label className="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">{t('incomes.target')} *</label>
            <select
              required
              value={form.target}
              onChange={(e) => setForm({ ...form, target: e.target.value, category_id: '' })}
              className="w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/30 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100"
            >
              <option value="">—</option>
              {canAdministration && (
                <optgroup label={t('incomes.administrationGroup')}>
                  {scopeCountries.map((c) => (
                    <option key={`country-${c.id}`} value={`country:${c.id}`}>
                      {t('incomes.administrationOption', { country: c.name })}
                    </option>
                  ))}
                </optgroup>
              )}
              <optgroup label={t('incomes.agencyGroup')}>
                {agencyOptions.map((a) => (
                  <option key={`agency-${a.id}`} value={`agency:${a.id}`}>
                    {scopeCountries.length > 1 ? `${a.name} — ${a.country}` : a.name}
                  </option>
                ))}
              </optgroup>
            </select>
            {formErrors.agency_id && <p className="mt-1 text-xs text-red-500">{formErrors.agency_id}</p>}
            {formErrors.country_id && <p className="mt-1 text-xs text-red-500">{formErrors.country_id}</p>}
          </div>
          <Select
            label={`${t('incomes.category')} *`}
            required
            value={form.category_id}
            onChange={(e) => setForm({ ...form, category_id: e.target.value })}
            error={formErrors.category_id}
          >
            <option value="">—</option>
            {categoryOptions.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </Select>
          <Input label={`${t('incomes.amount')} *`} type="number" min={0.01} step="0.01" required value={form.amount} onChange={(e) => setForm({ ...form, amount: e.target.value })} error={formErrors.amount} />
          <Input label={`${t('incomes.date')} *`} type="date" required value={form.income_date} onChange={(e) => setForm({ ...form, income_date: e.target.value })} error={formErrors.income_date} />
          <Input label={t('incomes.payer')} placeholder={t('incomes.payerPlaceholder')} value={form.payer} onChange={(e) => setForm({ ...form, payer: e.target.value })} error={formErrors.payer} />
          <Input label={t('incomes.note')} value={form.note} onChange={(e) => setForm({ ...form, note: e.target.value })} error={formErrors.note} />
          <div>
            <label className="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">{t('incomes.justification')}</label>
            <input
              type="file"
              accept="image/*,application/pdf"
              onChange={(e) => setCreateFile(e.target.files?.[0] ?? null)}
              className="block w-full text-sm text-gray-600 file:mr-3 file:rounded-lg file:border-0 file:bg-brand-50 file:px-3 file:py-2 file:text-sm file:font-medium file:text-brand-700 dark:text-gray-300"
            />
          </div>
          <p className="text-xs text-gray-500 dark:text-gray-400">{t('incomes.circuitHint')}</p>
          <div className="flex justify-end gap-3">
            <Button type="button" variant="outline" onClick={() => setCreateOpen(false)} className="flex-1">{t('common.cancel')}</Button>
            <Button type="submit" isLoading={submitting} className="flex-1">{t('common.create')}</Button>
          </div>
        </form>
      </Modal>

      {/* Modification */}
      <Modal isOpen={editTarget !== null} onClose={() => setEditTarget(null)} title={t('incomes.editTitle')} maxWidth="max-w-lg">
        <form onSubmit={handleEdit} className="flex flex-col gap-4">
          {editErrors.general && <Alert variant="error">{editErrors.general}</Alert>}
          {editTarget && (
            <p className="text-sm text-gray-500 dark:text-gray-400">{editTarget.number} — {formatCurrency(editTarget.amount)}</p>
          )}
          <Select
            label={`${t('incomes.category')} *`}
            required
            value={editForm.category_id}
            onChange={(e) => setEditForm({ ...editForm, category_id: e.target.value })}
            error={editErrors.category_id}
          >
            <option value="">—</option>
            {editCategoryOptions.map((c) => <option key={c.id} value={c.id}>{c.name}</option>)}
          </Select>
          <Input label={`${t('incomes.amount')} *`} type="number" min={0.01} step="0.01" required value={editForm.amount} onChange={(e) => setEditForm({ ...editForm, amount: e.target.value })} error={editErrors.amount} />
          <Input label={`${t('incomes.date')} *`} type="date" required value={editForm.income_date} onChange={(e) => setEditForm({ ...editForm, income_date: e.target.value })} error={editErrors.income_date} />
          <Input label={t('incomes.payer')} value={editForm.payer} onChange={(e) => setEditForm({ ...editForm, payer: e.target.value })} error={editErrors.payer} />
          <Input label={t('incomes.note')} value={editForm.note} onChange={(e) => setEditForm({ ...editForm, note: e.target.value })} error={editErrors.note} />
          <div className="flex justify-end gap-3">
            <Button type="button" variant="outline" onClick={() => setEditTarget(null)} className="flex-1">{t('common.cancel')}</Button>
            <Button type="submit" isLoading={editSubmitting} className="flex-1">{t('common.save')}</Button>
          </div>
        </form>
      </Modal>

      {/* Annulation */}
      <Modal isOpen={cancelTarget !== null} onClose={() => setCancelTarget(null)} title={t('incomes.cancelIncome')} maxWidth="max-w-md">
        <div className="flex flex-col gap-4">
          {cancelTarget && (
            <p className="text-sm text-gray-600 dark:text-gray-300">{cancelTarget.number} — {formatCurrency(cancelTarget.amount)}</p>
          )}
          <p className="text-sm text-gray-500 dark:text-gray-400">{t('incomes.cancelConfirm')}</p>
          <div className="flex justify-end gap-3">
            <Button variant="outline" onClick={() => setCancelTarget(null)} disabled={cancelSubmitting} className="flex-1">{t('common.cancel')}</Button>
            <Button variant="danger" onClick={handleCancel} isLoading={cancelSubmitting} className="flex-1">{t('incomes.cancelIncome')}</Button>
          </div>
        </div>
      </Modal>

      {/* Rejet */}
      <Modal isOpen={rejectTarget !== null} onClose={() => setRejectTarget(null)} title={t('incomes.reject')} maxWidth="max-w-sm">
        <div className="flex flex-col gap-4">
          <Input label={t('incomes.rejectionReason')} required value={rejectReason} onChange={(e) => setRejectReason(e.target.value)} />
          <div className="flex justify-end gap-3">
            <Button variant="outline" onClick={() => setRejectTarget(null)} className="flex-1">{t('common.cancel')}</Button>
            <Button onClick={() => rejectTarget && handleAction('reject', rejectTarget)} disabled={!rejectReason.trim()} className="flex-1">{t('common.confirm')}</Button>
          </div>
        </div>
      </Modal>

      {/* Encaissement */}
      <Modal isOpen={receiveTarget !== null} onClose={() => setReceiveTarget(null)} title={t('incomes.receive')} maxWidth="max-w-sm">
        <div className="flex flex-col gap-4">
          {receiveTarget && (
            <p className="text-sm text-gray-500 dark:text-gray-400">
              {receiveTarget.number} — {formatCurrency(receiveTarget.amount)}
              {receiveTarget.payer ? ` · ${receiveTarget.payer}` : ''}
            </p>
          )}
          {receiveTarget && !receiveTarget.justification_path && (
            <>
              <Alert variant="error">{t('incomes.justificationRequiredToReceive')}</Alert>
              <label className="inline-flex cursor-pointer items-center gap-2 text-sm font-medium text-brand-600 dark:text-brand-300">
                {uploadingId === receiveTarget.id ? <Spinner /> : <Camera className="h-4 w-4" />}
                {t('incomes.attachJustification')}
                <input
                  type="file"
                  accept="image/*,application/pdf"
                  className="hidden"
                  disabled={uploadingId === receiveTarget.id}
                  onChange={(e) => { attachJustification(receiveTarget, e.target.files?.[0]); e.target.value = ''; }}
                />
              </label>
            </>
          )}
          <Select
            label={t('incomes.treasuryAccount')}
            required
            value={receiveAccount}
            onChange={(e) => setReceiveAccount(e.target.value)}
            error={receiveAccounts.length === 0 ? t('incomes.noTreasuryAccount') : undefined}
          >
            <option value="">—</option>
            {receiveAccounts.map((a) => (
              <option key={a.id} value={a.id}>
                {a.code ? `${a.code} · ` : ''}{a.name} ({formatCurrency(a.balance)})
              </option>
            ))}
          </Select>
          <div className="flex justify-end gap-3">
            <Button variant="outline" onClick={() => setReceiveTarget(null)} className="flex-1">{t('common.cancel')}</Button>
            <Button onClick={handleReceive} isLoading={receiving} disabled={!receiveAccount || !receiveTarget?.justification_path} className="flex-1">{t('common.confirm')}</Button>
          </div>
        </div>
      </Modal>

      {/* Détail */}
      {detail && (
        <Modal isOpen={true} onClose={() => setDetail(null)} title={`${t('incomes.detail')} — ${detail.number}`} maxWidth="max-w-lg">
          <div className="flex flex-col gap-3 text-sm">
            <div className="grid grid-cols-2 gap-3">
              <div><span className="text-gray-500">{t('incomes.amount')}:</span> <span className="font-medium">{formatCurrency(detail.amount)}</span></div>
              <div><span className="text-gray-500">{t('common.status')}:</span> {statusBadge(detail)}</div>
              <div><span className="text-gray-500">{t('incomes.date')}:</span> {new Date(detail.income_date).toLocaleDateString()}</div>
              <div><span className="text-gray-500">{t('incomes.category')}:</span> {detail.category?.name ?? '—'}</div>
              <div><span className="text-gray-500">{t('incomes.payer')}:</span> {detail.payer || '—'}</div>
              <div><span className="text-gray-500">{t('incomes.target')}:</span> {targetLabel(detail)}</div>
              <div><span className="text-gray-500">{t('incomes.requestor')}:</span> {personName(detail.requestor)}</div>
              <div><span className="text-gray-500">{t('incomes.approver')}:</span> {personName(detail.approver)}</div>
              <div><span className="text-gray-500">{t('incomes.receiver')}:</span> {personName(detail.receiver)}</div>
              <div><span className="text-gray-500">{t('incomes.treasuryAccount')}:</span> {detail.treasury_account?.name ?? '—'}</div>
            </div>
            {detail.note && <div><span className="text-gray-500">{t('incomes.note')}:</span> {detail.note}</div>}
            {detail.rejection_reason && <div><span className="text-red-500">{t('incomes.rejectionReason')}:</span> {detail.rejection_reason}</div>}
            <div className="flex justify-end pt-2">
              <Button variant="outline" onClick={() => setDetail(null)}>{t('common.close')}</Button>
            </div>
          </div>
        </Modal>
      )}
    </div>
  );
}

function extractFieldErrors(error: unknown, fallback: string): Record<string, string> {
  const err = error as { response?: { data?: { errors?: Record<string, string[]>; message?: string } } };
  const fields = err?.response?.data?.errors;
  if (!fields) return { general: err?.response?.data?.message ?? fallback };
  const result: Record<string, string> = {};
  for (const [key, messages] of Object.entries(fields)) {
    result[key] = messages[0] ?? '';
  }
  return result;
}
