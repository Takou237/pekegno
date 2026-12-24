import { client } from './client';
import type {
  Paginated,
  Course,
  CoursePayload,
  CourseListParams,
  CoursePromotion,
  CoursePromotionPayload,
  CoursePromotionType,
  Trainer,
  TrainerPayload,
  TrainerCandidate,
  TrainerCandidatesResult,
  EnrollmentStatus,
  Learner,
  SessionStatus,
  TrainingSession,
  SessionPayload,
  TrainerSessionItem,
  TrainerStats,
  LearnerEnrollmentItem,
  LearnerStats,
  CourseProgressItem,
  CourseModule,
  CourseModulePayload,
  FormationEnrollment,
  FormationEnrollmentPayload,
  LearnerObservation as LearnerObservationItem,
  SellerProfile,
} from '@/types/formation';
import type {
  ExecutionStatus,
  TrainerRealization,
  TrainerRealizationPage,
} from '@/types/agencyDepartment';

export type {
  Paginated,
  Course,
  CoursePayload,
  CourseListParams,
  CoursePromotion,
  CoursePromotionPayload,
  CoursePromotionType,
  Trainer,
  TrainerPayload,
  TrainerCandidate,
  TrainerCandidatesResult,
  EnrollmentStatus,
  Learner,
  SessionStatus,
  TrainingSession,
  SessionPayload,
  TrainerSessionItem,
  TrainerStats,
  LearnerEnrollmentItem,
  LearnerStats,
  CourseProgressItem,
  CourseModule,
  CourseModulePayload,
  FormationEnrollment,
  FormationEnrollmentPayload,
  LearnerObservationItem,
  SellerProfile,
};

export interface SessionModuleTrainerRow {
  course_module_id: string;
  name: string;
  trainer: { id: string; first_name: string; last_name: string; email: string | null } | null;
}

export interface CourseSessionFeedbackRow {
  session_id: string;
  start_at: string | null;
  trainer_name: string | null;
  validations_count: number;
  expected_count: number;
  average_satisfaction: number | null;
  not_validated: { learner_name: string }[];
}

export interface CourseSessionFeedbackObservation {
  session_id: string;
  learner_name: string;
  content: string;
  satisfaction: number;
  validated_at: string | null;
}

export interface CourseSessionFeedback {
  average_satisfaction: number | null;
  course?: { id: string; name: string; code: string };
  sessions: CourseSessionFeedbackRow[];
  observations: CourseSessionFeedbackObservation[];
}

export type ExamStatus = 'draft' | 'published';
export type ExamQuestionType = 'single' | 'multiple';

export interface ExamChoice {
  id: string;
  position: number;
  label: string;
  images: string[];
  is_correct: boolean;
}

export interface ExamQuestion {
  id: string;
  position: number;
  prompt: string;
  type: ExamQuestionType;
  points: number;
  time_limit_seconds: number | null;
  images: string[];
  choices: ExamChoice[];
}

export interface Exam {
  id: string;
  course_id: string;
  title: string;
  duration_minutes: number | null;
  default_question_seconds: number | null;
  pass_score: number;
  max_attempts: number;
  status: ExamStatus;
  questions: ExamQuestion[];
  created_at: string | null;
}

export interface ExamChoicePayload {
  label: string;
  is_correct: boolean;
  images?: string[];
}

export interface ExamQuestionPayload {
  prompt: string;
  type: ExamQuestionType;
  points?: number;
  time_limit_seconds?: number | null;
  images?: string[];
  choices: ExamChoicePayload[];
}

export interface ExamPayload {
  title: string;
  duration_minutes: number | null;
  default_question_seconds?: number | null;
  pass_score?: number;
  max_attempts?: number;
  questions: ExamQuestionPayload[];
}

export type ExamLearnerStatus = 'passed' | 'failed' | 'in_progress' | 'not_taken';

export interface ExamResultAttempt {
  id: string;
  attempt_number: number;
  score: number | null;
  earned_points: number | null;
  passed: boolean | null;
  started_at: string | null;
  submitted_at: string | null;
}

export interface ExamResultLearner {
  enrollment_id: string;
  enrollment_status: string;
  learner: { id: string | null; name: string; email: string | null };
  sessions: { id: string; label: string }[];
  status: ExamLearnerStatus;
  attempts_used: number;
  max_attempts: number;
  best_score: number | null;
  best_points: number | null;
  last_attempt_at: string | null;
  attempts: ExamResultAttempt[];
}

export interface ExamResultQuestion {
  id: string;
  position: number;
  prompt: string;
  type: ExamQuestionType;
  points: number;
  copies: number;
  answered: number;
  correct_rate: number | null;
  average_earned: number | null;
}

