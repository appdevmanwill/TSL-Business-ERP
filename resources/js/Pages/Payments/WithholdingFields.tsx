import { decimalToMinor, FieldError, Money } from '@/Components/UI';
import { useId } from 'react';

export type WithholdingRule = {
  id: number;
  code: string;
  name: string;
  direction: 'receipt' | 'payment';
  authority: string;
  rate: string;
  effective_from: string;
  effective_to: string | null;
};

export type WithholdingDraft = {
  rule_id: string;
  basis: string;
  evidence_reference: string;
  exchange_rate: string;
};

export function withholdingMinor(rule: WithholdingRule | undefined, basis: string): bigint {
  const minor = decimalToMinor(basis);
  if (!rule || minor === null || minor <= 0n) return 0n;
  const [whole, fraction = ''] = rule.rate.split('.');
  const millionths = BigInt(whole + fraction.padEnd(8, '0'));
  return (minor * millionths + 50000000n) / 100000000n;
}

export function ratePercent(rate: string): string {
  const [, fractional = ''] = rate.split('.');
  const percent = fractional.padEnd(8, '0');
  return `${Number(percent.slice(0, 2))}.${percent.slice(2)}`.replace(/\.?0+$/, '');
}

export function WithholdingFields({ documentNo, currency, paymentCurrency, baseCurrency, rules, value, change, errors }: {
  documentNo: string;
  currency: string;
  paymentCurrency: string;
  baseCurrency: string;
  rules: WithholdingRule[];
  value: WithholdingDraft | null;
  change: (data: WithholdingDraft | null) => void;
  errors: Partial<Record<keyof WithholdingDraft, string>>;
}) {
  const id = useId();
  const rule = rules.find(item => String(item.id) === value?.rule_id);
  const fields = value || { rule_id: '', basis: '', evidence_reference: '', exchange_rate: '' };
  return <div className="workflow-section">
    <div className="form-group">
      <label htmlFor={`${id}-rule`}>Withholding rule for {documentNo}</label>
      <select id={`${id}-rule`} value={fields.rule_id} onChange={event => change(event.target.value ? { ...fields, rule_id: event.target.value } : null)}>
        <option value="">No withholding recorded</option>
        {rules.map(item => <option key={item.id} value={item.id}>{item.code} · {item.name} · {ratePercent(item.rate)}% · {item.authority}</option>)}
      </select>
      <FieldError error={errors.rule_id} />
    </div>
    {value && <div className="grid grid-cols-2">
      <div className="form-group">
        <label htmlFor={`${id}-basis`}>Eligible amount excluding VAT ({currency})</label>
        <input id={`${id}-basis`} inputMode="decimal" value={value.basis} onChange={event => change({ ...value, basis: event.target.value })} required />
        <FieldError error={errors.basis} />
      </div>
      <div className="form-group">
        <label htmlFor={`${id}-evidence`}>Deduction evidence reference</label>
        <input id={`${id}-evidence`} maxLength={160} value={value.evidence_reference} onChange={event => change({ ...value, evidence_reference: event.target.value })} required />
        <FieldError error={errors.evidence_reference} />
      </div>
      {currency !== paymentCurrency && currency !== baseCurrency && <div className="form-group">
        <label htmlFor={`${id}-rate`}>Withholding exchange rate ({baseCurrency} per {currency})</label>
        <input id={`${id}-rate`} inputMode="decimal" value={value.exchange_rate} onChange={event => change({ ...value, exchange_rate: event.target.value })} required />
        <FieldError error={errors.exchange_rate} />
      </div>}
      {rule && <p>Calculated withholding <Money amount={withholdingMinor(rule, value.basis).toString()} currency={currency} />.</p>}
    </div>}
  </div>;
}
