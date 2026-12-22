import type { Agency } from './agency';
import type { CommissionPayment } from './commercial';

export type InvoiceStatus = 'unpaid' | 'partial' | 'paid' | 'cancelled';
export type InvoiceValidationStatus = 'pending' | 'validated' | 'rejected';
export type InvoiceSource = 'in_person' | 'commercial_online' | 'client_self';
// Une caisse = un moyen de paiement : cash, om, momo, wave, moov, bank ou la clé d'une caisse créée.
export type PaymentMethod = string;

export interface AgencySnapshot {
  name: string;
  code: string;
  city: string | null;
  address: string | null;
  phone: string | null;
  email: string | null;
}

export interface InvoiceItem {
  id: string;
  invoice_id: string;
  service_id: string | null;
  product_id: string | null;
  label: string;
  unit_price: string;
  quantity: number;
  line_total: string;
  pass_tier: string | null;
  pass_label: string | null;
}

export interface InvoicePayment {
  id: string;
  invoice_id: string;
  amount: string;
  payment_method: PaymentMethod;
  is_advance: boolean;
  paid_at: string;
  /** Jour où l'argent a été reçu : la date qui compte (Bilan, caisses, Comptabilité). */
  received_at?: string | null;
  /** Jour où le paiement a été validé. */
  validated_at?: string | null;
  received_by: string | null;
  comment: string | null;
  treasury_account_id: string | null;
  /** P11 : numéro de transaction mobile money. */
  reference?: string | null;
  /** REC-AAAAMMJJ-NNN : numéro du reçu imprimable de ce versement. */
  receipt_number: string | null;
  receiver?: { id: string; first_name: string | null; last_name: string | null; email: string } | null;
  treasury_account?: { id: string; name: string; type: string } | null;
}

export interface InvoicePaymentAccount {
  label: string;
  details: string;
  holder?: string | null;
}

/** Données du modèle de facture imprimable (GET /invoices/{id}). */
export interface InvoicePrintData {
  issuer: {
    company_name: string | null;
    header_lines: string | null;
    footer_lines: string | null;
    stamp_url: string | null;
    /** P10 : résolus département → agence → pays → groupe. */
    signature_url?: string | null;
    signatory?: string;
    payment_accounts: InvoicePaymentAccount[];
  };
  recipient: { name: string | null; country: string | null; phone: string | null; email: string | null };
  items: { id: string; description: string | null; period_start: string | null; period_end: string | null }[];
}

export interface Invoice {
  id: string;
  number: string;
  currency_code?: string;
  print?: InvoicePrintData;
  agency_id: string | null;
  client_id: string | null;
  client_name: string | null;
  client_label: string | null;
  commercial_id: string | null;
  seller_user_id: string | null;
  created_by: string | null;
  invoice_date: string;
  payment_type: PaymentMethod | null;
  payer_phone: string | null;
  total_amount: string;
  amount_paid: string;
  declared_advance: string | null;
  discount: string;
  vat_rate: string;
  vat_amount: number;
  status: InvoiceStatus;
  validation_status: InvoiceValidationStatus;
  validated_by: string | null;
  validated_at: string | null;
  validator?: { id: string; first_name: string | null; last_name: string | null; email: string } | null;
  rejection_reason: string | null;
  source: InvoiceSource | null;
  commission_amount: string | null;
  points_awarded: number | null;
  comment: string | null;
  cancelled_at: string | null;
  created_at: string;
  updated_at: string;
  balance_due: number;
  is_cancelled: boolean;
  agency_snapshot: AgencySnapshot | null;
  agency?: Pick<Agency, 'id' | 'name' | 'code'> | null;
  client?: { id: string; first_name: string | null; last_name: string | null; email: string; client_number: string | null; phone: string | null } | null;
  commercial?: { id: string; first_name: string; last_name: string; email?: string | null } | null;
  seller?: { id: string; first_name: string | null; last_name: string | null; email: string } | null;
  items?: InvoiceItem[];
  payments?: InvoicePayment[];
  payment_proofs?: PaymentProof[];
  payment_proofs_count?: number;
  commission_payments?: CommissionPayment[];
  /** Date du dernier versement (prǸsent avec sort=last_activity). */
  last_payment_at?: string | null;
  /** T8.2 : facture similaire (même client, même montant) sur les 7 derniers jours. */
  duplicate_warning?: { number: string; invoice_date: string | null; total_amount: number } | null;
}

