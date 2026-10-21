import React from 'react';
import { Head, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import {
  Title,
  Card,
  Money,
  StatusBadge,
  EmptyState,
} from '@/Components/UI';
import { TaxReturn, TaxRegime, SharedProps } from '@/types';
import { Calculator, AlertCircle } from 'lucide-react';

interface TaxIndexProps {
  returns?: TaxReturn[];
  regimes?: TaxRegime[];
  activeRegime?: TaxRegime | null;
}

export default function TaxIndex({
  returns = [],
  regimes = [],
  activeRegime,
}: TaxIndexProps) {
  const { company } = usePage<SharedProps>().props;
  const baseCurrency = company?.base_currency || 'NGN';

  return (
    <AppLayout>
      <Head title="Tax overview — TSL Business" />

      <Title
        title="Tax overview"
        sub="VAT accounting and saved tax records. Qualified tax review is required."
      />

      {/* Explain the supported scope without implying statutory certification. */}
      <div
        style={{
          background: 'var(--tsl-surface-soft)',
          border: '1px solid var(--tsl-border)',
          borderRadius: 'var(--tsl-radius-card)',
          padding: '14px 18px',
          marginBottom: 20,
          display: 'flex',
          alignItems: 'center',
          gap: 12,
          fontSize: 13,
          color: 'var(--tsl-text-muted)',
        }}
      >
        <AlertCircle size={20} className="text-primary" style={{ flexShrink: 0 }} aria-hidden="true" />
        <div>
          <p style={{ margin: '0 0 8px' }}>
            <strong>Implemented:</strong> VAT accounting on supported documents and income/expense
            entries uses deterministic, server-enforced accounting rules.
          </p>
          <p style={{ margin: '0 0 8px' }}>
            <strong>Configurable data:</strong> VAT amounts use the selected company tax code&apos;s
            rate. Server posting rules determine the VAT accounts. This page displays saved records; it cannot edit
            tax codes. Saved jurisdiction regimes do not automatically set posting rules.
          </p>
          <p style={{ margin: '0 0 8px' }}>
            <strong>Unavailable:</strong> Withholding tax (WHT), company income tax, PAYE and
            automated statutory return calculation or filing are not implemented.
          </p>
          <p style={{ margin: 0 }}>
            These records and configurable VAT are not legally certified tax calculations.
            Obtain qualified, period-specific review. AI cannot approve tax treatment or override
            accounting rules.
          </p>
        </div>
      </div>

      <div className="grid grid-cols-2" style={{ marginBottom: 20 }}>
        {/* A selected record is informational metadata, not a posting-rule engine. */}
        <Card
          title="Saved regime for the current date"
          subtitle="Informational metadata; not applied automatically to postings"
          actions={
            activeRegime ? (
              <span className="badge">Saved metadata</span>
            ) : (
              <span className="badge">No saved regime</span>
            )
          }
        >
          {activeRegime ? (
            <div>
              <div style={{ fontSize: 20, fontWeight: 700, color: 'var(--tsl-text)' }}>
                {activeRegime.name}
              </div>
              <div className="text-muted" style={{ fontSize: 13, marginTop: 4 }}>
                Country: <strong>{activeRegime.country_code}</strong> · Recorded effective from{' '}
                <strong>{activeRegime.effective_from}</strong>{' '}
                {activeRegime.effective_to ? `to ${activeRegime.effective_to}` : '(No end date recorded)'}
              </div>

              {activeRegime.rules && (
                <div
                  style={{
                    marginTop: 14,
                    padding: 12,
                    background: 'var(--tsl-surface-soft)',
                    borderRadius: 'var(--tsl-radius-input)',
                    fontSize: 12,
                  }}
                >
                  <div className="font-semibold" style={{ marginBottom: 4 }}>
                    Saved parameters (display only):
                  </div>
                  <pre
                    style={{
                      margin: 0,
                      fontFamily: 'monospace',
                      whiteSpace: 'pre-wrap',
                      color: 'var(--tsl-text)',
                    }}
                  >
                    {JSON.stringify(activeRegime.rules, null, 2)}
                  </pre>
                </div>
              )}
            </div>
          ) : (
            <div>
              <div style={{ fontSize: 18, fontWeight: 700 }}>No saved regime for this date</div>
              <p className="text-muted" style={{ fontSize: 13, margin: '6px 0 0' }}>
                No saved jurisdiction regime matches this company&apos;s current date. VAT posting
                uses the tax code selected on each supported entry; no statutory regime is inferred here.
              </p>
            </div>
          )}
        </Card>

        {/* Preserve existing records without implying historical tax computation. */}
        <Card
          title="Saved jurisdiction regimes"
          subtitle="Stored dates and parameters for reference; not a posting-rule engine"
        >
          {regimes.length === 0 ? (
            <p className="text-muted" style={{ fontSize: 13, margin: 0 }}>
              No jurisdiction regime records saved for this country.
            </p>
          ) : (
            <div style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
              {regimes.map(r => (
                <div
                  key={r.id}
                  style={{
                    display: 'flex',
                    alignItems: 'center',
                    justifyContent: 'space-between',
                    padding: '10px 14px',
                    borderRadius: 'var(--tsl-radius-input)',
                    border: '1px solid var(--tsl-border)',
                    background: 'var(--tsl-surface-soft)',
                  }}
                >
                  <div>
                    <div className="font-medium" style={{ fontSize: 13 }}>
                      {r.name}
                    </div>
                    <div className="text-muted" style={{ fontSize: 11 }}>
                      {r.country_code} · Effective {r.effective_from}
                    </div>
                  </div>
                  <StatusBadge value={r.active ? 'active' : 'inactive'} />
                </div>
              ))}
            </div>
          )}
        </Card>
      </div>

      {/* Tax Returns Table */}
      <Card
        title="Saved tax return records"
        subtitle="Read-only records; no automatic compilation or filing"
      >
        {returns.length === 0 ? (
          <EmptyState
            title="No saved tax return records"
            description="Automated tax-return calculations and filing are unavailable. Obtain qualified review and use the relevant authority's filing process."
            icon={Calculator}
          />
        ) : (
          <div className="table-wrapper">
            <p className="text-muted" style={{ fontSize: 13 }}>
              Saved amounts and statuses are not confirmation of tax-authority acceptance,
              payment or refund entitlement.
            </p>
            <table>
              <thead>
                <tr>
                  <th>Return Type</th>
                  <th>Period Start</th>
                  <th>Period End</th>
                  <th className="text-right">Recorded amount</th>
                  <th>Recorded status</th>
                </tr>
              </thead>
              <tbody>
                {returns.map(ret => (
                  <tr key={ret.id}>
                    <td className="font-semibold uppercase">{ret.type}</td>
                    <td>{ret.period_start}</td>
                    <td>{ret.period_end}</td>
                    <td className="text-right font-bold tabular">
                      <Money amount={ret.amount_minor} currency={baseCurrency} />
                    </td>
                    <td>
                      <StatusBadge value={ret.status} />
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>
    </AppLayout>
  );
}
