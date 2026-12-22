export type CommissionType = 'none' | 'percent' | 'fixed';

export interface Setting {
  key: string;
  value: string | number | boolean | null;
  description: string | null;
  updated_by: string | null;
  updated_at: string | null;
}

export interface SettingsPayload {
  sales_points_per_sale?: number;
  prospect_points_per_add?: number;
  prospect_points_per_conversion?: number;
  inactivity_period_days?: number;
  inactivity_penalty_points?: number;
  default_commission_type?: CommissionType;
  default_commission_value?: number;
  invoice_prefix?: string;
  group_currency?: string;
  session_lifetime_minutes?: number;
  cash_auto_closing_enabled?: boolean;
  cash_closing_time?: string;
  cash_reopening_time?: string;
  group_rccm?: string | null;
  group_signature_url?: string | null;
  group_stamp_url?: string | null;
  certificate_signatory_name?: string | null;
  certificate_signatory_title?: string | null;
}
