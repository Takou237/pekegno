import { client } from './client';
import type { Order, Invoice, FormationEnrollment, Attendance, LearnerObservation, LearnerProfile, PaginatedResponse, PaymentProof, Cart, SessionValidation, SessionValidationItem, Exam, ExamAttempt, ExamSubmitResult, ExamAnswerResponse, ExamCorrection } from '@/types';
import type { ClientPrestation } from './agency.api';

export interface CheckoutLine {
  line_type?: 'catalog' | 'manual';
  service_id?: string;
  product_id?: string;
  label?: string;
  description?: string;
  unit_price?: number;
  quantity?: number;
}

export interface CartItemPayload {
  service_id?: string;
  product_id?: string;
  quantity?: number;
}

export interface PackageContract {
  id: string;
  number: string;
  start_date: string;
  end_date: string;
  amount: number | string;
  status: string;
}

export interface PackagePrestation {
  id: string;
  reference: string | null;
  name: string;
  status: string;
}

export const clientApi = {
  async getOrders(): Promise<PaginatedResponse<Order>> {
    const { data } = await client.get('/client/orders');
    return data;
  },

  async getOrder(id: string): Promise<Order> {
    const { data } = await client.get(`/client/orders/${id}`);
    return data;
  },

  async getCart(): Promise<Cart> {
    const { data } = await client.get('/client/cart');
    return data;
  },

  async syncCart(payload: { agency_id?: string | null; items: CartItemPayload[] }): Promise<Cart> {
    const { data } = await client.put('/client/cart', payload);
    return data;
  },

  async addToCart(payload: CartItemPayload): Promise<Cart> {
    const { data } = await client.post('/client/cart/items', payload);
    return data;
  },

  async updateCartItem(itemId: string, quantity: number): Promise<Cart> {
    const { data } = await client.put(`/client/cart/items/${itemId}`, { quantity });
    return data;
  },

  async removeCartItem(itemId: string): Promise<Cart> {
    const { data } = await client.delete(`/client/cart/items/${itemId}`);
    return data;
  },

  async clearCart(): Promise<Cart> {
    const { data } = await client.delete('/client/cart');
    return data;
  },

  async checkout(payload: { agency_id: string; lines: CheckoutLine[] }): Promise<{ order: Order; invoice: Invoice }> {
    const { data } = await client.post('/client/checkout', payload);
    return data;
  },

  /**
   * Souscription du client connecté à un package du catalogue public.
   * Crée contrat + prestation + facture « pending » : le paiement se fait ensuite
   * depuis « Mes factures » (preuve de paiement examinée par l'agence).
   */
  async subscribeToPackage(
    packageId: string,
    payload: {
      periods: number;
      start_date?: string;
      payment_type?: string;
      payment_method?: string;
      advance?: number;
      auto_renew?: boolean;
    },
  ): Promise<{ contract: PackageContract; prestation: PackagePrestation; invoice: Invoice }> {
    const { data } = await client.post(`/client/packages/${packageId}/subscribe`, payload);
    return data;
  },

  async getInvoices(): Promise<PaginatedResponse<Invoice>> {
    const { data } = await client.get('/client/invoices');
    return data;
  },

  async getInvoice(id: string): Promise<Invoice> {
    const { data } = await client.get(`/client/invoices/${id}`);
    return data;
  },

  async deleteInvoice(id: string): Promise<{ message: string }> {
    const { data } = await client.delete(`/client/invoices/${id}`);
    return data;
  },

  async downloadReceipt(invoiceId: string): Promise<Blob> {
    const { data } = await client.get<Blob>(`/client/invoices/${invoiceId}/receipt`, { responseType: 'blob' });
    return data;
  },

  async uploadPaymentProof(invoiceId: string, formData: FormData): Promise<{ payment_proof: PaymentProof; url: string }> {
    const { data } = await client.post(`/client/invoices/${invoiceId}/payment-proof`, formData, {
      headers: { 'Content-Type': 'multipart/form-data' },
    });
    return data;
  },

  /**
   * Souscription à une offre de prestation (onglet Packages) — miroir de
   * l'inscription à une formation : la prestation naît en attente de
   * validation, le contrat et la facture suivent à la validation par l'agence.
   */
  async subscribeToOffer(
    offerId: string,
    payload: { budget: number; start_date: string; end_date: string; description?: string },
  ): Promise<{ prestation: ClientPrestation }> {
    const { data } = await client.post(`/client/offers/${offerId}/subscribe`, payload);
    return data;
  },

  async getEnrollments(): Promise<PaginatedResponse<FormationEnrollment>> {
    const { data } = await client.get('/client/enrollments');
    return data;
  },

  async enroll(payload: { course_id: string; training_session_id?: string }): Promise<FormationEnrollment> {
    const { data } = await client.post('/client/enrollments', payload);
    return data;
  },

  async getLearnerProfile(): Promise<LearnerProfile> {
    const { data } = await client.get('/client/learner-profile');
    return data;
  },

  async getAttendances(): Promise<PaginatedResponse<Attendance>> {
    const { data } = await client.get('/client/attendances');
    return data;
  },

  async getObservations(): Promise<PaginatedResponse<LearnerObservation>> {
    const { data } = await client.get('/client/observations');
    return data;
  },

  async addObservation(payload: { course_module_id: string; content: string }): Promise<LearnerObservation> {
    const { data } = await client.post('/client/observations', payload);
    return data;
  },

  async getSessionValidations(): Promise<SessionValidationItem[]> {
    const { data } = await client.get('/client/session-validations');
    return data;
  },

  async validateSession(payload: {
    training_session_id: string;
    content: string;
    satisfaction: number;
  }): Promise<SessionValidation> {
    const { data } = await client.post('/client/session-validations', payload);
    return data;
  },

  async getExams(): Promise<Exam[]> {
    const { data } = await client.get('/client/exams');
    return data;
  },

  async startExamAttempt(examId: string): Promise<ExamAttempt> {
    const { data } = await client.post(`/client/exams/${examId}/attempts`);
    return data;
  },

  async getExamAttempt(attemptId: string): Promise<ExamAttempt> {
    const { data } = await client.get(`/client/exam-attempts/${attemptId}`);
    return data;
  },

  async submitExamAttempt(
    attemptId: string,
    payload: { answers: { question_id: string; choice_ids: string[] }[] },
  ): Promise<ExamSubmitResult> {
    const { data } = await client.post(`/client/exam-attempts/${attemptId}/submit`, payload);
    return data;
  },

  async answerExamQuestion(
    attemptId: string,
    payload: { question_id: string; choice_ids: string[] },
  ): Promise<ExamAnswerResponse> {
    const { data } = await client.post(`/client/exam-attempts/${attemptId}/answer`, payload);
    return data;
  },

  async getExamCorrection(attemptId: string): Promise<ExamCorrection> {
    const { data } = await client.get(`/client/exam-attempts/${attemptId}/correction`);
    return data;
  },
};
