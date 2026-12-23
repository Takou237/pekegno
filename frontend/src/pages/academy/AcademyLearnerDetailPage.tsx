import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { useNavigate, useParams, useSearchParams } from 'react-router-dom';
import {
  ArrowLeft,
  CalendarDays,
  CalendarClock,
  BookOpen,
  Wallet,
  Clock,
  UserCheck,
  BadgeCheck,
  Mail,
  Phone,
  Globe,
  Users,
  Award,
  CalendarCheck,
  Pencil,
} from 'lucide-react';
import { useTranslation } from 'react-i18next';
import { academyApi, type LearnerEnrollmentItem, type LearnerStats } from '@/api/academy.api';
import { certificatesApi } from '@/api/certificates.api';
import { extractErrorMessage } from '@/api/errors';
import { SkeletonDashboard } from '@/components/ui/Skeleton';
import { Badge } from '@/components/ui/Badge';
import { Button } from '@/components/ui/Button';
import { Input } from '@/components/ui/Input';
import { Modal } from '@/components/ui/Modal';
import { CountryAutocomplete } from '@/components/ui/CountryAutocomplete';
import { useAuth } from '@/hooks/useAuth';
import { useToast } from '@/hooks/useToast';
import { currentLocale } from '@/i18n';
import { formatCurrency } from '@/utils/number';
import type { Certificate } from '@/types/certificate';

function StatCard({
  label,
  value,
  icon,
  tone,
  hint,
}: {
  label: string;
  value: string | number;
  icon: ReactNode;
  tone: string;
  hint?: string;
}) {
  return (
    <div className="rounded-2xl border border-gray-100 bg-white p-4 sm:p-5 dark:border-gray-800 dark:bg-gray-900">
      <div className="flex flex-col items-start gap-2 *:max-w-full sm:flex-row sm:items-center sm:gap-3">
        <div className={`flex h-10 w-10 shrink-0 items-center justify-center rounded-lg ${tone}`}>
          {icon}
        </div>
        <div className="w-full min-w-0">
          <p className="truncate text-lg font-bold sm:text-2xl text-gray-900 dark:text-white">{value}</p>
          <p className="truncate text-sm text-gray-500 dark:text-gray-400">{label}</p>
          {hint && <p className="truncate text-xs text-gray-400 dark:text-gray-500">{hint}</p>}
        </div>
      </div>
    </div>
  );
}

