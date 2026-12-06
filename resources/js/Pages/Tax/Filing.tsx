import React from "react";
import { Head, Link, useForm } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import { Card, ErrorSummary, Pagination, Title } from "@/Components/UI";
import { PageList } from "@/types";
import "../../../css/business-workflows.css";

type Kind = "vat" | "withholding" | "company_tax";
type RecordSummary = {
  id: number;
  kind: Kind;
  authority: string;
  status: "pending" | "approved" | "declined";
  period_start: string;
  period_end: string;
  as_of: string;
  receipt_date: string | null;
};
type Detail = RecordSummary & {
  taxpayer: string;
  tin: string | null;
  functional_currency: string;
  supersedes_id: number | null;
  tax_return_id: number | null;
  prepared_by: number;
  reviewed_by: number | null;
  reference: string;
  review_reference: string | null;
  snapshot_sha256: string;
  receipt_reference: string | null;
  receipt_recorded_by: number | null;
  sheet: number;
  sheets: { name: string; count: number }[];
  preview: { columns: string[]; rows: PageList<(string | number | null)[]> } | null;
};
type Props = {
  today: string;
  month: string;
  kinds: Record<Kind, string>;
  canPrepare: boolean;
  canReview: boolean;
  canDownload: boolean;
  canRecordReceipt: boolean;
  selected: Detail | null;
  records: PageList<RecordSummary>;
  calculations: { id: number; period_start: string; period_end: string }[];
  calculation: number;
  authorities: string[];
};

