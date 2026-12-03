import { useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { ArrowLeft } from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { usersApi, type UserOverview, type UserOverviewInvoice } from '@/api/users.api';
import { extractErrorMessage } from '@/api/errors';
import { formatCurrency } from '@/utils/number';
import { formatDateTimeFr } from '@/utils/date';
import { Badge } from '@/components/ui/Badge';
import { SkeletonDetail } from '@/components/ui/Skeleton';
import { PeriodPicker, defaultPeriod, type Period } from '@/components/ui/PeriodPicker';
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
  const [period, setPeriod] = useState<Period>(defaultPeriod());
  const [data, setData] = useState<UserOverview | null>(null);
  const [error, setError] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);

  useEffect(() => {
    if (!id) return;
    let cancelled = false;
    setLoading(true);
    usersApi
      .overview(id, period)
      .then((d) => { if (!cancelled) { setData(d); setError(null); } })
      .catch((e) => { if (!cancelled) setError(extractErrorMessage(e, t('userRecord.loadFailed'))); })
      .finally(() => { if (!cancelled) setLoading(false); });
    return () => { cancelled = true; };
  }, [id, period, t]);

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
  const currency = data.sales_invoices[0]?.currency_code ?? data.created_invoices[0]?.currency_code ?? null;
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
          <PeriodPicker value={period} onChange={setPeriod} />
        </div>
      </div>

      <div className="grid grid-cols-2 gap-3 lg:grid-cols-5">
        <Stat label={t('userRecord.salesCount')} value={String(data.sales.count)} />
        <Stat label={t('userRecord.revenue')} value={money(data.sales.revenue)} />
        <Stat label={t('userRecord.collected')} value={money(data.sales.collected)} />
        <Stat label={t('userRecord.pendingValidation')} value={String(data.sales.pending_validation)} />
        <Stat label={t('userRecord.commissions')} value={money(data.commissions.total)} />
      </div>

      <Section title={t('userRecord.salesTitle')} hint={t('userRecord.salesHint')}>
        <InvoiceTable rows={data.sales_invoices} empty={t('userRecord.noSales')} />
      </Section>

      <Section title={t('userRecord.createdTitle')} hint={t('userRecord.createdHint')}>
        <InvoiceTable rows={data.created_invoices} empty={t('userRecord.noCreated')} />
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
        {data.commissions.entries.length === 0 ? (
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
                {data.commissions.entries.map((c) => (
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
      </Section>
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
