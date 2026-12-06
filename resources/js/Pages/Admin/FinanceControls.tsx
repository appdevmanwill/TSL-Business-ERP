import ContextHelp from "@/Components/ContextHelp";
import React, { useState } from "react";
import { Head, Link, useForm, usePage } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import { Card, ErrorSummary, Title } from "@/Components/UI";
import { SharedProps } from "@/types";
import "../../../css/business-workflows.css";
type Account = {
  id: number;
  code: string;
  name: string;
  type: string;
  subtype: string;
};
type Code = {
  id: number;
  code: string;
  name: string;
  rate: string;
  usage: string;
  effective_from: string | null;
  effective_to: string | null;
  version: number;
  active: boolean;
  output_account_id: number;
  input_account_id: number;
};
type ReviewPolicy = { enabled: boolean; can_manage: boolean };

function ReviewPolicyCard({ policy, path, title, label, saveLabel, children }: {
  policy: ReviewPolicy;
  path: string;
  title: string;
  label: string;
  saveLabel: string;
  children: React.ReactNode;
}) {
  const form = useForm({ enabled: policy.enabled, confirmed: false });

  return (
    <Card title={title}>
      <p>{policy.enabled ? "Required." : "Off."} {children}</p>
      {policy.can_manage && (
        <form className="workflow-form" onSubmit={(event) => {
          event.preventDefault();
          form.put(path, {
            preserveScroll: true,
            onSuccess: () => form.reset("confirmed"),
          });
        }}>
          <ErrorSummary errors={form.errors} />
          <label>
            <input type="checkbox" checked={form.data.enabled} onChange={(event) =>
              form.setData({ enabled: event.target.checked, confirmed: false })} />
            {label}
          </label>
          {form.data.enabled !== policy.enabled && <>
            <label>
              <input type="checkbox" checked={form.data.confirmed} onChange={(event) => form.setData("confirmed", event.target.checked)} />
              I confirm this change to the company’s approval policy.
            </label>
            <button className="btn btn-primary" disabled={!form.data.confirmed || form.processing}>
              {saveLabel}
            </button>
          </>}
        </form>
      )}
    </Card>
  );
}