function EnrollmentTable({
  title,
  icon,
  items,
  emptyLabel,
  showEnrolledAt = false,
}: {
  title: string;
  icon: ReactNode;
  items: LearnerEnrollmentItem[];
  emptyLabel: string;
  /** Inscriptions récentes : date d'inscription (ordre du tableau). */
  showEnrolledAt?: boolean;
}) {
  const { t } = useTranslation();

  function statusBadge(status: LearnerEnrollmentItem['status']) {
    if (status === 'completed') return <Badge variant="success">{t('academy.statusCompleted')}</Badge>;
    if (status === 'cancelled') return <Badge variant="error">{t('academy.statusCancelled')}</Badge>;
    if (status === 'pending') return <Badge variant="warning">{t('academy.statusPending')}</Badge>;
    return <Badge variant="brand">{t('academy.statusEnrolled')}</Badge>;
  }

  return (
    <div className="rounded-2xl border border-gray-100 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
      <h2 className="mb-3 flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
        {icon}
        {title}
      </h2>
      {items.length === 0 ? (
        <p className="text-sm text-gray-400">{emptyLabel}</p>
      ) : (
        <div className="overflow-x-auto">
          <table className="w-full text-left text-sm">
            <thead className="border-b border-gray-100 text-xs uppercase text-gray-400 dark:border-gray-800">
              <tr>
                {showEnrolledAt && <th className="pb-2 pr-4 font-medium">{t('academy.enrolledOn')}</th>}
                <th className="pb-2 pr-4 font-medium">{t('nav.courses')}</th>
                <th className="pb-2 pr-4 font-medium">{t('nav.trainers')}</th>
                <th className="pb-2 pr-4 font-medium">{t('academy.sessionDate')}</th>
                <th className="pb-2 font-medium">{t('common.status')}</th>
              </tr>
            </thead>
            <tbody className="divide-y divide-gray-100 dark:divide-gray-800">
              {items.map((item) => (
                <tr key={item.id}>
                  {showEnrolledAt && (
                    <td className="py-2.5 pr-4 text-gray-600 dark:text-gray-300">
                      {item.enrolled_at
                        ? new Date(item.enrolled_at).toLocaleDateString(currentLocale(), { dateStyle: 'short' })
                        : '—'}
                    </td>
                  )}
                  <td className="py-2.5 pr-4 font-medium text-gray-800 dark:text-gray-100">
                    {item.course?.name ?? '—'}
                  </td>
                  <td className="py-2.5 pr-4 text-gray-600 dark:text-gray-300">
                    {item.trainer ?? '—'}
                  </td>
                  <td className="py-2.5 pr-4 text-gray-600 dark:text-gray-300">
                    {item.start_at
                      ? new Date(item.start_at).toLocaleString(currentLocale(), {
                          dateStyle: 'short',
                          timeStyle: 'short',
                        })
                      : '—'}
                  </td>
                  <td className="py-2.5">{statusBadge(item.status)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  );
}

/**
 * Champs éditables d'un apprenant : identiques au formulaire
 * « nouvelle inscription → nouvel apprenant » (composant EnrollmentLearnerField)
 * auquel s'ajoute l'adresse saisie à la création depuis le menu Apprenants.
 */
interface LearnerEditFormState {
  first_name: string;
  last_name: string;
  email: string;
  phone: string;
  country: string;
  city: string;
  address: string;
  nationality: string;
  quartier: string;
  occupation: string;
  is_active: boolean;
}

/** Rôles habilités à modifier une fiche apprenant (métadonnée UI :
 * le backend applique la permission réelle enrollments.modifier). */
const EDITABLE_ROLES = [
  'super-admin',
  'direction-generale', 'directeur',
  'responsable-agence',
  'responsable-departement',
  'commercial',
  'caissier',
];

/**
 * asTrainer : fiche ouverte depuis l'espace formateur — lecture seule, limitée
 * aux sessions du formateur connecté.
 */
export default function AcademyLearnerDetailPage({ asTrainer = false }: { asTrainer?: boolean } = {}) {
  const { t } = useTranslation();
  const navigate = useNavigate();
  const { learnerId } = useParams<{ learnerId: string }>();
  const [searchParams] = useSearchParams();
  // Fiche ouverte depuis l'onglet Apprenants d'une formation précise
  // (?course_id=...) : tout ce qui suit ne concerne que cette formation.
  const courseId = searchParams.get('course_id') || '';
  const [data, setData] = useState<LearnerStats | null>(null);
  const [isLoading, setIsLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [certificates, setCertificates] = useState<Certificate[]>([]);
  const { user: currentUser } = useAuth();
  const { showToast } = useToast();

  // === Édition de la fiche apprenant ===
  const [editOpen, setEditOpen] = useState(false);
  const [editForm, setEditForm] = useState<LearnerEditFormState | null>(null);
  const [editError, setEditError] = useState<string | null>(null);
  const [isSaving, setIsSaving] = useState(false);
  const canEdit = !asTrainer && EDITABLE_ROLES.includes(currentUser?.role?.name ?? '');

  function openEdit() {
    if (!data) return;
    const { learner } = data;
    setEditForm({
      first_name: learner.first_name ?? '',
      last_name: learner.last_name ?? '',
      email: learner.email ?? '',
      phone: learner.phone ?? '',
      country: learner.country ?? '',
      city: learner.city ?? '',
      address: learner.address ?? '',
      nationality: learner.nationality ?? '',
      quartier: learner.quartier ?? '',
      occupation: learner.occupation ?? '',
      is_active: learner.is_active,
    });
    setEditError(null);
    setEditOpen(true);
  }

  function setEditField<K extends keyof LearnerEditFormState>(key: K, value: LearnerEditFormState[K]) {
    setEditForm((prev) => (prev ? ({ ...prev, [key]: value } as LearnerEditFormState) : prev));
  }

  async function handleEditSave(event: FormEvent) {
    event.preventDefault();
    if (!data || !editForm || !learnerId) return;
    if (!editForm.first_name.trim() || !editForm.last_name.trim()) {
      setEditError(t('academy.newLearnerRequired'));
      return;
    }
    setIsSaving(true);
    setEditError(null);
    // Les 9 champs du bloc « nouvel apprenant » : un champ laissé vide efface
    // la donnée (transmit comme null) sauf prénom/nom jamais vides.
    try {
      const updated = await academyApi.updateLearner(learnerId, {
        first_name: editForm.first_name.trim(),
        last_name: editForm.last_name.trim(),
        email: editForm.email.trim() || null,
        phone: editForm.phone.trim() || null,
        country: editForm.country.trim() || null,
        city: editForm.city.trim() || null,
        address: editForm.address.trim() || null,
        nationality: editForm.nationality.trim() || null,
        quartier: editForm.quartier.trim() || null,
        occupation: editForm.occupation.trim() || null,
        is_active: editForm.is_active,
      });
      setData((prev) => (prev ? { ...prev, learner: { ...prev.learner, ...updated } } : prev));
      showToast(t('academy.learnerUpdated'), 'success');
      setEditOpen(false);
    } catch (error) {
      setEditError(extractErrorMessage(error, t('academy.saveFailed')));
    } finally {
      setIsSaving(false);
    }
  }

  useEffect(() => {
    if (!learnerId) return;
    let active = true;
    setIsLoading(true);
    setLoadError(null);
    Promise.all([
      academyApi.learnerStats(learnerId, courseId, asTrainer),
      certificatesApi
        .list({ learner_user_id: learnerId, course_id: courseId || undefined, per_page: 50 })
        .catch(() => ({ data: [] as Certificate[], current_page: 1, last_page: 1, per_page: 50, total: 0 })),
    ])
      .then(([statsRes, certRes]) => {
        if (!active) return;
        setData(statsRes);
        setCertificates(certRes.data as Certificate[]);
      })
      .catch((error) => {
        if (active) setLoadError(extractErrorMessage(error, t('academy.loadFailed')));
      })
      .finally(() => { if (active) setIsLoading(false); });
    return () => { active = false; };
  }, [learnerId, courseId, asTrainer, t]);

  if (isLoading) return <SkeletonDashboard />;

  if (loadError || !data) {
    return (
      <div className="flex flex-col gap-4">
        <button
          type="button"
          onClick={() => navigate(-1)}
          className="flex w-fit items-center gap-2 text-sm text-gray-500 hover:text-brand-600 dark:text-gray-400"
        >
          <ArrowLeft className="h-4 w-4" />
          {t('nav.learners')}
        </button>
        <p className="text-sm text-error-500">{loadError ?? t('academy.loadFailed')}</p>
      </div>
    );
  }

  const { learner, stats } = data;
  const fullName =
    [learner.first_name, learner.last_name].filter(Boolean).join(' ') || learner.email;
  const initials =
    [learner.first_name, learner.last_name]
      .filter((part): part is string => Boolean(part))
      .map((part) => part.charAt(0).toUpperCase())
      .join('')
      .slice(0, 2) || '?';

  const statusBars = [
    { key: 'enrolled' as const, label: t('academy.statusEnrolled'), color: 'bg-brand-500' },
    { key: 'completed' as const, label: t('academy.statusCompleted'), color: 'bg-success-500' },
    { key: 'cancelled' as const, label: t('academy.statusCancelled'), color: 'bg-error-500' },
  ];

  return (
    <div className="flex flex-col gap-6">
      <button
        type="button"
        onClick={() => navigate(-1)}
        className="flex w-fit items-center gap-2 text-sm text-gray-500 hover:text-brand-600 dark:text-gray-400"
      >
        <ArrowLeft className="h-4 w-4" />
        {t('nav.learners')}
      </button>

      {courseId && (
        <div className="rounded-xl border border-brand-100 bg-brand-50 px-4 py-2.5 text-sm text-brand-700 dark:border-brand-500/20 dark:bg-brand-500/10 dark:text-brand-300">
          {t('academy.scopedToCourse', {
            course: stats.courses_progress?.[0]?.course_name ?? '',
          })}
        </div>
      )}

      {/* Profil apprenant */}
      <div className="rounded-2xl border border-gray-100 bg-white p-6 dark:border-gray-800 dark:bg-gray-900">
        <div className="flex flex-wrap items-center gap-4">
          <span className="flex h-14 w-14 shrink-0 items-center justify-center rounded-full bg-sky-50 text-lg font-semibold text-sky-600 dark:bg-sky-500/10 dark:text-sky-300">
            {initials}
          </span>
          <div className="min-w-0 flex-1">
            <div className="flex flex-wrap items-center gap-2">
              <h1 className="text-xl font-semibold text-gray-900 dark:text-white">{fullName}</h1>
              {learner.client_number && (
                <Badge variant="neutral">{learner.client_number}</Badge>
              )}
              {learner.is_active ? (
                <Badge variant="success">
                  <BadgeCheck className="mr-1 h-3 w-3" />
                  {t('common.active')}
                </Badge>
              ) : (
                <Badge variant="neutral">{t('common.inactive')}</Badge>
              )}
            </div>
            <div className="mt-1 flex flex-wrap items-center gap-x-4 gap-y-1 text-sm text-gray-500 dark:text-gray-400">
              <span className="flex items-center gap-1.5">
                <Mail className="h-3.5 w-3.5" />
                {learner.email}
              </span>
              {learner.phone && (
                <span className="flex items-center gap-1.5">
                  <Phone className="h-3.5 w-3.5" />
                  {learner.phone}
                </span>
              )}
              {learner.country && (
                <span className="flex items-center gap-1.5">
                  <Globe className="h-3.5 w-3.5" />
                  {learner.country}
                </span>
              )}
              {learner.created_at && (
                <span className="flex items-center gap-1.5 text-xs text-gray-400">
                  <CalendarCheck className="h-3.5 w-3.5" />
                  {t('academy.memberSince')} {new Date(learner.created_at).toLocaleDateString(currentLocale(), { dateStyle: 'medium' })}
                </span>
              )}
            </div>
          </div>
          {canEdit && (
            <Button variant="outline" size="sm" onClick={openEdit} className="shrink-0">
              <Pencil className="h-4 w-4" />
              {t('common.edit')}
            </Button>
          )}
        </div>
      </div>

      {/* Modal d'édition de l'apprenant : mêmes champs qu'à la création */}
      <Modal isOpen={editOpen} onClose={() => setEditOpen(false)} title={t('academy.editLearner')} maxWidth="max-w-2xl">
        {editForm && (
          <form onSubmit={handleEditSave} className="flex flex-col gap-3">
            <p className="text-xs text-gray-400 dark:text-gray-500">{t('academy.editLearnerHint')}</p>
            <div className="grid grid-cols-2 gap-3">
              <Input
                label={t('common.firstName')}
                required
                value={editForm.first_name}
                onChange={(e) => setEditField('first_name', e.target.value)}
              />
              <Input
                label={t('common.lastName')}
                required
                value={editForm.last_name}
                onChange={(e) => setEditField('last_name', e.target.value)}
              />
            </div>
            <Input
              label={t('common.email')}
              type="email"
              value={editForm.email}
              onChange={(e) => setEditField('email', e.target.value)}
            />
            <div className="grid grid-cols-2 gap-3">
              <Input
                label={t('common.phone')}
                value={editForm.phone}
                onChange={(e) => setEditField('phone', e.target.value)}
              />
              <CountryAutocomplete
                label={t('common.country')}
                value={editForm.country}
                onChange={(value) => setEditField('country', value)}
              />
            </div>
            <div className="grid grid-cols-2 gap-3">
              <Input
                label={t('common.city')}
                value={editForm.city}
                onChange={(e) => setEditField('city', e.target.value)}
              />
              <Input
                label={t('common.nationality')}
                value={editForm.nationality}
                onChange={(e) => setEditField('nationality', e.target.value)}
              />
            </div>
            <div className="grid grid-cols-2 gap-3">
              <Input
                label={t('common.address')}
                value={editForm.address}
                onChange={(e) => setEditField('address', e.target.value)}
              />
              <Input
                label={t('common.quartier')}
                value={editForm.quartier}
                onChange={(e) => setEditField('quartier', e.target.value)}
              />
            </div>
            <Input
              label={t('common.occupation')}
              value={editForm.occupation}
              onChange={(e) => setEditField('occupation', e.target.value)}
            />
            <div className="grid grid-cols-2 gap-3">
              <label className="flex flex-col gap-1.5 text-sm font-medium text-gray-700 dark:text-gray-300">
                <span>{t('common.active')}</span>
                <span className="h-px" />
                <span className="flex items-center gap-2 text-sm text-gray-600 dark:text-gray-400">
                  <input
                    type="checkbox"
                    checked={editForm.is_active}
                    onChange={(e) => setEditField('is_active', e.target.checked)}
                    className="h-4 w-4 rounded border-gray-300 text-brand-600 focus:ring-brand-500"
                  />
                  {editForm.is_active ? t('common.active') : t('common.inactive')}
                </span>
              </label>
            </div>
            {editError && <p className="text-sm text-error-500">{editError}</p>}
            <div className="mt-2 flex items-center justify-end gap-2">
              <Button type="button" variant="outline" onClick={() => setEditOpen(false)} disabled={isSaving}>
                {t('common.cancel')}
              </Button>
              <Button type="submit" disabled={isSaving || !editForm.first_name.trim() || !editForm.last_name.trim()}>
                {t('common.save')}
              </Button>
            </div>
          </form>
        )}
      </Modal>

      {/* KPIs */}
      <div className="grid grid-cols-2 gap-3 sm:gap-4 xl:grid-cols-5">
        <StatCard
          label={t('academy.enrollmentsTotal')}
          value={stats.enrollments_total}
          icon={<CalendarDays className="h-5 w-5" />}
          tone="bg-brand-50 text-brand-600 dark:bg-brand-500/10 dark:text-brand-400"
        />
        <StatCard
          label={t('academy.coursesTaken')}
          value={stats.courses_unique}
          icon={<BookOpen className="h-5 w-5" />}
          tone="bg-purple-50 text-purple-600 dark:bg-purple-500/10 dark:text-purple-400"
        />
        <StatCard
          label={t('academy.trainersUnique')}
          value={stats.trainers_unique ?? '—'}
          icon={<Users className="h-5 w-5" />}
          tone="bg-indigo-50 text-indigo-600 dark:bg-indigo-500/10 dark:text-indigo-400"
        />
        <StatCard
          label={t('academy.sessionsUpcoming')}
          value={stats.sessions_upcoming}
          icon={<CalendarClock className="h-5 w-5" />}
          tone="bg-sky-50 text-sky-600 dark:bg-sky-500/10 dark:text-sky-400"
        />
        <StatCard
          label={t('academy.learnerPaid')}
          value={formatCurrency(stats.total_paid)}
          hint={t('academy.totalInvoicedHint', { amount: formatCurrency(stats.total_invoiced) })}
          icon={<Wallet className="h-5 w-5" />}
          tone="bg-emerald-50 text-emerald-600 dark:bg-emerald-500/10 dark:text-emerald-400"
        />
      </div>

      {/* Métriques détaillées + barres de progression */}
      <div className="rounded-2xl border border-gray-100 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
        <h2 className="mb-4 text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
          {t('academy.metricsTitle')}
        </h2>
        <div className="grid grid-cols-2 gap-4 sm:grid-cols-4">
          <div>
            <p className="flex items-center gap-1.5 text-xs uppercase text-gray-400">
              <BadgeCheck className="h-3.5 w-3.5" />
              {t('academy.enrollmentsCompleted')}
            </p>
            <p className="mt-1 text-xl font-bold text-gray-900 dark:text-white">
              {stats.enrollments_by_status.completed}
            </p>
          </div>
          <div>
            <p className="flex items-center gap-1.5 text-xs uppercase text-gray-400">
              <UserCheck className="h-3.5 w-3.5" />
              {t('academy.attendanceCount')}
            </p>
            <p className="mt-1 text-xl font-bold text-gray-900 dark:text-white">
              {stats.attendance_count}
            </p>
          </div>
          <div>
            <p className="flex items-center gap-1.5 text-xs uppercase text-gray-400">
              <BadgeCheck className="h-3.5 w-3.5" />
              {t('academy.completionRate')}
            </p>
            <p className="mt-1 text-xl font-bold text-gray-900 dark:text-white">
              {stats.completion_rate}%
            </p>
          </div>
          <div>
            <p className="flex items-center gap-1.5 text-xs uppercase text-gray-400">
              <Clock className="h-3.5 w-3.5" />
              {t('academy.hoursCompleted')}
            </p>
            <p className="mt-1 text-xl font-bold text-gray-900 dark:text-white">
              {stats.hours_completed} {t('academy.hours')}
            </p>
          </div>
        </div>

        <div className="mt-5 flex flex-col gap-2.5">
          {statusBars.map(({ key, label, color }) => {
            const count = stats.enrollments_by_status[key] ?? 0;
            const percent =
              stats.enrollments_total > 0 ? Math.round((count / stats.enrollments_total) * 100) : 0;
            return (
              <div key={key} className="flex items-center gap-3">
                <span className="w-24 shrink-0 text-xs text-gray-500 dark:text-gray-400">{label}</span>
                <div className="h-2 flex-1 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-800">
                  <div className={`h-full rounded-full ${color}`} style={{ width: `${percent}%` }} />
                </div>
                <span className="w-8 shrink-0 text-right text-xs font-medium text-gray-700 dark:text-gray-200">
                  {count}
                </span>
              </div>
            );
          })}
        </div>
      </div>

      {/* Progression par formation */}
      <div className="rounded-2xl border border-gray-100 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
        <h2 className="mb-4 flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
          <BookOpen className="h-4 w-4" />
          {t('academy.progressByCourse')}
        </h2>
        {stats.courses_progress && stats.courses_progress.length === 0 ? (
          <p className="text-sm text-gray-400">{t('academy.noCourseProgress')}</p>
        ) : (
          <div className="flex flex-col gap-4">
            {(stats.courses_progress ?? []).map((course) => (
              <div key={course.course_id}>
                <div className="mb-1.5 flex items-center justify-between gap-3">
                  <span className="text-sm font-medium text-gray-800 dark:text-gray-100">
                    {course.course_name}
                    <span className="ml-2 font-mono text-xs font-normal text-gray-400">{course.course_code}</span>
                  </span>
                  <span className="text-xs font-semibold text-brand-600 dark:text-brand-300">
                    {course.progress_percent}%
                    <span className="ml-1 font-normal text-gray-400">
                      {t('academy.progressSeances', { present: course.completed_slots, total: course.total_slots })}
                    </span>
                  </span>
                </div>
                <div className="h-2.5 w-full overflow-hidden rounded-full bg-gray-100 dark:bg-gray-800">
                  <div
                    className={`h-full rounded-full transition-all ${
                      course.progress_percent >= 100 ? 'bg-success-500' : 'bg-brand-500'
                    }`}
                    style={{ width: `${Math.min(course.progress_percent, 100)}%` }}
                  />
                </div>
              </div>
            ))}
          </div>
        )}
      </div>

      {/* Certificats obtenus */}
      <div className="rounded-2xl border border-gray-100 bg-white p-5 dark:border-gray-800 dark:bg-gray-900">
        <h2 className="mb-3 flex items-center gap-2 text-sm font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
          <Award className="h-4 w-4" />
          {t('certificates.title')} ({certificates.length})
        </h2>
        {certificates.length === 0 ? (
          <p className="text-sm text-gray-400">{t('academy.noCertificates')}</p>
        ) : (
          <div className="flex flex-wrap gap-2">
            {certificates.map((cert) => (
              <div
                key={cert.id}
                className="flex items-center gap-2 rounded-xl border border-green-200 bg-green-50 px-3 py-2 dark:border-green-700/50 dark:bg-green-900/20"
              >
                <Award className="h-4 w-4 text-green-600 dark:text-green-400" />
                <div>
                  <p className="text-xs font-semibold text-green-700 dark:text-green-300">
                    {cert.enrollment?.course?.name ?? cert.number}
                  </p>
                  <p className="text-[10px] text-green-600/70 dark:text-green-400/70">
                    {cert.number} · {new Date(cert.issued_on).toLocaleDateString(currentLocale(), { dateStyle: 'medium' })}
                    {cert.mention && ` · ${cert.mention}`}
                  </p>
                </div>
              </div>
            ))}
          </div>
        )}
      </div>

      <EnrollmentTable
        title={t('academy.upcomingSessions')}
        icon={<CalendarClock className="h-4 w-4" />}
        items={data.upcoming_sessions}
        emptyLabel={t('academy.noUpcomingSessions')}
      />

      <EnrollmentTable
        title={t('academy.recentEnrollments')}
        icon={<CalendarDays className="h-4 w-4" />}
        items={data.recent_enrollments}
        emptyLabel={t('academy.noEnrollments')}
        showEnrolledAt
      />
    </div>
  );
}
