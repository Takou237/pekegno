export interface PaginatedResponse<T> {
  data: T[];
  meta: {
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
  };
  links?: {
    first: string | null;
    last: string | null;
    prev: string | null;
    next: string | null;
  };
}

export interface Country {
  id: string;
  name: string;
  code?: string;
  iso_code?: string;
  phone_code?: string;
  currency_code?: string;
  is_active?: boolean;
  agencies_count?: number;
}

export interface Agency {
  id: string;
  name: string;
  code?: string;
  country_id?: string;
  city: string | null;
  address?: string | null;
  phone?: string | null;
  email?: string | null;
  payment_methods_count?: number;
  country?: { id?: string; name?: string } | string;
}

export interface Category {
  id: string;
  name: string;
  icon?: string;
  color?: string;
}

export interface Service {
  id: string;
  name: string;
  description: string | null;
  price: number | string;
  effective_price: number | string;
  agency_id?: string | null;
  category_id?: string | null;
  cover_image: string | null;
  presentation_video?: string | null;
  is_seminar?: boolean;
  is_public: boolean;
  slug: string;
  agency?: Agency;
  category?: Category | null;
}

export interface Product {
  id: string;
  name: string;
  description: string | null;
  brand?: string | null;
  selling_price: number | string;
  price_with_tax?: number | string;
  tax_rate?: number | string;
  agency_id?: string | null;
  category_id?: string | null;
  cover_image: string | null;
  is_public?: boolean;
  slug: string;
  agency?: Agency;
  category?: Category | null;
}

export interface PublicCourseSession {
  id: string;
  start_at: string;
  end_at: string | null;
  max_capacity: number | null;
  enrolled_count: number;
}

export interface PublicCourse {
  id: string;
  slug: string;
  code: string;
  name: string;
  description: string | null;
  mode: 'online' | 'in_person' | 'mixed';
  price: number | string;
  effective_price: number | string;
  cover_image: string | null;
  sessions_count: number;
  objective?: string | null;
  prerequisites?: string | null;
  presentation_video?: string | null;
  duration_hours?: number | null;
  duration_type?: string | null;
  duration_months?: number | null;
  sessions?: PublicCourseSession[];
  categories: { id: string; name: string; color: string | null }[];
  agency?: Agency;
  /** Présent uniquement en vue "tous pays" : autres agences où cette même formation est proposée. */
  available_at?: { course_id: string; slug: string; agency_id: string; agency_name: string; country: string | null }[] | null;
}

export interface AgencyPaymentMethod {
  id: string;
  agency_id?: string;
  provider: string;
  phone_number: string | null;
  account_holder?: string | null;
  instructions?: string | null;
  is_active?: boolean;
}

export interface User {
  id: string;
  name: string;
  email: string;
  role: { name: string } | null;
  first_name?: string;
  last_name?: string;
  phone?: string | null;
  city?: string | null;
  country?: string | null;
  address?: string | null;
  client_number?: string;
  /** Double authentification (canal email sur le portail client). */
  two_factor_enabled?: boolean;
  two_factor_channel?: 'totp' | 'email';
}

/** Défi 2FA : réponse de POST /client/login quand le compte est protégé. */
export interface AuthTwoFactorChallengeResponse {
  two_factor_required: true;
  temp_token: string;
  two_factor_channel?: 'totp' | 'email';
}

export type LoginResponse = { user: User; token: string } | AuthTwoFactorChallengeResponse;

export function isTwoFactorChallenge(
  response: LoginResponse
): response is AuthTwoFactorChallengeResponse {
  return (response as AuthTwoFactorChallengeResponse).two_factor_required === true;
}

export interface Order {
  id: string;
  number: string;
  client_id: string;
  commercial_id: string | null;
  agency_id: string | null;
  channel: string;
  status: string;
  total_amount: number;
  created_at: string;
  updated_at: string;
  lines?: OrderLine[];
  invoice?: Invoice;
  agency?: {
    id: string;
    name: string;
    city: string;
    address?: string;
    phone?: string;
    email?: string;
  } | null;
}

export interface OrderLine {
  id: string;
  service_id: string | null;
  product_id: string | null;
  label: string;
  description: string | null;
  quantity: number;
  unit_price: number;
  line_total: number;
}

export interface Invoice {
  id: string;
  number: string;
  client_id: string;
  order_id: string | null;
  agency_id: string | null;
  status: string;
  validation_status: string;
  validated_by: string | null;
  validated_at: string | null;
  rejection_reason: string | null;
  source: string;
  total_amount: number;
  amount_paid: number;
  balance_due: number;
  created_at: string;
  updated_at: string;
  items?: InvoiceItem[];
  payments?: InvoicePayment[];
  payment_proofs_count?: number;
}

