import { FormEvent, Fragment, useState } from 'react';
import { router, useForm } from '@inertiajs/react';
import { ErrorSummary, FieldError, Modal, Money, generateUUID } from '@/Components/UI';
import { BankAccount, Minor } from '@/types';

export type ClosingValuation = {
  preview?: {
    rate_id: number;
    revision: string;
    rate: string;
    source: string | null;
    native_minor: Minor;
    carrying_minor: Minor;
    closing_minor: Minor;
    difference_minor: Minor;
    carrying_plan?: {
      steps: {
        journal_id: number;
        journal_no: string;
        date: string;
        kind: 'valuation' | 'withdrawal' | 'reversal';
        banks: { account_id: number; name: string; currency: string; amount_minor: Minor }[];
        fx_minor: Minor;
      }[];
    };
  };
  message?: string;
};

export function BankTransfer({ profiles, baseCurrency, today, open, close }: {
  profiles: BankAccount[];
  baseCurrency: string;
  today: string;
  open: boolean;
  close: () => void;
}) {
  const form = useForm({
    from_bank: '', to_bank: '', date: today, sent: '', received: '',
    conversion_value: '', reference: '', confirmed: false, idempotency_key: generateUUID(),
  });
  const from = profiles.find(bank => String(bank.id) === form.data.from_bank);
  const to = profiles.find(bank => String(bank.id) === form.data.to_bank);
  const same = Boolean(from && to && from.currency === to.currency);
  const crossForeign = Boolean(from && to && !same && from.currency !== baseCurrency && to.currency !== baseCurrency);
  const change = (field: 'from_bank' | 'to_bank' | 'date' | 'sent' | 'received' | 'conversion_value' | 'reference', value: string) =>
    form.setData(data => ({ ...data, [field]: value, confirmed: false }));
  const submit = (event: FormEvent) => {
    event.preventDefault();
    if (!form.data.confirmed || !from || !to || from.id === to.id) return;
    form.transform(data => ({
      ...data, received: same ? data.sent : data.received,
      conversion_value: crossForeign ? data.conversion_value : null,
    }));
    form.post('/banking/transfers', { preserveScroll: true, onSuccess: () => {
      form.reset();
      form.setData('idempotency_key', generateUUID());
      close();
    } });
  };

  return <Modal isOpen={open} onClose={() => !form.processing && close()} title="Record bank transfer">
    <form onSubmit={submit}>
      <ErrorSummary errors={form.errors} />
      <p>Use the amounts debited and credited by the two banks. Enter bank fees as a separate expense.</p>
      <div className="grid grid-cols-2">
        <div className="form-group">
          <label htmlFor="transfer-from">From bank</label>
          <select id="transfer-from" value={form.data.from_bank} onChange={e => change('from_bank', e.target.value)} required>
            <option value="">Select source bank</option>
            {profiles.map(bank => <option key={bank.id} value={bank.id}>{bank.name} · {bank.currency}</option>)}
          </select>
          <FieldError error={form.errors.from_bank} />
        </div>
        <div className="form-group">
          <label htmlFor="transfer-to">To bank</label>
          <select id="transfer-to" value={form.data.to_bank} onChange={e => change('to_bank', e.target.value)} required>
            <option value="">Select destination bank</option>
            {profiles.filter(bank => bank.id !== from?.id).map(bank => <option key={bank.id} value={bank.id}>{bank.name} · {bank.currency}</option>)}
          </select>
          <FieldError error={form.errors.to_bank} />
        </div>
        <div className="form-group">
          <label htmlFor="transfer-sent">{same ? 'Amount transferred' : 'Amount sent'}{from && ` (${from.currency})`}</label>
          <input id="transfer-sent" inputMode="decimal" value={form.data.sent} onChange={e => change('sent', e.target.value)} required />
          <FieldError error={form.errors.sent} />
        </div>
        {!same && <div className="form-group">
          <label htmlFor="transfer-received">Amount received{to && ` (${to.currency})`}</label>
          <input id="transfer-received" inputMode="decimal" value={form.data.received} onChange={e => change('received', e.target.value)} required />
          <FieldError error={form.errors.received} />
        </div>}
      </div>
      {crossForeign && <div className="form-group">
        <label htmlFor="transfer-value">Settlement value ({baseCurrency})</label>
        <input id="transfer-value" inputMode="decimal" value={form.data.conversion_value} onChange={e => change('conversion_value', e.target.value)} required />
        <span className="field-hint">Use the documented functional-currency equivalent of the conversion.</span>
        <FieldError error={form.errors.conversion_value} />
      </div>}
      <div className="grid grid-cols-2">
        <div className="form-group">
          <label htmlFor="transfer-date">Transfer date</label>
          <input id="transfer-date" type="date" max={today} value={form.data.date} onChange={e => change('date', e.target.value)} required />
          <FieldError error={form.errors.date} />
        </div>
        <div className="form-group">
          <label htmlFor="transfer-reference">Bank reference</label>
          <input id="transfer-reference" value={form.data.reference} maxLength={200} onChange={e => change('reference', e.target.value)} required />
          <FieldError error={form.errors.reference} />
        </div>
      </div>
      <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={e => form.setData('confirmed', e.target.checked)} />
        I checked both accounts and amounts against the transfer record.
      </label>
      <FieldError error={form.errors.confirmed} />
      <div className="modal-footer">
        <button type="button" className="btn btn-secondary" disabled={form.processing} onClick={close}>Cancel</button>
        <button type="submit" className="btn btn-primary" disabled={form.processing || !form.data.confirmed || !from || !to || from.id === to.id}>Post transfer</button>
      </div>
    </form>
  </Modal>;
}