export interface ExamResults {
  exam: {
    id: string;
    title: string;
    course_id: string;
    course_name: string | null;
    status: ExamStatus;
    pass_score: number;
    max_attempts: number;
    total_points: number;
    questions_count: number;
  };
  sessions: { id: string; label: string }[];
  stats: {
    enrolled: number;
    taken: number;
    passed: number;
    failed: number;
    in_progress: number;
    not_taken: number;
    pass_rate: number | null;
    average_best_score: number | null;
    average_best_points: number | null;
    submitted_attempts: number;
  };
  questions: ExamResultQuestion[];
  learners: ExamResultLearner[];
}

export interface ExamAttemptReview {
  id: string;
  exam_id: string;
  title: string;
  learner: { id: string | null; name: string; email: string | null };
  attempt_number: number;
  in_progress: boolean;
  score: number | null;
  passed: boolean | null;
  pass_score: number;
  earned_points: number;
  total_points: number;
  started_at: string | null;
  submitted_at: string | null;
  questions: {
    id: string;
    position: number;
    prompt: string;
    type: ExamQuestionType;
    points: number;
    images: string[];
    earned: number;
    answered: boolean;
    choices: { id: string; position: number; label: string; images: string[]; is_correct: boolean; chosen: boolean }[];
  }[];
}

