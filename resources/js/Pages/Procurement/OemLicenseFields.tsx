import { StatusBadge } from '@/Components/UI';

export type LicenseState = 'active' | 'due' | 'expired' | 'scheduled';

export type LicenseSummary = {
  id: number;
  name: string;
  entitlement_reference: string;
  supplier: { id: number; name: string };
  state: LicenseState;
  pending_renewal: boolean;
  starts_on: string | null;
  ends_on: string | null;
  renew_by_on: string | null;
  next_starts_on: string | null;
  gap_starts_on: string | null;
  seats: number | null;
};

export const licenseStateLabel: Record<LicenseState, string> = {
  active: 'Active',
  due: 'Renewal due',
  expired: 'Expired',
  scheduled: 'Scheduled',
};

export function LicenseStatus({ license }: { license: LicenseSummary }) {
  return <div className="workflow-actions">
    <StatusBadge value={{ active: 'active', due: 'warning', expired: 'overdue', scheduled: 'open' }[license.state]}
      label={licenseStateLabel[license.state]} />
    {license.pending_renewal && <StatusBadge value="pending" label="Renewal awaiting review" />}
  </div>;
}

export type TermInput = {
  starts_on: string;
  ends_on: string;
  renew_by_on: string;
  seats: string;
  evidence_reference: string;
  purchase_order_number: string;
};

export const emptyTerm = (startsOn: string): TermInput => ({
  starts_on: startsOn, ends_on: '', renew_by_on: '', seats: '1', evidence_reference: '', purchase_order_number: '',
});

export function TermFields({ data, onChange }: { data: TermInput; onChange: (key: keyof TermInput, value: string) => void }) {
  return <div className="workflow-grid">
    <label>Term starts<input type="date" value={data.starts_on} required onChange={event => onChange('starts_on', event.target.value)} /></label>
    <label>Term ends<input type="date" value={data.ends_on} min={data.starts_on} required onChange={event => onChange('ends_on', event.target.value)} /></label>
    <label>Renew by (optional)<input type="date" value={data.renew_by_on} max={data.ends_on} onChange={event => onChange('renew_by_on', event.target.value)} />
      <small>Defaults to 30 days before expiry or the start date for shorter terms.</small>
    </label>
    <label>Seats<input type="number" min={1} max={2147483647} step={1} required value={data.seats} onChange={event => onChange('seats', event.target.value)} /></label>
    <label>Supplier evidence reference<input maxLength={160} required value={data.evidence_reference} onChange={event => onChange('evidence_reference', event.target.value)} /></label>
    <label>Issued purchase order number (optional)<input maxLength={48} value={data.purchase_order_number}
      onChange={event => onChange('purchase_order_number', event.target.value)} /></label>
  </div>;
}
