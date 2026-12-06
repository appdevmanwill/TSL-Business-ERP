import { Head, Link, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, StatusBadge, Title } from '@/Components/UI';
import WorkflowDecision from '@/Components/WorkflowDecision';
import '../../../css/business-workflows.css';

type File = { id: number; reference: string; status: string; amount_minor: number; sha256: string | null; downloaded_at: string | null;
  void_evidence: string | null; review_note: string | null; run: { id: number; period_start: string };
  layout: { bank: { name: string }; reference: string; with_header: boolean; columns: { key: string; label: string }[] } };
type Row = { employee_no: string; amount_minor: number; ending: string; name: string; bank: string; code: string;
  review_number: string | null; verification: string | null };

export default function BankFile({ file, rows, canReview, canVoid, canReviewVoid, canDownload, canRecordResult, csrfToken, paymentId }: {
  file: File; rows: Row[]; canReview: boolean; canVoid: boolean; canReviewVoid: boolean; canDownload: boolean; canRecordResult: boolean; csrfToken: string;
  paymentId: number | null;
}) {
  const path = `/payroll/bank-files/${file.id}`;
  const form = useForm({ evidence: '', confirmed: false });
  const title = `Payroll bank file #${file.id}`;

  return <AppLayout>
    <Head title={title} />
    <Title title={title} sub={file.reference} actions={<Link className="btn btn-secondary" href="/payroll/bank-files">Payroll bank files</Link>} />
    <Card title="File summary">
      <StatusBadge value={file.status} label={file.status === 'partial_return' ? 'Partially returned' : undefined} />
      <dl className="workflow-facts">
        <dt>Payroll month</dt><dd><Link href={`/payroll/runs/${file.run.id}`}>{file.run.period_start.slice(0, 7)}</Link></dd>
        <dt>Funding bank</dt><dd>{file.layout.bank.name}</dd>
        <dt>Bank template reference</dt><dd>{file.layout.reference}</dd>
        <dt>Total net pay</dt><dd><Money amount={file.amount_minor} currency="NGN" /></dd>
        {file.sha256 && <><dt>SHA-256</dt><dd style={{ overflowWrap: 'anywhere' }}>{file.sha256}</dd></>}
        {file.downloaded_at && <><dt>First downloaded</dt><dd>{new Date(file.downloaded_at).toLocaleString()}</dd></>}
        {file.void_evidence && <><dt>Void request evidence</dt><dd>{file.void_evidence}</dd></>}
      </dl>
      {file.review_note && <p>{file.review_note}</p>}
      <div className="workflow-actions">
        {canDownload && <form method="post" action={path + '/download'}>
          <input type="hidden" name="_token" value={csrfToken} />
          <button className="btn btn-primary">Download approved CSV</button>
        </form>}
        {canDownload && !file.downloaded_at && <Link className="btn btn-secondary" href={path}>Refresh file status</Link>}
        {canRecordResult && <Link className="btn btn-secondary" href={`/payroll/settlements?file=${file.id}`}>Record confirmed salary payment</Link>}
        {paymentId && <Link className="btn btn-secondary" href={`/payroll/settlements/${paymentId}`}>View payment and returns</Link>}
      </div>
    </Card>
    <Card title="Beneficiaries">
      {rows.map(row => <section className="workflow-row" key={row.employee_no}>
        <div className="workflow-actions"><strong>{row.employee_no} · {row.name}</strong><Money amount={row.amount_minor} currency="NGN" /></div>
        <p>{row.bank} · Bank code {row.code} · Account {row.review_number ?? `ending in ${row.ending}`}</p>
        {row.verification && <p>Verification reference {row.verification}</p>}
      </section>)}
    </Card>
    {canReview && <Card title="Independent bank file review">
      <p>Check the net pay, bank details and column order against the approved records. Approval permits downloading the CSV for submission to the funding bank.</p>
      <p>{file.layout.with_header ? 'Header labels in file order' : 'Column order without a header row'}</p>
      <ol>{file.layout.columns.map(column => <li key={column.key}>{file.layout.with_header ? column.label : column.key}</li>)}</ol>
      <WorkflowDecision url={path + '/review'} label="Record bank file decision" approveLabel="Approve CSV download" />
    </Card>}
    {canVoid && <Card>
      <details className="workflow-section" open={Object.keys(form.errors).length ? true : undefined}>
        <summary>Request to void this file</summary>
        <form className="workflow-form" onSubmit={event => { event.preventDefault(); form.post(path + '/void'); }}>
          <ErrorSummary errors={form.errors} />
          <label>Evidence of bank rejection or non-execution<textarea required minLength={8} maxLength={500}
            value={form.data.evidence} onChange={event => form.setData({ evidence: event.target.value, confirmed: false })} /></label>
          <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
            I verified that the bank did not execute this salary batch.</label>
          <button className="btn btn-primary" disabled={!form.data.confirmed || form.processing}>Submit void request for review</button>
        </form>
      </details>
    </Card>}
    {canReviewVoid && <Card title="Independent void review">
      <p>Verify that the original file cannot result in a bank transfer before releasing this payroll for another payment.</p>
      <WorkflowDecision url={path + '/void/review'} label="Record void decision" approveLabel="Approve void request" />
    </Card>}
  </AppLayout>;
}
