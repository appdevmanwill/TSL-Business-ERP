export type Id = number;
export type Decimal = string | number;
export type Minor = number; // integer minor units (cents / kobo)
export type DateValue = string; // date or server ISO date value
export type Permission = string;
export type DocType = 'invoice' | 'bill' | 'quote' | 'proforma' | 'sales_credit' | 'purchase_credit';

export type PageList<T> = {
  data: T[];
  current_page: number;
  last_page: number;
  per_page: number;
  total: number;
  from: number | null;
  to: number | null;
  links: { url: string | null; label: string; active: boolean }[];
  next_page_url: string | null;
  prev_page_url: string | null;
};

export type UserPreferences = {
  experience_mode?: 'simple' | 'professional';
  theme?: 'light' | 'dark' | 'system';
};

export type AuthUser = {
  id: Id;
  name: string;
  display_name: string | null;
  username: string;
  email: string;
  phone: string | null;
  job_title: string | null;
  avatar_path: string | null;
  status: string; // global account status
  preferences: UserPreferences | null;
};

export type Company = {
  id: Id;
  name: string;
  slug: string;
  base_currency: string;
  country_code: string;
  timezone: string;
  today?: string;
  locale?: 'en-NG' | 'en-GB' | 'en-US';
  default_theme?: 'light' | 'dark' | 'system';
  logo_url: string | null;
};

export type MenuItemConfig = {
  href: string;
  label?: string;
  visible?: boolean;
  order?: number;
};

export type SharedProps = {
  auth: {
    user: AuthUser | null;
    roles: string[];
    permissions: Permission[];
    platform_audit?: boolean;
  };
  company: Company | null;
  companies: { id: Id; name: string; slug: string }[];
  menuConfig?: MenuItemConfig[];
  flash: {
    success: string | null;
    error: string | null;
    ai_response: unknown | null;
  };
  errors: Record<string, string>;
};

export type Account = {
  id: Id;
  company_id: Id;
  code: string;
  name: string;
  type: 'asset' | 'liability' | 'equity' | 'income' | 'other_income' | 'expense' | 'cost_of_sales' | string;
  subtype: string | null;
  normal_balance: 'debit' | 'credit';
  active: boolean | number;
  system: boolean | number;
};

export type Contact = {
  payment_terms_days?: number | null;
  id: Id;
  type: 'customer' | 'supplier' | 'both';
  name: string;
  email: string | null;
  phone: string | null;
  address: string | null;
  currency: string | null;
};

export type TaxCode = {
  id: Id;
  code: string;
  name: string;
  rate: Decimal;
  kind: string;
  output_account_id: Id | null;
  input_account_id: Id | null;
  active: boolean | number;
  usage?: "sales" | "purchase" | "both";
  effective_from?: string | null;
  effective_to?: string | null;
};

export type Project = {
  id: Id;
  code: string;
  name: string;
  contact_id: Id | null;
  status: string;
  currency: string;
  budget_minor: Minor;
  contract_value_minor: Minor;
  contact?: Contact | null;
};

export type Attachment = {
  id: Id;
  original_name: string;
  mime_type: string | null;
  size: number;
  sha256: string;
  download_url: string;
};

export type DocumentLine = {
  id: Id;
  description: string;
  account_id: Id | null;
  tax_code_id: Id | null;
  uom: string | null;
  brand: string | null;
  quantity: Decimal;
  unit_price_minor: Minor;
  discount_rate: Decimal;
  subtotal_minor: Minor;
  tax_minor: Minor;
  total_minor: Minor;
  tax_code?: TaxCode | null;
};

export type BusinessDocument = {
  id: Id;
  type: DocType;
  number: string;
  status: string;
  contact_id: Id | null;
  project_id: Id | null;
  issue_date: DateValue;
  due_date: DateValue | null;
  currency: string;
  exchange_rate: Decimal;
  subtotal_minor: Minor;
  tax_minor: Minor;
  total_minor: Minor;
  balance_minor: Minor;
  reference: string | null;
  notes: string | null;
  terms: string | null;
  source_document_id: Id | null;
  contact?: Contact | null;
  lines?: DocumentLine[];
  attachments?: Attachment[];
};

