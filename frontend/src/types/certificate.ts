export type CertificateStatus = 'issued' | 'revoked';

/** Statut calculé : délivré, expiré (au-delà de 3 ans) ou révoqué. */
export type CertificateValidity = 'issued' | 'expired' | 'revoked';

export interface Certificate {
  id: string;
  enrollment_id: string;
  training_session_id?: string | null;
  number: string;
  issued_on: string;
  expires_on?: string | null;
  mention: string | null;
  attendance_rate?: string | number | null;
  status: CertificateStatus;
  validity_status?: CertificateValidity;
  revoked_reason: string | null;
  file_path: string | null;
  created_by: string | null;
  created_at: string;
  enrollment?: {
    id: string;
    learner?: { id: string; first_name: string; last_name: string; name?: string };
    course?: { id: string; name: string };
  };
  session?: { id: string; start_at: string | null; end_at: string | null } | null;
}

export interface CertificatePayload {
  enrollment_id: string;
  mention?: string;
}

export interface AdmissionRow {
  session_participant_id: string;
  formation_enrollment_id: string;
  learner: { id: string | null; first_name: string | null; last_name: string | null; email: string | null };
  present: number;
  seances: number;
  rate: number | null;
  admitted: boolean;
  /** Procédure 08/12 : raisons qui empêchent d'admettre (aucune séance, 0 % de présence). */
  admission_blockers?: string[];
  /** Procédure 08/12 : raisons qui empêchent le certificat (non admis, non soldée, pas terminée). */
  certificate_blockers?: string[];
  exam_status?: {
    published: number;
    passed: number;
    best_scores: Record<string, number | null>;
    all_passed: boolean;
    /** false = case « examen obligatoire » décochée : notes affichées, non bloquantes */
    required?: boolean;
  };
  admitted_at: string | null;
  admitted_by: string | null;
  admission_mode: 'manual' | 'attendance' | null;
  certificate: {
    id: string;
    number: string;
    status: CertificateStatus;
    validity_status: CertificateValidity;
    issued_on: string | null;
    expires_on: string | null;
  } | null;
}

export interface SessionAdmissions {
  session: {
    id: string;
    course: { id: string; name: string; code: string } | null;
    trainer: string | null;
    agency: string | null;
    start_at: string | null;
    end_at: string | null;
    status: string;
  };
  seances: number;
  participants: AdmissionRow[];
  summary: { total: number; admitted: number; certified: number };
  can: { admit: boolean; issue: boolean };
  created?: number;
  skipped?: { name: string; reasons: string[] }[];
}

export type AdmissionPayload =
  | { mode: 'attendance'; threshold: number }
  | { mode: 'manual'; admitted: string[]; threshold?: number };
