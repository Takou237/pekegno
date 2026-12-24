import { useCallback, useEffect, useState, type FormEvent } from 'react';
import { Link, useLocation, useParams } from 'react-router-dom';
import { useTranslation } from 'react-i18next';
import { ArrowLeft, BarChart3, Check, ClipboardList, Pencil, Plus, Send, Trash2 } from 'lucide-react';
import {
  academyApi,
  type Exam,
  type ExamPayload,
  type ExamQuestionType,
} from '@/api/academy.api';
import type { Course } from '@/types/formation';
import { extractErrorMessage } from '@/api/errors';
import { useAuth } from '@/hooks/useAuth';
import { useToast } from '@/hooks/useToast';
import { canManageExams } from '@/utils/academyPermissions';
import { Button } from '@/components/ui/Button';
import { Badge } from '@/components/ui/Badge';
import { Modal } from '@/components/ui/Modal';
import { Input } from '@/components/ui/Input';
import { Select } from '@/components/ui/Select';
import { Alert } from '@/components/ui/Alert';
import { Checkbox } from '@/components/ui/Checkbox';
import { SkeletonTable } from '@/components/ui/Skeleton';
import { ExamImagesField } from '@/components/academy/ExamImagesField';

interface ChoiceFormState {
  label: string;
  is_correct: boolean;
  images: string[];
}

interface QuestionFormState {
  prompt: string;
  type: ExamQuestionType;
  points: string;
  time_limit_seconds: string;
  images: string[];
  choices: ChoiceFormState[];
}

interface ExamFormState {
  title: string;
  duration_minutes: string;
  default_question_seconds: string;
  pass_score: string;
  max_attempts: string;
  questions: QuestionFormState[];
}

function emptyQuestion(): QuestionFormState {
  return {
    prompt: '',
    type: 'single',
    points: '1',
    time_limit_seconds: '',
    images: [],
    choices: [
      { label: '', is_correct: false, images: [] },
      { label: '', is_correct: false, images: [] },
    ],
  };
}

function emptyForm(): ExamFormState {
  return {
    title: '',
    duration_minutes: '30',
    default_question_seconds: '',
    pass_score: '50',
    max_attempts: '1',
    questions: [emptyQuestion()],
  };
}