export type QuickTransaction = {
  id: Id;
  transaction_no: string;
  type: 'income' | 'expense';
  transaction_date: DateValue;
  currency: string;
  exchange_rate: Decimal;
  subtotal_minor: Minor;
  tax_minor: Minor;
  total_minor: Minor;
  description: string;
  reference: string | null;
  status: string;
  contact?: Contact | null;
  category_account?: Account;
  cash_account?: Pick<Account, 'id' | 'name'>;
  attachments?: Attachment[];
};

export type PaymentAllocation = {
  id: Id;
  business_document_id: Id;
  document_amount_minor: Minor;
  payment_amount_minor: Minor;
  base_allocated_minor: Minor;
  fx_gain_loss_minor: Minor;
  document: BusinessDocument;
};

export type Payment = {
  id: Id;
  payment_no: string;
  direction: 'receipt' | 'payment';
  payment_date: DateValue;
  currency: string;
  exchange_rate: Decimal;
  amount_minor: Minor;
  unallocated_minor: Minor;
  status: string;
  contact?: Contact | null;
  allocations: PaymentAllocation[];
};

export type TrialBalanceRow = {
  account_id: Id;
  code: string;
  name: string;
  type: string;
  normal_balance: 'debit' | 'credit';
  debit_minor: Minor;
  credit_minor: Minor;
  balance_minor: Minor;
};

export type Income = {
  rev: TrialBalanceRow[];
  exp: TrialBalanceRow[];
  revenue: Minor;
  expenses: Minor;
  profit_minor: Minor;
  sections: Record<'sales' | 'cost_of_sales' | 'gross_profit' | 'other_income' | 'operating_expenses' | 'net_profit',
    { label: string; rows: TrialBalanceRow[]; total_minor: Minor }>;
  gross_margin_percent: number | null;
};

export type Balance = {
  asset: TrialBalanceRow[];
  liability: TrialBalanceRow[];
  equity: TrialBalanceRow[];
  current_earnings_minor: Minor;
  prior_earnings_minor: Minor;
  unclosed_earnings_minor: Minor;
  assets_minor: Minor;
  liabilities_minor: Minor;
  equity_minor: Minor;
  balanced: boolean;
};

export type Cashflow = {
  operating: Minor;
  investing: Minor;
  financing: Minor;
  unclassified: Minor;
  net_change_minor: Minor;
  net_cash_flows_minor: Minor;
  exchange_effect_minor: Minor;
  opening_cash_minor: Minor;
  closing_cash_minor: Minor;
  reconciled: boolean;
  classification_complete: boolean;
  unclassified_entries: number;
};

export type Health = {
  score: number;
  balanced: boolean;
  profit_margin: number;
  issues: { severity: 'critical' | 'warning' | string; message: string }[];
};

export type CloseItem = {
  id: Id;
  key: string;
  label: string;
  completed: boolean;
  completed_by: Id | null;
  completed_at: string | null;
  evidence: string | null;
};

export type Period = {
  id: Id;
  fiscal_year_id: Id;
  name: string;
  starts_on: DateValue;
  ends_on: DateValue;
  status: 'open' | 'locked' | string;
  locked_at: string | null;
  locked_by: Id | null;
  checklist?: CloseItem[];
};

export type JournalLine = {
  id: Id;
  account_id: Id;
  debit_minor: Minor;
  credit_minor: Minor;
  memo: string | null;
  account: Account;
};

export type JournalEntry = {
  id: Id;
  entry_no: string;
  entry_date: DateValue;
  description: string;
  status: string;
  source_type: string | null;
  source_id: Id | null;
  reverses_entry_id: Id | null;
  posted_at: string | null;
  lines: JournalLine[];
};

export type BankAccount = {
  id: Id;
  active: boolean;
  ledger_account_id: Id;
  name: string;
  bank_name: string | null;
  account_number: string | null;
  currency: string;
  ledger_balance_minor: Minor | null;
  functional_ledger_balance_minor?: Minor | null;
  ledger_label: string | null;
  shared_ledger: boolean;
  ledger_opened_on?: string | null;
  reconciliation_blocker: string | null;
};

