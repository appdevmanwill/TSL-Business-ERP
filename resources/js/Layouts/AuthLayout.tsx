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
            Nigeria and Africa's rule-first financial intelligence platform.
            Double-entry accounting, configurable VAT, ledger provenance,
            and optional AI explanations.
          </p>

          <div style={{ marginTop: 28, display: 'flex', flexDirection: 'column', gap: 12 }}>
            <div style={{ display: 'flex', alignItems: 'center', gap: 10, fontSize: 14 }}>
              <CheckCircle2 size={18} className="text-success" />
              <span>Ledger-derived balances and management reports</span>
            </div>
            <div style={{ display: 'flex', alignItems: 'center', gap: 10, fontSize: 14 }}>
              <CheckCircle2 size={18} className="text-success" />
              <span>Reviewed workbook and CSV trial-balance imports</span>
            </div>
            <div style={{ display: 'flex', alignItems: 'center', gap: 10, fontSize: 14 }}>
              <CheckCircle2 size={18} className="text-success" />
              <span>AI explains; accounting rules authorize financial posting</span>
            </div>
          </div>
        </div>

        <footer className="auth-hero-footer">
          <span>© 2026 TSL Business</span>
          <span>Privacy and access controls</span>
          <span>Privacy & Tenant Isolation</span>
        </footer>
      </section>

      {/* Right Form Card */}
      <main className="auth-form-wrapper">
        <div className="auth-form-card">{children}</div>
      </main>
    </div>
  );
}
