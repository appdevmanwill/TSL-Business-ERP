import { useState } from 'react';
import { Head, Link, router, useForm } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, ErrorSummary, Modal, Pagination, Title, generateUUID } from '@/Components/UI';
import { PageList } from '@/types';
import { emptyTerm, LicenseStatus, licenseStateLabel, TermFields, type LicenseSummary } from './OemLicenseFields';
import '../../../css/business-workflows.css';
import '../../../css/stacked-tables.css';

type Reference = { id: number; name: string };
type Filters = { search: string; state: string };
const path = '/procurement/licenses';

export default function OemLicenses({ licenses, filters, canRecord, today, suppliers, products, projects }: {
  licenses: PageList<LicenseSummary>;
  filters: Filters;
  canRecord: boolean;
  today: string;
  suppliers: Reference[];
  products: Array<Reference & { sku: string }>;
  projects: Array<Reference & { code: string }>;
}) {
  const [query, setQuery] = useState(filters);
  const [registering, setRegistering] = useState(false);
  const registration = useForm({ name: '', supplier_id: '', product_id: '', project_id: '', entitlement_reference: '',
    ...emptyTerm(today), confirmed: false, idempotency_key: generateUUID() });

  return <AppLayout>
    <Head title="OEM licences" />
    <Title title="OEM licences" sub="Track supplier entitlements, expiry and reviewed renewals."
      actions={<div className="workflow-actions">
        <Link href="/procurement" className="btn btn-secondary">Procurement</Link>
        {canRecord && <button type="button" className="btn btn-primary" onClick={() => setRegistering(true)}>Register licence</button>}
      </div>} />
    <Card title="Licence register">
      <form className="workflow-form workflow-section" onSubmit={event => {
        event.preventDefault();
        router.get(path, { search: query.search.trim(), state: query.state }, { preserveScroll: true });
      }}>
        <div className="workflow-grid">
          <label>Search licence, reference or supplier<input type="search" maxLength={160} value={query.search}
            onChange={event => setQuery({ ...query, search: event.target.value })} /></label>
          <label>Licence status<select value={query.state} onChange={event => setQuery({ ...query, state: event.target.value })}>
            <option value="all">All statuses</option>
            {Object.entries(licenseStateLabel).map(([state, label]) => <option key={state} value={state}>{label}</option>)}
            <option value="pending">Renewal awaiting review</option>
          </select></label>
        </div>
        <div className="workflow-actions"><button className="btn btn-secondary" type="submit">Apply filters</button>
          {(filters.search || filters.state !== 'all') && <Link className="btn btn-secondary" href={path}>Clear filters</Link>}
        </div>
      </form>
      {licenses.data.length ? <>
        <div className="table-wrapper procurement-table"><table>
          <thead><tr><th>Licence</th><th>Supplier</th><th>Seats</th><th>Term ends</th><th>Renew by</th><th>Status</th></tr></thead>
          <tbody>{licenses.data.map(license => <tr key={license.id}>
            <td data-label="Licence"><Link href={`${path}/${license.id}`}>{license.name}</Link><br /><small>{license.entitlement_reference}</small></td>
            <td data-label="Supplier">{license.supplier.name}</td>
            <td data-label="Seats">{license.seats}</td>
            <td data-label="Term ends">{license.ends_on}</td>
            <td data-label="Renew by">{license.next_starts_on ? `Next term ${license.next_starts_on}` : license.renew_by_on}
              {license.gap_starts_on && <><br /><small>Coverage gap from {license.gap_starts_on}</small></>}</td>
            <td data-label="Status"><LicenseStatus license={license} /></td>
          </tr>)}</tbody>
        </table></div>
        <Pagination p={licenses} />
      </> : <p>{filters.search || filters.state !== 'all' ? 'No licences match these filters.' : 'No OEM licences have been registered.'}</p>}
    </Card>
    {canRecord && <Modal isOpen={registering} title="Register OEM licence" onClose={() => !registration.processing && setRegistering(false)}>
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        registration.post(path);
      }}>
        <ErrorSummary errors={registration.errors} />
        <div className="workflow-grid">
          <label>Licence name<input required maxLength={160} value={registration.data.name} onChange={event => registration.setData('name', event.target.value)} /></label>
          <label>Supplier<select required value={registration.data.supplier_id} onChange={event => registration.setData('supplier_id', event.target.value)}>
            <option value="">Choose a supplier</option>{suppliers.map(option => <option key={option.id} value={option.id}>{option.name}</option>)}
          </select></label>
          <label>Entitlement reference<input required maxLength={160} value={registration.data.entitlement_reference}
            onChange={event => registration.setData('entitlement_reference', event.target.value)} />
            <small>Use the supplier’s reference. Keep activation keys in the OEM portal.</small>
          </label>
          <label>Catalog item (optional)<select value={registration.data.product_id} onChange={event => registration.setData('product_id', event.target.value)}>
            <option value="">None</option>{products.map(option => <option key={option.id} value={option.id}>{option.sku} · {option.name}</option>)}
          </select></label>
          <label>Project (optional)<select value={registration.data.project_id} onChange={event => registration.setData('project_id', event.target.value)}>
            <option value="">None</option>{projects.map(option => <option key={option.id} value={option.id}>{option.code} · {option.name}</option>)}
          </select></label>
        </div>
        <TermFields data={registration.data} onChange={(field, value) => registration.setData(data => ({ ...data, [field]: value, confirmed: false }))} />
        <label className="inline-check"><input type="checkbox" checked={registration.data.confirmed} onChange={event => registration.setData('confirmed', event.target.checked)} />
          I verified this existing entitlement against the supplier record.</label>
        <button type="submit" className="btn btn-primary" disabled={registration.processing || !registration.data.confirmed}>Save licence</button>
      </form>
    </Modal>}
  </AppLayout>;
}
