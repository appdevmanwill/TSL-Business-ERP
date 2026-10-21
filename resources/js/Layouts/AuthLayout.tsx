import React from 'react';
import { ShieldCheck, ArrowRight, CheckCircle2 } from 'lucide-react';

export default function AuthLayout({ children }: { children: React.ReactNode }) {
  return (
    <div className="auth-layout">
      {/* Left Hero Panel */}
      <section className="auth-hero" aria-label="Brand Overview">
        <div className="auth-hero-brand">
          <span style={{ fontSize: 28 }}>▥</span>
          <span>TSL Business</span>
        </div>

        <div className="auth-hero-content">
          <h1>
            Bring your books.
            <br />
            Keep your history.
            <br />
            Understand your numbers.
          </h1>
          <p>
            Modern accounting and financial management for Nigerian businesses.
            Double-entry bookkeeping, configurable VAT, verified report provenance,
            and explainable financial records.
          </p>

          <div style={{ marginTop: 28, display: 'flex', flexDirection: 'column', gap: 12 }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: 10, fontSize: 14 }}>
              <CheckCircle2 size={18} className="text-success" />
              <span>Double-entry balances and management reports</span>
            </div>
            <div style={{ display: 'flex', alignItems: 'center', gap: 10, fontSize: 14 }}>
              <CheckCircle2 size={18} className="text-success" />
              <span>Spreadsheet workbook and CSV migration imports</span>
            </div>
            <div style={{ display: 'flex', alignItems: 'center', gap: 10, fontSize: 14 }}>
              <CheckCircle2 size={18} className="text-success" />
              <span>Strict accounting rules govern every financial entry</span>
            </div>
          </div>
        </div>

        <footer className="auth-hero-footer">
          <span>© 2026 TSL Business</span>
          <span>Verified Double-Entry Ledger</span>
          <span>Tenant Isolation</span>
        </footer>
      </section>

      {/* Right Form Card */}
      <main className="auth-form-wrapper">
        <div className="auth-form-card">{children}</div>
      </main>
    </div>
  );
}
