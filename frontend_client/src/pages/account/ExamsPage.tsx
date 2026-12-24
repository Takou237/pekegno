import { useCallback, useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { clientApi } from '@/api/client.api';
import { extractErrorMessage } from '@/api/client';
import { useToast } from '@/context/ToastContext';
import type { Exam, ExamAttempt, ExamAttemptQuestion, ExamCorrection, ExamSubmitResult } from '@/types';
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

function secondsUntil(iso: string | null | undefined, now: number): number | null {
  if (!iso) return null;
  return Math.max(0, Math.floor((new Date(iso).getTime() - now) / 1000));
}

function formatPoints(value: number): string {
  return Number.isInteger(value) ? String(value) : value.toFixed(2).replace(/\.?0+$/, '');
}

/** Images d'une question ou d'une réponse : un clic ouvre l'image en grand. */
function ExamImages({ images, small = false }: { images: string[]; small?: boolean }) {
  if (!images || images.length === 0) return null;
  return (
    <div className="flex flex-wrap gap-2">
      {images.map((url, index) => (
        <a key={`${url}-${index}`} href={url} target="_blank" rel="noopener noreferrer" onClick={(e) => e.stopPropagation()}>
          <img
            src={url}
            alt=""
            loading="lazy"
            className={`rounded-lg border border-gray-200 object-contain bg-gray-50 ${small ? 'max-h-24 max-w-[10rem]' : 'max-h-64 max-w-full'}`}
          />
        </a>
      ))}
    </div>
  );
}

export default function ExamsPage() {
  const { t } = useTranslation();
  const { showToast } = useToast();
  const [exams, setExams] = useState<Exam[]>([]);
  const [loading, setLoading] = useState(true);
  const [startingId, setStartingId] = useState<string | null>(null);
  const [attempt, setAttempt] = useState<ExamAttempt | null>(null);
  const [answers, setAnswers] = useState<Record<string, string[]>>({});
  const [now, setNow] = useState(() => Date.now());
  const [submitting, setSubmitting] = useState(false);
  const [result, setResult] = useState<ExamSubmitResult | null>(null);
  const [correction, setCorrection] = useState<ExamCorrection | null>(null);
  const [loadingCorrectionId, setLoadingCorrectionId] = useState<string | null>(null);
  const [error, setError] = useState<string | null>(null);
  const submittedRef = useRef(false);
  // Question déjà envoyée (passage automatique) : évite un double envoi.
  const sentQuestionRef = useRef<string | null>(null);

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
    if (!attempt) return;
    setNow(Date.now());
    const interval = window.setInterval(() => setNow(Date.now()), 1000);
    return () => window.clearInterval(interval);
  }, [attempt]);

  const globalRemaining = attempt ? secondsUntil(attempt.deadline_at, now) : null;
  const questionRemaining = attempt?.sequential ? secondsUntil(attempt.question_deadline_at, now) : null;

  const finish = async (graded: ExamSubmitResult) => {
    setResult(graded);
    setAttempt(null);
    setAnswers({});
    showToast(t('account.examSubmitted'), 'success');
    await loadExams();
  };

  const handleStart = async (exam: Exam) => {
    setError(null);
    setResult(null);
    setCorrection(null);
    setStartingId(exam.id);

    try {
      const data = exam.open_attempt
        ? await clientApi.getExamAttempt(exam.open_attempt.id)
        : await clientApi.startExamAttempt(exam.id);
      setAttempt(data);
      setAnswers({});
      submittedRef.current = false;
      sentQuestionRef.current = null;
    } catch (err) {
      const message = extractErrorMessage(err, t('account.examStartError'));
      setError(message);
      showToast(message, 'error');
      await loadExams();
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
      await finish(await clientApi.submitExamAttempt(attempt.id, payload));
    } catch (err) {
      const data = (err as { response?: { data?: Partial<ExamSubmitResult> } })?.response?.data;
      if (data && typeof data.score === 'number') {
        await finish({
          id: attempt.id,
          score: data.score,
          passed: Boolean(data.passed),
          earned_points: data.earned_points,
          total_points: data.total_points,
          correction_available: data.correction_available,
          submitted_at: new Date().toISOString(),
        });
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

  /** Examen question par question : envoie la question en cours, reçoit la suivante. */
  const handleNext = async (question: ExamAttemptQuestion) => {
    if (!attempt || submitting || sentQuestionRef.current === question.id) return;
    sentQuestionRef.current = question.id;
    setSubmitting(true);
    setError(null);

    try {
      const response = await clientApi.answerExamQuestion(attempt.id, {
        question_id: question.id,
        choice_ids: answers[question.id] ?? [],
      });
      if (response.finished && response.result) {
        if (response.message) showToast(response.message, 'info');
        await finish(response.result);
      } else if (response.attempt) {
        setAttempt(response.attempt);
      }
    } catch (err) {
      const data = (err as { response?: { data?: { attempt?: ExamAttempt } } })?.response?.data;
      if (data?.attempt) {
        // Question déjà passée côté serveur (temps écoulé) : on se recale.
        showToast(extractErrorMessage(err, t('account.examSubmitError')), 'info');
        setAttempt(data.attempt);
      } else {
        sentQuestionRef.current = null;
        const message = extractErrorMessage(err, t('account.examSubmitError'));
        setError(message);
        showToast(message, 'error');
        // Tentative close entre-temps (temps global écoulé…) : retour à la liste.
        if ((err as { response?: { status?: number } })?.response?.status === 422) {
          setAttempt(null);
          await loadExams();
        }
      }
    } finally {
      setSubmitting(false);
    }
  };

  // Temps global écoulé : remise automatique.
  useEffect(() => {
    if (attempt && globalRemaining !== null && globalRemaining <= 0 && !submitting && !submittedRef.current) {
      void handleSubmit();
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [globalRemaining, attempt, submitting]);

  // Temps de la question écoulé : passage automatique à la suivante.
  useEffect(() => {
    const current = attempt?.sequential ? attempt.questions[0] : undefined;
    if (current && questionRemaining !== null && questionRemaining <= 0 && !submitting) {
      void handleNext(current);
    }
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [questionRemaining, attempt, submitting]);

  const openCorrection = async (attemptId: string) => {
    setLoadingCorrectionId(attemptId);
    setError(null);
    try {
      setCorrection(await clientApi.getExamCorrection(attemptId));
      window.scrollTo({ top: 0, behavior: 'smooth' });
    } catch (err) {
      const message = extractErrorMessage(err, t('account.correctionError'));
      setError(message);
      showToast(message, 'error');
    } finally {
      setLoadingCorrectionId(null);
    }
  };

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

  const renderQuestion = (question: ExamAttemptQuestion, number: number) => {
    const multiple = question.type === 'multiple';
    const selected = answers[question.id] ?? [];
    return (
      <div key={question.id} className="bg-white rounded-xl p-6 shadow-sm border border-gray-100 space-y-3">
        <div className="flex items-start justify-between gap-3">
          <p className="font-medium text-gray-900 whitespace-pre-line">
            {number}. {question.prompt}
          </p>
          <span className="text-xs text-gray-400 whitespace-nowrap">{question.points} pt</span>
        </div>
        <ExamImages images={question.images} />
        <p className="text-xs text-gray-500">{multiple ? t('account.multipleChoice') : t('account.singleChoice')}</p>
        <div className="space-y-2">
          {question.choices.map((choice) => (
            <label
              key={choice.id}
              className="flex items-start gap-3 rounded-lg border border-gray-200 px-3 py-2 text-sm text-gray-700 cursor-pointer hover:bg-gray-50"
            >
              <input
                type={multiple ? 'checkbox' : 'radio'}
                name={`question-${question.id}`}
                checked={selected.includes(choice.id)}
                onChange={() => toggleChoice(question.id, choice.id, multiple)}
                className="mt-0.5 h-4 w-4 accent-brand-500"
              />
              <span className="space-y-2">
                <span className="block">{choice.label}</span>
                <ExamImages images={choice.images} small />
              </span>
            </label>
          ))}
        </div>
      </div>
    );
  };

  if (loading) return <Spinner className="py-20" />;

  if (attempt) {
    const current = attempt.sequential ? attempt.questions[0] : undefined;
    const position = attempt.current_position ?? 1;
    const isLast = position >= attempt.questions_count;

    return (
      <div className="space-y-6">
        <div className="flex flex-wrap items-center justify-between gap-3">
          <div>
            <h1 className="text-2xl font-bold text-gray-900">{attempt.title}</h1>
            {attempt.sequential && (
              <p className="text-sm text-gray-500">
                {t('account.questionProgress', { current: position, total: attempt.questions_count })}
              </p>
            )}
          </div>
          <div className="flex flex-wrap items-center gap-2">
            {questionRemaining !== null && (
              <Badge variant={questionRemaining <= 10 ? 'error' : 'warning'}>
                {t('account.questionTime')} {formatRemaining(questionRemaining)}
              </Badge>
            )}
            {globalRemaining !== null ? (
              <Badge variant={globalRemaining <= 60 ? 'error' : 'brand'}>
                {t('account.remainingTime')} {formatRemaining(globalRemaining)}
              </Badge>
            ) : (
              !attempt.sequential && <Badge variant="neutral">{t('account.noTimeLimit')}</Badge>
            )}
          </div>
        </div>

        {attempt.sequential && <Alert variant="info">{t('account.sequentialNotice')}</Alert>}
        {globalRemaining !== null && globalRemaining <= 0 && <Alert variant="info">{t('account.deadlineReached')}</Alert>}
        {error && <Alert variant="error">{error}</Alert>}

        {attempt.sequential ? (
          current && (
            <>
              {renderQuestion(current, position)}
              <div className="sticky bottom-4 flex justify-end">
                <Button onClick={() => handleNext(current)} isLoading={submitting} disabled={submitting}>
                  {isLast ? t('account.submitExam') : t('account.nextQuestion')}
                </Button>
              </div>
            </>
          )
        ) : (
          <>
            <div className="space-y-4">
              {attempt.questions.map((question, index) => renderQuestion(question, index + 1))}
            </div>
            <div className="sticky bottom-4 flex justify-end">
              <Button onClick={handleSubmit} isLoading={submitting} disabled={submitting}>
                {t('account.submitExam')}
              </Button>
            </div>
          </>
        )}
      </div>
    );
  }

  if (correction) {
    return (
      <div className="space-y-6">
        <div className="flex flex-wrap items-start justify-between gap-3">
          <div>
            <h1 className="text-2xl font-bold text-gray-900">{t('account.correctionTitle', { title: correction.title })}</h1>
            <p className="text-sm text-gray-500">{t('account.attemptNumber', { number: correction.attempt_number })}</p>
          </div>
          <Button variant="outline" onClick={() => setCorrection(null)}>
            {t('account.backToExams')}
          </Button>
        </div>

        <div className="bg-white rounded-xl p-6 shadow-sm border border-gray-100 flex flex-wrap items-center gap-4">
          <p className="text-lg font-bold text-gray-900">
            {t('account.resultPoints', {
              earned: formatPoints(correction.earned_points),
              total: correction.total_points,
              score: correction.score,
            })}
          </p>
          <Badge variant={correction.passed ? 'success' : 'error'}>
            {correction.passed ? t('account.passed') : t('account.failed')}
          </Badge>
          <div className="flex flex-wrap gap-3 text-xs text-gray-500">
            <span className="inline-flex items-center gap-1"><span className="h-3 w-3 rounded bg-green-500" /> {t('account.legendCorrect')}</span>
            <span className="inline-flex items-center gap-1"><span className="h-3 w-3 rounded bg-red-500" /> {t('account.legendWrong')}</span>
          </div>
        </div>

        <div className="space-y-4">
          {correction.questions.map((question, index) => {
            const full = question.earned >= question.points;
            const none = question.earned <= 0;
            return (
              <div key={question.id} className="bg-white rounded-xl p-6 shadow-sm border border-gray-100 space-y-3">
                <div className="flex items-start justify-between gap-3">
                  <p className="font-medium text-gray-900 whitespace-pre-line">
                    {index + 1}. {question.prompt}
                  </p>
                  <Badge variant={full ? 'success' : none ? 'error' : 'warning'}>
                    {formatPoints(question.earned)} / {question.points} pt
                  </Badge>
                </div>
                <ExamImages images={question.images} />
                {!question.answered && <p className="text-xs text-red-600">{t('account.notAnswered')}</p>}
                <div className="space-y-2">
                  {question.choices.map((choice) => {
                    const tone = choice.is_correct
                      ? 'border-green-300 bg-green-50 text-green-800'
                      : choice.chosen
                        ? 'border-red-300 bg-red-50 text-red-800'
                        : 'border-gray-200 text-gray-600';
                    return (
                      <div key={choice.id} className={`flex items-start gap-3 rounded-lg border px-3 py-2 text-sm ${tone}`}>
                        <span className="mt-0.5 w-4 text-center font-bold" aria-hidden="true">
                          {choice.is_correct ? '✓' : choice.chosen ? '✗' : ''}
                        </span>
                        <span className="flex-1 space-y-2">
                          <span className="block">{choice.label}</span>
                          <ExamImages images={choice.images} small />
                        </span>
                        {choice.chosen && (
                          <span className="whitespace-nowrap text-xs font-medium">{t('account.yourAnswer')}</span>
                        )}
                      </div>
                    );
                  })}
                </div>
              </div>
            );
          })}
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
          <p className="text-lg font-bold text-gray-900">
            {typeof result.earned_points === 'number' && typeof result.total_points === 'number'
              ? t('account.resultPoints', {
                  earned: formatPoints(result.earned_points),
                  total: result.total_points,
                  score: result.score,
                })
              : t('account.resultScore', { score: result.score })}
          </p>
          <div className="flex flex-wrap items-center gap-3">
            <Badge variant={result.passed ? 'success' : 'error'}>
              {result.passed ? t('account.passed') : t('account.failed')}
            </Badge>
            {result.correction_available ? (
              <Button size="sm" variant="outline" onClick={() => openCorrection(result.id)} isLoading={loadingCorrectionId === result.id}>
                {t('account.viewCorrection')}
              </Button>
            ) : (
              <span className="text-xs text-gray-500">{t('account.correctionAfterLastAttempt')}</span>
            )}
          </div>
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
                    <dd className="font-medium text-gray-900">
                      {exam.duration_minutes !== null
                        ? t('account.minutesShort', { count: exam.duration_minutes })
                        : t('account.noTimeLimit')}
                    </dd>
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

                {exam.sequential && <p className="text-xs text-gray-500">{t('account.sequentialNotice')}</p>}

                {canStart && (
                  <Button
                    onClick={() => handleStart(exam)}
                    isLoading={startingId === exam.id}
                    disabled={startingId === exam.id}
                    fullWidth
                  >
                    {exam.open_attempt ? t('account.resumeExam') : t('account.startExam')}
                  </Button>
                )}

                {exam.correction_available ? (
                  <div className="flex flex-wrap gap-2">
                    {exam.attempts.map((item) => (
                      <Button
                        key={item.id}
                        size="sm"
                        variant="outline"
                        onClick={() => openCorrection(item.id)}
                        isLoading={loadingCorrectionId === item.id}
                      >
                        {exam.attempts.length > 1
                          ? t('account.viewCorrectionOf', { number: item.attempt_number, score: item.score ?? 0 })
                          : t('account.viewCorrection')}
                      </Button>
                    ))}
                  </div>
                ) : (
                  exam.attempts_used > 0 && (
                    <p className="text-xs text-gray-500">{t('account.correctionAfterLastAttempt')}</p>
                  )
                )}
              </div>
            );
          })}
        </div>
      )}
    </div>
  );
}