export interface InvoiceItem {
  id: string;
  description: string;
  quantity: number;
  unit_price: number;
  total: number;
}

export interface InvoicePayment {
  id: string;
  amount: number;
  payment_method: string;
  reference: string | null;
  created_at: string;
}

export interface FormationEnrollment {
  id: string;
  learner_user_id: string;
  course_id: string;
  status: string;
  enrolled_at: string;
  course?: {
    id: string;
    name: string;
    code?: string | null;
    mode?: string | null;
    description: string | null;
    duration_hours?: number | null;
    cover_image?: string | null;
    modules?: CourseModule[];
  };
}

export interface CourseModule {
  id: string;
  course_id?: string;
  name: string;
  order_index?: number;
  title?: string;
  description?: string | null;
  order?: number;
}

export interface ModulePresence {
  id: string;
  name: string;
  order_index?: number;
  presences: {
    present: number;
    absent: number;
    recorded: number;
  };
}

export interface LearnerCourse {
  id: string;
  enrolled_at: string;
  status: string;
  course: {
    id: string;
    name: string;
    code?: string | null;
    description: string | null;
    cover_image?: string | null;
    mode?: string | null;
  };
  invoice?: {
    id: string;
    number: string;
    validation_status: string;
    status: string;
    total_amount: number;
    amount_paid: number;
  } | null;
  modules: ModulePresence[];
}

export interface LearnerProfile {
  profile: {
    id: string;
    first_name: string;
    last_name: string;
    email: string;
    client_number?: string | null;
    phone?: string | null;
  };
  courses: LearnerCourse[];
}

export interface Attendance {
  id: string;
  learner_user_id: string;
  training_session_id: string;
  course_module_id?: string | null;
  status: string;
  recorded_at?: string;
  date?: string;
  training_session?: {
    id: string;
    course_id: string;
    module_id?: string | null;
    start_at?: string | null;
    status?: string;
    course?: { id: string; name: string };
    module?: { id: string; name: string; order_index?: number };
  };
  course_module?: { id: string; name?: string; order_index?: number };
}

export interface LearnerObservation {
  id: string;
  learner_user_id: string;
  author_user_id: string | null;
  course_id?: string | null;
  course_module_id: string | null;
  session_id?: string | null;
  content: string;
  visible_to_client: boolean;
  created_at: string;
  author?: { id: string; first_name?: string; last_name?: string; name?: string };
  course_module?: { id: string; name?: string; order_index?: number };
  course?: { id: string; name?: string };
}

export interface PaymentProof {
  id: string;
  invoice_id: string;
  submitted_by: string | null;
  payment_method: string;
  phone_number_used: string | null;
  reference: string | null;
  file_path: string;
  status: string;
  notes: string | null;
  created_at: string;
}

export interface CartItem {
  id: string;
  type: 'service' | 'product' | null;
  service_id: string | null;
  product_id: string | null;
  service?: { id: string } | null;
  product?: { id: string } | null;
  name: string;
  unit_price: number;
  effective_price: number;
  quantity: number;
  line_total: number;
  available: boolean;
  reason?: string | null;
  cover_image: string | null;
  slug: string | null;
  category_name: string | null;
  agency_id?: string | null;
  agency_name?: string | null;
}

export interface Cart {
  id: string;
  agency_id: string | null;
  agency: { id: string; name: string; city: string | null } | null;
  items: CartItem[];
  total: number;
  count: number;
}

export type PackageBillingPeriod = 'monthly' | 'quarterly' | 'yearly' | 'one_shot';

export interface PublicPackageItem {
  id: string;
  label: string;
  quantity: number | null;
  frequency: string | null;
  action_type: string | null;
}

export interface PublicPackageRecommendation {
  id: string;
  label: string;
  quantity: number;
  teamRole: { id: string; name: string } | null;
}

export interface PublicPackagePromotion {
  type: string;
  promo_price: string | null;
  discount_percent: string | null;
  start_date: string | null;
  end_date: string | null;
  is_active: boolean;
}

/** Une agence qui propose le package (choix de l'agence avant souscription). */
export interface PublicPackageAgency {
  id: string;
  name: string;
  city: string | null;
  country: string | null;
  phone: string | null;
  email: string | null;
  /** Pack propre à cette agence : c'est celui-ci qui est souscrit. */
  package_id: string;
}

/** Offre de prestation Agency sur le catalogue public (lecture seule). */
export interface PublicOffer {
  id: string;
  name: string;
  description: string | null;
  is_active: boolean;
  subscriptions_count: number;
  category: { id: string; name: string; color: string | null } | null;
  agency: { id: string; name: string; city: string | null; country: string | null } | null;
}