export function BankValuation({ bank, date, today, baseCurrency, valuation, open, close }: {
  bank: BankAccount;
  date: string;
  today: string;
  baseCurrency: string;
  valuation: ClosingValuation;
  open: boolean;
  close: () => void;
}) {
  const [chosenDate, setChosenDate] = useState(date);
  const form = useForm({ confirmed: false, revision: '', idempotency_key: generateUUID() });
  const preview = valuation.preview;
  const current = !!preview && chosenDate === date;
  const reviewed = Boolean(current && form.data.confirmed && form.data.revision === preview?.revision);
  const submit = (event: FormEvent) => {
    event.preventDefault();
    if (!reviewed) return;
    form.transform(data => ({ ...data, date }));
    form.post(`/banking/${bank.id}/revalue`, { preserveScroll: true, onSuccess: () => {
      form.setData({ confirmed: false, revision: '', idempotency_key: generateUUID() });
      close();
    } });
  };

  return <Modal isOpen={open} onClose={() => !form.processing && close()} title="Closing-rate revaluation">
    <form onSubmit={submit}>
      <ErrorSummary errors={form.errors} />
      <p>{bank.name} · {bank.currency}</p>
      <div className="form-group">
        <label htmlFor="valuation-date">Accounting period end</label>
        <input id="valuation-date" type="date" max={today} value={chosenDate} onChange={e => {
          setChosenDate(e.target.value);
          form.setData('confirmed', false);
        }} />
        <button type="button" className="btn btn-secondary" disabled={!chosenDate || form.processing} onClick={() => {
          form.setData('confirmed', false);
          router.get('/banking', { bank_account: bank.id, period_end: chosenDate }, { preserveState: true, preserveScroll: true });
        }}>Check closing rate</button>
      </div>
      {chosenDate === date && valuation.message && <p role="status">{valuation.message}</p>}
      {current && <div className="workflow-section" aria-label="Closing-rate journal preview">
        <p>1 {bank.currency} = {preview.rate} {baseCurrency}{preview.source && ` · ${preview.source}`}</p>
        <dl>
          <dt>Bank balance</dt><dd><Money amount={preview.native_minor} currency={bank.currency} /></dd>
          <dt>Current carrying amount</dt><dd><Money amount={preview.carrying_minor} currency={baseCurrency} /></dd>
          <dt>Closing carrying amount</dt><dd><Money amount={preview.closing_minor} currency={baseCurrency} /></dd>
          <dt>Adjustment to bank carrying amount</dt><dd><Money amount={preview.difference_minor} currency={baseCurrency} /></dd>
        </dl>
        {preview.carrying_plan && <section className="workflow-section" aria-label="Dated carrying adjustments">
          <h3>Dated carrying adjustments</h3>
          <p>Review the functional-currency entries related to later bank movements.</p>
          {preview.carrying_plan.steps.length === 0 && <p>The later movements require no additional carrying entries.</p>}
          {preview.carrying_plan.steps.map(step => <div className="workflow-row" key={step.journal_id}>
            <strong>{step.date} · {step.journal_no}</strong>
            <dl className="workflow-facts">
              {step.banks.map(account => <Fragment key={account.account_id}>
                <dt>{account.name} · {account.currency}</dt><dd><Money amount={account.amount_minor} currency={baseCurrency} /></dd>
              </Fragment>)}
              {Number(step.fx_minor) !== 0 && <>
                <dt>{step.kind === 'valuation' ? 'Unrealised FX adjustment' : step.kind === 'reversal' ? 'Reversal FX adjustment' : 'Realised FX adjustment'}</dt>
                <dd><Money amount={step.fx_minor} currency={baseCurrency} /> · debit basis</dd>
              </>}
            </dl>
          </div>)}
        </section>}
        {Number(preview.difference_minor) === 0 ? <p>The carrying amount already matches the closing rate.</p>
          : <label className="inline-check"><input type="checkbox" checked={reviewed} onChange={e => form.setData(data => ({
              ...data, confirmed: e.target.checked, revision: preview.revision,
              idempotency_key: data.revision === preview.revision ? data.idempotency_key : generateUUID(),
            }))} />
            {preview.carrying_plan ? 'I reviewed the closing rate and all dated carrying adjustments.' : 'I checked the date, closing rate and proposed adjustment.'}
          </label>}
      </div>}
      <div className="modal-footer">
        <button type="button" className="btn btn-secondary" disabled={form.processing} onClick={close}>Close</button>
        <button type="submit" className="btn btn-primary" disabled={form.processing || !reviewed || Number(preview?.difference_minor) === 0}>Post revaluation</button>
      </div>
    </form>
  </Modal>;
}
