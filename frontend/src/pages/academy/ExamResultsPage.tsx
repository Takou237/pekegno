import { useCallback, useEffect, useMemo, useState } from 'react';
import { Link, useLocation, useParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { ArrowLeft, Download } from 'lucide-react';
import {
  academyApi,
  type ExamAttemptReview,
  type ExamLearnerStatus,
  type ExamResults,
} from '@/api/academy.api';
import { extractErrorMessage } from '@/api/errors';
import { useToast } from '@/hooks/useToast';
import { formatDateTimeFr } from '@/utils/date';
import { Button } from '@/components/ui/Button';
import { Badge } from '@/components/ui/Badge';
import { Modal } from '@/components/ui/Modal';
import { Select } from '@/components/ui/Select';
import { Alert } from '@/components/ui/Alert';
import { SkeletonTable } from '@/components/ui/Skeleton';

type StatusFilter = 'all' | 'taken' | ExamLearnerStatus;

const STATUS_VARIANT: Record<ExamLearnerStatus, 'success' | 'error' | 'warning' | 'neutral'> = {
  passed: 'success',
  failed: 'error',
  in_progress: 'warning',
  not_taken: 'neutral',
};

function formatPoints(value: number | null | undefined): string {
  if (value === null || value === undefined) return '—';
  return Number.isInteger(value) ? String(value) : value.toFixed(2).replace(/\.?0+$/, '');
}

function csvCell(value: string | number | null | undefined): string {
  const text = value === null || value === undefined ? '' : String(value);
  return /[";\n]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
}

function StatCard({ label, value, hint }: { label: string; value: string; hint?: string }) {
  return (
    <div className="rounded-2xl border border-gray-100 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
      <p className="text-xs text-gray-500 dark:text-gray-400">{label}</p>
      <p className="mt-1 text-2xl font-semibold text-gray-900 dark:text-white">{value}</p>
      {hint && <p className="mt-0.5 text-xs text-gray-400">{hint}</p>}
    </div>
  );
}

export default function ExamResultsPage() {
  const { t } = useTranslation();
  const { showToast } = useToast();
  const { examId } = useParams<{ examId: string }>();
  const { pathname } = useLocation();

  const [sessionId, setSessionId] = useState('');
  const [statusFilter, setStatusFilter] = useState<StatusFilter>('all');
  const [data, setData] = useState<ExamResults | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [review, setReview] = useState<ExamAttemptReview | null>(null);
  const [loadingReviewId, setLoadingReviewId] = useState<string | null>(null);

  const load = useCallback(async () => {
    if (!examId) return;
    setIsLoading(true);
    setLoadError(null);
    try {
      setData(await academyApi.examResults(examId, sessionId || undefined));
    } catch (error) {
      setLoadError(extractErrorMessage(error, t('common.error')));
    } finally {
      setIsLoading(false);
    }
  }, [examId, sessionId, t]);

  useEffect(() => {
    load();
  }, [load]);

  const learners = useMemo(() => {
    const rows = data?.learners ?? [];
    if (statusFilter === 'all') return rows;
    if (statusFilter === 'taken') return rows.filter((row) => row.attempts_used > 0);
    return rows.filter((row) => row.status === statusFilter);
  }, [data, statusFilter]);

  async function openReview(attemptId: string) {
    setLoadingReviewId(attemptId);
    try {
      setReview(await academyApi.examAttemptReview(attemptId));
    } catch (error) {
      showToast(extractErrorMessage(error, t('common.error')), 'error');
    } finally {
      setLoadingReviewId(null);
    }
  }

  function exportCsv() {
    if (!data) return;
    const header = [
      t('examResults.learner'),
      t('examResults.email'),
      t('examResults.sessions'),
      t('common.status'),
      t('examResults.attempts'),
      t('examResults.bestScorePercent'),
      t('examResults.bestScorePoints'),
      t('examResults.totalPoints'),
      t('examResults.lastAttempt'),
    ];
    const lines = learners.map((row) =>
      [
        row.learner.name,
        row.learner.email,
        row.sessions.map((s) => s.label).join(' | '),
        t(`examResults.status.${row.status}`),
        `${row.attempts_used}/${row.max_attempts}`,
        row.best_score,
        row.best_points,
        data.exam.total_points,
        row.last_attempt_at ? formatDateTimeFr(row.last_attempt_at) : '',
      ]
        .map(csvCell)
        .join(';'),
    );
    // BOM : Excel ouvre le fichier en UTF-8 (accents).
    const blob = new Blob(['\uFEFF' + [header.map(csvCell).join(';'), ...lines].join('\n')], {
      type: 'text/csv;charset=utf-8',
    });
    const url = URL.createObjectURL(blob);
    const link = document.createElement('a');
    link.href = url;
    link.download = `resultats-${data.exam.title.replace(/[^\p{L}\p{N}]+/gu, '-').toLowerCase()}.csv`;
    link.click();
    URL.revokeObjectURL(url);
  }

  if (isLoading && !data) return <SkeletonTable rows={6} />;

  const backLink = pathname.replace(/\/[^/]+\/(results|resultats)\/?$/, '');
  const stats = data?.stats;

  return (
    <div className="flex flex-col gap-6">
      <div className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <Link
            to={backLink}
            className="mb-2 inline-flex items-center gap-1.5 text-sm text-gray-500 hover:text-brand-600 dark:text-gray-400"
          >
            <ArrowLeft className="h-4 w-4" />
            {t('examsPage.title')}
          </Link>
          <h1 className="text-xl font-semibold text-gray-900 dark:text-white">
            {t('examResults.title', { title: data?.exam.title ?? '' })}
          </h1>
          <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
            {data?.exam.course_name ?? '—'} ·{' '}
            {t('examResults.examMeta', {
              score: data?.exam.pass_score ?? 0,
              points: data?.exam.total_points ?? 0,
              attempts: data?.exam.max_attempts ?? 0,
            })}
          </p>
        </div>
        <Button variant="outline" onClick={exportCsv} disabled={!data || learners.length === 0}>
          <Download className="h-4 w-4" />
          {t('examResults.exportCsv')}
        </Button>
      </div>

      {loadError && <Alert variant="error">{loadError}</Alert>}

      {data && stats && (
        <>
          <div className="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-6">
            <StatCard label={t('examResults.statEnrolled')} value={String(stats.enrolled)} />
            <StatCard
              label={t('examResults.statTaken')}
              value={String(stats.taken)}
              hint={t('examResults.statTakenHint', { inProgress: stats.in_progress, notTaken: stats.not_taken })}
            />
            <StatCard label={t('examResults.statPassed')} value={String(stats.passed)} hint={t('examResults.statFailedHint', { count: stats.failed })} />
            <StatCard
              label={t('examResults.statPassRate')}
              value={stats.pass_rate === null ? '—' : `${stats.pass_rate} %`}
              hint={t('examResults.statPassRateHint')}
            />
            <StatCard
              label={t('examResults.statAverage')}
              value={stats.average_best_score === null ? '—' : `${stats.average_best_score} %`}
              hint={
                stats.average_best_points === null
                  ? t('examResults.statAverageHint')
                  : t('examResults.statAveragePoints', {
                      points: formatPoints(stats.average_best_points),
                      total: data.exam.total_points,
                    })
              }
            />
            <StatCard label={t('examResults.statCopies')} value={String(stats.submitted_attempts)} hint={t('examResults.statCopiesHint')} />
          </div>

          <section className="rounded-2xl border border-gray-100 bg-white dark:border-gray-800 dark:bg-gray-900">
            <header className="border-b border-gray-100 px-5 py-3 dark:border-gray-800">
              <h2 className="text-sm font-semibold text-gray-800 dark:text-gray-100">{t('examResults.questionsTitle')}</h2>
              <p className="text-xs text-gray-500 dark:text-gray-400">{t('examResults.questionsHint')}</p>
            </header>
            <div className="overflow-x-auto">
              <table className="w-full text-left text-sm">
                <thead className="text-xs text-gray-500 dark:text-gray-400">
                  <tr>
                    <th className="px-5 py-2 font-medium">#</th>
                    <th className="px-5 py-2 font-medium">{t('examResults.question')}</th>
                    <th className="px-5 py-2 font-medium">{t('examResults.correctRate')}</th>
                    <th className="px-5 py-2 font-medium">{t('examResults.averagePoints')}</th>
                    <th className="px-5 py-2 font-medium">{t('examResults.unanswered')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
                  {data.questions.map((question, index) => {
                    const rate = question.correct_rate;
                    const color = rate === null ? 'bg-gray-300' : rate >= 70 ? 'bg-green-500' : rate >= 40 ? 'bg-amber-500' : 'bg-red-500';
                    return (
                      <tr key={question.id}>
                        <td className="px-5 py-2 text-gray-500">{index + 1}</td>
                        <td className="max-w-md px-5 py-2 text-gray-800 dark:text-gray-100">
                          <span className="line-clamp-2">{question.prompt}</span>
                        </td>
                        <td className="px-5 py-2">
                          {rate === null ? (
                            <span className="text-gray-400">—</span>
                          ) : (
                            <div className="flex items-center gap-2">
                              <div className="h-2 w-24 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-800">
                                <div className={`h-full ${color}`} style={{ width: `${Math.min(100, rate)}%` }} />
                              </div>
                              <span className="text-xs text-gray-600 dark:text-gray-300">{rate} %</span>
                            </div>
                          )}
                        </td>
                        <td className="px-5 py-2 text-gray-600 dark:text-gray-300">
                          {formatPoints(question.average_earned)} / {question.points}
                        </td>
                        <td className="px-5 py-2 text-gray-600 dark:text-gray-300">
                          {question.copies === 0 ? '—' : question.copies - question.answered}
                        </td>
                      </tr>
                    );
                  })}
                </tbody>
              </table>
            </div>
          </section>

          <section className="rounded-2xl border border-gray-100 bg-white dark:border-gray-800 dark:bg-gray-900">
            <header className="flex flex-wrap items-end justify-between gap-3 border-b border-gray-100 px-5 py-3 dark:border-gray-800">
              <h2 className="text-sm font-semibold text-gray-800 dark:text-gray-100">{t('examResults.learnersTitle')}</h2>
              <div className="flex flex-wrap gap-3">
                <div className="w-56">
                  <Select
                    label={t('examResults.session')}
                    value={sessionId}
                    onChange={(event) => setSessionId(event.target.value)}
                  >
                    <option value="">{t('examResults.allSessions')}</option>
                    {data.sessions.map((session) => (
                      <option key={session.id} value={session.id}>
                        {session.label}
                      </option>
                    ))}
                  </Select>
                </div>
                <div className="w-48">
                  <Select
                    label={t('common.status')}
                    value={statusFilter}
                    onChange={(event) => setStatusFilter(event.target.value as StatusFilter)}
                  >
                    <option value="all">{t('examResults.filterAll')}</option>
                    <option value="taken">{t('examResults.filterTaken')}</option>
                    <option value="passed">{t('examResults.status.passed')}</option>
                    <option value="failed">{t('examResults.status.failed')}</option>
                    <option value="in_progress">{t('examResults.status.in_progress')}</option>
                    <option value="not_taken">{t('examResults.status.not_taken')}</option>
                  </Select>
                </div>
              </div>
            </header>

            {learners.length === 0 ? (
              <p className="px-5 py-8 text-center text-sm text-gray-500 dark:text-gray-400">{t('examResults.noLearners')}</p>
            ) : (
              <div className="overflow-x-auto">
                <table className="w-full text-left text-sm">
                  <thead className="text-xs text-gray-500 dark:text-gray-400">
                    <tr>
                      <th className="px-5 py-2 font-medium">{t('examResults.learner')}</th>
                      <th className="px-5 py-2 font-medium">{t('common.status')}</th>
                      <th className="px-5 py-2 font-medium">{t('examResults.attempts')}</th>
                      <th className="px-5 py-2 font-medium">{t('examResults.bestScore')}</th>
                      <th className="px-5 py-2 font-medium">{t('examResults.lastAttempt')}</th>
                      <th className="px-5 py-2 font-medium">{t('examResults.answers')}</th>
                    </tr>
                  </thead>
                  <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
                    {learners.map((row) => (
                      <tr key={row.enrollment_id} className="align-top hover:bg-gray-50 dark:hover:bg-gray-800/50">
                        <td className="px-5 py-3">
                          <p className="font-medium text-gray-800 dark:text-gray-100">{row.learner.name || '—'}</p>
                          <p className="text-xs text-gray-500 dark:text-gray-400">{row.learner.email}</p>
                          {row.sessions.length > 0 && (
                            <p className="text-[11px] text-gray-400">{row.sessions.map((s) => s.label).join(' · ')}</p>
                          )}
                        </td>
                        <td className="px-5 py-3">
                          <Badge variant={STATUS_VARIANT[row.status]}>{t(`examResults.status.${row.status}`)}</Badge>
                        </td>
                        <td className="px-5 py-3 text-gray-600 dark:text-gray-300">
                          {row.attempts_used} / {row.max_attempts}
                        </td>
                        <td className="px-5 py-3 text-gray-800 dark:text-gray-100">
                          {row.best_score === null ? (
                            <span className="text-gray-400">—</span>
                          ) : (
                            <>
                              <span className="font-medium">{row.best_score} %</span>
                              <span className="block text-xs text-gray-500">
                                {formatPoints(row.best_points)} / {data.exam.total_points} pts
                              </span>
                            </>
                          )}
                        </td>
                        <td className="px-5 py-3 text-xs text-gray-600 dark:text-gray-300">
                          {row.last_attempt_at ? formatDateTimeFr(row.last_attempt_at) : '—'}
                        </td>
                        <td className="px-5 py-3">
                          {row.attempts.length === 0 ? (
                            <span className="text-gray-400">—</span>
                          ) : (
                            <div className="flex flex-wrap gap-1.5">
                              {row.attempts.map((attempt) => (
                                <Button
                                  key={attempt.id}
                                  size="sm"
                                  variant="outline"
                                  isLoading={loadingReviewId === attempt.id}
                                  onClick={() => openReview(attempt.id)}
                                >
                                  {attempt.submitted_at
                                    ? t('examResults.attemptButton', {
                                        number: attempt.attempt_number,
                                        score: attempt.score ?? 0,
                                      })
                                    : t('examResults.attemptInProgress', { number: attempt.attempt_number })}
                                </Button>
                              ))}
                            </div>
                          )}
                        </td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            )}
          </section>
        </>
      )}

      <Modal
        isOpen={review !== null}
        onClose={() => setReview(null)}
        title={
          review
            ? t('examResults.reviewTitle', { name: review.learner.name, number: review.attempt_number })
            : ''
        }
        maxWidth="max-w-3xl"
      >
        {review && (
          <div className="flex flex-col gap-4">
            <div className="flex flex-wrap items-center gap-3 rounded-xl bg-gray-50 p-3 text-sm dark:bg-gray-800/50">
              <span className="font-semibold text-gray-900 dark:text-white">
                {t('examResults.reviewScore', {
                  earned: formatPoints(review.earned_points),
                  total: review.total_points,
                  score: review.score ?? 0,
                })}
              </span>
              {review.in_progress ? (
                <Badge variant="warning">{t('examResults.status.in_progress')}</Badge>
              ) : (
                <Badge variant={review.passed ? 'success' : 'error'}>
                  {review.passed ? t('examResults.status.passed') : t('examResults.status.failed')}
                </Badge>
              )}
              <span className="text-xs text-gray-500">
                {formatDateTimeFr(review.submitted_at ?? review.started_at)}
              </span>
              <span className="ml-auto flex gap-3 text-xs text-gray-500">
                <span className="inline-flex items-center gap-1">
                  <span className="h-3 w-3 rounded bg-green-500" /> {t('examResults.legendCorrect')}
                </span>
                <span className="inline-flex items-center gap-1">
                  <span className="h-3 w-3 rounded bg-red-500" /> {t('examResults.legendWrong')}
                </span>
              </span>
            </div>

            {review.questions.map((question, index) => {
              const full = question.earned >= question.points;
              const none = question.earned <= 0;
              return (
                <div key={question.id} className="rounded-xl border border-gray-200 p-4 dark:border-gray-800">
                  <div className="flex items-start justify-between gap-3">
                    <p className="whitespace-pre-line text-sm font-medium text-gray-800 dark:text-gray-100">
                      {index + 1}. {question.prompt}
                    </p>
                    <Badge variant={full ? 'success' : none ? 'error' : 'warning'}>
                      {formatPoints(question.earned)} / {question.points} pt
                    </Badge>
                  </div>
                  {question.images.length > 0 && (
                    <div className="mt-2 flex flex-wrap gap-2">
                      {question.images.map((url, i) => (
                        <a key={`${url}-${i}`} href={url} target="_blank" rel="noopener noreferrer">
                          <img src={url} alt="" className="max-h-40 rounded-lg border border-gray-200 object-contain dark:border-gray-700" />
                        </a>
                      ))}
                    </div>
                  )}
                  {!question.answered && <p className="mt-1 text-xs text-error-600">{t('examResults.notAnswered')}</p>}
                  <ul className="mt-3 flex flex-col gap-1.5">
                    {question.choices.map((choice) => {
                      const tone = choice.is_correct
                        ? 'border-green-300 bg-green-50 text-green-800 dark:border-green-800 dark:bg-green-900/20 dark:text-green-300'
                        : choice.chosen
                          ? 'border-red-300 bg-red-50 text-red-800 dark:border-red-800 dark:bg-red-900/20 dark:text-red-300'
                          : 'border-gray-200 text-gray-600 dark:border-gray-700 dark:text-gray-300';
                      return (
                        <li key={choice.id} className={`flex items-start gap-2 rounded-lg border px-3 py-2 text-sm ${tone}`}>
                          <span className="w-4 text-center font-bold" aria-hidden="true">
                            {choice.is_correct ? '✓' : choice.chosen ? '✗' : ''}
                          </span>
                          <span className="flex-1">
                            {choice.label}
                            {choice.images.length > 0 && (
                              <span className="mt-1 flex flex-wrap gap-1.5">
                                {choice.images.map((url, i) => (
                                  <img key={`${url}-${i}`} src={url} alt="" className="h-12 rounded border border-gray-200 object-contain" />
                                ))}
                              </span>
                            )}
                          </span>
                          {choice.chosen && (
                            <span className="whitespace-nowrap text-xs font-medium">{t('examResults.learnerAnswer')}</span>
                          )}
                        </li>
                      );
                    })}
                  </ul>
                </div>
              );
            })}
          </div>
        )}
      </Modal>
    </div>
  );
}
