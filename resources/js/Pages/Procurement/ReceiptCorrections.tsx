import { useState } from 'react';
import { useForm } from '@inertiajs/react';
import { Card, ErrorSummary, Modal, StatusBadge, generateUUID } from '@/Components/UI';
import { quantityLabel } from './Terms';

type CorrectionLine = { id: number; label: string; available: number };
export type ReceiptCorrection = {
  id: number; purchase_receipt_line_id: number; quantity_units: number; status: string; reference: string; reason: string;
  review_note: string | null; preparer: { name: string } | null; reviewer: { name: string } | null; canReview: boolean;
};

export default function ReceiptCorrections({ path, canPrepare, lines, history }: {
  path: string; canPrepare: boolean; lines: CorrectionLine[]; history: ReceiptCorrection[];
}) {
  const [adding, setAdding] = useState(false);
  const [reviewing, setReviewing] = useState<ReceiptCorrection | null>(null);
  const correction = useForm({ line_id: '', quantity: '', reference: '', reason: '', confirmed: false, idempotency_key: generateUUID() });
  const review = useForm({ decision: 'approve', note: '', confirmed: false });
  const eligible = lines.filter(line => line.available > 0);
  const selected = eligible.find(line => String(line.id) === correction.data.line_id);
  const label = (id: number) => lines.find(line => line.id === id)?.label;
  if (!history.length && !(canPrepare && lines.length)) return null;

  return <>
    <Card title="Receipt corrections">
      {canPrepare && eligible.length > 0 && <button type="button" className="btn btn-secondary" onClick={() => {
        correction.clearErrors();
        setAdding(true);
      }}>Request receipt correction</button>}
      {canPrepare && !eligible.length && <p>There are no unclaimed receipt quantities available for a new correction.</p>}
      {history.length > 0 && <div className="table-wrapper procurement-table"><table>
        <thead><tr><th>Receipt and item</th><th>Quantity to remove</th><th>Evidence and reason</th><th>Status</th></tr></thead>
        <tbody>{history.map(record => <tr key={record.id}>
          <td data-label="Receipt and item">{label(record.purchase_receipt_line_id)}</td>
          <td data-label="Quantity to remove">{quantityLabel(record.quantity_units)}</td>
          <td data-label="Evidence and reason"><strong>{record.reference}</strong><br />{record.reason}
            {record.preparer && <div>Prepared by {record.preparer.name}</div>}
            {record.reviewer && <div>Reviewed by {record.reviewer.name}</div>}
            {record.review_note && <div>{record.review_note}</div>}
          </td>
          <td data-label="Status"><StatusBadge value={record.status} />
            {record.canReview && <div className="workflow-actions"><button type="button" className="btn btn-secondary btn-sm" onClick={() => {
              review.reset();
              review.clearErrors();
              setReviewing(record);
            }}>Review correction</button></div>}
          </td>
        </tr>)}</tbody>
      </table></div>}
    </Card>
    <Modal title="Request receipt correction" isOpen={adding} onClose={() => !correction.processing && setAdding(false)}>
      <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        correction.post(path + '/receipt-corrections', { preserveScroll: true, onSuccess: () => {
          correction.reset();
          correction.setData('idempotency_key', generateUUID());
          setAdding(false);
        } });
      }}>
        <ErrorSummary errors={correction.errors} />
        <label>Receipt and item<select required value={correction.data.line_id} onChange={event => correction.setData(data => ({
          ...data, line_id: event.target.value, quantity: '', confirmed: false,
        }))}>
          <option value="">Choose an eligible receipt line</option>
          {eligible.map(line => <option key={line.id} value={line.id}>{line.label}</option>)}
        </select></label>
        <label>Quantity to remove<input required inputMode="decimal" value={correction.data.quantity} onChange={event =>
          correction.setData(data => ({ ...data, quantity: event.target.value, confirmed: false }))} />
          {selected && <small>{quantityLabel(selected.available)} available to correct</small>}
        </label>
        <label>Correction evidence reference<input required maxLength={160} value={correction.data.reference}
          onChange={event => correction.setData(data => ({ ...data, reference: event.target.value, confirmed: false }))} /></label>
        <label>Reason<textarea required minLength={8} maxLength={500} value={correction.data.reason}
          onChange={event => correction.setData(data => ({ ...data, reason: event.target.value, confirmed: false }))} /></label>
        <label className="inline-check"><input type="checkbox" checked={correction.data.confirmed} onChange={event =>
          correction.setData('confirmed', event.target.checked)} /> I checked the receipt and supporting evidence.</label>
        <button type="submit" className="btn btn-primary" disabled={!correction.data.confirmed || correction.processing}>Submit correction for review</button>
      </form>
    </Modal>
    <Modal title="Review receipt correction" isOpen={Boolean(reviewing)} onClose={() => !review.processing && setReviewing(null)}>
      {reviewing && <form className="workflow-form" onSubmit={event => {
        event.preventDefault();
        review.post(`${path}/receipt-corrections/${reviewing.id}/review`, { preserveScroll: true, onSuccess: () => setReviewing(null) });
      }}>
        <ErrorSummary errors={review.errors} />
        <p>{label(reviewing.purchase_receipt_line_id)} · Remove {quantityLabel(reviewing.quantity_units)}</p>
        <p>{reviewing.reference} · {reviewing.reason}</p>
        <label>Decision<select value={review.data.decision} onChange={event =>
          review.setData(data => ({ ...data, decision: event.target.value, confirmed: false }))}>
          <option value="approve">Approve</option><option value="decline">Decline</option>
        </select></label>
        <label>Review note<textarea required={review.data.decision === 'decline'} minLength={8} maxLength={500} value={review.data.note}
          onChange={event => review.setData(data => ({ ...data, note: event.target.value, confirmed: false }))} /></label>
        <label className="inline-check"><input type="checkbox" checked={review.data.confirmed} onChange={event =>
          review.setData('confirmed', event.target.checked)} /> I verified the quantity and evidence.</label>
        <button type="submit" className="btn btn-primary" disabled={!review.data.confirmed || review.processing}>Record correction decision</button>
      </form>}
    </Modal>
  </>;
}