export default function FinanceControls(p: {
  accounts: Account[];
  taxCodes: Code[];
  defaults: Record<"income" | "expense" | "invoice" | "bill", number>;
  documentApproval: ReviewPolicy;
  transactionReview: ReviewPolicy;
  accountingActionReview: ReviewPolicy;
  paymentReview: ReviewPolicy;
}) {
  const { auth } = usePage<SharedProps>().props;
  const [editing, setEditing] = useState<Code | null>(null);
  const form = useForm({
    code: "",
    name: "",
    percent: "7.5",
    usage: "both",
    effective_from: "",
    effective_to: "",
    output_account_id: String(
      p.accounts.find((x) => x.type === "liability" && x.subtype === "tax")
        ?.id || "",
    ),
    input_account_id: String(
      p.accounts.find((x) => x.type === "asset" && x.subtype === "tax")?.id ||
        "",
    ),
    active: true,
    confirmed: false,
  });
  const defaults = useForm({ ...p.defaults, confirmed: false });
  const edit = (code: Code) => {
    setEditing(code);
    form.setData({
      code: code.code,
      name: code.name,
      percent: String(Number(code.rate) * 100),
      usage: code.usage,
      effective_from: code.effective_from?.slice(0, 10) || "",
      effective_to: code.effective_to?.slice(0, 10) || "",
      output_account_id: String(code.output_account_id),
      input_account_id: String(code.input_account_id),
      active: code.active,
      confirmed: false,
    });
  };
  return (
    <AppLayout>
      <Head title="Finance defaults & TaxCodes" />
      <div className="workflow-section">
        <div className="workflow-actions">
          <span>
            Finance Defaults <ContextHelp topic="finance-defaults" />
          </span>
        </div>
        <Title
          title="Finance defaults & TaxCodes"
          sub="Govern new-work classifications and VAT choices without rewriting history."
          actions={
            <Link className="btn btn-secondary" href="/admin/settings">
              Settings control centre
            </Link>
          }
        />
        <ReviewPolicyCard policy={p.documentApproval} path="/admin/settings/finance/document-approval"
          title="Independent document approval" label="Require independent approval" saveLabel="Save approval policy">
          A colleague who did not prepare the current version must approve it and someone outside the preparation team must post it. Make sure your team has an independent reviewer before enabling this. Existing approved documents awaiting posting or conversion may need a fresh review.
        </ReviewPolicyCard>
        <ReviewPolicyCard policy={p.transactionReview} path="/admin/settings/finance/transaction-review"
          title="Independent review of quick transactions" label="Require independent transaction review" saveLabel="Save transaction review policy">
          Staff prepare income and expenses as drafts. An authorised colleague outside the preparation team reviews and posts each draft.
        </ReviewPolicyCard>
        <ReviewPolicyCard policy={p.accountingActionReview} path="/admin/settings/finance/accounting-action-review"
          title="Review of reversals and period reopening" label="Require independent accounting action review" saveLabel="Save accounting action policy">
          A colleague with authority over the affected record and the accounting approval grant must approve each reversal or period reopening.
        </ReviewPolicyCard>
        <ReviewPolicyCard policy={p.paymentReview} path="/admin/settings/finance/payment-review"
          title="Independent payment review" label="Require independent payment review" saveLabel="Save payment review policy">
          A colleague with payment posting authority must approve each receipt or supplier payment prepared by another person.
        </ReviewPolicyCard>
        <Card title="New-work classification defaults">
          <p>
            Each choice is an existing company account. New document lines save
            the selected account. Changing defaults never reclassifies existing
            draft selections or posted journals.
          </p>
          <form
            className="workflow-form"
            onSubmit={(e) => {
              e.preventDefault();
              defaults.put("/admin/settings/finance/defaults");
            }}
          >
            <ErrorSummary errors={defaults.errors} />
            <div className="workflow-grid">
              {(["income", "expense", "invoice", "bill"] as const).map(
                (key) => (
                  <label key={key}>
                    {key} default
                    <select
                      disabled={!auth.permissions.includes("accounting.manage")}
                      value={defaults.data[key]}
                      onChange={(e) =>
                        defaults.setData(key, Number(e.target.value))
                      }
                    >
                      {p.accounts
                        .filter((x) =>
                          (["income", "invoice"].includes(key)
                            ? ["income", "other_income"]
                            : ["expense", "cost_of_sales"]
                          ).includes(x.type),
                        )
                        .map((x) => (
                          <option key={x.id} value={x.id}>
                            {x.code} · {x.name}
                          </option>
                        ))}
                    </select>
                  </label>
                ),
              )}
            </div>
            {auth.permissions.includes("settings.manage") &&
              auth.permissions.includes("accounting.manage") && (
                <>
                  <label>
                    <input
                      type="checkbox"
                      checked={defaults.data.confirmed}
                      onChange={(e) =>
                        defaults.setData("confirmed", e.target.checked)
                      }
                    />
                    I confirm these defaults for new work only.
                  </label>
                  <button
                    className="btn btn-primary"
                    disabled={!defaults.data.confirmed || defaults.processing}
                  >
                    Save classification defaults
                  </button>
                </>
              )}
          </form>
        </Card>
        <Card title="Company TaxCodes">
          {p.taxCodes.map((code) => (
            <div className="workflow-row" key={code.id}>
              <strong>
                {code.code} · {code.name}
              </strong>
              <p>
                {Number(code.rate) * 100}% · {code.usage} · version{" "}
                {code.version} · {code.active ? "Active" : "Inactive"} ·{" "}
                {code.effective_from?.slice(0, 10) || "No start restriction"} to{" "}
                {code.effective_to?.slice(0, 10) || "Open end"}
              </p>
              {auth.permissions.includes("tax.manage") && (
                <button
                  className="btn btn-secondary"
                  onClick={() => edit(code)}
                >
                  Edit / create next revision
                </button>
              )}
            </div>
          ))}
          <Link className="btn btn-secondary" href="/admin/settings/documents">
            Choose default VAT for new document lines
          </Link>
        </Card>
        {auth.permissions.includes("tax.manage") && (
          <Card
            title={
              editing ? `Revise ${editing.code}` : "Create company TaxCode"
            }
          >
            <form
              className="workflow-form"
              onSubmit={(e) => {
                e.preventDefault();
                editing
                  ? form.put(`/admin/settings/finance/tax-codes/${editing.id}`)
                  : form.post("/admin/settings/finance/tax-codes");
              }}
            >
              <ErrorSummary errors={form.errors} />
              <div className="workflow-grid">
                <label>
                  Code
                  <input
                    required
                    maxLength={40}
                    value={form.data.code}
                    onChange={(e) => form.setData("code", e.target.value)}
                  />
                </label>
                <label>
                  Name
                  <input
                    required
                    maxLength={150}
                    value={form.data.name}
                    onChange={(e) => form.setData("name", e.target.value)}
                  />
                </label>
                <label>
                  VAT rate · percent
                  <input
                    required
                    type="number"
                    step="0.0001"
                    min="0"
                    max="100"
                    value={form.data.percent}
                    onChange={(e) => form.setData("percent", e.target.value)}
                  />
                </label>
                <label>
                  Use
                  <select
                    value={form.data.usage}
                    onChange={(e) => form.setData("usage", e.target.value)}
                  >
                    <option value="both">Sales and purchases</option>
                    <option value="sales">Sales only</option>
                    <option value="purchase">Purchases only</option>
                  </select>
                </label>
                {(["effective_from", "effective_to"] as const).map((k) => (
                  <label key={k}>
                    {k.replaceAll("_", " ")}
                    <input
                      type="date"
                      value={form.data[k]}
                      onChange={(e) => form.setData(k, e.target.value)}
                    />
                  </label>
                ))}
                {(["output_account_id", "input_account_id"] as const).map(
                  (k) => (
                    <label key={k}>
                      {k === "output_account_id"
                        ? "Output VAT liability"
                        : "Input VAT asset"}
                      <select
                        required
                        value={form.data[k]}
                        onChange={(e) => form.setData(k, e.target.value)}
                      >
                        {p.accounts
                          .filter(
                            (x) =>
                              x.subtype === "tax" &&
                              x.type ===
                                (k === "output_account_id"
                                  ? "liability"
                                  : "asset"),
                          )
                          .map((x) => (
                            <option key={x.id} value={x.id}>
                              {x.code} · {x.name}
                            </option>
                          ))}
                      </select>
                    </label>
                  ),
                )}
              </div>
              <label>
                <input
                  type="checkbox"
                  checked={form.data.active}
                  onChange={(e) => form.setData("active", e.target.checked)}
                />
                Available for new applicable work
              </label>
              <p>
                Versions and audit history retain changes. Saved document tax
                amounts/rate labels remain frozen; this does not alter corporate
                statutory rates or file returns. An expired/inapplicable code
                cannot be selected for a new source date.
              </p>
              <label>
                <input
                  type="checkbox"
                  checked={form.data.confirmed}
                  onChange={(e) => form.setData("confirmed", e.target.checked)}
                />
                I reviewed the rate, usage, dates and VAT account mappings.
              </label>
              <div className="workflow-actions">
                <button
                  className="btn btn-primary"
                  disabled={!form.data.confirmed || form.processing}
                >
                  Save TaxCode revision
                </button>
                {editing && (
                  <button
                    type="button"
                    className="btn btn-secondary"
                    onClick={() => {
                      setEditing(null);
                      form.reset();
                    }}
                  >
                    Create another code
                  </button>
                )}
              </div>
            </form>
          </Card>
        )}
      </div>
    </AppLayout>
  );
}