/** Package du catalogue public : consultation libre, souscription depuis la fiche (client connecté). */
export interface PublicPackage {
  id: string;
  code: string | null;
  name: string;
  tagline: string | null;
  description: string | null;
  prerequisites: string | null;
  price_per_month: string;
  original_price: string | null;
  price_is_starting_from: boolean;
  effective_price: string;
  billing_period: PackageBillingPeriod;
  min_duration_months: number | null;
  cover_image: string | null;
  category: Category | null;
  agency: { id: string; name: string; city: string | null; country: string | null; phone?: string | null; email?: string | null } | null;
  items: PublicPackageItem[];
  recommendations: PublicPackageRecommendation[];
  promotions: PublicPackagePromotion[];
  /** Packs homonymes regroupés : une seule carte par nom dans le catalogue. */
  agencies: PublicPackageAgency[];
  agency_count: number;
}

/** Reponse de la verification publique d'un certificat. */
export interface CertificateVerification {
  valid: boolean;
  status?: 'issued' | 'revoked';
  /** Statut calcule : valide, expire (au-dela de 3 ans) ou revoque. */
  validity_status?: 'issued' | 'expired' | 'revoked';
  number?: string;
  issued_on?: string | null;
  expires_on?: string | null;
  mention?: string | null;
  revoked_reason?: string | null;
  learner?: string | null;
  course?: string | null;
  period?: { from: string | null; to: string | null };
  site?: string | null;
  verification_url?: string;
  /** QR code (SVG en data URI) qui mene a cette page de verification. */
  qr?: string;
  message?: string;
}

export interface SessionValidation {
  id: string;
  content: string;
  satisfaction: number;
  validated_at: string | null;
}

export interface SessionValidationItem {
  session_id: string;
  course_name: string | null;
  start_at: string | null;
  end_at: string | null;
  validation: SessionValidation | null;
}

export interface ExamOpenAttempt {
  id: string;
  attempt_number: number;
  started_at: string | null;
  deadline_at: string | null;
}

export interface ExamAttemptSummary {
  id: string;
  attempt_number: number;
  score: number | null;
  passed: boolean;
  submitted_at: string | null;
}

export interface Exam {
  id: string;
  course_id: string;
  course_name: string | null;
  title: string;
  /** null = examen sans limite de durée */
  duration_minutes: number | null;
  /** true = questions chronométrées, une à la fois, sans retour */
  sequential: boolean;
  pass_score: number;
  max_attempts: number;
  questions_count: number;
  attempts_used: number;
  best_score: number | null;
  passed: boolean;
  correction_available: boolean;
  attempts: ExamAttemptSummary[];
  open_attempt: ExamOpenAttempt | null;
}

export interface ExamAttemptChoice {
  id: string;
  position: number;
  label: string;
  images: string[];
}

export interface ExamAttemptQuestion {
  id: string;
  position: number;
  prompt: string;
  type: 'single' | 'multiple';
  points: number;
  time_limit_seconds: number | null;
  images: string[];
  choices: ExamAttemptChoice[];
}

export interface ExamAttempt {
  id: string;
  exam_id: string;
  title: string;
  attempt_number: number;
  started_at: string | null;
  deadline_at: string | null;
  duration_minutes: number | null;
  pass_score: number;
  sequential: boolean;
  questions_count: number;
  /** Examen séquentiel : position (1…N) de la question en cours */
  current_position?: number;
  question_deadline_at?: string | null;
  /** Examen séquentiel : seulement la question en cours */
  questions: ExamAttemptQuestion[];
}

export interface ExamAnswerResponse {
  finished: boolean;
  message?: string;
  attempt?: ExamAttempt;
  result?: ExamSubmitResult;
}

export interface ExamCorrectionChoice {
  id: string;
  position: number;
  label: string;
  images: string[];
  is_correct: boolean;
  chosen: boolean;
}

export interface ExamCorrectionQuestion {
  id: string;
  position: number;
  prompt: string;
  type: 'single' | 'multiple';
  points: number;
  images: string[];
  earned: number;
  answered: boolean;
  choices: ExamCorrectionChoice[];
}

export interface ExamCorrection {
  id: string;
  exam_id: string;
  title: string;
  attempt_number: number;
  score: number;
  passed: boolean;
  pass_score: number;
  earned_points: number;
  total_points: number;
  submitted_at: string | null;
  questions: ExamCorrectionQuestion[];
}

export interface ExamSubmitResult {
  id: string;
  score: number;
  passed: boolean;
  earned_points?: number;
  total_points?: number;
  submitted_at: string | null;
  correction_available?: boolean;
}
