import { useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { ArrowLeft } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { usersApi, type Paged, type UserOverview, type UserOverviewInvoice, type UserOverviewPages } from '@/api/users.api';
import { Pagination } from '@/components/ui/Pagination';
import { extractErrorMessage } from '@/api/errors';
import { formatCurrency } from '@/utils/number';
import { formatDateTimeFr } from '@/utils/date';
import { Badge } from '@/components/ui/Badge';
import { SkeletonDetail } from '@/components/ui/Skeleton';
import { PeriodPicker, defaultPeriod, type Period } from '@/components/ui/PeriodPicker';
import { Button } from '@/components/ui/Button';
import { InvoiceStatusBadge } from '@/pages/invoices/InvoiceListPage';
import type { InvoiceStatus } from '@/types/invoice';

/**
 * Fiche d'un utilisateur (retour du 03/12) : identité, ventes de la période,
 * factures saisies pour d'autres vendeurs et commissions.
 */
export default function UserRecordPage() {
  const { id } = useParams<{ id: string }>();
  const { t } = useTranslation();
  const navigate = useNavigate();
  // Par défaut : tout l'historique (comme la fiche commerciale).
  const [period, setPeriodState] = useState<Period | null>(null);
  // Une page par liste ; changer de période revient à la page 1.
  const [pages, setPages] = useState<UserOverviewPages>({});
  const setPeriod = (p: Period | null) => { setPeriodState(p); setPages({}); };
  const goTo = (key: keyof UserOverviewPages) => (page: number) => setPages((prev) => ({ ...prev, [key]: page }));
  const [data, setData] = useState<UserOverview | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    if (!id) return;
    let cancelled = false;
    setLoading(true);
    usersApi
      .overview(id, period, pages)
      .then((d) => { if (!cancelled) { setData(d); setError(null); } })
      .catch((e) => { if (!cancelled) setError(extractErrorMessage(e, t('userRecord.loadFailed'))); })
      .finally(() => { if (!cancelled) setLoading(false); });
    return () => { cancelled = true; };
  }, [id, period, pages, t]);

  const back = (
    <button
      type="button"
      onClick={() => navigate(-1)}
      className="mb-3 inline-flex items-center gap-1.5 text-sm font-medium text-brand-600 hover:underline"
    >
      <ArrowLeft className="h-4 w-4" />
      {t('userRecord.back')}
    </button>
  );

  if (loading && !data) return <SkeletonDetail />;
  if (error || !data) {
    return (
      <div className="flex flex-col gap-4">
        {back}
        <p className="text-sm text-error-500">{error ?? t('userRecord.loadFailed')}</p>
      </div>
    );
  }

  const u = data.user;
  const currency = data.sales_invoices.data[0]?.currency_code ?? data.created_invoices.data[0]?.currency_code ?? null;
  const money = (v: number) => formatCurrency(v, currency);
  const commissionStatus = (s: string) => {
    const key = { calculated: 'statusCalculated', validated: 'statusValidated', paid: 'statusPaid', cancelled: 'statusCancelled' }[s];
    return key ? t(`commissions.${key}`) : s;
  };

  return (
    <div className="flex flex-col gap-6">
      <div>
        {back}
        <div className="flex flex-wrap items-start justify-between gap-4">
          <div>
            <div className="flex flex-wrap items-center gap-3">
              <h1 className="text-xl font-semibold text-gray-900 dark:text-white">
                {[u.first_name, u.last_name].filter(Boolean).join(' ') || u.email}
              </h1>
              {u.role && <Badge variant="neutral">{t(`roles.${u.role}`, { defaultValue: u.role })}</Badge>}
              {u.is_active ? <Badge variant="success">{t('common.active')}</Badge> : <Badge variant="error">{t('common.inactive')}</Badge>}
              {u.two_factor_enabled && <Badge variant="brand">2FA</Badge>}
            </div>
            <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
              {[u.email, u.phone, u.agencies.join(', ')].filter(Boolean).join(' · ')}
            </p>
            <p className="mt-0.5 text-xs text-gray-400">
              {t('userRecord.lastLogin')} : {u.last_login_at ? formatDateTimeFr(u.last_login_at) : t('userRecord.never')}
              {' · '}
              {t('userRecord.createdAt')} : {u.created_at ? formatDateTimeFr(u.created_at) : '—'}
            </p>
          </div>
          <div className="flex flex-col items-end gap-2">
            <div className="flex gap-2">
              <Button size="sm" variant={period ? 'outline' : 'primary'} onClick={() => setPeriod(null)}>
                {t('userRecord.allHistory')}
              </Button>
              {!period && (
                <Button size="sm" variant="outline" onClick={() => setPeriod(defaultPeriod())}>
                  {t('userRecord.choosePeriod')}
                </Button>
              )}
            </div>
            {period && <PeriodPicker value={period} onChange={setPeriod} />}
            {data.commercial && (
              <Link to={`/commercials/${data.commercial.id}`} className="text-sm font-medium text-brand-600 hover:underline">
                {t('userRecord.commercialProfile')} →
              </Link>
            )}
          </div>
        </div>
      </div>

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-5">
        <Stat label={t('userRecord.salesCount')} value={String(data.sales.count)} />
        <Stat label={t('userRecord.revenue')} value={money(data.sales.revenue)} />
        <Stat label={t('userRecord.collected')} value={money(data.sales.collected)} />
        <Stat label={t('userRecord.pendingValidation')} value={String(data.sales.pending_validation)} />
        <Stat label={t('userRecord.commissions')} value={money(data.commissions.total)} />
      </div>

      {(data.services_sold.length > 0 || data.monthly.length > 0) && (
        <div className="grid gap-6 lg:grid-cols-2">
          <Section title={t('userRecord.servicesSold')}>
            {data.services_sold.length === 0 ? (
              <p className="p-5 text-sm text-gray-500 dark:text-gray-400">—</p>
            ) : (
              <table className="w-full text-left text-sm">
                <thead className="border-b border-gray-100 text-xs uppercase text-gray-400 dark:border-gray-800">
                  <tr>
                    <th className="px-5 py-3 font-medium">{t('userRecord.designation')}</th>
                    <th className="px-5 py-3 font-medium text-right">{t('userRecord.quantity')}</th>
                    <th className="px-5 py-3 font-medium text-right">{t('userRecord.total')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
                  {data.services_sold.map((r) => (
                    <tr key={r.label}>
                      <td className="px-5 py-2.5 text-gray-700 dark:text-gray-200">{r.label || '—'}</td>
                      <td className="px-5 py-2.5 text-right text-gray-600 dark:text-gray-300">{r.quantity}</td>
                      <td className="px-5 py-2.5 text-right text-gray-800 dark:text-gray-100">{money(r.total)}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            )}
          </Section>
          <Section title={t('userRecord.monthly')}>
            <table className="w-full text-left text-sm">
              <thead className="border-b border-gray-100 text-xs uppercase text-gray-400 dark:border-gray-800">
                <tr>
                  <th className="px-5 py-3 font-medium">{t('userRecord.month')}</th>
                  <th className="px-5 py-3 font-medium text-right">{t('userRecord.salesCount')}</th>
                  <th className="px-5 py-3 font-medium text-right">{t('userRecord.revenue')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
                {data.monthly.map((m) => (
                  <tr key={m.month}>
                    <td className="px-5 py-2.5 text-gray-700 dark:text-gray-200">{m.month.split('-').reverse().join('/')}</td>
                    <td className="px-5 py-2.5 text-right text-gray-600 dark:text-gray-300">{m.count}</td>
                    <td className="px-5 py-2.5 text-right text-gray-800 dark:text-gray-100">{money(m.total)}</td>
                  </tr>
                ))}
              </tbody>
            </table>
          </Section>
        </div>
      )}

      <Section title={t('userRecord.salesTitle')} hint={period ? t('userRecord.salesHint') : t('userRecord.salesHintAll')}>
        <InvoiceTable rows={data.sales_invoices.data} empty={t('userRecord.noSales')} />
        <Pager list={data.sales_invoices} onPageChange={goTo('sales_page')} />
      </Section>

      <Section title={t('userRecord.createdTitle')} hint={t('userRecord.createdHint')}>
        <InvoiceTable rows={data.created_invoices.data} empty={t('userRecord.noCreated')} />
        <Pager list={data.created_invoices} onPageChange={goTo('created_page')} />
      </Section>

      <Section title={t('userRecord.commissionsTitle')}>
        {Object.keys(data.commissions.by_status).length > 0 && (
          <div className="flex flex-wrap gap-2 px-5 pt-4">
            {Object.entries(data.commissions.by_status).map(([s, v]) => (
              <Badge key={s} variant="neutral">
                {commissionStatus(s)} : {v.count} · {money(v.amount)}
              </Badge>
            ))}
          </div>
        )}
        {data.commissions.entries.data.length === 0 ? (
          <p className="p-5 text-sm text-gray-500 dark:text-gray-400">{t('userRecord.noCommissions')}</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead className="border-b border-gray-100 text-xs uppercase text-gray-400 dark:border-gray-800">
                <tr>
                  <th className="px-5 py-3 font-medium">{t('commissions.date')}</th>
                  <th className="px-5 py-3 font-medium">{t('commissions.invoice')}</th>
                  <th className="px-5 py-3 font-medium text-right">{t('commissions.baseAmount')}</th>
                  <th className="px-5 py-3 font-medium text-right">{t('userRecord.amount')}</th>
                  <th className="px-5 py-3 font-medium">{t('common.status')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
                {data.commissions.entries.data.map((c) => (
                  <tr key={c.id}>
                    <td className="px-5 py-3 text-gray-600 dark:text-gray-300">{c.date ?? '—'}</td>
                    <td className="px-5 py-3 text-gray-600 dark:text-gray-300">{c.invoice ?? '—'}</td>
                    <td className="px-5 py-3 text-right text-gray-600 dark:text-gray-300">{money(c.base_amount)}</td>
                    <td className="px-5 py-3 text-right font-medium text-gray-800 dark:text-gray-100">{money(c.amount)}</td>
                    <td className="px-5 py-3"><Badge variant={c.status === 'cancelled' ? 'error' : c.status === 'paid' ? 'success' : 'neutral'}>{commissionStatus(c.status)}</Badge></td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
        <Pager list={data.commissions.entries} onPageChange={goTo('commissions_page')} />
      </Section>
    </div>
  );
}

function Pager<T>({ list, onPageChange }: { list: Paged<T>; onPageChange: (page: number) => void }) {
  if (list.meta.total === 0) return null;
  return (
    <div className="border-t border-gray-100 px-5 py-3 dark:border-gray-800">
      <Pagination
        currentPage={list.meta.current_page}
        lastPage={list.meta.last_page}
        total={list.meta.total}
        perPage={list.meta.per_page}
        onPageChange={onPageChange}
      />
    </div>
  );
}

function Stat({ label, value }: { label: string; value: string }) {
  return (
    <div className="rounded-2xl border border-gray-100 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
      <p className="text-xs text-gray-500 dark:text-gray-400">{label}</p>
      <p className="mt-1 text-lg font-semibold text-gray-900 dark:text-white">{value}</p>
    </div>
  );
}

function Section({ title, hint, children }: { title: string; hint?: string; children: React.ReactNode }) {
  return (
    <div className="rounded-2xl border border-gray-100 bg-white dark:border-gray-800 dark:bg-gray-900">
      <div className="border-b border-gray-100 px-5 py-3 dark:border-gray-800">
        <h2 className="text-sm font-semibold text-gray-800 dark:text-gray-100">{title}</h2>
        {hint && <p className="text-xs text-gray-500 dark:text-gray-400">{hint}</p>}
      </div>
      {children}
    </div>
  );
}

function InvoiceTable({ rows, empty }: { rows: UserOverviewInvoice[]; empty: string }) {
  const { t } = useTranslation();
  if (rows.length === 0) return <p className="p-5 text-sm text-gray-500 dark:text-gray-400">{empty}</p>;
  return (
    <div className="overflow-x-auto">
      <table className="w-full text-left text-sm">
        <thead className="border-b border-gray-100 text-xs uppercase text-gray-400 dark:border-gray-800">
          <tr>
            <th className="px-5 py-3 font-medium">{t('userRecord.number')}</th>
            <th className="px-5 py-3 font-medium">{t('commissions.date')}</th>
            <th className="px-5 py-3 font-medium">{t('userRecord.client')}</th>
            <th className="px-5 py-3 font-medium">{t('userRecord.agency')}</th>
            <th className="px-5 py-3 font-medium text-right">{t('userRecord.total')}</th>
            <th className="px-5 py-3 font-medium text-right">{t('userRecord.paid')}</th>
            <th className="px-5 py-3 font-medium">{t('common.status')}</th>
          </tr>
        </thead>
        <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
          {rows.map((i) => (
            <tr key={i.id} className="hover:bg-gray-50 dark:hover:bg-gray-800/50">
              <td className="px-5 py-3 font-medium">
                <Link to={`/invoices/${i.id}`} className="text-brand-600 hover:underline">{i.number}</Link>
              </td>
              <td className="px-5 py-3 text-gray-600 dark:text-gray-300">{i.invoice_date ?? '—'}</td>
              <td className="px-5 py-3 text-gray-600 dark:text-gray-300">{i.client ?? '—'}</td>
              <td className="px-5 py-3 text-gray-600 dark:text-gray-300">{i.agency ?? '—'}</td>
              <td className="px-5 py-3 text-right text-gray-800 dark:text-gray-100">{formatCurrency(i.total_amount, i.currency_code)}</td>
              <td className="px-5 py-3 text-right text-gray-600 dark:text-gray-300">{formatCurrency(i.amount_paid, i.currency_code)}</td>
              <td className="px-5 py-3">
                <div className="flex flex-wrap gap-1">
                  {i.cancelled ? (
                    <Badge variant="error">{t('userRecord.cancelled')}</Badge>
                  ) : (
                    <InvoiceStatusBadge status={i.status as InvoiceStatus} />
                  )}
                  {!i.cancelled && i.validation_status === 'pending' && <Badge variant="warning">{t('userRecord.toValidate')}</Badge>}
                  {!i.cancelled && i.validation_status === 'rejected' && <Badge variant="error">{t('userRecord.rejected')}</Badge>}
                </div>
              </td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
