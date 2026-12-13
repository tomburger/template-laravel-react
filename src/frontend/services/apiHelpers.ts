import type { AxiosRequestConfig } from 'axios';

const AUTH_TOKEN_KEY = 'auth_token';

// Options for the generated Orval endpoints: Bearer token from storage, cookies, no baseURL prefix
export const authRequestOptions = (): AxiosRequestConfig => {
  const token = localStorage.getItem(AUTH_TOKEN_KEY);

  return {
    baseURL: '',
    withCredentials: true,
    headers: token ? { Authorization: `Bearer ${token}` } : undefined,
  };
};

// Returns the first validation error if present, otherwise the server message
export const apiErrorMessage = (err: any, fallback: string): string => {
  const errors = err?.response?.data?.errors;
  if (errors) {
    const first = Object.values(errors)[0] as string[] | undefined;
    if (first?.[0]) return first[0];
  }
  return err?.response?.data?.message || fallback;
};

// Response shapes (the OpenAPI spec does not describe responses, so Orval returns unknown)
export type Location = { id: number; name: string; variable_symbol_code: string | null; payment_iban: string | null; payment_account: string | null; payment_bank_code: string | null; units_count: number; owners: UserOption[] };
export type Unit = { id: number; location_id: number; code: string; category: string | null };
export type Member = {
  id: number;
  first_name: string;
  last_name: string;
  phone_number: string | null;
  category: string | null;
  email: string | null;
  user_name: string | null;
};
export type UserOption = { id: number; name: string; email: string };
export type OwnerInput = { owner_ids: number[] };
export const SEASON_STATUSES = ['preparation', 'reserved', 'open', 'closed'] as const;
export type SeasonStatus = typeof SEASON_STATUSES[number];
export type Season = { id: number; name: string; variable_symbol_code: string | null; start_date: string; end_date: string; status: SeasonStatus; owners: UserOption[]; allocation_expiry_days: number | null };
export type PricingRule = {
  id: number;
  season_id: number | null;
  season_name: string | null;
  unit_category: string | null;
  member_category: string | null;
  priority: number;
  price: string;
};
export type Payment = {
  id: number;
  external_id: string;
  paid_at: string;
  paid_at_offset: string | null;
  amount: string;
  currency: string | null;
  counterparty_account: string | null;
  counterparty_name: string | null;
  counterparty_bank_code: string | null;
  counterparty_bank_name: string | null;
  constant_symbol: string | null;
  variable_symbol: string | null;
  specific_symbol: string | null;
  user_identification: string | null;
  message: string | null;
  transaction_type: string | null;
  executed_by: string | null;
  details: string | null;
  comment: string | null;
  counterparty_bic: string | null;
  instruction_id: string | null;
  payer_reference: string | null;
  source: string;
  created_at: string | null;
  updated_at: string | null;
};
export type PaymentSettlement = {
  allocation_id: number;
  amount: string;
  status: AllocationStatus;
  first_name: string;
  last_name: string;
  season_name: string;
  location_name: string;
  unit_code: string;
};
export type PaymentWithSettlements = Payment & { settlements: PaymentSettlement[] };
export type MemberEnrollment = {
  id: number;
  season_id: number;
  member_id: number;
  first_name: string;
  last_name: string;
  category: string | null;
  member_category: string | null;
};
export type UnitEnrollment = {
  id: number;
  season_id: number;
  unit_id: number;
  location_id: number;
  code: string;
  location_name: string;
  category: string | null;
  unit_category: string | null;
};
export type AvailableMember = { id: number; first_name: string; last_name: string; category: string | null };
export type AvailableUnit = { id: number; code: string; category: string | null; location_name: string };
export type AllocationStatus = 'pending' | 'confirmed' | 'paid' | 'cancelled';
export type Allocation = {
  id: number;
  season_id: number;
  member_season_id: number;
  unit_season_id: number;
  member_name: string;
  member_category: string | null;
  unit_code: string;
  location_name: string;
  unit_category: string | null;
  status: AllocationStatus;
  amount_due: string;
  variable_symbol: string;
};
