import { FormEvent, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { ErrorSummary, FieldError, Modal, Money } from '@/Components/UI';
import { BankAccount, BankTransaction, Id, Minor } from '@/types';
import '../../../css/business-workflows.css';

export type StatementMatchData = {
  row: BankTransaction;
  date: string;
  from: string;
  grouped: boolean;
  more: boolean;
  lines: Array<{ id: Id; entry_no: string; entry_date: string; description: string; amount_minor: Minor }>;
};

export function StatementMatch({ bank, periodEnd, match }: { bank: BankAccount; periodEnd: string; match: StatementMatchData }) {
  const [date, setDate] = useState(match.date);
  const [from, setFrom] = useState(match.from);
  const removing = match.row.status === 'matched' && ['journal_line', 'journal_lines'].includes(match.row.matched_type || '');
  const form = useForm({ period_end: periodEnd, line_id: '', line_ids: [] as Id[], confirmed: false, reason: '' });
  const selected = match.lines.filter(line => form.data.line_ids.includes(line.id));
  const total = selected.reduce((amount, line) => amount + BigInt(line.amount_minor), 0n);
  const difference = BigInt(match.row.amount_minor) - total;
  const currentSearch = date === match.date && (!match.grouped || from === match.from);
  const ready = currentSearch && form.data.confirmed && (match.grouped ? selected.length >= 2 && difference === 0n : !!form.data.line_id);
  const params = { bank_account: bank.id, period_end: periodEnd };
  const search = (grouped: boolean, through: string, start = through) => router.get('/banking',
    { ...params, match_row: match.row.id, match_date: through, match_mode: grouped ? 'group' : 'single', match_from: grouped ? start : undefined },
    { preserveScroll: true, preserveState: true });
  const resetSelection = () => form.setData(data => ({ ...data, line_id: '', line_ids: [], confirmed: false }));
  const close = () => {
    if (!form.processing) router.get('/banking', params, { preserveScroll: true, preserveState: true });
  };
  const submit = (event: FormEvent) => {
    event.preventDefault();
    const url = `/banking/${bank.id}/statement/${match.row.id}/match`;
    if (removing) {
      form.delete(url, { preserveScroll: true });
    } else if (ready) {
      form.transform(data => ({ period_end: data.period_end, confirmed: data.confirmed,
        ...(match.grouped ? { line_ids: data.line_ids } : { line_id: data.line_id }) }));
      form.put(url, { preserveScroll: true });
    }
  };

  return <Modal isOpen onClose={close} title={removing ? 'Remove statement match' : 'Match statement row'}>
    <form onSubmit={submit}>
      <ErrorSummary errors={form.errors} />
      <p>{match.row.transaction_date} · {match.row.description} · <Money amount={match.row.amount_minor} currency={match.row.currency} /></p>
      {removing ? <div className="form-group">
        {match.lines.length > 0 && <ul>{match.lines.map(line => <li key={line.id}>{line.entry_no} · {line.description} · <Money
          amount={line.amount_minor} currency={bank.currency} /></li>)}</ul>}
        <label htmlFor="statement-unmatch-reason">Reason for removing the match</label>
        <textarea id="statement-unmatch-reason" minLength={8} maxLength={500} required value={form.data.reason} onChange={e => form.setData('reason', e.target.value)} />
        <FieldError error={form.errors.reason} />
      </div> : <>
        <div className="workflow-actions">
          <button type="button" className={match.grouped ? 'btn btn-outline' : 'btn btn-secondary'} aria-pressed={!match.grouped}
            onClick={() => search(false, match.date)}>Exact line</button>
          <button type="button" className={match.grouped ? 'btn btn-secondary' : 'btn btn-outline'} aria-pressed={match.grouped}
            onClick={() => search(true, match.date)}>Group journal lines</button>
        </div>
        <div className="form-group">
          {match.grouped && <>
            <label htmlFor="statement-ledger-from">Journal date from</label>
            <input id="statement-ledger-from" type="date" value={from} onChange={e => { setFrom(e.target.value); resetSelection(); }} />
          </>}
          <label htmlFor="statement-ledger-date">{match.grouped ? 'Journal date through' : 'Search by journal date'}</label>
          <input id="statement-ledger-date" type="date" value={date} onChange={e => {
            setDate(e.target.value);
            resetSelection();
          }} />
          <button type="button" className="btn btn-secondary" disabled={!date || (match.grouped && (!from || from > date)) || form.processing}
            onClick={() => search(match.grouped, date, from)}>Find journal lines</button>
        </div>
        {currentSearch && match.more && <p role="status">Showing the first {match.lines.length} eligible lines. Narrow the journal dates for more specific results.</p>}
        {currentSearch && (match.lines.length ? <>
          {match.grouped ? <>
            <fieldset>
              <legend>Posted bank journal lines</legend>
              <div className="workflow-form">
                {match.lines.map(line => <label key={line.id}>
                  <input type="checkbox" checked={form.data.line_ids.includes(line.id)} onChange={e => form.setData(data => ({
                    ...data, line_ids: e.target.checked ? [...data.line_ids, line.id] : data.line_ids.filter(id => id !== line.id), confirmed: false,
                  }))} />
                  <span>{line.entry_date} · {line.entry_no} · {line.description} · <Money amount={line.amount_minor} currency={bank.currency} /></span>
                </label>)}
              </div>
              <FieldError error={form.errors.line_ids} />
            </fieldset>
            <dl className="workflow-facts" aria-live="polite">
              <dt>Selected total</dt><dd><Money amount={total.toString()} currency={bank.currency} /></dd>
              <dt>Difference</dt><dd><Money amount={difference.toString()} currency={bank.currency} /></dd>
            </dl>
          </> : <div className="form-group">
            <label htmlFor="statement-ledger-line">Posted bank journal line</label>
            <select id="statement-ledger-line" value={form.data.line_id} onChange={e => form.setData(data => ({
              ...data, line_id: e.target.value, confirmed: false,
            }))} required>
              <option value="">Select a line with the same amount and currency</option>
              {match.lines.map(line => <option key={line.id} value={line.id}>{line.entry_no} · {line.description}</option>)}
            </select>
            <FieldError error={form.errors.line_id} />
          </div>}
          <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={e => form.setData('confirmed', e.target.checked)} />
            {match.grouped ? 'I checked that these posted lines belong to this statement row.' : 'I checked that this posted line matches the statement row.'}
          </label>
          <FieldError error={form.errors.confirmed} />
        </> : <p role="status">{match.grouped ? 'No unused posted bank lines in this currency were found for those dates.'
          : 'No unused posted bank line matches this amount and currency on the selected date.'}</p>)}
      </>}
      <div className="modal-footer">
        <button type="button" className="btn btn-secondary" disabled={form.processing} onClick={close}>Cancel</button>
        <button type="submit" className="btn btn-primary" disabled={form.processing || (removing ? form.data.reason.trim().length < 8
          : !ready)}>{removing ? 'Remove match' : 'Confirm match'}</button>
      </div>
    </form>
  </Modal>;
}
