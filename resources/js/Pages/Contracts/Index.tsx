import { Head, Link, useForm, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Money, Pagination, StatusBadge, Title, generateUUID } from '@/Components/UI';
import { FinancialClassification, emptyClassification, type ClassificationOptions } from '@/Components/FinancialClassification';
import { PageList, SharedProps } from '@/types';
import '../../../css/business-workflows.css';

type Reference = { id: number; name: string; code: string };
type Contract = { id: number; reference: string; status: string; project: Reference; customer: Reference; price_minor: number; earned_minor: number };
const path = '/service-contracts';
const obligation = () => ({ description: '', amount: '', method: 'milestone', basis: '' });

export default function Contracts({ contracts, configured, position, canConfigure, canPrepare, today, currency, projects, accounts, dimensions }: {
  contracts: PageList<Contract>; configured: boolean; canConfigure: boolean; canPrepare: boolean; today: string; currency: string;
  projects: Reference[]; accounts: Reference[]; dimensions: ClassificationOptions | null;
  position: { asset: number; liability: number; asset_ledger: number; liability_ledger: number } | null;
}) {
  const canViewReports = usePage<SharedProps>().props.auth.permissions.includes('reports.view');
  const controls = useForm({ asset_code: '', liability_code: '', reference: '', confirmed: false });
  const form = useForm({ project_id: '', income_account_id: '', reference: '', allocation_basis: '', agreed_on: today,
    starts_on: today, ends_on: '', price: '', obligations: [obligation()], ...emptyClassification, confirmed: false, idempotency_key: generateUUID() });
  const updateLine = (index: number, values: Partial<ReturnType<typeof obligation>>) => form.setData(data => ({ ...data, confirmed: false,
    obligations: data.obligations.map((row, key) => key === index ? { ...row, ...values } : row) }));

  return <AppLayout>
    <Head title="Service contracts" />
    <Title title="Service contracts" sub="Review SLA and milestone terms, record performance, and reconcile contract balances."
      actions={canViewReports && <Link className="btn btn-secondary" href="/reports/contract-revenue?view=deferred">Deferred revenue waterfall</Link>} />
    {position && <Card title="Contract account reconciliation">
      <dl className="workflow-facts">
        <dt>Contract assets</dt><dd><Money amount={position.asset} currency={currency} /></dd>
        <dt>Contract asset ledger difference</dt><dd><Money amount={position.asset_ledger - position.asset} currency={currency} /></dd>
        <dt>Deferred contract revenue</dt><dd><Money amount={position.liability} currency={currency} /></dd>
        <dt>Deferred revenue ledger difference</dt><dd><Money amount={position.liability_ledger - position.liability} currency={currency} /></dd>
      </dl>
    </Card>}
    {canConfigure && <Card title="Activate contract accounts">
      <form className="workflow-form" onSubmit={event => { event.preventDefault(); controls.post(path + '/controls'); }}>
        <ErrorSummary errors={controls.errors} />
        <label>New contract asset account code<input required maxLength={24} value={controls.data.asset_code} onChange={event => controls.setData('asset_code', event.target.value)} /></label>
        <label>New deferred revenue account code<input required maxLength={24} value={controls.data.liability_code} onChange={event => controls.setData('liability_code', event.target.value)} /></label>
        <label>Finance approval reference<input required minLength={8} maxLength={160} value={controls.data.reference} onChange={event => controls.setData('reference', event.target.value)} /></label>
        <label className="inline-check"><input type="checkbox" checked={controls.data.confirmed} onChange={event => controls.setData('confirmed', event.target.checked)} />
          I approve these dedicated accounts for service contracts.</label>
        <button className="btn btn-primary" disabled={!controls.data.confirmed || controls.processing}>Activate contract accounts</button>
      </form>
    </Card>}
    {configured && canPrepare && <Card>
      <details className="workflow-section" open={Object.keys(form.errors).length ? true : undefined}>
        <summary>Prepare a service contract</summary>
        {projects.length === 0 ? <p>Choose an active company-currency project with a customer and no prior posted sales.</p> :
          <form className="workflow-form" onSubmit={event => { event.preventDefault(); form.post(path, { preserveState: 'errors' }); }}>
            <ErrorSummary errors={form.errors} />
            <p>Use a dedicated project for this agreement. Once approved, its invoices follow the contract ledger. Finance verifies the allocation and recognition basis.</p>
            <div className="workflow-grid">
              <label>Dedicated project<select required value={form.data.project_id} onChange={event => form.setData('project_id', event.target.value)}>
                <option value="">Choose a project</option>{projects.map(row => <option key={row.id} value={row.id}>{row.code} · {row.name}</option>)}
              </select></label>
              <label>Revenue account<select required value={form.data.income_account_id} onChange={event => form.setData('income_account_id', event.target.value)}>
                <option value="">Choose an income account</option>{accounts.map(row => <option key={row.id} value={row.id}>{row.code} · {row.name}</option>)}
              </select></label>
              <label>Signed agreement reference<input required maxLength={160} value={form.data.reference} onChange={event => form.setData('reference', event.target.value)} /></label>
              <label>Agreed on<input type="date" required max={today} value={form.data.agreed_on} onChange={event => form.setData('agreed_on', event.target.value)} /></label>
              <label>Service begins<input type="date" required value={form.data.starts_on} onChange={event => form.setData('starts_on', event.target.value)} /></label>
              <label>Service ends<input type="date" required min={form.data.starts_on} value={form.data.ends_on} onChange={event => form.setData('ends_on', event.target.value)} /></label>
              <label>Fixed price excluding VAT ({currency})<input required inputMode="decimal" value={form.data.price} onChange={event => form.setData('price', event.target.value)} /></label>
              <label>Price allocation basis<input required minLength={8} maxLength={500} value={form.data.allocation_basis} onChange={event => form.setData('allocation_basis', event.target.value)} /></label>
            </div>
            <FinancialClassification options={dimensions} value={form.data} select={(field, value) => form.setData(field, value)} />
            {form.data.obligations.map((row, index) => <fieldset className="workflow-section" key={index}>
              <legend>Performance obligation {index + 1}</legend>
              <div className="workflow-grid">
                <label>Promised service<input required maxLength={240} value={row.description} onChange={event => updateLine(index, { description: event.target.value })} /></label>
                <label>Allocated price ({currency})<input required inputMode="decimal" value={row.amount} onChange={event => updateLine(index, { amount: event.target.value })} /></label>
                <label>Recognition method<select value={row.method} onChange={event => updateLine(index, { method: event.target.value })}>
                  <option value="milestone">Acceptance at a point in time</option><option value="progress">Reviewed progress over time</option>
                </select></label>
                <label>Performance measure and evidence<input required minLength={8} maxLength={500} value={row.basis} onChange={event => updateLine(index, { basis: event.target.value })} /></label>
              </div>
              {form.data.obligations.length > 1 && <button type="button" className="btn btn-secondary" onClick={() => form.setData('obligations', form.data.obligations.filter((_, key) => key !== index))}>Remove obligation {index + 1}</button>}
            </fieldset>)}
            {form.data.obligations.length < 50 && <button type="button" className="btn btn-secondary" onClick={() => form.setData('obligations', [...form.data.obligations, obligation()])}>Add obligation</button>}
            <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
              I checked the terms against the signed customer agreement.</label>
            <button className="btn btn-primary" disabled={!form.data.confirmed || form.processing}>Submit service contract</button>
          </form>}
      </details>
    </Card>}
    <Card title="Contract register">
      {contracts.data.length === 0 && <p>No service contracts recorded.</p>}
      {contracts.data.map(contract => <section key={contract.id} className="workflow-row">
        <div className="workflow-actions"><Link href={`${path}/${contract.id}`}>{contract.reference}</Link><StatusBadge value={contract.status} /></div>
        <p>{contract.project.name} · {contract.customer.name}</p>
        <p>Fixed price <Money amount={contract.price_minor} currency={currency} /> · Recognized <Money amount={contract.earned_minor} currency={currency} /></p>
      </section>)}
      <Pagination p={contracts} />
    </Card>
  </AppLayout>;
}