export default function CourseExamsPage() {
  const { t } = useTranslation();
  const { user } = useAuth();
  const { showToast } = useToast();
  const { departmentId, courseId } = useParams<{ departmentId: string; courseId: string }>();
  const { pathname } = useLocation();
  const canManage = canManageExams(user);

  const [course, setCourse] = useState<Course | null>(null);
  const [exams, setExams] = useState<Exam[]>([]);
  const [isLoading, setIsLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);

  const [editorOpen, setEditorOpen] = useState(false);
  const [editing, setEditing] = useState<Exam | null>(null);
  const [form, setForm] = useState<ExamFormState>(emptyForm);
  const [formError, setFormError] = useState<string | null>(null);
  const [isSaving, setIsSaving] = useState(false);

  const [publishingId, setPublishingId] = useState<string | null>(null);
  const [publishErrors, setPublishErrors] = useState<Record<string, string>>({});

  const load = useCallback(async () => {
    if (!courseId) return;
    setIsLoading(true);
    setLoadError(null);
    try {
      const [courseData, examsData] = await Promise.all([
        academyApi.getCourse(courseId),
        academyApi.courseExams(courseId),
      ]);
      setCourse(courseData);
      setExams(examsData);
    } catch (error) {
      setLoadError(extractErrorMessage(error, t('common.error')));
    } finally {
      setIsLoading(false);
    }
  }, [courseId, t]);

  useEffect(() => {
    load();
  }, [load]);

  function openCreate() {
    setEditing(null);
    setForm(emptyForm());
    setFormError(null);
    setEditorOpen(true);
  }

  function openEdit(exam: Exam) {
    setEditing(exam);
    setForm({
      title: exam.title,
      duration_minutes: exam.duration_minutes === null ? '' : String(exam.duration_minutes),
      default_question_seconds: exam.default_question_seconds === null ? '' : String(exam.default_question_seconds),
      pass_score: String(exam.pass_score),
      max_attempts: String(exam.max_attempts),
      questions: exam.questions.map((question) => ({
        prompt: question.prompt,
        type: question.type,
        points: String(question.points),
        time_limit_seconds: question.time_limit_seconds === null ? '' : String(question.time_limit_seconds),
        images: question.images ?? [],
        choices: question.choices.map((choice) => ({
          label: choice.label,
          is_correct: choice.is_correct,
          images: choice.images ?? [],
        })),
      })),
    });
    setFormError(null);
    setEditorOpen(true);
  }

  function updateQuestion(index: number, patch: Partial<QuestionFormState>) {
    setForm((prev) => ({
      ...prev,
      questions: prev.questions.map((question, qIndex) =>
        qIndex === index ? { ...question, ...patch } : question,
      ),
    }));
  }

  function setQuestionType(index: number, type: ExamQuestionType) {
    setForm((prev) => ({
      ...prev,
      questions: prev.questions.map((question, qIndex) => {
        if (qIndex !== index) return question;
        if (type === 'single') {
          let kept = false;
          const choices = question.choices.map((choice) => {
            if (!choice.is_correct || kept) {
              return { ...choice, is_correct: false };
            }
            kept = true;
            return choice;
          });
          return { ...question, type, choices };
        }
        return { ...question, type };
      }),
    }));
  }

  function addQuestion() {
    setForm((prev) => ({ ...prev, questions: [...prev.questions, emptyQuestion()] }));
  }

  function removeQuestion(index: number) {
    setForm((prev) => ({ ...prev, questions: prev.questions.filter((_, qIndex) => qIndex !== index) }));
  }

  function updateChoice(questionIndex: number, choiceIndex: number, patch: Partial<ChoiceFormState>) {
    setForm((prev) => ({
      ...prev,
      questions: prev.questions.map((question, qIndex) =>
        qIndex === questionIndex
          ? {
              ...question,
              choices: question.choices.map((choice, cIndex) =>
                cIndex === choiceIndex ? { ...choice, ...patch } : choice,
              ),
            }
          : question,
      ),
    }));
  }

  function toggleChoiceCorrect(questionIndex: number, choiceIndex: number, checked: boolean) {
    setForm((prev) => ({
      ...prev,
      questions: prev.questions.map((question, qIndex) => {
        if (qIndex !== questionIndex) return question;
        return {
          ...question,
          choices: question.choices.map((choice, cIndex) => {
            if (question.type === 'single') {
              return { ...choice, is_correct: checked && cIndex === choiceIndex };
            }
            return cIndex === choiceIndex ? { ...choice, is_correct: checked } : choice;
          }),
        };
      }),
    }));
  }

  function addChoice(questionIndex: number) {
    setForm((prev) => ({
      ...prev,
      questions: prev.questions.map((question, qIndex) =>
        qIndex === questionIndex
          ? { ...question, choices: [...question.choices, { label: '', is_correct: false, images: [] }] }
          : question,
      ),
    }));
  }

  function removeChoice(questionIndex: number, choiceIndex: number) {
    setForm((prev) => ({
      ...prev,
      questions: prev.questions.map((question, qIndex) =>
        qIndex === questionIndex
          ? { ...question, choices: question.choices.filter((_, cIndex) => cIndex !== choiceIndex) }
          : question,
      ),
    }));
  }

  async function handleSubmit(event: FormEvent) {
    event.preventDefault();
    if (!courseId) return;

    const title = form.title.trim();
    // Durée facultative (réunion du 23/12) : vide = pas de chrono global.
    const duration = form.duration_minutes.trim() === '' ? null : Number(form.duration_minutes);
    const passScore = form.pass_score.trim() === '' ? undefined : Number(form.pass_score);
    const maxAttempts = form.max_attempts.trim() === '' ? undefined : Number(form.max_attempts);

    if (!title) {
      setFormError(t('examsPage.titleRequired'));
      return;
    }
    const defaultQuestionSeconds =
      form.default_question_seconds.trim() === '' ? null : Number(form.default_question_seconds);
    if (
      defaultQuestionSeconds !== null &&
      (!Number.isInteger(defaultQuestionSeconds) || defaultQuestionSeconds < 5 || defaultQuestionSeconds > 3600)
    ) {
      setFormError(t('examsPage.timeLimitInvalid'));
      return;
    }
    if (duration !== null && (!Number.isInteger(duration) || duration < 1)) {
      setFormError(t('examsPage.durationInvalid'));
      return;
    }
    if (passScore !== undefined && (Number.isNaN(passScore) || passScore < 0 || passScore > 100)) {
      setFormError(t('examsPage.passScoreInvalid'));
      return;
    }
    if (maxAttempts !== undefined && (!Number.isInteger(maxAttempts) || maxAttempts < 1)) {
      setFormError(t('examsPage.maxAttemptsInvalid'));
      return;
    }
    if (form.questions.length === 0) {
      setFormError(t('examsPage.questionRequired'));
      return;
    }

    for (let qIndex = 0; qIndex < form.questions.length; qIndex++) {
      const question = form.questions[qIndex];
      if (!question.prompt.trim()) {
        setFormError(t('examsPage.questionPromptRequired', { position: qIndex + 1 }));
        return;
      }
      if (question.choices.length < 2) {
        setFormError(t('examsPage.choicesRequired', { position: qIndex + 1 }));
        return;
      }
      if (question.choices.some((choice) => !choice.label.trim())) {
        setFormError(t('examsPage.choiceLabelRequired', { position: qIndex + 1 }));
        return;
      }
      if (!question.choices.some((choice) => choice.is_correct)) {
        setFormError(t('examsPage.correctRequired', { position: qIndex + 1 }));
        return;
      }
      if (question.type === 'single' && question.choices.filter((choice) => choice.is_correct).length > 1) {
        setFormError(t('examsPage.singleCorrectRequired', { position: qIndex + 1 }));
        return;
      }
    }

    const questions = form.questions.map((question) => ({
      prompt: question.prompt.trim(),
      type: question.type,
      points: question.points.trim() === '' ? undefined : Number(question.points),
      time_limit_seconds: question.time_limit_seconds.trim() === '' ? null : Number(question.time_limit_seconds),
      images: question.images,
      choices: question.choices.map((choice) => ({
        label: choice.label.trim(),
        is_correct: choice.is_correct,
        images: choice.images,
      })),
    }));

    const timeInvalid = questions.some(
      (question) =>
        question.time_limit_seconds !== null &&
        (!Number.isInteger(question.time_limit_seconds) ||
          question.time_limit_seconds < 5 ||
          question.time_limit_seconds > 3600),
    );
    if (timeInvalid) {
      setFormError(t('examsPage.timeLimitInvalid'));
      return;
    }

    const pointsInvalid = questions.some(
      (question) => question.points !== undefined && (!Number.isInteger(question.points) || question.points < 1),
    );
    if (pointsInvalid) {
      setFormError(t('examsPage.pointsInvalid'));
      return;
    }

    const payload: ExamPayload = {
      title,
      duration_minutes: duration,
      default_question_seconds: defaultQuestionSeconds,
      pass_score: passScore,
      max_attempts: maxAttempts,
      questions,
    };

    setIsSaving(true);
    setFormError(null);
    try {
      const saved = editing
        ? await academyApi.updateExam(editing.id, payload)
        : await academyApi.createExam(courseId, payload);
      setExams((prev) =>
        editing ? prev.map((exam) => (exam.id === saved.id ? saved : exam)) : [saved, ...prev],
      );
      setEditorOpen(false);
      showToast(t('academy.saved'), 'success');
    } catch (error) {
      setFormError(extractErrorMessage(error, t('common.error')));
    } finally {
      setIsSaving(false);
    }
  }

  async function handlePublish(exam: Exam) {
    setPublishingId(exam.id);
    setPublishErrors((prev) => {
      const next = { ...prev };
      delete next[exam.id];
      return next;
    });
    try {
      const saved = await academyApi.publishExam(exam.id);
      setExams((prev) => prev.map((item) => (item.id === saved.id ? saved : item)));
      showToast(t('examsPage.publishedToast', { title: saved.title }), 'success');
    } catch (error) {
      setPublishErrors((prev) => ({
        ...prev,
        [exam.id]: extractErrorMessage(error, t('common.error')),
      }));
    } finally {
      setPublishingId(null);
    }
  }

  if (isLoading && !course) return <SkeletonTable rows={5} />;

  const backLink = departmentId
    ? `/departments/${departmentId}/courses/${courseId}`
    : pathname.replace(/\/[^/]+\/examens\/?$/, '');

  return (
    <div className="flex flex-col gap-6">
      <div className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <Link
            to={backLink}
            className="mb-2 inline-flex items-center gap-1.5 text-sm text-gray-500 hover:text-brand-600 dark:text-gray-400"
          >
            <ArrowLeft className="h-4 w-4" />
            {t('nav.courses')}
          </Link>
          <h1 className="text-xl font-semibold text-gray-900 dark:text-white">{t('examsPage.title')}</h1>
          <p className="mt-1 text-sm text-gray-500 dark:text-gray-400">
            {course?.name ?? '—'}
            {course?.code ? ` — ${course.code}` : ''}
          </p>
        </div>
        {canManage && (
          <Button onClick={openCreate}>
            <Plus className="h-4 w-4" />
            {t('examsPage.newExam')}
          </Button>
        )}
      </div>

      {loadError && <Alert variant="error">{loadError}</Alert>}

      {exams.length === 0 ? (
        <div className="rounded-2xl border border-gray-100 bg-white p-8 text-center dark:border-gray-800 dark:bg-gray-900">
          <ClipboardList className="mx-auto h-10 w-10 text-gray-300 dark:text-gray-600" />
          <p className="mt-3 text-sm text-gray-500 dark:text-gray-400">{t('examsPage.empty')}</p>
          {canManage && (
            <Button className="mt-4" onClick={openCreate}>
              <Plus className="h-4 w-4" />
              {t('examsPage.newExam')}
            </Button>
          )}
        </div>
      ) : (
        <div className="flex flex-col gap-4">
          {exams.map((exam) => {
            const published = exam.status === 'published';
            return (
              <article
                key={exam.id}
                className="rounded-2xl border border-gray-100 bg-white p-5 dark:border-gray-800 dark:bg-gray-900"
              >
                <div className="flex flex-wrap items-start justify-between gap-3">
                  <div>
                    <div className="flex flex-wrap items-center gap-2">
                      <h2 className="text-base font-semibold text-gray-900 dark:text-white">{exam.title}</h2>
                      <Badge variant={published ? 'success' : 'neutral'}>
                        {published ? t('examsPage.statusPublished') : t('examsPage.statusDraft')}
                      </Badge>
                    </div>
                    <p className="mt-1 text-xs text-gray-500 dark:text-gray-400">
                      {t(exam.duration_minutes === null ? 'examsPage.metaNoDuration' : 'examsPage.meta', {
                        duration: exam.duration_minutes,
                        score: exam.pass_score,
                        attempts: exam.max_attempts,
                        questions: exam.questions.length,
                      })}
                    </p>
                  </div>
                  <div className="flex flex-wrap gap-2">
                    <Link
                      to={`${pathname.replace(/\/$/, '')}/${exam.id}/${/\/exams\/?$/.test(pathname) ? 'results' : 'resultats'}`}
                      className="inline-flex items-center gap-1.5 rounded-lg border border-gray-300 px-3 py-1.5 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:text-gray-200 dark:hover:bg-gray-800"
                    >
                      <BarChart3 className="h-4 w-4" />
                      {t('examResults.open')}
                    </Link>
                  {canManage && !published && (
                    <>
                      <Button variant="outline" size="sm" onClick={() => openEdit(exam)}>
                        <Pencil className="h-4 w-4" />
                        {t('common.edit')}
                      </Button>
                      <Button
                        size="sm"
                        isLoading={publishingId === exam.id}
                        onClick={() => handlePublish(exam)}
                      >
                        <Send className="h-4 w-4" />
                        {t('examsPage.publish')}
                      </Button>
                    </>
                  )}
                  </div>
                </div>

                {publishErrors[exam.id] && (
                  <Alert variant="error" className="mt-3">
                    {publishErrors[exam.id]}
                  </Alert>
                )}

                <details className="mt-4">
                  <summary className="cursor-pointer text-sm font-medium text-brand-600 dark:text-brand-400">
                    {t('examsPage.questionsCount', { count: exam.questions.length })}
                  </summary>
                  <ol className="mt-3 flex flex-col gap-3">
                    {exam.questions.map((question, qIndex) => (
                      <li
                        key={question.id}
                        className="rounded-xl border border-gray-100 p-3 text-sm dark:border-gray-800"
                      >
                        <div className="flex flex-wrap items-start justify-between gap-2">
                          <p className="font-medium text-gray-800 dark:text-gray-100">
                            {qIndex + 1}. {question.prompt}
                          </p>
                          <span className="whitespace-nowrap text-xs text-gray-500 dark:text-gray-400">
                            {question.type === 'single'
                              ? t('examsPage.typeSingle')
                              : t('examsPage.typeMultiple')}{' '}
                            · {question.points} {t('examsPage.pointShort')}
                            {(question.time_limit_seconds ?? exam.default_question_seconds) !== null &&
                              ` · ${t('examsPage.secondsShort', { count: question.time_limit_seconds ?? exam.default_question_seconds ?? 0 })}`}
                          </span>
                        </div>
                        {question.images.length > 0 && (
                          <div className="mt-2 flex flex-wrap gap-2">
                            {question.images.map((url, index) => (
                              <img
                                key={`${url}-${index}`}
                                src={url}
                                alt=""
                                className="h-16 w-24 rounded-lg border border-gray-200 object-cover dark:border-gray-700"
                              />
                            ))}
                          </div>
                        )}
                        <ul className="mt-2 flex flex-col gap-1">
                          {question.choices.map((choice) => (
                            <li key={choice.id} className="flex items-center gap-2 text-gray-600 dark:text-gray-300">
                              {choice.is_correct && <Check className="h-3.5 w-3.5 text-green-600 dark:text-green-400" />}
                              <span className={choice.is_correct ? 'font-medium text-green-700 dark:text-green-400' : ''}>
                                {choice.label}
                              </span>
                              {choice.images.map((url, index) => (
                                <img
                                  key={`${url}-${index}`}
                                  src={url}
                                  alt=""
                                  className="h-8 w-12 rounded border border-gray-200 object-cover dark:border-gray-700"
                                />
                              ))}
                            </li>
                          ))}
                        </ul>
                      </li>
                    ))}
                  </ol>
                </details>
              </article>
            );
          })}
        </div>
      )}

      <Modal
        isOpen={editorOpen}
        onClose={() => setEditorOpen(false)}
        title={editing ? t('examsPage.editExam') : t('examsPage.newExam')}
        maxWidth="max-w-3xl"
      >
        <form onSubmit={handleSubmit} className="flex flex-col gap-4">
          <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <div className="sm:col-span-2">
              <Input
                label={t('examsPage.examTitle')}
                value={form.title}
                onChange={(event) => setForm((prev) => ({ ...prev, title: event.target.value }))}
                required
              />
            </div>
            <Input
              label={t('examsPage.durationOptional')}
              type="number"
              min={1}
              value={form.duration_minutes}
              placeholder={t('examsPage.noLimit')}
              hint={t('examsPage.durationHint')}
              onChange={(event) => setForm((prev) => ({ ...prev, duration_minutes: event.target.value }))}
            />
            <Input
              label={t('examsPage.defaultQuestionTime')}
              type="number"
              min={5}
              max={3600}
              value={form.default_question_seconds}
              placeholder={t('examsPage.noLimit')}
              hint={t('examsPage.defaultQuestionTimeHint')}
              onChange={(event) => setForm((prev) => ({ ...prev, default_question_seconds: event.target.value }))}
            />
            <Input
              label={t('examsPage.passScore')}
              type="number"
              min={0}
              max={100}
              value={form.pass_score}
              onChange={(event) => setForm((prev) => ({ ...prev, pass_score: event.target.value }))}
            />
            <Input
              label={t('examsPage.maxAttempts')}
              type="number"
              min={1}
              value={form.max_attempts}
              onChange={(event) => setForm((prev) => ({ ...prev, max_attempts: event.target.value }))}
            />
          </div>

          <div className="flex items-center justify-between">
            <h3 className="text-sm font-semibold text-gray-800 dark:text-gray-100">{t('examsPage.questions')}</h3>
            <Button type="button" variant="outline" size="sm" onClick={addQuestion}>
              <Plus className="h-4 w-4" />
              {t('examsPage.addQuestion')}
            </Button>
          </div>

          <p className="-mt-2 text-xs text-gray-500 dark:text-gray-400">{t('examsPage.timeLimitHint')}</p>

          {form.questions.map((question, qIndex) => (
            <div
              key={qIndex}
              className="rounded-xl border border-gray-200 p-4 dark:border-gray-800"
            >
              <div className="mb-3 flex items-center justify-between">
                <h4 className="text-sm font-semibold text-gray-700 dark:text-gray-200">
                  {t('examsPage.questionNumber', { number: qIndex + 1 })}
                </h4>
                <button
                  type="button"
                  onClick={() => removeQuestion(qIndex)}
                  disabled={form.questions.length <= 1}
                  className="rounded-lg p-1.5 text-gray-400 hover:bg-error-50 hover:text-error-600 disabled:cursor-not-allowed disabled:opacity-40 dark:hover:bg-gray-800"
                  aria-label={t('examsPage.removeQuestion')}
                >
                  <Trash2 className="h-4 w-4" />
                </button>
              </div>

              <div className="flex flex-col gap-3">
                <div className="flex flex-col gap-1.5">
                  <label
                    htmlFor={`exam-question-${qIndex}`}
                    className="text-sm font-medium text-gray-700 dark:text-gray-300"
                  >
                    {t('examsPage.questionPrompt')}
                  </label>
                  <textarea
                    id={`exam-question-${qIndex}`}
                    rows={2}
                    value={question.prompt}
                    onChange={(event) => updateQuestion(qIndex, { prompt: event.target.value })}
                    className="w-full rounded-lg border border-gray-300 px-4 py-2.5 text-sm text-gray-800 focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-500/30 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-100"
                    required
                  />
                  <ExamImagesField
                    images={question.images}
                    onChange={(images) => updateQuestion(qIndex, { images })}
                  />
                </div>

                <div className="grid grid-cols-1 gap-3 sm:grid-cols-3">
                  <Select
                    label={t('examsPage.questionType')}
                    value={question.type}
                    onChange={(event) => setQuestionType(qIndex, event.target.value as ExamQuestionType)}
                  >
                    <option value="single">{t('examsPage.typeSingle')}</option>
                    <option value="multiple">{t('examsPage.typeMultiple')}</option>
                  </Select>
                  <Input
                    label={t('examsPage.points')}
                    type="number"
                    min={1}
                    value={question.points}
                    onChange={(event) => updateQuestion(qIndex, { points: event.target.value })}
                  />
                  <Input
                    label={t('examsPage.timeLimit')}
                    type="number"
                    min={5}
                    max={3600}
                    value={question.time_limit_seconds}
                    placeholder={
                      form.default_question_seconds.trim() !== ''
                        ? t('examsPage.examDefaultPlaceholder', { count: Number(form.default_question_seconds) })
                        : t('examsPage.noLimit')
                    }
                    onChange={(event) => updateQuestion(qIndex, { time_limit_seconds: event.target.value })}
                  />
                </div>

                <div>
                  <div className="mb-2 flex items-center justify-between">
                    <span className="text-sm font-medium text-gray-700 dark:text-gray-300">
                      {t('examsPage.choices')}
                    </span>
                    <Button type="button" variant="ghost" size="sm" onClick={() => addChoice(qIndex)}>
                      <Plus className="h-4 w-4" />
                      {t('examsPage.addChoice')}
                    </Button>
                  </div>
                  <div className="flex flex-col gap-2">
                    {question.choices.map((choice, cIndex) => (
                      <div key={cIndex} className="flex flex-wrap items-end gap-2">
                        <div className="min-w-0 flex-1">
                          <Input
                            placeholder={t('examsPage.choiceLabel', { letter: String.fromCharCode(65 + cIndex) })}
                            value={choice.label}
                            onChange={(event) => updateChoice(qIndex, cIndex, { label: event.target.value })}
                            aria-label={t('examsPage.choiceLabel', { letter: String.fromCharCode(65 + cIndex) })}
                            required
                          />
                        </div>
                        <div className="flex h-[42px] items-center px-1">
                          <Checkbox
                            label={t('examsPage.correctChoice')}
                            checked={choice.is_correct}
                            onChange={(event) => toggleChoiceCorrect(qIndex, cIndex, event.target.checked)}
                          />
                        </div>
                        <button
                          type="button"
                          onClick={() => removeChoice(qIndex, cIndex)}
                          disabled={question.choices.length <= 2}
                          className="rounded-lg p-2.5 text-gray-400 hover:bg-error-50 hover:text-error-600 disabled:cursor-not-allowed disabled:opacity-40 dark:hover:bg-gray-800"
                          aria-label={t('examsPage.removeChoice')}
                        >
                          <Trash2 className="h-4 w-4" />
                        </button>
                        <div className="basis-full">
                          <ExamImagesField
                            compact
                            images={choice.images}
                            onChange={(images) => updateChoice(qIndex, cIndex, { images })}
                          />
                        </div>
                      </div>
                    ))}
                  </div>
                </div>
              </div>
            </div>
          ))}

          {formError && <Alert variant="error">{formError}</Alert>}

          <div className="flex flex-wrap justify-end gap-2">
            <Button type="button" variant="outline" onClick={() => setEditorOpen(false)}>
              {t('common.cancel')}
            </Button>
            <Button type="submit" isLoading={isSaving}>
              {t('common.save')}
            </Button>
          </div>
        </form>
      </Modal>
    </div>
  );
}
