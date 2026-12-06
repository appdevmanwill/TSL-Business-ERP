import {
  Account,
  BusinessDocument,
  Contact,
  DocType,
  Project,
  TaxCode,
} from "@/types";

export type CustomerSnapshot = {
  name: string;
  address: string;
  contact_person: string;
  email: string;
  phone: string;
  tax_id: string;
};
export type Layout = {
  schema_version: number;
  title: string;
  theme_color: string;
  logo_visible: boolean;
  letterhead_visible: boolean;
  letterhead_align?: "left" | "center" | "right";
  tax_identity_visible: boolean;
  header_mode?: "standard" | "artwork_replace";
  company_name_visible?: boolean;
  address_visible?: boolean;
  email_visible?: boolean;
  phone_visible?: boolean;
  tin_visible?: boolean;
  vat_visible?: boolean;
  amount_words_visible: boolean;
  reference_visible?: boolean;
  columns: { key: string; label: string; visible: boolean }[];
  blocks: {
    key: string;
    visible: boolean;
    align: "left" | "center" | "right";
  }[];
  custom_columns: { key: string; label: string }[];
};
export type PaymentTerms = {
  mode: "text" | "percentage";
  text: string;
  stages: { label: string; percentage: string }[];
};
export type StudioConfig = {
  layout?: Layout;
  payment_terms?: PaymentTerms;
  bank_account_ids?: number[];
  signatory_ids?: number[];
  template_id?: number | null;
};
export type StudioDocument = Omit<BusinessDocument, "lines"> & Partial<Record<ClassificationField, number | null>> & {
  service_contract_id?: number | null;
  accounting?: DocumentAccounting | null;
  draft_revision?: string;
  revision_number?: number;
  revision_requires_signer?: boolean;
  signature_confirmation?: {
    actor_name: string;
    confirmed_at: string;
    kind: string;
  } | null;
  customer_snapshot?: Partial<CustomerSnapshot> | null;
  presentation?: StudioConfig | null;
  converted_from_document_id?: number | null;
  lines?: (NonNullable<BusinessDocument["lines"]>[number] & {
    product_id?: number | null;
    sku_snapshot?: string | null;
    metadata?: { custom_values?: Record<string, string> };
  })[];
};
export type DocumentAccounting = {
  account_id: string;
  sales_category: string;
  discount_type: "none" | "percentage" | "fixed";
  discount_value: string;
  tax_code_id: string;
  tax_mode?: "line";
};
export type DocumentDraft = {
  uuid: string;
  revision: number;
  payload: Record<string, unknown>;
  updated_at?: string | null;
  document_id?: number | null;
  document_revision?: number;
  type?: string;
};
export type StudioSettings = {
  defaults: {
    presentation?: Layout;
    template_id?: number | null;
    payment_terms?: PaymentTerms;
    bank_account_ids?: number[];
    signatory_ids?: number[];
    due_days?: number;
    terms?: string;
    notes?: string;
    default_tax_code_id?: number | null;
    currency?: string;
  };
  templates: { id: number; name: string; version: number; schema: Layout }[];
  bankAccounts: {
    id: number;
    name: string;
    bank_name?: string;
    account_number?: string;
    currency: string;
  }[];
  signatories: {
    id: number;
    name: string;
    title?: string;
    signature_configured?: boolean;
  }[];
  enabledCurrencies: string[];
  currencyRates: {
    currency: string;
    rate: string;
    effective_date: string;
    active: boolean;
  }[];
  defaultWarnings?: string[];
};
export type StudioFormProps = {
  dimensionOptions?: ClassificationOptions;
  type: DocType;
  contacts: Contact[];
  projects: Project[];
  accounts: Account[];
  taxCodes: TaxCode[];
  document?: StudioDocument | null;
  studioSettings?: StudioSettings;
  studioWarnings?: string[];
  preselectedContactId?: number | null;
  preselectedProjectId?: number | null;
  preselectedContractId?: number | null;
  serviceContracts?: { id: number; project_id: number; reference: string; agreed_on: string }[];
  preselectedTemplateId?: number | null;
  draft?: DocumentDraft;
  drafts?: Omit<DocumentDraft, "payload">[];
};
export const defaultLayout: Layout = {
  schema_version: 1,
  title: "",
  theme_color: "#1769ff",
  logo_visible: true,
  letterhead_visible: true,
  letterhead_align: "center",
  tax_identity_visible: true,
  amount_words_visible: true,
  reference_visible: true,
  columns: [
    { key: "description", label: "Description", visible: true },
    { key: "brand", label: "Brand", visible: false },
    { key: "uom", label: "UOM", visible: false },
    { key: "quantity", label: "Quantity", visible: true },
    { key: "unit_price", label: "Unit price", visible: true },
    { key: "discount", label: "Discount", visible: false },
    { key: "tax", label: "Tax", visible: false },
    { key: "amount", label: "Amount", visible: true },
  ],
  blocks: ["payment_terms", "banks", "notes", "terms", "signatories"].map(
    (key) => ({ key, visible: true, align: "left" }),
  ),
  custom_columns: [],
};
import type { ClassificationField, ClassificationOptions } from "@/Components/FinancialClassification";
