import { useCallback, useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { ArrowLeft, Award, Download, FileText, Percent, Printer, Save, User } from 'lucide-react';
import { certificatesApi, downloadPdf, openPdf } from '@/api/certificates.api';
import { extractErrorMessage } from '@/api/errors';
import { useToast } from '@/hooks/useToast';
import { Button } from '@/components/ui/Button';
import { Alert } from '@/components/ui/Alert';
import { SkeletonTable } from '@/components/ui/Skeleton';
import { Badge } from '@/components/ui/Badge';
import type { AdmissionRow, SessionAdmissions } from '@/types/certificate';

function learnerName(row: AdmissionRow): string {
  return [row.learner.last_name, row.learner.first_name].filter(Boolean).join(' ') || row.learner.email || '—';
}

function rateColor(rate: number | null, threshold: number): string {
  if (rate === null) return 'bg-gray-300 dark:bg-gray-600';
  return rate >= threshold ? 'bg-green-500' : 'bg-orange-400';
}

/**
 * Admissions et certificats d'une session : l'apprenant inscrit n'a droit au
 * certificat que s'il est ADMIS. Le formateur coche les admis, ou applique un
 * critère de présence (ex. 70 % des séances). Les certificats des admis se
 * délivrent puis se téléchargent en un seul PDF (A4 paysage, un par page).
 */
export default function SessionAdmissionsPage() {
  const { sessionId } = useParams<{ sessionId: string }>();
  const { t } = useTranslation();
  const { showToast } = useToast();

  const [data, setData] = useState<SessionAdmissions | null>(null);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [selected, setSelected] = useState<Set<string>>(new Set());
  const [threshold, setThreshold] = useState('70');
  const [busy, setBusy] = useState<'' | 'criterion' | 'manual' | 'issue' | 'pdf' | 'print' | string>('');

  const apply = useCallback((res: SessionAdmissions) => {
    setData(res);
    setSelected(new Set(res.participants.filter((p) => p.admitted).map((p) => p.formation_enrollment_id)));
  }, []);

  const load = useCallback(() => {
    if (!sessionId) return;
    setLoading(true);
    setLoadError(null);
    certificatesApi
      .admissions(sessionId)
      .then(apply)
      .catch((error) => setLoadError(extractErrorMessage(error, t('common.error'))))
      .finally(() => setLoading(false));
  }, [sessionId, apply, t]);

  useEffect(() => {
    load();
  }, [load]);

  const thresholdValue = Math.min(100, Math.max(1, Number(threshold) || 70));
  const dirty = useMemo(() => {
    if (!data) return false;
    const current = new Set(data.participants.filter((p) => p.admitted).map((p) => p.formation_enrollment_id));
    return current.size !== selected.size || [...selected].some((id) => !current.has(id));
  }, [data, selected]);

  // Procédure 08/12 : seuls les admis dont la formation est soldée et terminée.
  const toIssue = data ? data.participants.filter((p) => p.admitted && !p.certificate && (p.certificate_blockers ?? []).length === 0).length : 0;
  const certifiedCount = data ? data.participants.filter((p) => p.certificate && p.certificate.status === 'issued').length : 0;

  function toggle(row: AdmissionRow) {
    if (row.certificate) return; // déjà certifié : reste admis
    // Pas d'admission sans présence (aucun appel, ou 0 %) — le serveur refuse aussi.
    if (!row.admitted && !selected.has(row.formation_enrollment_id) && (row.admission_blockers ?? []).length > 0) return;
    setSelected((prev) => {
      const next = new Set(prev);
      if (next.has(row.formation_enrollment_id)) next.delete(row.formation_enrollment_id);
      else next.add(row.formation_enrollment_id);
      return next;
    });
  }

  async function run(kind: string, action: () => Promise<void>) {
    setBusy(kind);
    try {
      await action();
    } catch (error) {
      showToast(extractErrorMessage(error, t('common.error')), 'error');
    } finally {
      setBusy('');
    }
  }

  // Le critère PRÉSÉLECTIONNE (sans enregistrer) : le formateur ajuste ensuite
  // les cases (ajoute un apprenant sous le seuil, en retire un au-dessus), puis enregistre.
  const [criterionUsed, setCriterionUsed] = useState<number | null>(null);

  function preselect() {
    if (!data) return;
    const next = new Set<string>();
    for (const p of data.participants) {
      if (p.certificate || (p.rate !== null && p.rate > 0 && p.rate >= thresholdValue)) next.add(p.formation_enrollment_id);
    }
    setSelected(next);
    setCriterionUsed(thresholdValue);
    showToast(t('admissions.preselected', { count: next.size, threshold: thresholdValue }), 'info');
  }

  const saveSelection = () =>
    run('manual', async () => {
      const res = await certificatesApi.saveAdmissions(sessionId!, {
        mode: 'manual',
        admitted: [...selected],
        ...(criterionUsed !== null ? { threshold: criterionUsed } : {}),
      });
      apply(res);
      setCriterionUsed(null);
      showToast(t('admissions.savedCount', { count: res.summary.admitted }), 'success');
    });

  const issueAll = () =>
    run('issue', async () => {
      const res = await certificatesApi.issueForSession(sessionId!);
      apply(res);
      showToast(t('admissions.issuedCount', { count: res.created ?? 0 }), 'success');
      if (res.skipped && res.skipped.length > 0) {
        showToast(
          t('admissions.skippedTitle') + '\n' + res.skipped.map((s) => `${s.name} : ${s.reasons.join(' ')}`).join('\n'),
          'error',
        );
      }
    });

  const fileName = `certificats-${(data?.session.course?.name ?? 'session').replace(/\s+/g, '-')}.pdf`;

  const downloadAll = () =>
    run('pdf', async () => {
      downloadPdf(await certificatesApi.sessionPdf(sessionId!), fileName);
    });

  const printAll = () =>
    run('print', async () => {
      openPdf(await certificatesApi.sessionPdf(sessionId!), fileName);
    });

  const openOne = (row: AdmissionRow) =>
    run(`one-${row.certificate!.id}`, async () => {
      openPdf(await certificatesApi.pdf(row.certificate!.id), `certificat-${row.certificate!.number}.pdf`);
    });

  if (loading && !data) return <SkeletonTable rows={6} />;
  if (loadError || !data) return <p className="p-6 text-sm text-error-500">{loadError ?? t('common.error')}</p>;

  const { session, can } = data;
  const fmt = (iso: string | null) => (iso ? new Date(iso).toLocaleDateString() : '—');

  return (
    <div className="flex flex-col gap-6">
      <div className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <button
            type="button"
            onClick={() => window.history.back()}
            className="mb-2 flex items-center gap-1.5 text-sm text-gray-500 hover:text-brand-600 dark:text-gray-400"
          >
            <ArrowLeft className="h-4 w-4" />
            {t('nav.sessions')}
          </button>
          <h1 className="text-xl font-semibold text-gray-900 dark:text-white">{t('admissions.title')}</h1>
          <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
            {session.course?.name ?? '—'} — {fmt(session.start_at)} → {session.end_at ? fmt(session.end_at) : t('admissions.noEnd')}
          </p>
          {session.trainer && (
            <p className="mt-1 flex items-center gap-1 text-xs text-gray-500 dark:text-gray-400">
              <User className="h-3.5 w-3.5" /> {session.trainer}
              {session.agency ? ` · ${session.agency}` : ''}
            </p>
          )}
        </div>
        <div className="flex flex-wrap gap-2">
          {can.issue && (
            <Button onClick={issueAll} isLoading={busy === 'issue'} disabled={toIssue === 0 || dirty}>
              <Award className="h-4 w-4" />
              {t('admissions.issueAll', { count: toIssue })}
            </Button>
          )}
          <Button variant="outline" onClick={downloadAll} isLoading={busy === 'pdf'} disabled={certifiedCount === 0}>
            <Download className="h-4 w-4" />
            {t('admissions.downloadAll')}
          </Button>
          <Button variant="outline" onClick={printAll} isLoading={busy === 'print'} disabled={certifiedCount === 0}>
            <Printer className="h-4 w-4" />
            {t('admissions.printAll')}
          </Button>
        </div>
      </div>

      <div className="grid grid-cols-2 gap-4 md:grid-cols-4">
        {[
          [t('admissions.enrolled'), data.summary.total],
          [t('admissions.seances'), data.seances],
          [t('admissions.admitted'), data.summary.admitted],
          [t('admissions.certified'), data.summary.certified],
        ].map(([label, value]) => (
          <div key={String(label)} className="rounded-2xl border border-gray-100 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
            <p className="text-xs text-gray-500 dark:text-gray-400">{label}</p>
            <p className="mt-1 text-2xl font-bold text-gray-900 dark:text-white">{value}</p>
          </div>
        ))}
      </div>

      {can.admit && (
        <div className="rounded-2xl border border-gray-100 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
          <h2 className="text-sm font-semibold text-gray-800 dark:text-gray-100">{t('admissions.howTitle')}</h2>
          <p className="mt-1 text-xs text-gray-500 dark:text-gray-400">{t('admissions.howHint')}</p>
          <div className="mt-4 flex flex-wrap items-end gap-3">
            <div>
              <label className="mb-1.5 block text-sm font-medium text-gray-700 dark:text-gray-300">{t('admissions.threshold')}</label>
              <div className="relative w-32">
                <input
                  type="number"
                  min={1}
                  max={100}
                  value={threshold}
                  onChange={(e) => setThreshold(e.target.value)}
                  className="w-full rounded-lg border border-gray-300 py-2.5 pl-3 pr-8 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/30 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100"
                />
                <Percent className="pointer-events-none absolute right-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" />
              </div>
            </div>
            <Button variant="outline" onClick={preselect} disabled={data.seances === 0}>
              {t('admissions.applyCriterion', { threshold: thresholdValue })}
            </Button>
            <span className="text-xs text-gray-400">{t('admissions.then')}</span>
            <Button onClick={saveSelection} isLoading={busy === 'manual'} disabled={!dirty}>
              <Save className="h-4 w-4" />
              {t('admissions.saveSelection')}
            </Button>
          </div>
          {data.seances === 0 && (
            <div className="mt-3">
              <Alert variant="info">{t('admissions.noSeances')}</Alert>
            </div>
          )}
          {dirty && can.issue && (
            <p className="mt-3 text-xs text-orange-600 dark:text-orange-400">{t('admissions.saveBeforeIssue')}</p>
          )}
        </div>
      )}

      <div className="rounded-2xl border border-gray-100 bg-white dark:border-gray-800 dark:bg-gray-900">
        {data.participants.length === 0 ? (
          <p className="p-6 text-sm text-gray-500 dark:text-gray-400">{t('academy.noEnrollments')}</p>
        ) : (
          <div className="overflow-x-auto">
            <table className="w-full text-left text-sm">
              <thead className="border-b border-gray-100 text-xs uppercase text-gray-400 dark:border-gray-800">
                <tr>
                  <th className="w-10 px-5 py-3 font-medium">{t('admissions.admittedShort')}</th>
                  <th className="px-5 py-3 font-medium">{t('certificates.learner')}</th>
                  <th className="px-5 py-3 font-medium">{t('admissions.presences')}</th>
                  <th className="px-5 py-3 font-medium">{t('admissions.rate')}</th>
                  <th className="px-5 py-3 font-medium">{t('admissions.exams')}</th>
                  <th className="px-5 py-3 font-medium">{t('common.status')}</th>
                  <th className="px-5 py-3 font-medium">{t('certificates.title')}</th>
                </tr>
              </thead>
              <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
                {data.participants.map((row) => {
                  const checked = selected.has(row.formation_enrollment_id);
                  const examStatus = row.exam_status;
                  return (
                    <tr key={row.session_participant_id} className="hover:bg-gray-50 dark:hover:bg-gray-800/50">
                      <td className="px-5 py-3">
                        <input
                          type="checkbox"
                          className="h-4 w-4 accent-brand-600"
                          checked={checked}
                          disabled={!can.admit || Boolean(row.certificate) || (!row.admitted && !checked && (row.admission_blockers ?? []).length > 0)}
                          title={!row.admitted && (row.admission_blockers ?? []).length > 0 ? row.admission_blockers!.join(' ') : undefined}
                          onChange={() => toggle(row)}
                          aria-label={t('admissions.admittedShort')}
                        />
                      </td>
                      <td className="px-5 py-3 font-medium text-gray-800 dark:text-gray-100">{learnerName(row)}</td>
                      <td className="px-5 py-3 text-gray-600 dark:text-gray-300">
                        {row.present} / {row.seances}
                      </td>
                      <td className="px-5 py-3">
                        {row.rate === null ? (
                          <span className="text-gray-400">—</span>
                        ) : (
                          <div className="flex items-center gap-2">
                            <div className="h-2 w-20 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-800">
                              <div className={`h-full ${rateColor(row.rate, thresholdValue)}`} style={{ width: `${Math.min(100, row.rate)}%` }} />
                            </div>
                            <span className="text-xs text-gray-600 dark:text-gray-300">{Math.round(row.rate)} %</span>
                          </div>
                        )}
                      </td>
                      <td className="px-5 py-3">
                        {!examStatus || examStatus.published === 0 ? (
                          <span className="text-gray-400">—</span>
                        ) : (
                          <div className="flex flex-col gap-1">
                            <span className="text-xs text-gray-600 dark:text-gray-300">
                              {examStatus.passed} / {examStatus.published}
                            </span>
                            {examStatus.required === false ? (
                              <Badge variant="neutral">{t('admissions.examOptional')}</Badge>
                            ) : (
                              <Badge variant={examStatus.all_passed ? 'success' : 'warning'}>
                                {examStatus.all_passed
                                  ? t('admissions.examsPassed')
                                  : t('admissions.examsNotPassed')}
                              </Badge>
                            )}
                            <span className="text-[11px] text-gray-400">
                              {Object.values(examStatus.best_scores ?? {})
                                .map((score) => (score === null ? '—' : `${Math.round(score)} %`))
                                .join(' · ')}
                            </span>
                          </div>
                        )}
                      </td>
                      <td className="px-5 py-3">
                        {row.admitted ? (
                          <span className="inline-flex rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-700 dark:bg-green-900/30 dark:text-green-300">
                            {t('admissions.statusAdmitted')}
                            {row.admission_mode === 'attendance' ? ` · ${t('admissions.byCriterion')}` : row.admission_mode === 'manual' ? ` · ${t('admissions.byTrainer')}` : ''}
                          </span>
                        ) : (
                          <span className="inline-flex rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-600 dark:bg-gray-800 dark:text-gray-300">
                            {t('admissions.statusNotAdmitted')}
                          </span>
                        )}
                      </td>
                      <td className="px-5 py-3">
                        {row.certificate ? (
                          <button
                            type="button"
                            onClick={() => openOne(row)}
                            disabled={busy === `one-${row.certificate.id}`}
                            className="inline-flex items-center gap-1 font-mono text-xs text-brand-600 hover:underline disabled:opacity-50"
                          >
                            <FileText className="h-3.5 w-3.5" />
                            {row.certificate.number}
                            {row.certificate.validity_status !== 'issued' && (
                              <span className="ml-1 rounded bg-red-100 px-1 text-[10px] text-red-700">
                                {t(`certificates.status${row.certificate.validity_status === 'expired' ? 'Expired' : 'Revoked'}`)}
                              </span>
                            )}
                          </button>
                        ) : (row.certificate_blockers ?? []).length > 0 ? (
                          <ul className="space-y-0.5 text-xs text-amber-700 dark:text-amber-400">
                            {row.certificate_blockers!.map((r) => (
                              <li key={r}>• {r}</li>
                            ))}
                          </ul>
                        ) : row.admitted ? (
                          <span className="text-xs text-green-700 dark:text-green-400">{t('admissions.readyToIssue')}</span>
                        ) : (
                          <span className="text-xs text-gray-400">—</span>
                        )}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}
      </div>
    </div>
  );
}
