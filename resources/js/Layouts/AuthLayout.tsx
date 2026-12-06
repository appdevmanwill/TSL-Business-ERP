import React, { useState } from "react";
import { CheckCircle2, Lock, ShieldCheck } from "lucide-react";

export interface PortalBrandingProps {
  brand_name: string;
  login_layout: "centered" | "split";
  login_theme: "slate" | "navy" | "ocean";
  login_heading: string;
  login_subtitle: string;
  hero_headline: string;
  hero_description: string;
  footer_note: string;
  show_forgot_password: boolean;
  logo_url: string;
  emblem_url: string;
  has_custom_logo: boolean;
}

export const DEFAULT_PORTAL_BRANDING: PortalBrandingProps = {
  brand_name: "Technovative Solutions Ltd",
  login_layout: "centered",
  login_theme: "slate",
  login_heading: "Welcome back",
  login_subtitle:
    "Sign in to access your company ledger, invoices, and financial reports.",
  hero_headline: "Financial clarity for modern business.",
  hero_description:
    "Double-entry accounting, tax compliance, procurement, inventory, payroll, and audit-ready reporting in one secure workspace.",
  footer_note: "© 2026 Technovative Solutions Ltd",
  show_forgot_password: true,
  logo_url: "/brand/tsl-logo.png",
  emblem_url: "/brand/tsl-emblem.png",
  has_custom_logo: false,
};

interface AuthLayoutProps {
  children: React.ReactNode;
  branding?: Partial<PortalBrandingProps> | null;
}

export default function AuthLayout({ children, branding }: AuthLayoutProps) {
  const b: PortalBrandingProps = {
    ...DEFAULT_PORTAL_BRANDING,
    ...(branding || {}),
  };
  const [logoFailed, setLogoFailed] = useState(false);
  const isSplit = b.login_layout === "split";
  const isDarkCanvas = b.login_theme === "navy" || b.login_theme === "ocean";

  if (!isSplit) {
    return (
      <div className={`auth-centered-shell theme-${b.login_theme}`}>
        <div className="auth-centered-container">
          <header className="auth-centered-brand">
            <div
              className={`auth-logo-frame ${isDarkCanvas ? "on-dark" : "on-light"}`}
            >
              {!logoFailed ? (
                <img
                  src={b.logo_url}
                  alt={b.brand_name}
                  className="auth-brand-logo"
                  onError={() => setLogoFailed(true)}
                />
              ) : (
                <span className="auth-brand-fallback">{b.brand_name}</span>
              )}
            </div>
          </header>

          <main className="auth-elevated-card">{children}</main>

          <footer className="auth-centered-footer">
            <div className="auth-trust-row">
              <span>
                <ShieldCheck size={14} /> Double-entry ledger
              </span>
              <span>
                <Lock size={14} /> Role-based controls
              </span>
            </div>
            {b.footer_note && (
              <div className="auth-copyright">{b.footer_note}</div>
            )}
          </footer>
        </div>
      </div>
    );
  }

  return (
    <div className={`auth-layout auth-split-refined theme-${b.login_theme}`}>
      <section className="auth-hero" aria-label="Brand Overview">
        <div className="auth-hero-top">
          <div className="auth-logo-frame on-dark">
            {!logoFailed ? (
              <img
                src={b.logo_url}
                alt={b.brand_name}
                className="auth-brand-logo"
                onError={() => setLogoFailed(true)}
              />
            ) : (
              <span className="auth-brand-fallback">{b.brand_name}</span>
            )}
          </div>
        </div>

        <div className="auth-hero-content">
          <span className="auth-hero-eyebrow">ENTERPRISE FINANCIAL SUITE</span>
          <h1>{b.hero_headline}</h1>
          <p>{b.hero_description}</p>

          <div className="auth-hero-pillars">
            <div className="auth-hero-pillar">
              <CheckCircle2 size={17} className="auth-pillar-icon" />
              <span>Double-entry balances &amp; IFRS management reports</span>
            </div>
            <div className="auth-hero-pillar">
              <CheckCircle2 size={17} className="auth-pillar-icon" />
              <span>Procurement, inventory, payroll &amp; tax compliance</span>
            </div>
            <div className="auth-hero-pillar">
              <CheckCircle2 size={17} className="auth-pillar-icon" />
              <span>Maker-checker approvals &amp; immutable audit trail</span>
            </div>
          </div>
        </div>

        <footer className="auth-hero-footer">
          <span>{b.footer_note || `© 2026 ${b.brand_name}`}</span>
          <span>Audit-ready accounting</span>
        </footer>
      </section>

      <main className="auth-form-wrapper">
        <div className="auth-split-mobile-logo">
          {!logoFailed ? (
            <img
              src={b.logo_url}
              alt={b.brand_name}
              className="auth-brand-logo"
              onError={() => setLogoFailed(true)}
            />
          ) : (
            <span className="auth-brand-fallback">{b.brand_name}</span>
          )}
        </div>
        <div className="auth-form-card auth-elevated-card">{children}</div>
      </main>
    </div>
  );
}
