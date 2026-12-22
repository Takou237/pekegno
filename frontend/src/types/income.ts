export type IncomeStatus = 'draft' | 'submitted' | 'approved' | 'rejected' | 'received' | 'closed';

type Person = { id: string; username: string; first_name: string; last_name: string };

/** Entrée d'argent hors facture (apport, remboursement reçu…). */
export interface Income {
  id: string;
  number: string;
  agency_id: string | null;
  /** Entrée de l'Administration d'un pays : pays sans agence. */
  country_id?: string | null;
  department_id: string | null;
  category_id: string;
  amount: number;
  income_date: string;
  /** Personne ou organisme qui remet l'argent. */
  payer: string | null;
  status: IncomeStatus;
  requested_by: string;
  approved_by: string | null;
  approved_at: string | null;
  rejected_by: string | null;
  rejection_reason: string | null;
  received_by: string | null;
  received_at: string | null;
  treasury_account_id: string | null;
  justification_path: string | null;
  justification_url?: string | null;
  note: string | null;
  cancelled_by: string | null;
  cancelled_at: string | null;
  is_cancelled?: boolean;
  created_at: string;
  updated_at: string;
  agency?: { id: string; name: string } | null;
  country?: { id: string; name: string } | null;
  department?: { id: string; name: string } | null;
  category?: { id: string; name: string; type: string };
  requestor?: Person;
  approver?: Person | null;
  rejector?: Person | null;
  receiver?: Person | null;
  treasury_account?: { id: string; name: string; code?: string | null } | null;
}

export interface IncomeListParams {
  status?: IncomeStatus;
  agency_id?: string;
  country_id?: string;
  administration?: boolean;
  from?: string;
  to?: string;
  search?: string;
  page?: number;
  per_page?: number;
}

export interface IncomeListResponse {
  data: Income[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
}

export interface IncomeCreatePayload {
  /** Agence, ou Administration d'un pays (country_id, sans agence). */
  agency_id?: string | null;
  country_id?: string | null;
  department_id?: string;
  category_id: string;
  amount: number;
  income_date: string;
  payer?: string;
  note?: string;
}
