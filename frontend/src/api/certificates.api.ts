import { client } from './client';
import type {
  AdmissionPayload,
  Certificate,
  CertificatePayload,
  SessionAdmissions,
} from '@/types/certificate';

/** Ouvre un PDF reçu de l'API dans un nouvel onglet (repli : téléchargement). */
export function openPdf(blob: Blob, filename: string) {
  const url = URL.createObjectURL(new Blob([blob], { type: 'application/pdf' }));
  const win = window.open(url, '_blank');
  if (!win) {
    const a = document.createElement('a');
    a.href = url;
    a.download = filename;
    a.click();
  }
  setTimeout(() => URL.revokeObjectURL(url), 60_000);
}

/** Télécharge un PDF reçu de l'API. */
export function downloadPdf(blob: Blob, filename: string) {
  const url = URL.createObjectURL(new Blob([blob], { type: 'application/pdf' }));
  const a = document.createElement('a');
  a.href = url;
  a.download = filename;
  a.click();
  setTimeout(() => URL.revokeObjectURL(url), 60_000);
}

export const certificatesApi = {
  list(params?: { status?: string; search?: string; course_id?: string; learner_user_id?: string; page?: number; per_page?: number }) {
    return client.get('/certificates', { params }).then((r) => r.data);
  },
  get(id: string): Promise<Certificate> {
    return client.get(`/certificates/${id}`).then((r) => r.data);
  },
  create(payload: CertificatePayload): Promise<Certificate> {
    return client.post('/certificates', payload).then((r) => r.data);
  },
  revoke(id: string, reason: string): Promise<Certificate> {
    return client.post(`/certificates/${id}/revoke`, { revoked_reason: reason }).then((r) => r.data);
  },
  pdf(id: string): Promise<Blob> {
    return client.get(`/certificates/${id}/pdf`, { responseType: 'blob' }).then((r) => r.data as Blob);
  },

  // Admissions et certificats d'une session
  admissions(sessionId: string): Promise<SessionAdmissions> {
    return client.get(`/training-sessions/${sessionId}/admissions`, { cache: false }).then((r) => r.data);
  },
  saveAdmissions(sessionId: string, payload: AdmissionPayload): Promise<SessionAdmissions> {
    return client.put(`/training-sessions/${sessionId}/admissions`, payload).then((r) => r.data);
  },
  issueForSession(sessionId: string, enrollmentIds?: string[]): Promise<SessionAdmissions> {
    return client
      .post(`/training-sessions/${sessionId}/certificates`, enrollmentIds ? { enrollment_ids: enrollmentIds } : {})
      .then((r) => r.data);
  },
  sessionPdf(sessionId: string): Promise<Blob> {
    return client.get(`/training-sessions/${sessionId}/certificates/pdf`, { responseType: 'blob' }).then((r) => r.data as Blob);
  },

};
