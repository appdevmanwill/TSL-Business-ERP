import ContextHelp from "@/Components/ContextHelp";
import React, { useState } from "react";
import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import { Card, Money, Title, ErrorSummary, Pagination } from "@/Components/UI";
import { FixedAsset, SharedProps, PageList } from "@/types";
import { CurrencyConfiguration, configuredRate } from "@/currency-rates";
import "../../../css/business-workflows.css";
type Account = {
  id: number;
  name: string;
  code: string;
  type: string;
  subtype: string;
  normal_balance: string;
};
type Policy = {
  id: number;
  name: string;
  code: string;
  version: number;
  effective_from: string;
  useful_life_months: number;
  tax_class: number | null;
};
type Asset = FixedAsset & {
  serial_number: string | null;
  location: string | null;
  custodian: string | null;
  current_custody: {
    employee_number: string | null;
    employee: { active: boolean } | null;
  } | null;
  currency: string | null;
  native_cost_minor: number | null;
  exchange_rate: string;
  acquisition_mode: string;
  acquisition_line_id: number | null;
  policy_snapshot: Record<string, string | number> | null;
};
type Props = {
  assets: PageList<Asset>;
  accounts: Account[];
  policies: Policy[];
  acquisitionLines: {
    id: number;
    entry_no: string;
    entry_date: string;
    debit_minor: number;
    name: string;
  }[];
  currencyConfiguration: CurrencyConfiguration;
  totals: { cost: string; depreciation: string };
  filter: { status?: string; q?: string; needs_return?: boolean | "0" | "1" };
};
function AssetCard({ asset: a, p }: { asset: Asset; p: Props }) {
  const { auth, company } = usePage<SharedProps>().props,
    base = company?.base_currency || "NGN";
  const [date, setDate] = useState(
    company?.today || new Date().toISOString().slice(0, 10),
  );
  const form = useForm({
    date,
    proceeds: "0.00",
    cash_account_id: "",
    gain_account_id: String(
      p.accounts.find((x) => x.type === "other_income")?.id || "",
    ),
    loss_account_id: String(
      p.accounts.find((x) => x.type === "expense" && x.subtype === "operating")
        ?.id || "",
    ),
    reason: "",
    confirmed: false,
    acquisition_line_id: "",
    idempotency_key: crypto.randomUUID(),
  });
  const select = (
    key: "cash_account_id" | "gain_account_id" | "loss_account_id",
    label: string,
    rows: Account[],
  ) => (
    <label>
      {label}
      <select
        value={form.data[key]}
        onChange={(e) => form.setData(key, e.target.value)}
      >
        <option value="">Choose</option>
        {rows.map((x) => (
          <option key={x.id} value={x.id}>
            {x.code} · {x.name}
          </option>
        ))}
      </select>
    </label>
  );
  return (
    <Card title={a.name}>
      <div className="workflow-section">
        <p>
          {a.category} · {a.status} · acquired {a.acquired_on.slice(0, 10)}
        </p>
        <dl className="workflow-facts">
          <dt>Serial number</dt><dd>{a.serial_number || "Unrecorded"}</dd>
          <dt>Custodian</dt><dd>{a.custodian || "Unassigned"}{a.current_custody?.employee_number && " · " + a.current_custody.employee_number}</dd>
          <dt>Location</dt><dd>{a.location || "Unrecorded"}</dd>
        </dl>
        {a.current_custody?.employee?.active === false && <p>Inactive employee · equipment return outstanding</p>}
        <Link className="btn btn-secondary" href={`/assets/${a.id}/custody`} aria-label={`Equipment custody for ${a.name}`}>
          Equipment custody
        </Link>
        <p>
          Original cost{" "}
          <Money
            amount={a.native_cost_minor ?? a.cost_minor}
            currency={a.currency || base}
          />{" "}
          · saved rate {a.exchange_rate || "1"}
        </p>
        <p>
          Base cost <Money amount={a.cost_minor} currency={base} /> ·
          accumulated depreciation{" "}
          <Money amount={a.accumulated_depreciation_minor} currency={base} /> ·
          carrying amount{" "}
          <Money
            amount={
              ["disposed", "retired"].includes(a.status)
                ? 0
                : a.cost_minor - a.accumulated_depreciation_minor
            }
            currency={base}
          />
        </p>
        <p>
          Acquisition: {a.acquisition_mode.replaceAll("_", " ")} ·{" "}
          {a.acquisition_line_id
            ? `capitalisation line #${a.acquisition_line_id}`
            : "Opening/legacy register; link recorded capitalisation before depreciation or disposal."}
        </p>
        <details>
          <summary>Frozen asset policy</summary>
          {Object.entries(
            a.policy_snapshot || {
              method: a.method,
              useful_life_months: a.useful_life_months,
            },
          ).map(([k, v]) => (
            <p key={k}>
              {k.replaceAll("_", " ")}: {String(v)}
            </p>
          ))}
          <p>
            Full-month straight-line depreciation uses the acquisition policy.
            Later class defaults do not rewrite it.
          </p>
        </details>
        <ErrorSummary errors={form.errors} />
        {["active", "archived"].includes(a.status) && (
          <>
            {auth.permissions.includes("assets.post") &&
              (a.acquisition_line_id ||
                a.acquisition_mode === "legacy_register") && (
                <div className="workflow-form">
                  <label>
                    Depreciation through
                    <input
                      type="date"
                      value={date}
                      onChange={(e) => setDate(e.target.value)}
                    />
                  </label>
                  <button
                    className="btn btn-secondary"
                    disabled={form.processing}
                    onClick={() =>
                      router.post(`/assets/${a.id}/depreciate`, { date })
                    }
                  >
                    Post due depreciation
                  </button>
                </div>
              )}
            {auth.permissions.includes("assets.manage") && (
              <button
                className="btn btn-secondary"
                onClick={() =>
                  router.post(`/assets/${a.id}/archive`, { confirmed: true })
                }
              >
                {a.status === "archived"
                  ? "Return to active register"
                  : "Archive register entry"}
              </button>
            )}
            {!a.acquisition_line_id &&
              auth.permissions.includes("accounting.view") &&
              auth.permissions.includes("assets.manage") && (
                <details>
                  <summary>
                    Link existing capitalisation · no new journal
                  </summary>
                  <form
                    className="workflow-form"
                    onSubmit={(e) => {
                      e.preventDefault();
                      form.post(`/assets/${a.id}/link`);
                    }}
                  >
                    <label>
                      Unassigned recorded acquisition line
                      <select
                        required
                        value={form.data.acquisition_line_id}
                        onChange={(e) =>
                          form.setData("acquisition_line_id", e.target.value)
                        }
                      >
                        <option value="">
                          Choose exact cost / asset account line
                        </option>
                        {p.acquisitionLines.map((x) => (
                          <option key={x.id} value={x.id}>
                            {x.entry_no} · {x.name} · {x.debit_minor / 100}
                          </option>
                        ))}
                      </select>
                    </label>
                    <label>
                      <input
                        type="checkbox"
                        checked={form.data.confirmed}
                        onChange={(e) =>
                          form.setData("confirmed", e.target.checked)
                        }
                      />
                      I verified this is the asset's existing capitalisation.
                    </label>
                    <button
                      className="btn btn-primary"
                      disabled={!form.data.confirmed || form.processing}
                    >
                      Link verified acquisition
                    </button>
                    <p>
                      Latest 200 unassigned lines shown. Locate older lines in
                      the account ledger and enter its line ID if needed.
                    </p>
                    <label>
                      Older verified line ID
                      <input
                        inputMode="numeric"
                        value={form.data.acquisition_line_id}
                        onChange={(e) =>
                          form.setData("acquisition_line_id", e.target.value)
                        }
                      />
                    </label>
                  </form>
                </details>
              )}
            {a.acquisition_line_id &&
              auth.permissions.includes("assets.post") && (
                <details>
                  <summary>Dispose / retire with an accounting record</summary>
                  <form
                    className="workflow-form"
                    onSubmit={(e) => {
                      e.preventDefault();
                      form.post(`/assets/${a.id}/dispose`);
                    }}
                  >
                    <p>
                      Removes recorded asset cost and depreciation, records
                      proceeds and the gain/loss. A zero-proceeds retirement
                      recognises any remaining carrying value as a loss. Amounts
                      below are in {base}.
                    </p>
                    <label>
                      Disposal date
                      <input
                        type="date"
                        required
                        value={form.data.date}
                        onChange={(e) => form.setData("date", e.target.value)}
                      />
                    </label>
                    <label>
                      Proceeds · {base}
                      <input
                        type="number"
                        step="0.01"
                        min="0"
                        required
                        value={form.data.proceeds}
                        onChange={(e) =>
                          form.setData("proceeds", e.target.value)
                        }
                      />
                    </label>
                    {select(
                      "cash_account_id",
                      "Proceeds cash / bank",
                      p.accounts.filter((x) =>
                        ["cash", "bank"].includes(x.subtype),
                      ),
                    )}
                    {select(
                      "gain_account_id",
                      "Disposal gain",
                      p.accounts.filter((x) =>
                        ["income", "other_income"].includes(x.type),
                      ),
                    )}
                    {select(
                      "loss_account_id",
                      "Disposal loss",
                      p.accounts.filter((x) => x.type === "expense"),
                    )}
                    <label>
                      Reason
                      <textarea
                        minLength={8}
                        maxLength={500}
                        required
                        value={form.data.reason}
                        onChange={(e) => form.setData("reason", e.target.value)}
                      />
                    </label>
                    <label>
                      <input
                        type="checkbox"
                        checked={form.data.confirmed}
                        onChange={(e) =>
                          form.setData("confirmed", e.target.checked)
                        }
                      />
                      I confirm the disposal journal and retained history.
                    </label>
                    <button
                      className="btn btn-primary"
                      disabled={!form.data.confirmed || form.processing}
                    >
                      Post disposal / retirement
                    </button>
                  </form>
                </details>
              )}
          </>
        )}
      </div>
    </Card>
  );
}
export default function AssetRegister(p: Props) {
  const { auth, company, errors } = usePage<SharedProps>().props,
    base = company?.base_currency || "NGN",
    today = company?.today || new Date().toISOString().slice(0, 10);
  const [search, setSearch] = useState(p.filter.q || "");
  const [needsReturn, setNeedsReturn] = useState(p.filter.needs_return === true || p.filter.needs_return === "1");
  const filterAssets = (status: string) => {
    router.get("/assets", { status: status || undefined, q: search.trim() || undefined, needs_return: needsReturn ? "1" : undefined }, { preserveState: true });
  };
  const form = useForm({
    name: "",
    category: "Equipment",
    serial_number: "",
    location: "",
    custodian: "",
    asset_account_id: String(
      p.accounts.find((x) => x.subtype === "fixed_asset")?.id || "",
    ),
    accum_depr_account_id: String(
      p.accounts.find((x) => x.subtype === "accumulated_depreciation")?.id ||
        "",
    ),
    depr_expense_account_id: String(
      p.accounts.find((x) => x.subtype === "depreciation")?.id || "",
    ),
    acquired_on: today,
    cost: "",
    residual_value: "0.00",
    useful_life_months: "36",
    policy_id: "",
    currency: base,
    exchange_rate: "1",
    mode: "opening_register",
    cash_account_id: "",
    acquisition_line_id: "",
    reference: "",
    confirmed: false,
    idempotency_key: crypto.randomUUID(),
  });
  const policy = useForm({
    code: "",
    name: "",
    effective_from: today,
    useful_life_months: "36",
    tax_class: "",
    confirmed: false,
  });
  return (
    <AppLayout>
      <Head title="Assets & class policies" />
      <div className="workflow-section">
        <div className="workflow-actions">
          <span>
            Asset Lifecycle <ContextHelp topic="asset-lifecycle" />
          </span>
          <span>
            Asset Policies <ContextHelp topic="asset-policies" />
          </span>
        </div>
        <Title
          title="Assets & class policies"
          sub="Acquisition, frozen depreciation policy, posted history and safe disposal."
          actions={
            <>
              <Link className="btn btn-secondary" href="/assets/software">Software intangibles</Link>
              {auth.permissions.includes("accounting.view") && <Link className="btn btn-secondary" href="/assets/leases">Lease register</Link>}
              <Link className="btn btn-secondary" href="/tax">Tax & capital-allowance report</Link>
            </>
          }
        />
        <ErrorSummary errors={errors} />
        <Card title={`Register totals · ${base}`}>
          <p>
            Historical cost <Money amount={p.totals.cost} currency={base} /> ·
            historical depreciation{" "}
            <Money amount={p.totals.depreciation} currency={base} />
          </p>
          <p>
            Totals include the selected register scope, including retained
            disposed assets. Disposed carrying values are zero in the ledger;
            historical cost is retained here.
          </p>
        </Card>
        {auth.permissions.includes("assets.manage") && (
          <details className="workflow-row">
            <summary>Register an acquisition / existing asset</summary>
            <Card title="Review acquisition before saving">
              <form
                className="workflow-form"
                onSubmit={(e) => {
                  e.preventDefault();
                  form.post("/assets", {
                    onSuccess: () => {
                      form.reset();
                      form.setData("idempotency_key", crypto.randomUUID());
                    },
                  });
                }}
              >
                <ErrorSummary errors={form.errors} />
                <div className="workflow-grid">
                  {(
                    [
                      "name",
                      "category",
                      "serial_number",
                      "location",
                      "custodian",
                    ] as const
                  ).map((k) => (
                    <label key={k}>
                      {k.replaceAll("_", " ")}
                      <input
                        required={["name", "category"].includes(k)}
                        maxLength={150}
                        value={form.data[k]}
                        onChange={(e) => form.setData(k, e.target.value)}
                      />
                    </label>
                  ))}
                  <label>
                    Acquisition date
                    <input
                      type="date"
                      required
                      value={form.data.acquired_on}
                      onChange={(e) =>
                        form.setData("acquired_on", e.target.value)
                      }
                    />
                  </label>
                  <label>
                    Class policy snapshot
                    <select
                      value={form.data.policy_id}
                      onChange={(e) => {
                        const row = p.policies.find(
                          (x) => String(x.id) === e.target.value,
                        );
                        form.setData({
                          ...form.data,
                          policy_id: e.target.value,
                          useful_life_months: String(
                            row?.useful_life_months || 36,
                          ),
                          category: row?.name || form.data.category,
                        });
                      }}
                    >
                      <option value="">Asset-specific reviewed life</option>
                      {p.policies.map((x) => (
                        <option key={x.id} value={x.id}>
                          {x.code} v{x.version} · {x.name} ·{" "}
                          {x.useful_life_months} months ·{" "}
                          {x.effective_from.slice(0, 10)}
                        </option>
                      ))}
                    </select>
                  </label>
                  <label>
                    Useful life · months
                    <input
                      required
                      type="number"
                      min="1"
                      max="1200"
                      value={form.data.useful_life_months}
                      onChange={(e) =>
                        form.setData("useful_life_months", e.target.value)
                      }
                    />
                  </label>
                  <label>
                    Native currency
                    <select
                      value={form.data.currency}
                      onChange={(e) =>
                        form.setData({
                          ...form.data,
                          currency: e.target.value,
                          exchange_rate: configuredRate(
                            p.currencyConfiguration,
                            base,
                            e.target.value,
                            form.data.acquired_on,
                          ),
                        })
                      }
                    >
                      {p.currencyConfiguration.enabledCurrencies.map((x) => (
                        <option key={x}>{x}</option>
                      ))}
                    </select>
                  </label>
                  <label>
                    Acquisition rate · {base} per native
                    <input
                      required
                      type="number"
                      step="0.00000001"
                      min="0.00000001"
                      value={form.data.exchange_rate}
                      onChange={(e) =>
                        form.setData("exchange_rate", e.target.value)
                      }
                    />
                  </label>
                  {(["cost", "residual_value"] as const).map((k) => (
                    <label key={k}>
                      {k.replaceAll("_", " ")} · {form.data.currency}
                      <input
                        required
                        type="number"
                        step="0.01"
                        min="0"
                        value={form.data[k]}
                        onChange={(e) => form.setData(k, e.target.value)}
                      />
                    </label>
                  ))}
                  {(
                    [
                      [
                        "asset_account_id",
                        "Fixed asset account",
                        "fixed_asset",
                      ],
                      [
                        "accum_depr_account_id",
                        "Accumulated depreciation account",
                        "accumulated_depreciation",
                      ],
                      [
                        "depr_expense_account_id",
                        "Depreciation expense account",
                        "depreciation",
                      ],
                    ] as const
                  ).map(([k, label, sub]) => (
                    <label key={k}>
                      {label}
                      <select
                        required
                        value={form.data[k]}
                        onChange={(e) => form.setData(k, e.target.value)}
                      >
                        <option value="">Choose</option>
                        {p.accounts
                          .filter((x) => x.subtype === sub)
                          .map((x) => (
                            <option key={x.id} value={x.id}>
                              {x.code} · {x.name}
                            </option>
                          ))}
                      </select>
                    </label>
                  ))}
                </div>
                <label>
                  How is this asset already accounted for?
                  <select
                    value={form.data.mode}
                    onChange={(e) => form.setData("mode", e.target.value)}
                  >
                    <option value="opening_register">
                      Opening / legacy register only · no acquisition journal
                    </option>
                    <option value="existing_journal">
                      Link existing capitalisation · no new acquisition
                    </option>
                    {auth.permissions.includes("assets.post") && (
                      <option value="cash_purchase">
                        New cash purchase · post acquisition once
                      </option>
                    )}
                  </select>
                </label>
                {form.data.mode === "cash_purchase" && (
                  <label>
                    Cash / bank account
                    <select
                      required
                      value={form.data.cash_account_id}
                      onChange={(e) =>
                        form.setData("cash_account_id", e.target.value)
                      }
                    >
                      <option value="">Choose</option>
                      {p.accounts
                        .filter((x) => ["cash", "bank"].includes(x.subtype))
                        .map((x) => (
                          <option key={x.id} value={x.id}>
                            {x.name}
                          </option>
                        ))}
                    </select>
                  </label>
                )}
                {form.data.mode === "existing_journal" && (
                  <label>
                    Unassigned acquisition line
                    <select
                      required
                      value={form.data.acquisition_line_id}
                      onChange={(e) =>
                        form.setData("acquisition_line_id", e.target.value)
                      }
                    >
                      <option value="">Choose exact account and cost</option>
                      {p.acquisitionLines.map((x) => (
                        <option key={x.id} value={x.id}>
                          {x.entry_no} · {x.name} · {x.debit_minor / 100}
                        </option>
                      ))}
                    </select>
                  </label>
                )}
                <label>
                  Acquisition / opening-balance evidence reference
                  <input
                    required
                    minLength={5}
                    maxLength={255}
                    value={form.data.reference}
                    onChange={(e) => form.setData("reference", e.target.value)}
                  />
                </label>
                <p>
                  Opening register mode creates no acquisition journal.
                  Reconcile or link its recorded capitalisation before disposal.
                  If the purchase was already posted in a bill/import/journal,
                  link that entry instead of creating another purchase.
                  Cash-purchase mode records the full capitalised cost;
                  recoverable VAT must be handled by a reviewed purchase bill
                  and existing-line link.
                </p>
                <label>
                  <input
                    type="checkbox"
                    checked={form.data.confirmed}
                    onChange={(e) =>
                      form.setData("confirmed", e.target.checked)
                    }
                  />
                  I reviewed the acquisition mode, source, amount and asset
                  policy and confirm no double capitalisation.
                </label>
                <button
                  className="btn btn-primary"
                  disabled={!form.data.confirmed || form.processing}
                >
                  Save reviewed acquisition
                </button>
              </form>
            </Card>
          </details>
        )}
        <form className="workflow-form" onSubmit={(event) => {
          event.preventDefault();
          filterAssets(p.filter.status || "");
        }}>
          <label>
            Search by asset, serial number or current custodian
            <input type="search" maxLength={100} value={search} onChange={(event) => setSearch(event.target.value)} />
          </label>
          <label>
            <input type="checkbox" checked={needsReturn} onChange={(event) => setNeedsReturn(event.target.checked)} />
            Show equipment held by inactive employees
          </label>
          <button className="btn btn-secondary">Search assets</button>
        </form>
        <div className="workflow-actions">
          {["", "active", "archived", "disposed", "retired"].map((status) => (
            <button
              className="btn btn-secondary"
              key={status}
              aria-pressed={(p.filter.status || "") === status}
              onClick={() => filterAssets(status)}
            >
              {status || "All assets"}
            </button>
          ))}
        </div>
        {p.assets.data.map((a) => (
          <AssetCard key={a.id} asset={a} p={p} />
        ))}
        {!p.assets.data.length && (
          <Card title="No assets in this view">
            <p>Change the filters or register an acquisition.</p>
          </Card>
        )}
        <Pagination p={p.assets} />
        {auth.permissions.includes("assets.manage") && (
          <Card title="Create a new class policy version">
            <form
              className="workflow-form"
              onSubmit={(e) => {
                e.preventDefault();
                policy.post("/assets/policies");
              }}
            >
              <ErrorSummary errors={policy.errors} />
              <div className="workflow-grid">
                <label>
                  Class reference
                  <input
                    required
                    pattern="[A-Z0-9_-]{2,40}"
                    value={policy.data.code}
                    onChange={(e) => policy.setData("code", e.target.value)}
                  />
                </label>
                <label>
                  Class name
                  <input
                    required
                    maxLength={150}
                    value={policy.data.name}
                    onChange={(e) => policy.setData("name", e.target.value)}
                  />
                </label>
                <label>
                  Effective from
                  <input
                    required
                    type="date"
                    value={policy.data.effective_from}
                    onChange={(e) =>
                      policy.setData("effective_from", e.target.value)
                    }
                  />
                </label>
                <label>
                  Book useful life · months
                  <input
                    required
                    type="number"
                    min="1"
                    max="1200"
                    value={policy.data.useful_life_months}
                    onChange={(e) =>
                      policy.setData("useful_life_months", e.target.value)
                    }
                  />
                </label>
                <label>
                  Suggested 2026 capital-allowance class
                  <select
                    value={policy.data.tax_class}
                    onChange={(e) =>
                      policy.setData("tax_class", e.target.value)
                    }
                  >
                    <option value="">Requires tax review</option>
                    <option value="1">Class 1 · 10% annual</option>
                    <option value="2">Class 2 · 20% annual</option>
                    <option value="3">Class 3 · 25% annual</option>
                  </select>
                </label>
              </div>
              <p>
                Book depreciation and tax allowances are separate. The current
                ordinary-company tax policy has no initial allowance. Each
                version applies only to newly selected acquisitions; existing
                snapshots stay unchanged.
              </p>
              <label>
                <input
                  type="checkbox"
                  checked={policy.data.confirmed}
                  onChange={(e) =>
                    policy.setData("confirmed", e.target.checked)
                  }
                />
                I confirm a new default policy version.
              </label>
              <button
                className="btn btn-primary"
                disabled={!policy.data.confirmed || policy.processing}
              >
                Create class policy version
              </button>
            </form>
          </Card>
        )}
      </div>
    </AppLayout>
  );
}
