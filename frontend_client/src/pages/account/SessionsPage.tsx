import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { clientApi } from '@/api/client.api';
import { extractErrorMessage } from '@/api/client';
import { useToast } from '@/context/ToastContext';
import type { SessionValidationItem } from '@/types';
import { formatDate } from '@/utils';
import { Spinner } from '@/components/ui/Spinner';
import { Badge } from '@/components/ui/Badge';
import { Button } from '@/components/ui/Button';
import { Alert } from '@/components/ui/Alert';

interface Draft {
  content: string;
  satisfaction: string;
}

export default function SessionsPage() {
  const { t } = useTranslation();
  const { showToast } = useToast();
  const [sessions, setSessions] = useState<SessionValidationItem[]>([]);
  const [loading, setLoading] = useState(true);
  const [drafts, setDrafts] = useState<Record<string, Draft>>({});
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [submitting, setSubmitting] = useState<string | null>(null);

  useEffect(() => {
    clientApi.getSessionValidations()
      .then((data) => setSessions(data))
      .catch(() => {})
      .finally(() => setLoading(false));
  }, []);

  const updateDraft = (sessionId: string, patch: Partial<Draft>) => {
    setDrafts((prev) => ({
      ...prev,
      [sessionId]: { ...(prev[sessionId] ?? { content: '', satisfaction: '' }), ...patch },
    }));
    setErrors((prev) => {
      if (!prev[sessionId]) return prev;
      const next = { ...prev };
      delete next[sessionId];
      return next;
    });
  };

  const handleValidate = async (sessionId: string) => {
    const draft = drafts[sessionId] ?? { content: '', satisfaction: '' };
    setSubmitting(sessionId);
    setErrors((prev) => {
      const next = { ...prev };
      delete next[sessionId];
      return next;
    });

    try {
      const validation = await clientApi.validateSession({
        training_session_id: sessionId,
        content: draft.content.trim(),
        satisfaction: Number(draft.satisfaction),
      });
      setSessions((prev) => prev.map((s) => (s.session_id === sessionId ? { ...s, validation } : s)));
      showToast(t('account.validationSuccess'), 'success');
    } catch (error) {
      const message = extractErrorMessage(error, t('account.validationError'));
      setErrors((prev) => ({ ...prev, [sessionId]: message }));
      showToast(message, 'error');
    } finally {
      setSubmitting(null);
    }
  };

  if (loading) return <Spinner className="py-20" />;

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold text-gray-900">{t('account.sessions')}</h1>
        <p className="text-sm text-gray-500 mt-1">{t('account.sessionsSubtitle')}</p>
      </div>

      {sessions.length === 0 ? (
        <div className="bg-white rounded-xl p-8 text-center text-gray-500 shadow-sm border border-gray-100">
          {t('account.noSessions')}
        </div>
      ) : (
        <div className="space-y-4">
          {sessions.map((session) => {
            const draft = drafts[session.session_id] ?? { content: '', satisfaction: '' };
            const started = Boolean(session.start_at) && new Date(session.start_at as string).getTime() <= Date.now();
            const tooShort = draft.content.trim().length < 10;
            const canSubmit = started && !tooShort && draft.satisfaction !== '' && submitting !== session.session_id;

            return (
              <div key={session.session_id} className="bg-white rounded-xl p-6 shadow-sm border border-gray-100 space-y-4">
                <div className="flex flex-wrap items-start justify-between gap-3">
                  <div>
                    <h2 className="font-semibold text-gray-900">{session.course_name ?? '-'}</h2>
                    <p className="text-sm text-gray-500">
                      {session.start_at ? formatDate(session.start_at) : '-'}
                      {session.end_at ? ` — ${formatDate(session.end_at)}` : ''}
                    </p>
                  </div>
                  <Badge variant={session.validation ? 'success' : 'warning'}>
                    {session.validation ? t('account.sessionValidated') : t('account.sessionToValidate')}
                  </Badge>
                </div>

                {session.validation ? (
                  <div className="rounded-lg bg-gray-50 p-4 space-y-2">
                    <div className="flex items-center justify-between gap-3">
                      <span className="text-sm font-medium text-gray-700">
                        {t('account.satisfactionLabel')} : {session.validation.satisfaction} / 5
                      </span>
                      <span className="text-xs text-gray-400">
                        {session.validation.validated_at ? formatDate(session.validation.validated_at) : ''}
                      </span>
                    </div>
                    <p className="text-sm text-gray-600 whitespace-pre-line">{session.validation.content}</p>
                  </div>
                ) : !started ? (
                  <Alert variant="info">
                    {t('account.sessionNotStarted', { date: session.start_at ? formatDate(session.start_at) : '-' })}
                  </Alert>
                ) : (
                  <div className="space-y-4">
                    {errors[session.session_id] && <Alert variant="error">{errors[session.session_id]}</Alert>}

                    <div className="space-y-1">
                      <label htmlFor={`observation-${session.session_id}`} className="block text-sm font-medium text-gray-700">
                        {t('account.observationLabel')}
                      </label>
                      <textarea
                        id={`observation-${session.session_id}`}
                        rows={3}
                        value={draft.content}
                        onChange={(e) => updateDraft(session.session_id, { content: e.target.value })}
                        placeholder={t('account.observationPlaceholder')}
                        className="block w-full rounded-lg border border-gray-300 px-3 py-2.5 text-sm text-gray-900 placeholder-gray-400 focus:outline-none focus:ring-2 focus:ring-brand-500/20 focus:border-brand-500"
                      />
                      {draft.content.length > 0 && tooShort && (
                        <p className="text-sm text-error-500">{t('account.observationTooShort')}</p>
                      )}
                    </div>

                    <div className="space-y-1">
                      <label htmlFor={`satisfaction-${session.session_id}`} className="block text-sm font-medium text-gray-700">
                        {t('account.satisfactionLabel')}
                      </label>
                      <select
                        id={`satisfaction-${session.session_id}`}
                        value={draft.satisfaction}
                        onChange={(e) => updateDraft(session.session_id, { satisfaction: e.target.value })}
                        className="block w-full sm:w-64 rounded-lg border border-gray-300 px-3 py-2.5 text-sm text-gray-900 focus:outline-none focus:ring-2 focus:ring-brand-500/20 focus:border-brand-500"
                      >
                        <option value="">—</option>
                        {[1, 2, 3, 4, 5].map((value) => (
                          <option key={value} value={String(value)}>
                            {t('account.satisfactionOption', { value })}
                          </option>
                        ))}
                      </select>
                      <p className="text-xs text-gray-400">{t('account.satisfactionHint')}</p>
                    </div>

                    <Button
                      onClick={() => handleValidate(session.session_id)}
                      disabled={!canSubmit}
                      isLoading={submitting === session.session_id}
                    >
                      {t('account.validateSession')}
                    </Button>
                  </div>
                )}
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
}
