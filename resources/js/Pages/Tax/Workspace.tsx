import ContextHelp from "@/Components/ContextHelp";
import React from "react";
import { Head, Link, useForm, usePage } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import { Card, ErrorSummary, Money, Pagination, Title } from "@/Components/UI";
import { PageList, SharedProps } from "@/types";
import "../../../css/business-workflows.css";
type Policy = {
  effective_from: string;
  verified_on: string;
  scope: string;
  source: string;
  references: string;
  cit_rate: string;
  development_rate: string;
  minimum_effective_rate: string;
  small_turnover_minor: number;
  small_fixed_assets_minor: number;
};
type AssetRow = {
  name: string;
  class: string;
  cost: string;
  prior_allowances: string;
  prior_years: string;
  pre_2026: boolean;
  in_use: boolean;
  qualifying_confirmed: boolean;
  taxable_use_percent: string;
  acquired_on: string;
};
export default function TaxWorkspace(p: {
  returns: PageList<{
    id: number;
    type: string;
    period_start: string;
    period_end: string;
    amount_minor: number;
    status: string;
    policy_version: string | null;
  }>;
  policies: Record<string, Policy>;
  today: string;
  assets: {
    id: number;
    name: string;
    cost_minor: number;
    acquired_on: string;
    policy_snapshot: { tax_class?: number } | null;
  }[];
}) {
  const { auth, company } = usePage<SharedProps>().props;
  const form = useForm({
    policy_version: Object.keys(p.policies)[0] || "",
    period_start: `${p.today.slice(0, 4)}-01-01`,
    period_end: p.today,
    scope: "ordinary_resident_single_trade",
    turnover: "0.00",
    fixed_assets: "0.00",
    profit_mode: company?.base_currency === "NGN" ? "ledger" : "reviewed_ngn",
    reviewed_profit: "",
    reviewed_depreciation: "",
    conversion_reason: "",
    software_treatment_reference: "",
    lease_treatment_reference: "",
    loss_brought_forward: "0.00",
    allowance_brought_forward: "0.00",
    franked_income: "0.00",
    unrealised_net_gain: "0.00",
    adjustments: [] as { kind: string; label: string; amount: string }[],
    assets: [] as AssetRow[],
    confirmed: false,
    loss_scope_confirmed: false,
    calculation_uuid: crypto.randomUUID(),
  });
  const policy = p.policies[form.data.policy_version];
  const addAsset = (a?: (typeof p.assets)[number]) =>
    form.setData("assets", [
      ...form.data.assets,
      {
        name: a?.name || "",
        class: String(a?.policy_snapshot?.tax_class || ""),
        cost: a ? String(a.cost_minor / 100) : "",
        prior_allowances: "0.00",
        prior_years: "0",
        pre_2026: !!a && a.acquired_on.slice(0, 10) < "2026-01-01",
        in_use: false,
        qualifying_confirmed: false,
        taxable_use_percent: "100",
        acquired_on: a?.acquired_on.slice(0, 10) || p.today,
      },
    ]);
  const assetField = <K extends keyof AssetRow>(
    index: number,
    key: K,
    value: AssetRow[K],
  ) =>
    form.setData(
      "assets",
      form.data.assets.map((a, n) =>
        n === index ? { ...a, [key]: value } : a,
      ),
    );
  return (
    <AppLayout>
      <Head title="Tax & capital allowances" />
      <div className="workflow-section">
        <div className="workflow-actions">
          <span>
            Statutory Tax <ContextHelp topic="statutory-tax" />
          </span>
        </div>
        <Title
          title="Tax & capital allowances"
          sub="Versioned calculations for review, separate from VAT posting and filing."
          actions={
            <div className="workflow-actions">
              <Link className="btn btn-secondary" href="/tax/withholding">Withholding tax</Link>
              <Link className="btn btn-secondary" href="/tax/monthly">Monthly tax schedules</Link>
              <Link className="btn btn-secondary" href="/tax/deferred">Deferred tax</Link>
              <Link className="btn btn-secondary" href="/tax/filing">Filing workbooks</Link>
              <Link className="btn btn-secondary" href="/assets">
                Asset register
              </Link>
              {auth.permissions.includes("accounting.view") && (
                <Link
                  className="btn btn-secondary"
                  href="/admin/settings/finance"
                >
                  Company TaxCodes
                </Link>
              )}
            </div>
          }
        />
        <Card title="Applicable policy and scope">
          <p>
            Current source research is recorded as of 22 October 2026. Each
            saved report retains its exact policy, inputs and ledger
            fingerprint. Recalculate after a law or source-ledger change; saved
            reports do not silently change.
          </p>
          {Object.entries(p.policies).map(([key, x]) => (
            <details key={key} open>
              <summary>
                {key} · effective {x.effective_from}
              </summary>
              <p>{x.scope}</p>
              <p>
                Ordinary CIT {Number(x.cit_rate) * 100}% · qualifying
                small-company CIT 0% · development levy{" "}
                {Number(x.development_rate) * 100}% · covered large-company
                effective-tax floor {Number(x.minimum_effective_rate) * 100}%.
              </p>
              <p>
                Small-company annual turnover at most{" "}
                <Money amount={x.small_turnover_minor} currency="NGN" /> and
                fixed assets at most{" "}
                <Money amount={x.small_fixed_assets_minor} currency="NGN" />.
              </p>
              <a href={x.source} target="_blank" rel="noreferrer">
                Official source · {x.references}
              </a>
            </details>
          ))}
          <p>
            Petroleum, insurance, free zones, MNE groups, incentives, multiple
            trades with ring-fenced losses and pre-2026/cross-regime periods
            need a separate verified policy and specialist review. WHT/PAYE and
            filing are separate workflows. Do not select ordinary-company
            treatment for those circumstances.
          </p>
        </Card>
        {auth.permissions.includes("tax.manage") && (
          <Card title="Prepare a transparent tax calculation">
            <form
              className="workflow-form"
              onSubmit={(e) => {
                e.preventDefault();
                form.post("/tax/calculations");
              }}
            >
              <ErrorSummary errors={form.errors} />
              <div className="workflow-grid">
                <label>
                  Policy version
                  <select
                    required
                    value={form.data.policy_version}
                    onChange={(e) =>
                      form.setData("policy_version", e.target.value)
                    }
                  >
                    {Object.keys(p.policies).map((x) => (
                      <option key={x}>{x}</option>
                    ))}
                  </select>
                </label>
                <label>
                  Basis period start
                  <input
                    required
                    type="date"
                    min={policy?.effective_from}
                    value={form.data.period_start}
                    onChange={(e) =>
                      form.setData("period_start", e.target.value)
                    }
                  />
                </label>
                <label>
                  Basis period end
                  <input
                    required
                    type="date"
                    value={form.data.period_end}
                    onChange={(e) => form.setData("period_end", e.target.value)}
                  />
                </label>
                <label>
                  Annual gross turnover · NGN
                  <input
                    required
                    type="number"
                    step="0.01"
                    min="0"
                    value={form.data.turnover}
                    onChange={(e) => form.setData("turnover", e.target.value)}
                  />
                </label>
                <label>
                  Total fixed assets for classification · NGN
                  <input
                    required
                    type="number"
                    step="0.01"
                    min="0"
                    value={form.data.fixed_assets}
                    onChange={(e) =>
                      form.setData("fixed_assets", e.target.value)
                    }
                  />
                </label>
                <label>
                  Accounting source
                  <select
                    value={form.data.profit_mode}
                    onChange={(e) =>
                      form.setData("profit_mode", e.target.value)
                    }
                  >
                    {company?.base_currency === "NGN" && (
                      <option value="ledger">
                        Posted NGN accrual profit and depreciation
                      </option>
                    )}
                    <option value="reviewed_ngn">
                      Reviewed NGN amounts with reconciliation
                    </option>
                  </select>
                </label>
              </div>
              {form.data.profit_mode === "reviewed_ngn" && (
                <div className="workflow-grid">
                  <label>
                    Reviewed accounting profit / loss · NGN
                    <input
                      required
                      type="number"
                      step="0.01"
                      value={form.data.reviewed_profit}
                      onChange={(e) =>
                        form.setData("reviewed_profit", e.target.value)
                      }
                    />
                  </label>
                  <label>
                    Reviewed book depreciation · NGN
                    <input
                      required
                      type="number"
                      step="0.01"
                      min="0"
                      value={form.data.reviewed_depreciation}
                      onChange={(e) =>
                        form.setData("reviewed_depreciation", e.target.value)
                      }
                    />
                  </label>
                  <label>
                    Reconciliation / currency conversion basis
                    <textarea
                      required
                      minLength={10}
                      maxLength={1000}
                      value={form.data.conversion_reason}
                      onChange={(e) =>
                        form.setData("conversion_reason", e.target.value)
                      }
                    />
                  </label>
                </div>
              )}
              <p>
                Book depreciation is added back automatically from the selected
                source. Exclude it from the other add-backs below. Provide
                supported deductions/exempt income and disallowable expenses as
                individually labelled adjustments.
              </p>
              <fieldset>
                <legend>Other reviewed tax adjustments · NGN</legend>
                {form.data.adjustments.map((a, index) => (
                  <div className="workflow-grid workflow-row" key={index}>
                    <label>
                      Treatment
                      <select
                        value={a.kind}
                        onChange={(e) =>
                          form.setData(
                            "adjustments",
                            form.data.adjustments.map((x, n) =>
                              n === index ? { ...x, kind: e.target.value } : x,
                            ),
                          )
                        }
                      >
                        <option value="add_back">Add back / disallow</option>
                        <option value="deduct">
                          Deduct / exempt income adjustment
                        </option>
                      </select>
                    </label>
                    <label>
                      Basis / evidence
                      <input
                        required
                        minLength={5}
                        maxLength={255}
                        value={a.label}
                        onChange={(e) =>
                          form.setData(
                            "adjustments",
                            form.data.adjustments.map((x, n) =>
                              n === index ? { ...x, label: e.target.value } : x,
                            ),
                          )
                        }
                      />
                    </label>
                    <label>
                      Amount
                      <input
                        required
                        type="number"
                        min="0"
                        step="0.01"
                        value={a.amount}
                        onChange={(e) =>
                          form.setData(
                            "adjustments",
                            form.data.adjustments.map((x, n) =>
                              n === index
                                ? { ...x, amount: e.target.value }
                                : x,
                            ),
                          )
                        }
                      />
                    </label>
                    <button
                      type="button"
                      className="btn btn-secondary"
                      onClick={() =>
                        form.setData(
                          "adjustments",
                          form.data.adjustments.filter((_, n) => n !== index),
                        )
                      }
                    >
                      Remove adjustment
                    </button>
                  </div>
                ))}
                <button
                  type="button"
                  className="btn btn-secondary"
                  onClick={() =>
                    form.setData("adjustments", [
                      ...form.data.adjustments,
                      { kind: "add_back", label: "", amount: "0.00" },
                    ])
                  }
                >
                  Add reviewed adjustment
                </button>
              </fieldset>
              <label>
                Reviewed software asset tax treatment
                <input maxLength={500} value={form.data.software_treatment_reference}
                  onChange={(event) => form.setData("software_treatment_reference", event.target.value)} />
                <small>Required for periods with software amortisation, impairment or a posted disposal. Record any applicable reviewed adjustments above.</small>
              </label>
              <label>
                Reviewed lease tax treatment
                <input maxLength={500} value={form.data.lease_treatment_reference}
                  onChange={(event) => form.setData("lease_treatment_reference", event.target.value)} />
                <small>Required for periods with posted lease interest or right-of-use depreciation. Record any applicable reviewed adjustments above.</small>
              </label>
              <div className="workflow-grid">
                {(
                  [
                    [
                      "loss_brought_forward",
                      "Supported same-trade loss brought forward",
                    ],
                    [
                      "allowance_brought_forward",
                      "Unutilised allowance brought forward",
                    ],
                    [
                      "franked_income",
                      "Franked investment income in accounting profit · minimum effective tax",
                    ],
                    [
                      "unrealised_net_gain",
                      "Unrealised net gain in accounting profit · negative for net loss",
                    ],
                  ] as const
                ).map(([key, label]) => (
                  <label key={key}>
                    {label} · NGN
                    <input
                      required
                      type="number"
                      step="0.01"
                      min={key === "unrealised_net_gain" ? undefined : "0"}
                      value={form.data[key]}
                      onChange={(e) => form.setData(key, e.target.value)}
                    />
                  </label>
                ))}
              </div>
              <fieldset>
                <legend>Capital allowance schedule · NGN</legend>
                <p>
                  Annual class 1: 10%
                  (buildings/agriculture/masts/intangibles/heavy transport);
                  class 2: 20% (plant/agricultural
                  equipment/furniture/mining/other equipment); class 3: 25%
                  (motor vehicles/software/other capital). No current ordinary
                  initial allowance. Short basis periods prorate annual relief.
                  Tax cost and prior allowances require evidence.
                </p>
                <div className="workflow-actions">
                  <button
                    type="button"
                    className="btn btn-secondary"
                    onClick={() => addAsset()}
                  >
                    Add reviewed tax asset
                  </button>
                  <select
                    aria-label="Add register asset to tax schedule"
                    value=""
                    onChange={(e) => {
                      const a = p.assets.find(
                        (x) => x.id === Number(e.target.value),
                      );
                      if (a) addAsset(a);
                    }}
                  >
                    <option value="">
                      Add suggested register asset · verify tax cost/class
                    </option>
                    {p.assets.map((x) => (
                      <option key={x.id} value={x.id}>
                        {x.name}
                      </option>
                    ))}
                  </select>
                </div>
                {form.data.assets.map((a, index) => (
                  <div className="workflow-row" key={index}>
                    <div className="workflow-grid">
                      <label>
                        Asset name
                        <input
                          required
                          value={a.name}
                          onChange={(e) =>
                            assetField(index, "name", e.target.value)
                          }
                        />
                      </label>
                      <label>
                        Statutory class
                        <select
                          required
                          value={a.class}
                          onChange={(e) =>
                            assetField(index, "class", e.target.value)
                          }
                        >
                          <option value="">Choose verified class</option>
                          {[1, 2, 3].map((n) => (
                            <option key={n}>{n}</option>
                          ))}
                        </select>
                      </label>
                      <label>
                        Acquired on
                        <input
                          required
                          type="date"
                          value={a.acquired_on}
                          onChange={(e) =>
                            assetField(index, "acquired_on", e.target.value)
                          }
                        />
                      </label>
                      {(
                        [
                          ["cost", "Qualifying cost"],
                          [
                            "prior_allowances",
                            "Prior allowances accrued / granted",
                          ],
                          ["prior_years", "Prior years of relief"],
                          [
                            "taxable_use_percent",
                            "Allowable taxable-use percentage",
                          ],
                        ] as const
                      ).map(([key, label]) => (
                        <label key={key}>
                          {label}
                          <input
                            required
                            type="number"
                            min="0"
                            step={
                              ["prior_years", "taxable_use_percent"].includes(
                                key,
                              )
                                ? "1"
                                : "0.01"
                            }
                            max={
                              key === "taxable_use_percent" ? 100 : undefined
                            }
                            value={a[key]}
                            onChange={(e) =>
                              assetField(index, key, e.target.value)
                            }
                          />
                        </label>
                      ))}
                    </div>
                    {(
                      [
                        [
                          "pre_2026",
                          "Apply transitional remaining-life treatment for pre-2026 expenditure",
                        ],
                        [
                          "in_use",
                          "Owned and used for business at basis-period end",
                        ],
                        [
                          "qualifying_confirmed",
                          "Tax qualification, VAT/import duty compliance and allowable taxable-use share checked",
                        ],
                      ] as const
                    ).map(([key, label]) => (
                      <label className="workflow-actions" key={key}>
                        <input
                          type="checkbox"
                          checked={a[key]}
                          onChange={(e) =>
                            assetField(index, key, e.target.checked)
                          }
                        />
                        {label}
                      </label>
                    ))}
                    <button
                      type="button"
                      className="btn btn-secondary"
                      onClick={() =>
                        form.setData(
                          "assets",
                          form.data.assets.filter((_, n) => n !== index),
                        )
                      }
                    >
                      Remove tax asset
                    </button>
                  </div>
                ))}
              </fieldset>
              <label className="workflow-actions">
                <input
                  type="checkbox"
                  checked={form.data.loss_scope_confirmed}
                  onChange={(e) =>
                    form.setData("loss_scope_confirmed", e.target.checked)
                  }
                />
                I verified same-trade loss and allowance balances, no double
                claims and the company's ordinary resident scope.
              </label>
              <label className="workflow-actions">
                <input
                  type="checkbox"
                  checked={form.data.confirmed}
                  onChange={(e) => form.setData("confirmed", e.target.checked)}
                />
                I reviewed these NGN inputs and applicable law. Save a
                calculation for qualified review, without posting or filing.
              </label>
              <button
                className="btn btn-primary"
                disabled={
                  !form.data.confirmed ||
                  !form.data.loss_scope_confirmed ||
                  form.processing
                }
              >
                Calculate & save review report
              </button>
            </form>
          </Card>
        )}
        <Card title="Saved tax calculation history">
          {p.returns.data.map((x) => (
            <div className="workflow-row" key={x.id}>
              <Link href={`/tax/calculations/${x.id}`}>
                {x.type} · {x.period_start.slice(0, 10)} to{" "}
                {x.period_end.slice(0, 10)}
              </Link>
              <p>
                <Money amount={x.amount_minor} currency="NGN" /> · {x.status} ·{" "}
                {x.policy_version || "Legacy saved record"}
              </p>
            </div>
          ))}
          {!p.returns.data.length && (
            <p>
              No saved calculations. VAT accounting continues to use the TaxCode
              selected on supported business entries.
            </p>
          )}
          <Pagination p={p.returns} />
        </Card>
      </div>
    </AppLayout>
  );
}
