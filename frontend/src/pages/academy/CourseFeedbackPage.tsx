import { useCallback, useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { ArrowLeft, ClipboardCheck, MessageSquare, Star, Users } from 'lucide-react';
import { academyApi, type CourseSessionFeedback } from '@/api/academy.api';
import { extractErrorMessage } from '@/api/errors';
import { SkeletonTable } from '@/components/ui/Skeleton';
import { Alert } from '@/components/ui/Alert';
import { Badge } from '@/components/ui/Badge';
import { currentLocale } from '@/i18n';

function formatDate(value: string | null): string {
  if (!value) return '—';
  return new Date(value).toLocaleDateString(currentLocale(), {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
  });
}

function formatDateTime(value: string | null): string {
  if (!value) return '—';
  return new Date(value).toLocaleString(currentLocale(), {
    day: '2-digit',
    month: 'short',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

function satisfactionLabel(value: number | null): string {
  return value === null ? '—' : `${value.toFixed(1)} / 5`;
}

export default function CourseFeedbackPage() {
  const { t } = useTranslation();
  const { departmentId, courseId } = useParams<{ departmentId: string; courseId: string }>();

  const [data, setData] = useState<CourseSessionFeedback | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);

  const load = useCallback(async () => {
    if (!courseId) return;
    setIsLoading(true);
    setLoadError(null);
    try {
      setData(await academyApi.courseSessionFeedback(courseId));
    } catch (error) {
      setLoadError(extractErrorMessage(error, t('common.error')));
    } finally {
      setIsLoading(false);
    }
  }, [courseId, t]);

  useEffect(() => {
    load();
  }, [load]);

  if (isLoading && !data) return <SkeletonTable rows={6} />;
  if (loadError && !data) {
    return (
      <div className="flex flex-col gap-4">
        <Link
          to={`/departments/${departmentId}/courses/${courseId}`}
          className="inline-flex items-center gap-2 text-sm text-gray-500 hover:text-gray-700 dark:hover:text-gray-300"
        >
          <ArrowLeft className="h-4 w-4" />
          {t('nav.courses')}
        </Link>
        <Alert variant="error">{loadError}</Alert>
      </div>
    );
  }
  if (!data) return null;

  const sessionDates = new Map(data.sessions.map((session) => [session.session_id, session.start_at]));
  const totalValidations = data.sessions.reduce((sum, session) => sum + session.validations_count, 0);
  const totalExpected = data.sessions.reduce((sum, session) => sum + session.expected_count, 0);

  return (
    <div className="flex flex-col gap-6">
      <div>
        <Link
          to={`/departments/${departmentId}/courses/${courseId}`}
          className="mb-2 inline-flex items-center gap-1.5 text-sm text-gray-500 hover:text-brand-600 dark:text-gray-400"
        >
          <ArrowLeft className="h-4 w-4" />
          {t('nav.courses')}
        </Link>
        <h1 className="text-xl font-semibold text-gray-900 dark:text-white">{t('feedback.title')}</h1>
        <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
          {data.course?.name ?? '—'}
          {data.course?.code ? ` — ${data.course.code}` : ''}
        </p>
      </div>

      {loadError && <Alert variant="error">{loadError}</Alert>}

      <div className="grid grid-cols-2 gap-3 md:grid-cols-4">
        <div className="rounded-2xl border border-gray-100 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
          <p className="flex items-center gap-1.5 text-xs text-gray-500 dark:text-gray-400">
            <Star className="h-3.5 w-3.5" />
            {t('feedback.averageSatisfaction')}
          </p>
          <p className="mt-1 text-2xl font-bold text-gray-900 dark:text-white">
            {data.average_satisfaction === null ? '—' : data.average_satisfaction.toFixed(1)}
            {data.average_satisfaction !== null && <span className="text-sm font-medium text-gray-400"> / 5</span>}
          </p>
        </div>
        <div className="rounded-2xl border border-gray-100 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
          <p className="text-xs text-gray-500 dark:text-gray-400">{t('nav.sessions')}</p>
          <p className="mt-1 text-2xl font-bold text-gray-900 dark:text-white">{data.sessions.length}</p>
        </div>
        <div className="rounded-2xl border border-gray-100 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
          <p className="flex items-center gap-1.5 text-xs text-gray-500 dark:text-gray-400">
            <ClipboardCheck className="h-3.5 w-3.5" />
            {t('feedback.validations')}
          </p>
          <p className="mt-1 text-2xl font-bold text-gray-900 dark:text-white">
            {totalValidations}
            <span className="text-sm font-medium text-gray-400"> / {totalExpected}</span>
          </p>
        </div>
        <div className="rounded-2xl border border-gray-100 bg-white p-4 dark:border-gray-800 dark:bg-gray-900">
          <p className="flex items-center gap-1.5 text-xs text-gray-500 dark:text-gray-400">
            <MessageSquare className="h-3.5 w-3.5" />
            {t('feedback.observations')}
          </p>
          <p className="mt-1 text-2xl font-bold text-gray-900 dark:text-white">{data.observations.length}</p>
        </div>
      </div>

      <section className="flex flex-col gap-3">
        <h2 className="text-sm font-semibold text-gray-800 dark:text-gray-100">{t('feedback.bySession')}</h2>
        <div className="rounded-2xl border border-gray-100 bg-white dark:border-gray-800 dark:bg-gray-900">
          {data.sessions.length === 0 ? (
            <p className="p-6 text-sm text-gray-500 dark:text-gray-400">{t('academy.noSessions')}</p>
          ) : (
            <div className="overflow-x-auto">
              <table className="w-full text-left text-sm">
                <thead className="border-b border-gray-100 text-xs uppercase text-gray-400 dark:border-gray-800">
                  <tr>
                    <th className="px-5 py-3 font-medium">{t('feedback.session')}</th>
                    <th className="px-5 py-3 font-medium">{t('academy.trainer')}</th>
                    <th className="px-5 py-3 font-medium">{t('feedback.validations')}</th>
                    <th className="px-5 py-3 font-medium">{t('feedback.satisfaction')}</th>
                    <th className="px-5 py-3 font-medium">{t('feedback.notValidated')}</th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
                  {data.sessions.map((session) => (
                    <tr key={session.session_id} className="hover:bg-gray-50 dark:hover:bg-gray-800/50">
                      <td className="whitespace-nowrap px-5 py-3 font-medium text-gray-800 dark:text-gray-100">
                        {formatDate(session.start_at)}
                      </td>
                      <td className="px-5 py-3 text-gray-600 dark:text-gray-300">
                        {session.trainer_name ?? '—'}
                      </td>
                      <td className="whitespace-nowrap px-5 py-3 text-gray-600 dark:text-gray-300">
                        {session.validations_count} / {session.expected_count}
                      </td>
                      <td className="whitespace-nowrap px-5 py-3 text-gray-600 dark:text-gray-300">
                        {satisfactionLabel(session.average_satisfaction)}
                      </td>
                      <td className="px-5 py-3">
                        {session.not_validated.length === 0 ? (
                          <span className="text-gray-400">—</span>
                        ) : (
                          <div className="flex flex-wrap gap-1.5">
                            {session.not_validated.map((item, index) => (
                              <Badge key={`${session.session_id}-${item.learner_name}-${index}`} variant="warning">
                                {item.learner_name || '—'}
                              </Badge>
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
        </div>
      </section>

      <section className="flex flex-col gap-3">
        <h2 className="text-sm font-semibold text-gray-800 dark:text-gray-100">{t('feedback.observationsTitle')}</h2>
        <div className="rounded-2xl border border-gray-100 bg-white dark:border-gray-800 dark:bg-gray-900">
          {data.observations.length === 0 ? (
            <p className="p-6 text-sm text-gray-500 dark:text-gray-400">{t('feedback.noObservations')}</p>
          ) : (
            <ul className="divide-y divide-gray-100 dark:divide-gray-800">
              {data.observations.map((observation, index) => (
                <li key={`${observation.session_id}-${observation.validated_at}-${index}`} className="p-5">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex items-center gap-2 text-sm font-medium text-gray-800 dark:text-gray-100">
                      <Users className="h-4 w-4 text-gray-400" />
                      {observation.learner_name || '—'}
                    </div>
                    <div className="flex flex-wrap items-center gap-2 text-xs text-gray-500 dark:text-gray-400">
                      <Badge variant={observation.satisfaction >= 4 ? 'success' : observation.satisfaction >= 3 ? 'warning' : 'error'}>
                        {observation.satisfaction} / 5
                      </Badge>
                      <span>{formatDateTime(observation.validated_at)}</span>
                      <span>·</span>
                      <span>{t('feedback.sessionOf')} {formatDate(sessionDates.get(observation.session_id) ?? null)}</span>
                    </div>
                  </div>
                  <p className="mt-2 whitespace-pre-line text-sm text-gray-700 dark:text-gray-300">
                    {observation.content}
                  </p>
                </li>
              ))}
            </ul>
          )}
        </div>
      </section>
    </div>
  );
}
