import ContextHelp from "@/Components/ContextHelp";
import React from "react";
import { Head, Link } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import { Card, Money, Title } from "@/Components/UI";
import CurrentTaxPosting, { type CurrentTax } from "./CurrentTaxPosting";
import CurrentTaxSettlement, { type TaxSettlements } from "./CurrentTaxSettlement";
import "../../../css/business-workflows.css";
type Report = {
  policy_version: string;
  policy_sha256: string;
  source_fingerprint: string;
  classification: string;
  cit_rate: string;
  notes: string[];
  book_software_amortisation_minor?: number;
  book_software_impairment_minor?: number;
  software_disposal_present?: boolean;
  book_lease_interest_minor?: number;
  book_lease_depreciation_minor?: number;
  ledger_currency?: string;
  inputs?: { software_treatment_reference?: string; lease_treatment_reference?: string };
  policy: { source: string; verified_on: string; scope: string };
  capital_allowances: {
    name: string;
    class: number;
    rate: string;
    cost_minor: number;
    prior_allowances_minor: number;
    annual_allowance_minor: number;
    initial_allowance_minor: number;
    closing_residue_minor: number;
    reason: string;
  }[];
  [key: string]: unknown;
};
export default function TaxCalculation({
  record: r,
  currentTax,
  taxSettlements,
}: {
  currentTax: CurrentTax;
  taxSettlements: TaxSettlements;
  record: {
    id: number;
    type: string;
    period_start: string;
    period_end: string;
    status: string;
    amount_minor: number;
    calculation: Report | null;
  };
}) {
  const c = r.calculation;
  const rows = [
    ["accounting_profit_minor", "Accounting profit / loss"],
    ["depreciation_add_back_minor", "Book depreciation add-back"],
    ["other_add_back_minor", "Other disallowable add-backs"],
    ["deductions_minor", "Reviewed deductions / exempt income"],
    ["adjusted_profit_minor", "Adjusted profit / loss"],
    ["assessable_profit_minor", "Assessable profit · levy basis"],
    ["loss_used_minor", "Same-trade losses utilised"],
    ["loss_carried_forward_minor", "Loss carried forward"],
    ["allowance_current_minor", "Current annual capital allowances"],
    ["allowance_available_minor", "Current plus brought-forward allowances"],
    ["allowance_used_minor", "Allowances used after losses"],
    [
      "allowance_carried_forward_minor",
      "Unutilised allowances carried forward",
    ],
    ["taxable_profit_minor", "Taxable profit"],
    ["cit_minor", "Company income tax"],
    ["development_levy_minor", "Development levy"],
    [
      "education_tax_minor",
      "Legacy education tax · not applied by current policy",
    ],
    ["minimum_net_income_minor", "Net income · minimum effective-tax basis"],
    [
      "minimum_effective_amount_minor",
      "Applicable minimum effective covered-tax amount",
    ],
    ["minimum_top_up_minor", "Additional effective-tax top-up"],
    ["tax_total_minor", "Total calculated tax / levy"],
  ];
  return (
    <AppLayout>
      <Head title={`Tax review report ${r.id}`} />
      <div className="workflow-section">
        <div className="workflow-actions">
          <span>
            Statutory Tax <ContextHelp topic="statutory-tax" />
          </span>
        </div>
        <Title
          title={`Tax review report #${r.id}`}
          sub={`${r.period_start.slice(0, 10)} through ${r.period_end.slice(0, 10)} · ${r.status}`}
          actions={
            <div className="workflow-actions">
              <Link className="btn btn-secondary" href="/tax">
                Tax workspace
              </Link>
              {taxSettlements.provisions.length > 0 && <Link className="btn btn-secondary" href={`/tax/filing?calculation=${r.id}`}>
                Prepare filing workbook
              </Link>}
              <button
                className="btn btn-secondary"
                onClick={() => window.print()}
              >
                Print calculation
              </button>
              <a
                className="btn btn-secondary"
                href={`/tax/calculations/${r.id}/download`}
              >
                Download calculation JSON
              </a>
            </div>
          }
        />
        {c?.policy_version && <CurrentTaxPosting currentTax={currentTax} calculationId={r.id} periodEnd={r.period_end.slice(0, 10)}
          amounts={{ expense: Number(c.tax_total_minor), cit: Number(c.cit_minor),
            levy: Number(c.development_levy_minor), top_up: Number(c.minimum_top_up_minor) }} />}
        <CurrentTaxSettlement data={taxSettlements} />
        {!c?.policy_version ? (
          <Card title="Legacy saved tax record">
            <p>
              This older record has no reproducible verified-policy calculation.
              Recorded amount: <Money amount={r.amount_minor} currency="NGN" />.
              Review its original evidence.
            </p>
          </Card>
        ) : (
          <>
            <Card title="Frozen calculation basis">
              <p>
                {c.policy_version} · researched {c.policy.verified_on} ·{" "}
                {c.classification} company · CIT {Number(c.cit_rate) * 100}%
              </p>
              <p>{c.policy.scope}</p>
              <a href={c.policy.source} target="_blank" rel="noreferrer">
                Official statutory source
              </a>
              <p style={{ overflowWrap: "anywhere" }}>
                Policy SHA-256 {c.policy_sha256}
              </p>
              <p style={{ overflowWrap: "anywhere" }}>
                Ledger fingerprint {c.source_fingerprint}
              </p>
              {c.inputs?.software_treatment_reference && (
                <div>
                  {c.book_software_amortisation_minor !== undefined && <p>Book software amortisation <Money amount={c.book_software_amortisation_minor} currency={c.ledger_currency || "NGN"} />.</p>}
                  {c.book_software_impairment_minor !== undefined && <p>Net book software impairment <Money amount={c.book_software_impairment_minor} currency={c.ledger_currency || "NGN"} />.</p>}
                  {c.software_disposal_present && <p>This period includes a posted software disposal.</p>}
                  <p>Reviewed software tax treatment {c.inputs.software_treatment_reference}.</p>
                </div>
              )}
              {c.inputs?.lease_treatment_reference && (
                <div>
                  {c.book_lease_interest_minor !== undefined && <p>Book lease interest <Money amount={c.book_lease_interest_minor} currency={c.ledger_currency || "NGN"} />.</p>}
                  {c.book_lease_depreciation_minor !== undefined && <p>Book right-of-use depreciation <Money amount={c.book_lease_depreciation_minor} currency={c.ledger_currency || "NGN"} />.</p>}
                  <p>Reviewed lease tax treatment {c.inputs.lease_treatment_reference}.</p>
                </div>
              )}
              <p>
                Saved inputs and results remain unchanged when later settings or
                journals change.
              </p>
            </Card>
            <Card title="Transparent computation · NGN">
              <dl className="workflow-facts">
                {rows.map(([key, label]) => (
                  <React.Fragment key={key}>
                    <dt>{label}</dt>
                    <dd>
                      <Money amount={Number(c[key] || 0)} currency="NGN" />
                    </dd>
                  </React.Fragment>
                ))}
              </dl>
            </Card>
            <Card title="Capital allowance note">
              {c.capital_allowances.map((a, index) => (
                <div className="workflow-row" key={index}>
                  <strong>
                    {a.name} · class {a.class} · {Number(a.rate) * 100}%
                  </strong>
                  <p>
                    Qualifying cost{" "}
                    <Money amount={a.cost_minor} currency="NGN" /> · prior
                    allowances{" "}
                    <Money amount={a.prior_allowances_minor} currency="NGN" />
                  </p>
                  <p>
                    Annual allowance{" "}
                    <Money amount={a.annual_allowance_minor} currency="NGN" /> ·
                    initial allowance{" "}
                    <Money amount={a.initial_allowance_minor} currency="NGN" />{" "}
                    · residue{" "}
                    <Money amount={a.closing_residue_minor} currency="NGN" />
                  </p>
                  <p>{a.reason}</p>
                </div>
              ))}
              {!c.capital_allowances.length && (
                <p>No asset allowance schedule was claimed.</p>
              )}
            </Card>
            <Card title="Inputs, adjustments and limitations">
              {c.notes.map((n) => (
                <p key={n}>{n}</p>
              ))}
              <details>
                <summary>Exact saved inputs</summary>
                <pre
                  style={{ whiteSpace: "pre-wrap", overflowWrap: "anywhere" }}
                >
                  {JSON.stringify(c.inputs, null, 2)}
                </pre>
              </details>
              <p>
                No ledger postings, tax authority filing, payment or legal
                certification was performed.
              </p>
            </Card>
          </>
        )}
      </div>
    </AppLayout>
  );
}