export type BankTransaction = {
  id: Id;
  transaction_date: DateValue;
  description: string;
  reference: string | null;
  amount_minor: Minor;
  currency: string;
  source: string;
  status: string;
  matched_type?: string | null;
};

export type MigrationItem = {
  id: Id;
  source_section: string | null;
  source_location: string | null;
  source_label: string;
  detected_type: string | null;
  period: string | null;
  debit_minor: Minor;
  credit_minor: Minor;
  mapped_account_id: Id | null;
  confidence: Decimal;
  validation_status: string;
  provenance: Record<string, unknown> | null;
  mapped_account?: Account | null;
};

export type MigrationJob = {
  id: Id;
  uuid: string;
  name: string;
  status: string;
  source_type: string | null;
  source_filename: string | null;
  source_sha256: string | null;
  detected_periods: number[] | null;
  summary: null | {
    sheet_count?: number;
    sheets?: { title: string; kind: string; rows: number; columns: string }[];
    years?: number[];
    warnings?: string[];
    broken_references?: string[];
    broken_reference_count?: number;
    trial_balance_items?: number;
    requires_review?: boolean;
    message?: string;
    error?: string;
    text_preview?: string;
    scanned_or_low_text?: boolean;
  };
  items?: MigrationItem[];
  items_count?: number;
  approved_at: string | null;
  approved_by: Id | null;
};

export type FixedAsset = {
  id: Id;
  name: string;
  category: string;
  asset_account_id: Id;
  accum_depr_account_id: Id;
  depr_expense_account_id: Id;
  acquired_on: DateValue;
  cost_minor: Minor;
  residual_value_minor: Minor;
  useful_life_months: number;
  method: string;
  accumulated_depreciation_minor: Minor;
  status: string;
};

export type PermissionRecord = {
  id: Id;
  slug: string;
  name: string;
  module: string;
};

export type Role = {
  id: Id;
  name: string;
  slug: string;
  permissions: PermissionRecord[];
};

export type TaxRegime = {
  id: Id;
  country_code: string;
  name: string;
  effective_from: DateValue;
  effective_to: DateValue | null;
  rules: Record<string, unknown>;
  active: boolean | number;
};

export type TaxReturn = {
  id: Id;
  type: string;
  period_start: DateValue;
  period_end: DateValue;
  amount_minor: Minor;
  status: string;
  calculation: Record<string, unknown> | null;
};

export type AIActivity = {
  id: Id;
  mode: string;
  task_type: string;
  model: string | null;
  provider: string | null;
  paid: boolean | number;
  status: string;
  created_at: string;
};

export type FinancialMetric = 'revenue' | 'expenses' | 'profit' | 'assets' | 'cash'
  | 'cost_of_sales' | 'gross_profit' | 'operating_expenses';

export type ExplainResponse = {
  metric: FinancialMetric;
  currency: string;
  from: string | null;
  to: string;
  total_minor: Minor;
  calculation: string;
  ai_used: false;
  lines: PageList<{
    id: Id;
    journal_id: Id;
    entry_no: string;
    entry_date: DateValue;
    description: string;
    source_type: string | null;
    source_id: Id | null;
    account_id: Id;
    code: string;
    account_name: string;
    debit_minor: Minor;
    credit_minor: Minor;
    memo: string | null;
  }>;
};

export type AdminUser = {
  id: Id;
  name: string;
  display_name: string | null;
  username: string;
  email: string;
  phone: string | null;
  job_title: string | null;
  status: string; // company membership status
  account_status: string; // global platform status
  roles: Role[];
  two_factor_enabled?: boolean;
  two_factor_required?: boolean;
  two_factor_admin_exempt?: boolean;
};

export const ALLOWED_CURRENCIES = [
  'NGN',
  'USD',
  'GBP',
  'EUR',
  'CAD',
  'AUD',
  'GHS',
  'ZAR',
  'KES',
  'EGP',
  'CHF',
] as const;