export const academyApi = {
  async courses(params: CourseListParams = {}): Promise<Paginated<Course>> {
    const { data } = await client.get<Paginated<Course>>('/courses', { params });
    return data;
  },

  async getCourse(id: string): Promise<Course> {
    const { data } = await client.get<{ data: Course }>(`/courses/${id}`);
    return (data as { data?: Course }).data ?? (data as unknown as Course);
  },

  async createCourse(payload: CoursePayload): Promise<Course> {
    const { data } = await client.post<{ data: Course }>('/courses', payload);
    return data.data ?? (data as unknown as Course);
  },

  /** `warnings` : copies conservées malgré un pays décoché, car elles ont des inscrits (P8). */
  async updateCourse(id: string, payload: Partial<CoursePayload>): Promise<Course & { warnings?: string[] }> {
    const { data } = await client.put<{ data?: Course; warnings?: string[] }>(`/courses/${id}`, payload);
    const course = data.data ?? (data as unknown as Course);
    return { ...course, warnings: data.warnings };
  },

  /** Pays où cette formation est déployée (pré-coche le sélecteur en modification). */
  async courseDeployments(id: string): Promise<string[]> {
    const { data } = await client.get<{ country_ids: string[] }>(`/courses/${id}/deployments`);
    return data.country_ids;
  },

  async removeCourse(id: string): Promise<void> {
    await client.delete(`/courses/${id}`);
  },

  async trainers(
    params: { agency_id?: string; search?: string; is_active?: boolean; per_page?: number; page?: number } = {},
  ): Promise<Paginated<Trainer>> {
    const { data } = await client.get<Paginated<Trainer>>('/trainers', { params });
    return data;
  },

  async createTrainer(payload: TrainerPayload): Promise<Trainer> {
    const { data } = await client.post<{ data: Trainer }>('/trainers', payload);
    return data.data ?? (data as unknown as Trainer);
  },

  async updateTrainer(id: string, payload: Partial<TrainerPayload>): Promise<Trainer> {
    const { data } = await client.put<{ data: Trainer }>(`/trainers/${id}`, payload);
    return data.data ?? (data as unknown as Trainer);
  },

  async removeTrainer(id: string): Promise<void> {
    await client.delete(`/trainers/${id}`);
  },

  /** Personnes assignables à une session : comptes internes + profils externes. */
  async trainerCandidates(
    params: { agency_id?: string; search?: string; role?: string; per_page?: number } = {},
  ): Promise<TrainerCandidatesResult> {
    const { data } = await client.get<TrainerCandidatesResult>('/trainers/candidates', { params });
    return data;
  },

  async availableUsers(params: { agency_id?: string } = {}): Promise<
    { id: string; first_name: string | null; last_name: string | null; email: string; is_active: boolean; role?: string | null }[]
  > {
    const { data } = await client.get('/trainers/available-users', { params });
    return Array.isArray(data) ? data : [];
  },

  async linkTrainerUser(trainerId: string, userId: string): Promise<Trainer> {
    const { data } = await client.post<{ data: Trainer }>(`/trainers/${trainerId}/link-user`, {
      user_id: userId,
    });
    return data.data ?? (data as unknown as Trainer);
  },

  /** as_trainer : espace formateur, uniquement les apprenants des sessions du formateur connecté. */
  async learners(params: { agency_id?: string; status?: string; search?: string; course_id?: string; session_id?: string; as_trainer?: boolean; per_page?: number; page?: number } = {}): Promise<Paginated<Learner>> {
    const { data } = await client.get<Paginated<Learner>>('/learners', { params });
    return data;
  },

  async sessions(
    params: { agency_id?: string; course_id?: string; status?: string; per_page?: number; page?: number } = {},
  ): Promise<Paginated<TrainingSession>> {
    const { data } = await client.get<Paginated<TrainingSession>>('/training-sessions', { params });
    return data;
  },

  async createSession(payload: SessionPayload): Promise<TrainingSession> {
    const { data } = await client.post<{ data: TrainingSession }>('/training-sessions', payload);
    return data.data ?? (data as unknown as TrainingSession);
  },

  async updateSession(id: string, payload: Partial<SessionPayload>): Promise<TrainingSession> {
    const { data } = await client.put<{ data: TrainingSession }>(`/training-sessions/${id}`, payload);
    return data.data ?? (data as unknown as TrainingSession);
  },

  async removeSession(id: string): Promise<void> {
    await client.delete(`/training-sessions/${id}`);
  },

  async trainerStats(trainerId: string): Promise<TrainerStats> {
    const { data } = await client.get<TrainerStats>(`/trainers/${trainerId}/stats`);
    return data;
  },

  async myTrainerStats(): Promise<TrainerStats> {
    const { data } = await client.get<TrainerStats>('/trainers/me/stats');
    return data;
  },

  /** Réalisations de production assignées au formateur pour le pôle studio. */
  async myRealizations(
    params: { status?: ExecutionStatus; overdue?: boolean; per_page?: number; page?: number } = {},
  ): Promise<TrainerRealizationPage> {
    const { data } = await client.get<TrainerRealizationPage>('/trainers/me/realizations', { params });
    return data;
  },

  async updateMyRealization(
    executionId: string,
    payload: {
      status?: ExecutionStatus;
      done_at?: string | null;
      proof_url?: string | null;
      proof_file?: string | null;
      actual_cost?: number | null;
      note?: string | null;
    },
  ): Promise<TrainerRealization> {
    const { data } = await client.put<TrainerRealization>(
      `/trainers/me/realizations/${executionId}`,
      payload,
    );
    return data;
  },

  async updateLearner(
    learnerId: string,
    payload: {
      first_name?: string;
      last_name?: string;
      email?: string | null;
      phone?: string | null;
      country?: string | null;
      city?: string | null;
      nationality?: string | null;
      address?: string | null;
      quartier?: string | null;
      occupation?: string | null;
      is_active?: boolean;
    },
  ): Promise<LearnerStats['learner']> {
    const { data } = await client.put<{ data: LearnerStats['learner'] & { created_at?: string | null } }>(
      `/learners/${learnerId}`,
      payload,
    );
    return data.data ?? (data as unknown as LearnerStats['learner']);
  },

  async learnerStats(learnerId: string, courseId?: string, asTrainer = false): Promise<LearnerStats> {
    const { data } = await client.get<LearnerStats>(`/learners/${learnerId}/stats`, {
      params: { course_id: courseId || undefined, as_trainer: asTrainer ? 1 : undefined },
    });
    return data;
  },

  // === Modules ===
  async modules(courseId: string, trainingSessionId?: string): Promise<CourseModule[]> {
    const { data } = await client.get<CourseModule[]>(`/courses/${courseId}/modules`, {
      params: trainingSessionId ? { training_session_id: trainingSessionId } : undefined,
    });
    return data;
  },

  // Formateur de chaque module, pour UNE session.
  async sessionModuleTrainers(sessionId: string): Promise<SessionModuleTrainerRow[]> {
    const { data } = await client.get<SessionModuleTrainerRow[]>(`/training-sessions/${sessionId}/module-trainers`);
    return data;
  },

  async updateSessionModuleTrainers(
    sessionId: string,
    assignments: { course_module_id: string; trainer_id: string | null }[],
  ): Promise<SessionModuleTrainerRow[]> {
    const { data } = await client.put<SessionModuleTrainerRow[]>(`/training-sessions/${sessionId}/module-trainers`, { assignments });
    return data;
  },

  async createModule(courseId: string, payload: CourseModulePayload): Promise<CourseModule> {
    const { data } = await client.post<CourseModule>(`/courses/${courseId}/modules`, payload);
    return data;
  },

  async updateModule(courseId: string, moduleId: string, payload: Partial<CourseModulePayload>): Promise<CourseModule> {
    const { data } = await client.put<CourseModule>(`/courses/${courseId}/modules/${moduleId}`, payload);
    return data;
  },

  async removeModule(courseId: string, moduleId: string): Promise<void> {
    await client.delete(`/courses/${courseId}/modules/${moduleId}`);
  },

  async reorderModules(courseId: string, order: string[]): Promise<CourseModule[]> {
    const { data } = await client.put<CourseModule[]>(`/courses/${courseId}/modules/reorder`, { order });
    return data;
  },

  // === Formation Enrollments ===
  async formationEnrollments(params: { course_id?: string; agency_id?: string; status?: string; per_page?: number; page?: number } = {}): Promise<Paginated<FormationEnrollment>> {
    const { data } = await client.get<Paginated<FormationEnrollment>>('/formation-enrollments', { params });
    return data;
  },

  async createFormationEnrollment(payload: FormationEnrollmentPayload): Promise<FormationEnrollment> {
    const { data } = await client.post<FormationEnrollment>('/formation-enrollments', payload);
    return data;
  },

  async createFormationEnrollmentWithProof(
    payload: FormationEnrollmentPayload,
    proofFile: File,
    paymentType?: string,
  ): Promise<FormationEnrollment> {
    const formData = new FormData();
    formData.append('proof_file', proofFile);
    const append = (key: string, value: unknown) => {
      if (value === undefined || value === null) return;
      formData.append(key, String(value));
    };
    append('course_id', payload.course_id);
    append('learner_user_id', payload.learner_user_id);
    append('invoice_id', payload.invoice_id);
    append('seller_user_id', payload.seller_user_id);
    append('seller_trainer_id', payload.seller_trainer_id);
    append('training_session_id', payload.training_session_id);
    append('amount_paid', payload.amount_paid);
    append('status', payload.status);
    append('notes', payload.notes);
    append('discount_type', payload.discount_type);
    append('discount_value', payload.discount_value);
    append('client_was_created', payload.client_was_created ? '1' : undefined);
    append('payment_type', paymentType);
    append('transaction_reference', payload.transaction_reference);
    const { data } = await client.post<FormationEnrollment>('/formation-enrollments', formData);
    return data;
  },

  async updateFormationEnrollment(id: string, payload: Partial<FormationEnrollmentPayload>): Promise<FormationEnrollment> {
    const { data } = await client.put<FormationEnrollment>(`/formation-enrollments/${id}`, payload);
    return data;
  },

  async removeFormationEnrollment(id: string): Promise<void> {
    await client.delete(`/formation-enrollments/${id}`);
  },

  async courseLearners(courseId: string): Promise<FormationEnrollment[]> {
    const { data } = await client.get<FormationEnrollment[]>(`/courses/${courseId}/learners`);
    return data;
  },

  // === Formation Promotions ===
  async createFormationPromotion(courseId: string, payload: CoursePromotionPayload): Promise<CoursePromotion> {
    const { data } = await client.post<{ data: CoursePromotion }>(`/courses/${courseId}/promotions`, payload);
    return data.data ?? (data as unknown as CoursePromotion);
  },

  // === Learner Observations ===
  async learnerObservations(params: { learner_user_id?: string; course_id?: string; per_page?: number; page?: number } = {}): Promise<Paginated<LearnerObservationItem>> {
    const { data } = await client.get<Paginated<LearnerObservationItem>>('/learner-observations', { params });
    return data;
  },

  async createLearnerObservation(payload: { learner_user_id: string; course_id?: string; session_id?: string; content: string }): Promise<LearnerObservationItem> {
    const { data } = await client.post<LearnerObservationItem>('/learner-observations', payload);
    return data;
  },

  async removeLearnerObservation(id: string): Promise<void> {
    await client.delete(`/learner-observations/${id}`);
  },

  // === Retours de session ===
  async courseSessionFeedback(courseId: string): Promise<CourseSessionFeedback> {
    const { data } = await client.get<CourseSessionFeedback>(`/courses/${courseId}/session-feedback`);
    return data;
  },

  // === Examens ===
  async courseExams(courseId: string): Promise<Exam[]> {
    const { data } = await client.get<Exam[]>(`/courses/${courseId}/exams`);
    return Array.isArray(data) ? data : [];
  },

  async createExam(courseId: string, payload: ExamPayload): Promise<Exam> {
    const { data } = await client.post<Exam>(`/courses/${courseId}/exams`, payload);
    return data;
  },

  async updateExam(examId: string, payload: ExamPayload): Promise<Exam> {
    const { data } = await client.put<Exam>(`/exams/${examId}`, payload);
    return data;
  },

  async publishExam(examId: string): Promise<Exam> {
    const { data } = await client.post<Exam>(`/exams/${examId}/publish`);
    return data;
  },

  async examResults(examId: string, trainingSessionId?: string): Promise<ExamResults> {
    const { data } = await client.get<ExamResults>(`/exams/${examId}/results`, {
      params: trainingSessionId ? { training_session_id: trainingSessionId } : undefined,
    });
    return data;
  },

  async examAttemptReview(attemptId: string): Promise<ExamAttemptReview> {
    const { data } = await client.get<ExamAttemptReview>(`/exam-attempts/${attemptId}/review`);
    return data;
  },
};
