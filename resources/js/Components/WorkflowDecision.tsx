import { useForm } from '@inertiajs/react';
import { ErrorSummary } from '@/Components/UI';

export default function WorkflowDecision({ url, label, approveLabel, allowApproval = true }: {
  url: string; label: string; approveLabel: string; allowApproval?: boolean;
}) {
  const form = useForm({ decision: allowApproval ? 'approve' : 'decline', note: '', confirmed: false });
  return <form className="workflow-form" onSubmit={event => {
    event.preventDefault();
    form.post(url, { preserveScroll: true });
  }}>
    <ErrorSummary errors={form.errors} />
    <label>Decision<select value={form.data.decision} onChange={event => form.setData(data => ({ ...data, decision: event.target.value, confirmed: false }))}>
      {allowApproval && <option value="approve">{approveLabel}</option>}<option value="decline">Decline</option>
    </select></label>
    <label>Review note<textarea minLength={8} maxLength={500} required={form.data.decision === 'decline'}
      value={form.data.note} onChange={event => form.setData('note', event.target.value)} /></label>
    <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} />
      I checked the recorded evidence.</label>
    <button className="btn btn-primary" disabled={!form.data.confirmed || form.processing}>{label}</button>
  </form>;
}
