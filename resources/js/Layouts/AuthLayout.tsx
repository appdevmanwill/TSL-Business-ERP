import React, { useState } from "react";
import {
  BarChart3,
  FileScan,
  ShieldCheck,
  Sparkles,
} from "lucide-react";

export interface PortalHeroCard {
  title: string;
  subtitle: string;
}

export interface PortalBrandingProps {
  brand_name: string;
  login_layout: "centered" | "split";
  login_theme: "slate" | "navy" | "ocean";
  login_heading: string;
  login_subtitle: string;
  hero_badge: string;
  hero_eyebrow: string;
  hero_headline: string;
  hero_description: string;
  show_hero_cards: boolean;
  hero_cards: PortalHeroCard[];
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
  hero_badge: "Enterprise ERP Suite",
  hero_eyebrow: "BUILT FOR PRECISION & CONTROL",
  hero_headline: "Financial clarity for modern business.",
  hero_description:
    "Double-entry accounting, tax compliance, procurement, inventory, payroll, and audit-ready reporting in one secure workspace.",
  show_hero_cards: true,
  hero_cards: [
    {
      title: "Double-Entry Accounting",
      subtitle: "Balanced journals, IFRS statements & live aging",
    },
    {
      title: "Smart Document & Receipt OCR",
      subtitle: "Instant local PDF & receipt scanning for review",
    },
    {
      title: "Governance & Audit Trail",
      subtitle: "Maker-checker approvals, period locks & RBAC",
    },
  ],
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
    hero_cards:
      Array.isArray(branding?.hero_cards) && branding.hero_cards.length > 0
        ? branding.hero_cards
        : DEFAULT_PORTAL_BRANDING.hero_cards,
  };
  const [logoFailed, setLogoFailed] = useState(false);
  const isSplit = b.login_layout === "split";
  const isDarkCanvas = b.login_theme === "navy" || b.login_theme === "ocean";

  const visibleCards = b.show_hero_cards
    ? b.hero_cards.filter(
        (c) => (c.title || "").trim() !== "" || (c.subtitle || "").trim() !== "",
      )
    : [];

  const cardIcon = (idx: number) => {
    if (idx === 0) return <BarChart3 size={18} aria-hidden="true" />;
    if (idx === 1) return <FileScan size={18} aria-hidden="true" />;
    return <ShieldCheck size={18} aria-hidden="true" />;
  };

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
          {b.hero_badge.trim() !== "" && (
            <span className="auth-hero-status-chip">
              <Sparkles size={13} aria-hidden="true" />
              <span>{b.hero_badge}</span>
            </span>
          )}
        </div>

        <div className="auth-hero-content">
          {b.hero_eyebrow.trim() !== "" && (
            <span className="auth-hero-eyebrow">{b.hero_eyebrow}</span>
          )}
          <h1>{b.hero_headline}</h1>
          <p>{b.hero_description}</p>

          {visibleCards.length > 0 && (
            <div className="auth-hero-bento">
              {visibleCards.map((card, idx) => (
                <div key={idx} className="auth-bento-card">
                  <div className="auth-bento-icon">{cardIcon(idx)}</div>
                  <div>
                    {card.title && <strong>{card.title}</strong>}
                    {card.subtitle && <span>{card.subtitle}</span>}
                  </div>
                </div>
              ))}
            </div>
          )}
        </div>

        {b.footer_note && (
          <footer className="auth-hero-footer">
            <span>{b.footer_note}</span>
          </footer>
        )}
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