export interface InvoiceTotals {
  revenue: number;
  outstanding: number;
  advances: number;
}

export interface InvoiceListParams {
  search?: string;
  status?: InvoiceStatus | `${InvoiceStatus},${InvoiceStatus}`;
  validation_status?: InvoiceValidationStatus | `${InvoiceValidationStatus},${InvoiceValidationStatus}`;
  agency_id?: string;
  /** Uniquement les ventes de l'utilisateur connecté, toutes agences. */
  mine?: boolean;
  country_id?: string;
  client_id?: string;
  commercial_id?: string;
  from?: string;
  to?: string;
  include_cancelled?: boolean;
  from_enrollments?: boolean;
  from_contracts?: boolean;
  contract_department_id?: string;
  contract_id?: string;
  course_id?: string;
  session_id?: string;
  /** last_activity : dernière activité (vente ou dernier versement) d'abord. */
  sort?: 'last_activity';
  per_page?: number;
  page?: number;
}

export interface InvoiceLinePayload {
  service_id?: string;
  product_id?: string;
  label?: string;
  unit_price: number;
  quantity: number;
  pass_tier?: string;
}

export interface CreateInvoicePayload {
  agency_id?: string;
  client_id?: string;
  client_name?: string;
  commercial_id?: string;
  seller_user_id?: string;
  invoice_date?: string;
  date_override_reason?: string;
  payment_type?: PaymentMethod;
  payer_phone?: string;
  /** P11 : numéro de transaction mobile money. */
  transaction_reference?: string;
  comment?: string;
  advance?: number;
  discount?: number;
  vat_rate?: number;
  items: InvoiceLinePayload[];
}

export interface UpdateInvoicePayload {
  client_id?: string | null;
  client_name?: string | null;
  commercial_id?: string | null;
  seller_user_id?: string | null;
  payment_type?: PaymentMethod | null;
  payer_phone?: string | null;
  invoice_date?: string;
  date_override_reason?: string;
  comment?: string | null;
  advance?: number | null;
  discount?: number;
  vat_rate?: number;
  items?: (InvoiceLinePayload & { id?: string })[];
}

export interface PayInvoicePayload {
  amount: number;
  payment_method: PaymentMethod;
  is_advance?: boolean;
  paid_at?: string;
  date_override_reason?: string;
  comment?: string;
  treasury_account_id?: string;
  /** P11 : numéro de transaction mobile money. */
  transaction_reference?: string;
}

export interface RejectInvoicePayload {
  rejection_reason: string;
}

export type PaymentProofStatus = 'pending' | 'accepted' | 'rejected';

export interface PaymentProofInvoiceRef {
  id: string;
  number: string;
  client_name: string | null;
  /** Nom du client : fiche liée, sinon nom saisi (B19). */
  client_label?: string | null;
  /** Avance annoncée par le commercial à la création (B19). */
  declared_advance?: string | number | null;
  /** Articles de la facture (affichés dans « Paiements à valider »). */
  items?: { id: string; label: string | null; quantity: string | number; line_total?: string | number; pass_label?: string | null }[];
  currency_code?: string;
  total_amount: string | number;
  validation_status: string;
  status: string;
}

export interface PaymentProof {
  id: string;
  invoice_id: string;
  submitted_by: string | null;
  payment_method: string;
  phone_number_used: string | null;
  reference: string | null;
  /** Montant porté par la preuve (règlement du reste à payer) ; null à la création. */
  amount?: string | null;
  file_path: string;
  file_url: string | null;
  status: PaymentProofStatus;
  reviewed_by: string | null;
  reviewed_at: string | null;
  /** B25 : motif de rejet choisi dans la liste (null si acceptée). */
  rejection_code?: string | null;
  notes: string | null;
  created_at: string;
  updated_at: string;
  invoice?: PaymentProofInvoiceRef | null;
  submitter?: {
    id: string;
    first_name: string | null;
    last_name: string | null;
    email: string;
  } | null;
  reviewer?: {
    id: string;
    first_name: string | null;
    last_name: string | null;
    email: string;
  } | null;
}

export interface ProofReviewResponse {
  proof: PaymentProof;
  invoice: Invoice | null;
}

/** Règlement du reste à payer d'une facture partielle (preuve + montant). */
export interface PayRemainingPayload {
  amount: number;
  payment_method: PaymentMethod;
  phone_number_used?: string;
  reference?: string;
  file: File;
}