function Prepare({ today, month, kinds, calculations, calculation, authorities }: Props) {
  const selected = calculations.find((item) => item.id === calculation);
  const form = useForm({
    kind: selected ? "company_tax" as Kind : "vat" as Kind,
    month, as_of: today, authority: "", reference: "", confirmed: false,
    tax_return_id: selected ? String(selected.id) : "",
  });
  return <Card title="Prepare a workbook">
    <form className="workflow-form" onSubmit={(event) => { event.preventDefault(); form.post("/tax/filing"); }}>
      <ErrorSummary errors={form.errors} />
      <div className="workflow-grid">
        <label>Return type<select value={form.data.kind} onChange={(event) => form.setData("kind", event.target.value as Kind)}>
          {Object.entries(kinds).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
        </select></label>
        {form.data.kind === "company_tax" ? <label>Approved current tax basis<select required value={form.data.tax_return_id}
          onChange={(event) => form.setData("tax_return_id", event.target.value)}>
          <option value="">Choose an approved calculation</option>
          {calculations.map((item) => <option key={item.id} value={item.id}>#{item.id} · {item.period_start} to {item.period_end}</option>)}
        </select></label> : <label>Return month<input type="month" required value={form.data.month}
          onChange={(event) => form.setData("month", event.target.value)} /></label>}
        <label>Evidence through<input type="date" required max={today} value={form.data.as_of}
          onChange={(event) => form.setData("as_of", event.target.value)} /></label>
        <label>Filing authority<input required list={form.data.kind === "withholding" ? "recorded-withholding-authorities" : undefined}
          minLength={2} maxLength={100} value={form.data.authority} onChange={(event) => form.setData("authority", event.target.value)} /></label>
        <datalist id="recorded-withholding-authorities">{authorities.map((name) => <option key={name} value={name} />)}</datalist>
        <label>Finance workpaper reference<input required minLength={8} maxLength={500} value={form.data.reference}
          onChange={(event) => form.setData("reference", event.target.value)} /></label>
      </div>
      {form.data.kind === "company_tax" && !calculations.length && <p>Approve a current tax provision from a saved calculation first.</p>}
      {form.data.kind === "withholding" && <p>Use the authority name recorded on the withholding rules to include its deductions and remittances.</p>}
      <label className="workflow-checkbox"><input type="checkbox" required checked={form.data.confirmed}
        onChange={(event) => form.setData("confirmed", event.target.checked)} /> I have checked the authority, period and source records.</label>
      <div><button className="btn btn-primary" disabled={form.processing}>Submit workbook for review</button></div>
    </form>
  </Card>;
}

function Review({ id }: { id: number }) {
  const form = useForm({ decision: "approve", review_reference: "", confirmed: false });
  return <Card title="Independent review">
    <form className="workflow-form" onSubmit={(event) => { event.preventDefault(); form.post(`/tax/filing/${id}/review`); }}>
      <ErrorSummary errors={form.errors} />
      <div className="workflow-grid">
        <label>Decision<select value={form.data.decision} onChange={(event) => form.setData("decision", event.target.value)}>
          <option value="approve">Approve workbook</option><option value="decline">Decline workbook</option>
        </select></label>
        <label>Review reference<input required minLength={8} maxLength={500} value={form.data.review_reference}
          onChange={(event) => form.setData("review_reference", event.target.value)} /></label>
      </div>
      <label className="workflow-checkbox"><input type="checkbox" required checked={form.data.confirmed}
        onChange={(event) => form.setData("confirmed", event.target.checked)} /> I confirm this review decision.</label>
      <div><button className="btn btn-primary" disabled={form.processing}>Record review decision</button></div>
    </form>
  </Card>;
}

function Receipt({ pack, today }: { pack: Detail; today: string }) {
  const form = useForm({ receipt_date: "", receipt_reference: "", confirmed: false });
  return <Card title="Record filing receipt">
    <form className="workflow-form" onSubmit={(event) => { event.preventDefault(); form.post(`/tax/filing/${pack.id}/receipt`); }}>
      <ErrorSummary errors={form.errors} />
      <div className="workflow-grid">
        <label>Authority receipt reference<input required minLength={2} maxLength={160} value={form.data.receipt_reference}
          onChange={(event) => form.setData("receipt_reference", event.target.value)} /></label>
        <label>Authority receipt date<input type="date" required min={pack.period_end} max={today} value={form.data.receipt_date}
          onChange={(event) => form.setData("receipt_date", event.target.value)} /></label>
      </div>
      <label className="workflow-checkbox"><input type="checkbox" required checked={form.data.confirmed}
        onChange={(event) => form.setData("confirmed", event.target.checked)} /> I received this reference from the authority for this filing.</label>
      <div><button className="btn btn-primary" disabled={form.processing}>Save authority receipt</button></div>
    </form>
  </Card>;
}

const status = { pending: "Pending review", approved: "Approved", declined: "Declined" };

function DetailView({ pack, kinds, canDownload }: { pack: Detail; kinds: Props["kinds"]; canDownload: boolean }) {
  const path = `/tax/filing/${pack.id}`;
  return <>
    <Card title={`${kinds[pack.kind]} workbook #${pack.id}`}>
      <p>{status[pack.status]} · {pack.authority} · {pack.period_start} to {pack.period_end}</p>
      <dl className="workflow-grid">
        <div><dt>Taxpayer</dt><dd>{pack.taxpayer}</dd></div>
        <div><dt>Tax ID</dt><dd>{pack.tin || "Unrecorded"}</dd></div>
        <div><dt>Evidence through</dt><dd>{pack.as_of}</dd></div>
        <div><dt>Functional currency</dt><dd>{pack.functional_currency}</dd></div>
        <div><dt>Workpaper reference</dt><dd>{pack.reference}</dd></div>
        <div><dt>Review reference</dt><dd>{pack.review_reference || "Awaiting review"}</dd></div>
        {pack.receipt_reference && <div><dt>Authority receipt</dt><dd>{pack.receipt_reference} · {pack.receipt_date}</dd></div>}
        {pack.supersedes_id && <div><dt>Prior approved workbook</dt><dd><Link href={`/tax/filing/${pack.supersedes_id}`}>#{pack.supersedes_id}</Link></dd></div>}
        {pack.tax_return_id && <div><dt>Source calculation</dt><dd><Link href={`/tax/calculations/${pack.tax_return_id}`}>#{pack.tax_return_id}</Link></dd></div>}
      </dl>
      <p><strong>Evidence SHA-256</strong> <code style={{ overflowWrap: "anywhere" }}>{pack.snapshot_sha256}</code></p>
      {canDownload && <a className="btn btn-secondary" href={`${path}/download`}>Download approved Excel workbook</a>}
    </Card>
    <Card title="Workbook evidence">
      <nav aria-label="Workbook sheets" className="workflow-actions">
        {pack.sheets.map((sheet, index) => <Link key={sheet.name} className={`btn ${pack.sheet === index ? "btn-primary" : "btn-secondary"}`}
          href={`${path}?sheet=${index}`} aria-current={pack.sheet === index ? "page" : undefined} preserveScroll>
          {sheet.name} ({sheet.count})</Link>)}
      </nav>
      {pack.preview && <>
        <div className="table-wrapper" role="region" aria-label="Sheet rows" tabIndex={0}>
          <table>
            <thead><tr>{pack.preview.columns.map((column) => <th key={column} scope="col">{column}</th>)}</tr></thead>
            <tbody>{pack.preview.rows.data.map((row, index) => <tr key={index}>{row.map((value, column) => <td key={column}>{value ?? "—"}</td>)}</tr>)}</tbody>
          </table>
        </div>
        {!pack.preview.rows.data.length && <p>No rows on this sheet for the selected evidence.</p>}
        <Pagination p={pack.preview.rows} />
      </>}
    </Card>
  </>;
}

export default function Filing(props: Props) {
  const { selected, records, kinds } = props;
  return <AppLayout>
    <Head title="Tax filing workbooks" />
    <div className="workflow-section">
      <Title title="Tax filing workbooks" actions={<div className="workflow-actions">
        <Link className="btn btn-secondary" href="/tax">Tax Workspace</Link>
        {selected && <Link className="btn btn-secondary" href="/tax/filing">Workbook list</Link>}
      </div>} />
      <p>Use reviewed workbooks to reconcile Finance records before entering the return in the authority’s portal or latest form.</p>
      {props.canPrepare && <Prepare {...props} />}
      {selected ? <>
        <DetailView pack={selected} kinds={kinds} canDownload={props.canDownload} />
        {props.canReview && <Review key={`review-${selected.id}`} id={selected.id} />}
        {props.canRecordReceipt && <Receipt key={`receipt-${selected.id}`} pack={selected} today={props.today} />}
      </> : <Card title="Workbook history">
        {records.data.length ? <ul className="workflow-form">{records.data.map((record) => <li key={record.id}>
          <Link href={`/tax/filing/${record.id}`}>{kinds[record.kind]} workbook #{record.id}</Link>
          <div>{record.authority} · {record.period_start} to {record.period_end} · {status[record.status]}{record.receipt_date ? " · Receipt recorded" : ""}</div>
        </li>)}</ul> : <p>No workbooks prepared yet.</p>}
        <Pagination p={records} />
      </Card>}
    </div>
  </AppLayout>;
}
