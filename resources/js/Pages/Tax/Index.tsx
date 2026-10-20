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
import { Calculator, ShieldCheck, AlertCircle, FileText, CheckCircle2 } from 'lucide-react';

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
      <Head title="Tax & Statutory Compliance — TSL Business" />

      <Title
        title="Tax & Statutory Compliance"
        sub="Versioned tax regimes and statutory return tracking with rule-based rates."
      />

      {/* Compliance Advisory Banner */}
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
        <ShieldCheck size={20} className="text-primary" style={{ flexShrink: 0 }} />
        <div>
          <strong>Jurisdiction Compliance Architecture:</strong> TSL Business tracks standard
          VAT (7.5%), WHT, and company tax regimes using deterministic general-ledger rules.
          Statutory tax filings remain subject to independent jurisdiction filing and licensed
          professional audit certification.
        </div>
      </div>

      <div className="grid grid-cols-2" style={{ marginBottom: 20 }}>
        {/* Active Regime Card */}
        <Card
          title="Active Jurisdiction Tax Regime"
          subtitle="Currently active statutory rules for this company"
          actions={
            activeRegime ? (
              <span className="badge badge-success">Active Regime</span>
            ) : (
              <span className="badge badge-warning">Default Baseline</span>
            )
          }
        >
          {activeRegime ? (
            <div>
              <div style={{ fontSize: 20, fontWeight: 700, color: 'var(--tsl-text)' }}>
                {activeRegime.name}
              </div>
              <div className="text-muted" style={{ fontSize: 13, marginTop: 4 }}>
                Country: <strong>{activeRegime.country_code}</strong> · Effective from{' '}
                <strong>{activeRegime.effective_from}</strong>{' '}
                {activeRegime.effective_to ? `to ${activeRegime.effective_to}` : '(Indefinite)'}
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
                    Statutory Rule Parameters:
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
              <div style={{ fontSize: 18, fontWeight: 700 }}>Nigeria Standard VAT (7.5%)</div>
              <p className="text-muted" style={{ fontSize: 13, margin: '6px 0 0' }}>
                Default seeded regime utilizing standard input VAT (1150) and output VAT (2100)
                accounts.
              </p>
            </div>
          )}
        </Card>

        {/* Available Historical Regimes */}
        <Card
          title="Jurisdiction Regimes Catalog"
          subtitle="Versioned rules for multi-period historical calculations"
        >
          {regimes.length === 0 ? (
            <p className="text-muted" style={{ fontSize: 13, margin: 0 }}>
              No alternative historical tax regimes registered.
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
        title="Tax Returns & Filings Schedule"
        subtitle="Historical VAT and statutory return computations"
      >
        {returns.length === 0 ? (
          <EmptyState
            title="No Statutory Tax Returns Filed"
            description="Tax computations are compiled periodically from posted general ledger transactions."
            icon={Calculator}
          />
        ) : (
          <div className="table-wrapper">
            <table>
              <thead>
                <tr>
                  <th>Return Type</th>
                  <th>Period Start</th>
                  <th>Period End</th>
                  <th className="text-right">Tax Payable / (Refundable)</th>
                  <th>Status</th>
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