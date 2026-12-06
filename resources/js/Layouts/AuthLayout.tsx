import React, { useState } from "react";
import {
  BarChart3,
  FileScan,
  ShieldCheck,
  Sparkles,
} from "lucide-react";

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
  login_layout: "split",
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

          {b.footer_note && (
            <footer className="auth-centered-footer">
              <div className="auth-copyright">{b.footer_note}</div>
            </footer>
          )}
        </div>
      </div>
    );
  }

  return (
    <div className={`auth-layout auth-split-refined theme-${b.login_theme}`}>
      <section className="auth-hero" aria-label="Brand Overview">
        <div className="auth-hero-orb auth-hero-orb-1" aria-hidden="true" />
        <div className="auth-hero-orb auth-hero-orb-2" aria-hidden="true" />

        <div className="auth-hero-top">
          <div className="auth-logo-frame on-dark auth-split-logo-pill">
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
          <span className="auth-hero-status-chip">
            <Sparkles size={13} aria-hidden="true" />
            <span>Enterprise ERP Suite</span>
          </span>
        </div>

        <div className="auth-hero-content">
          <span className="auth-hero-eyebrow">
            BUILT FOR PRECISION &amp; CONTROL
          </span>
          <h1>{b.hero_headline}</h1>
          <p>{b.hero_description}</p>

          <div className="auth-hero-bento">
            <div className="auth-bento-card">
              <div className="auth-bento-icon">
                <BarChart3 size={18} aria-hidden="true" />
              </div>
              <div>
                <strong>Double-Entry Accounting</strong>
                <span>Balanced journals, IFRS statements &amp; live aging</span>
              </div>
            </div>

            <div className="auth-bento-card">
              <div className="auth-bento-icon">
                <FileScan size={18} aria-hidden="true" />
              </div>
              <div>
                <strong>Smart Document &amp; Receipt OCR</strong>
                <span>Instant local PDF &amp; receipt scanning for review</span>
              </div>
            </div>

            <div className="auth-bento-card">
              <div className="auth-bento-icon">
                <ShieldCheck size={18} aria-hidden="true" />
              </div>
              <div>
                <strong>Governance &amp; Audit Trail</strong>
                <span>Maker-checker approvals, period locks &amp; RBAC</span>
              </div>
            </div>
          </div>
        </div>

        <footer className="auth-hero-footer">
          <span>{b.footer_note || `© 2026 ${b.brand_name}`}</span>
        </footer>
      </section>

      <main className="auth-form-wrapper">
        <div className="auth-split-mobile-logo">
          <div className="auth-logo-frame on-light">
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

        <div className="auth-form-card auth-elevated-card auth-split-card">
          <div className="auth-card-accent-bar" aria-hidden="true" />
          {children}
        </div>
      </main>
    </div>
  );
}
