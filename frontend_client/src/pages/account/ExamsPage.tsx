import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { clientApi } from '@/api/client.api';
import { extractErrorMessage } from '@/api/client';
import { useToast } from '@/context/ToastContext';
import type { Exam, ExamAttempt, ExamSubmitResult } from '@/types';
import { Spinner } from '@/components/ui/Spinner';
import { Badge } from '@/components/ui/Badge';
import { Button } from '@/components/ui/Button';
import { Alert } from '@/components/ui/Alert';

function formatRemaining(seconds: number): string {
  const safe = Math.max(0, seconds);
  const minutes = Math.floor(safe / 60);
  const rest = safe % 60;
  return `${String(minutes).padStart(2, '0')}:${String(rest).padStart(2, '0')}`;
}

export default function ExamsPage() {
  const { t } = useTranslation();
  const { showToast } = useToast();
  const [exams, setExams] = useState<Exam[]>([]);
  const [loading, setLoading] = useState(true);
  const [startingId, setStartingId] = useState<string | null>(null);
  const [attempt, setAttempt] = useState<ExamAttempt | null>(null);
  const [answers, setAnswers] = useState<Record<string, string[]>>({});
  const [remaining, setRemaining] = useState(0);
  const [submitting, setSubmitting] = useState(false);
  const [result, setResult] = useState<ExamSubmitResult | null>(null);
  const [error, setError] = useState<string | null>(null);
  const submittedRef = useRef(false);

  const loadExams = useCallback(async () => {
    try {
      const data = await clientApi.getExams();
      setExams(data);
    } catch {
      // La liste reste vide : l'erreur de démarrage est affichée plus bas.
    } finally {
      setLoading(false);
    }
  }, []);

  useEffect(() => {
    void loadExams();
  }, [loadExams]);

  useEffect(() => {
    if (!attempt?.deadline_at) return;
    const deadline = new Date(attempt.deadline_at).getTime();
    const tick = () => setRemaining(Math.max(0, Math.floor((deadline - Date.now()) / 1000)));
    tick();
    const interval = window.setInterval(tick, 1000);
    return () => window.clearInterval(interval);
  }, [attempt]);

  const handleStart = async (exam: Exam) => {
    setError(null);
    setResult(null);
    setStartingId(exam.id);

    try {
      const data = exam.open_attempt
        ? await clientApi.getExamAttempt(exam.open_attempt.id)
        : await clientApi.startExamAttempt(exam.id);
      setAttempt(data);
      setAnswers({});
      submittedRef.current = false;
      const deadline = data.deadline_at ? new Date(data.deadline_at).getTime() : Date.now() + data.duration_minutes * 60000;
      setRemaining(Math.max(0, Math.floor((deadline - Date.now()) / 1000)));
    } catch (err) {
      const message = extractErrorMessage(err, t('account.examStartError'));
      setError(message);
      showToast(message, 'error');
    } finally {
      setStartingId(null);
    }
  };

  const handleSubmit = async () => {
    if (!attempt || submitting || submittedRef.current) return;
    submittedRef.current = true;
    setSubmitting(true);
    setError(null);

    try {
      const payload = {
        answers: attempt.questions.map((question) => ({
          question_id: question.id,
          choice_ids: answers[question.id] ?? [],
        })),
      };
      const graded = await clientApi.submitExamAttempt(attempt.id, payload);
      setResult(graded);
      setAttempt(null);
      showToast(t('account.examSubmitted'), 'success');
      await loadExams();
    } catch (err) {
      const data = (err as { response?: { data?: { score?: number; passed?: boolean } } })?.response?.data;
      if (data && typeof data.score === 'number') {
        setResult({
          id: attempt.id,
          score: data.score,
          passed: Boolean(data.passed),
          submitted_at: new Date().toISOString(),
        });
        setAttempt(null);
        await loadExams();
      } else {
        submittedRef.current = false;
        const message = extractErrorMessage(err, t('account.examSubmitError'));
        setError(message);
        showToast(message, 'error');
      }
    } finally {
      setSubmitting(false);
    }
  };

  useEffect(() => {
    if (attempt && remaining <= 0 && !submitting && !submittedRef.current) {
      void handleSubmit();
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [remaining, attempt, submitting]);

  const toggleChoice = (questionId: string, choiceId: string, multiple: boolean) => {
    setAnswers((prev) => {
      const current = prev[questionId] ?? [];
      if (multiple) {
        return {
          ...prev,
          [questionId]: current.includes(choiceId)
            ? current.filter((id) => id !== choiceId)
            : [...current, choiceId],
        };
      }
      return { ...prev, [questionId]: [choiceId] };
    });
  };

  if (loading) return <Spinner className="py-20" />;

  if (attempt) {
    return (
      <div className="space-y-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h1 className="text-2xl font-bold text-gray-900">{attempt.title}</h1>
            <p className="text-sm text-gray-500">
              {t('account.remainingTime')} : <span className="font-semibold text-brand-600">{formatRemaining(remaining)}</span>
            </p>
          </div>
          <Badge variant={remaining <= 60 ? 'error' : 'brand'}>
            {t('account.remainingTime')} {formatRemaining(remaining)}
          </Badge>
        </div>

        {remaining <= 0 && <Alert variant="info">{t('account.deadlineReached')}</Alert>}
        {error && <Alert variant="error">{error}</Alert>}

        <div className="space-y-4">
          {attempt.questions.map((question, index) => {
            const multiple = question.type === 'multiple';
            const selected = answers[question.id] ?? [];
            return (
              <div key={question.id} className="bg-white rounded-xl p-6 shadow-sm border border-gray-100 space-y-3">
                <div className="flex items-start justify-between gap-3">
                  <p className="font-medium text-gray-900">
                    {index + 1}. {question.prompt}
                  </p>
                  <span className="text-xs text-gray-400 whitespace-nowrap">{question.points} pt</span>
                </div>
                <p className="text-xs text-gray-500">{multiple ? t('account.multipleChoice') : t('account.singleChoice')}</p>
                <div className="space-y-2">
                  {question.choices.map((choice) => (
                    <label key={choice.id} className="flex items-center gap-3 rounded-lg border border-gray-200 px-3 py-2 text-sm text-gray-700 cursor-pointer hover:bg-gray-50">
                      <input
                        type={multiple ? 'checkbox' : 'radio'}
                        name={`question-${question.id}`}
                        checked={selected.includes(choice.id)}
                        onChange={() => toggleChoice(question.id, choice.id, multiple)}
                        className="h-4 w-4 accent-brand-500"
                      />
                      {choice.label}
                    </label>
                  ))}
                </div>
              </div>
            );
          })}
        </div>

        <div className="sticky bottom-4 flex justify-end">
          <Button onClick={handleSubmit} isLoading={submitting} disabled={submitting}>
            {t('account.submitExam')}
          </Button>
        </div>
      </div>
    );
  }

  return (
    <div className="space-y-6">
      <div>
        <h1 className="text-2xl font-bold text-gray-900">{t('account.exams')}</h1>
        <p className="text-sm text-gray-500 mt-1">{t('account.examsSubtitle')}</p>
      </div>

      {result && (
        <div className="bg-white rounded-xl p-6 shadow-sm border border-gray-100 space-y-3">
          <h2 className="font-semibold text-gray-900">{t('account.examResultTitle')}</h2>
          <p className="text-lg font-bold text-gray-900">{t('account.resultScore', { score: result.score })}</p>
          <Badge variant={result.passed ? 'success' : 'error'}>
            {result.passed ? t('account.passed') : t('account.failed')}
          </Badge>
        </div>
      )}

      {error && <Alert variant="error">{error}</Alert>}

      {exams.length === 0 ? (
        <div className="bg-white rounded-xl p-8 text-center text-gray-500 shadow-sm border border-gray-100">
          {t('account.noExams')}
        </div>
      ) : (
        <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
          {exams.map((exam) => {
            const exhausted = exam.attempts_used >= exam.max_attempts && !exam.open_attempt;
            const canStart = !exhausted;
            return (
              <div key={exam.id} className="bg-white rounded-xl p-6 shadow-sm border border-gray-100 space-y-4">
                <div className="flex items-start justify-between gap-3">
                  <div>
                    <p className="text-xs text-gray-400">{exam.course_name}</p>
                    <h2 className="font-semibold text-gray-900">{exam.title}</h2>
                  </div>
                  <Badge variant={exam.passed ? 'success' : exam.attempts_used > 0 ? 'warning' : 'neutral'}>
                    {exam.passed ? t('account.passed') : exam.attempts_used > 0 ? t('account.failed') : t('account.notTaken')}
                  </Badge>
                </div>

                <dl className="grid grid-cols-2 gap-2 text-sm">
                  <div>
                    <dt className="text-gray-500">{t('account.examDuration')}</dt>
                    <dd className="font-medium text-gray-900">{t('account.minutesShort', { count: exam.duration_minutes })}</dd>
                  </div>
                  <div>
                    <dt className="text-gray-500">{t('account.passScoreLabel')}</dt>
                    <dd className="font-medium text-gray-900">{exam.pass_score} %</dd>
                  </div>
                  <div>
                    <dt className="text-gray-500">{t('account.attemptsLabel')}</dt>
                    <dd className="font-medium text-gray-900">{exam.attempts_used} / {exam.max_attempts}</dd>
                  </div>
                  <div>
                    <dt className="text-gray-500">{t('account.bestScore')}</dt>
                    <dd className="font-medium text-gray-900">
                      {exam.best_score !== null ? `${exam.best_score} %` : t('account.notTaken')}
                    </dd>
                  </div>
                </dl>

                <Button
                  onClick={() => handleStart(exam)}
                  isLoading={startingId === exam.id}
                  disabled={!canStart || startingId === exam.id}
                  fullWidth
                >
                  {exam.open_attempt ? t('account.resumeExam') : t('account.startExam')}
                </Button>
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
}
