import React, { useRef, useState, useEffect } from "react";
import { Head, useForm, router, usePage, Link } from "@inertiajs/react";
import { SharedProps } from "@/types";
import {
  DEFAULT_PORTAL_BRANDING,
  PortalBrandingProps,
} from "@/Layouts/AuthLayout";
import "../../../css/business-workflows.css";
import AppLayout from "@/Layouts/AppLayout";
import {
  Card,
  Title,
  StatusBadge,
  ErrorSummary,
  FieldError,
} from "@/Components/UI";
import {
  getInstallPrompt,
  clearInstallPrompt,
  workerCacheName,
  cleanSupersededPublicCaches,
  InstallPrompt,
} from "@/pwa";
import {
  Building2,
  Palette,
  Globe2,
  Smartphone,
  Mail,
  Bot,
  Users,
  ShieldCheck,
  Database,
  Lock,
  RefreshCw,
  Download,
  Trash2,
  ExternalLink,
  CheckCircle2,
  AlertTriangle,
  Info,
  Sparkles,
  Check,
} from "lucide-react";

interface Props {
  pwaBuild?: string | null;
  mailStatus: {
    configured: boolean;
    transport: string;
    deliveryVerified: boolean;
    testAvailable: boolean;
  };
  aiPolicy: {
    server_mode: string;
    effective_mode: string;
    provider_configured: boolean;
    paid_fallback_enabled: boolean;
    activity_count: number;
    providers?: Record<
      string,
      { label: string; models: Record<string, string> }
    >;
  };
  settings: {
    default_theme?: "light" | "dark" | "system";
    pwa_name?: string;
    menu_configuration?: {
      href: string;
      label?: string;
      visible?: boolean;
      order?: number;
    }[];
    locale?: string;
    timezone?: string;
    smtp_host?: string;
    smtp_port?: number;
    smtp_username?: string;
    smtp_password_configured?: boolean;
    from_email?: string;
    from_name?: string;
    ai_mode?: "off" | "chat" | "assist";
    ai_chat_enabled?: boolean;
    ai_provider?: string;
    ai_model?: string;
    ai_api_key_configured?: boolean;
  };
  global?: {
    registration_enabled?: boolean;
  };
  companyRecord?: {
    id: number;
    name: string;
    slug: string;
    country_code: string;
    base_currency: string;
    timezone: string;
    logo_url?: string | null;
  };
  portalBranding?: Partial<PortalBrandingProps>;
  canManagePortalBranding?: boolean;
  canManagePlatformRegistration?: boolean;
  canManageIntegrationKeys?: boolean;
  aiAvailableModes?: ("off" | "chat" | "assist")[];
  twoFactorPolicy?: {
    enabled: boolean;
    required_for_non_admins: boolean;
    enrolled_users_count: number;
    total_users_count: number;
  };
  ocrSettings?: {
    browser_ocr_enabled: boolean;
    browser_ocr_page_limit: number;
  };
}

type SettingsTab =
  | "branding"
  | "appearance"
  | "region"
  | "pwa"
  | "mail"
  | "ai"
  | "team"
  | "security"
  | "integrations"
  | "registration";

export default function Settings({
  pwaBuild,
  mailStatus,
  aiPolicy,
  settings,
  global: globalSettings,
  companyRecord,
  portalBranding,
  canManagePortalBranding = false,
  canManagePlatformRegistration = false,
  canManageIntegrationKeys = false,
  aiAvailableModes = ["off"],
  twoFactorPolicy = {
    enabled: false,
    required_for_non_admins: false,
    enrolled_users_count: 0,
    total_users_count: 0,
  },
  ocrSettings = {
    browser_ocr_enabled: true,
    browser_ocr_page_limit: 12,
  },
}: Props) {
  const { auth } = usePage<SharedProps>().props;
  const canManageAI = auth.permissions.includes("ai.manage");
  const canManageRegistration =
    canManagePlatformRegistration && auth.permissions.includes("auth.manage");
  const canUsePortability = auth.permissions.some((permission) =>
    [
      "portability.export_own",
      "portability.export_user",
      "portability.export_company",
      "portability.inspect",
      "portability.view_report",
    ].includes(permission),
  );

  const [activeTab, setActiveTab] = useState<SettingsTab>("branding");
  const logoInput = useRef<HTMLInputElement>(null);
  const logoForm = useForm<{ logo: File | null }>({ logo: null });
  const portalLogoInput = useRef<HTMLInputElement>(null);
  const portalLogoForm = useForm<{ logo: File | null }>({ logo: null });
  const resolvedPortal: PortalBrandingProps = {
    ...DEFAULT_PORTAL_BRANDING,
    ...(portalBranding || {}),
    hero_cards:
      Array.isArray(portalBranding?.hero_cards) &&
      portalBranding.hero_cards.length > 0
        ? [0, 1, 2].map((i) => ({
            title: portalBranding.hero_cards?.[i]?.title ?? "",
            subtitle: portalBranding.hero_cards?.[i]?.subtitle ?? "",
          }))
        : DEFAULT_PORTAL_BRANDING.hero_cards,
  };
  const portalForm = useForm({
    brand_name: resolvedPortal.brand_name,
    login_layout: resolvedPortal.login_layout,
    login_theme: resolvedPortal.login_theme,
    login_heading: resolvedPortal.login_heading,
    login_subtitle: resolvedPortal.login_subtitle,
    hero_badge: resolvedPortal.hero_badge,
    hero_eyebrow: resolvedPortal.hero_eyebrow,
    hero_headline: resolvedPortal.hero_headline,
    hero_description: resolvedPortal.hero_description,
    show_hero_cards: resolvedPortal.show_hero_cards,
    hero_cards: resolvedPortal.hero_cards,
    footer_note: resolvedPortal.footer_note,
    show_forgot_password: resolvedPortal.show_forgot_password,
  });

  // PWA Diagnostic State
  const [isStandalone, setIsStandalone] = useState(false);
  const [isSecure, setIsSecure] = useState(false);
  const [swActive, setSwActive] = useState<boolean | null>(null);
  const [swVersion, setSwVersion] = useState<string | null>(null);
  const [manifestStatus, setManifestStatus] = useState("Checking manifest…");
  const [waitingUpdate, setWaitingUpdate] = useState(false);
  const [cacheCleanMessage, setCacheCleanMessage] = useState<string | null>(
    null,
  );
  const [updateStatus, setUpdateStatus] = useState<string | null>(null);
  const [installPromptEvent, setInstallPromptEvent] =
    useState<InstallPrompt | null>(getInstallPrompt);
  const [installOutcome, setInstallOutcome] = useState<string | null>(null);

  useEffect(() => {
    if (typeof window !== "undefined") {
      const standaloneMatch =
        window.matchMedia("(display-mode: standalone)").matches ||
        (window.navigator as any).standalone === true;
      setIsStandalone(standaloneMatch);
      setIsSecure(window.isSecureContext);

      let disposed = false;
      let registration: ServiceWorkerRegistration | undefined;
      let installing: ServiceWorker | null = null;
      const refreshWorker = async () => {
        const reg = await navigator.serviceWorker.getRegistration();
        const name = await workerCacheName(reg);
        if (!disposed) {
          setSwActive(Boolean(reg?.active));
          setSwVersion(name);
          setWaitingUpdate(Boolean(reg?.waiting));
        }
      };
      const onWorkerState = () => {
        void refreshWorker().catch(() => {});
      };
      const onUpdateFound = () => {
        installing?.removeEventListener("statechange", onWorkerState);
        installing = registration?.installing || null;
        installing?.addEventListener("statechange", onWorkerState);
        onWorkerState();
      };
      if ("serviceWorker" in navigator) {
        navigator.serviceWorker
          .getRegistration()
          .then((reg) => {
            if (disposed) return;
            registration = reg;
            reg?.addEventListener("updatefound", onUpdateFound);
            onUpdateFound();
          })
          .catch(() => setSwActive(false));
        navigator.serviceWorker.addEventListener(
          "controllerchange",
          onWorkerState,
        );
      } else setSwActive(false);

      const handlePrompt = () => {
        setInstallPromptEvent(getInstallPrompt());
        setIsStandalone(
          window.matchMedia("(display-mode: standalone)").matches,
        );
      };
      fetch("/pwa/manifest.json", {
        credentials: "same-origin",
        cache: "no-store",
      })
        .then(async (response) => {
          if (!response.ok) throw new Error("Manifest unavailable");
          const manifest = await response.json();
          const icons = manifest.icons || [];
          const valid = [192, 512].every((size) =>
            ["any", "maskable"].every((purpose) =>
              icons.some(
                (icon: {
                  src: string;
                  sizes: string;
                  type: string;
                  purpose: string;
                }) =>
                  icon.sizes === `${size}x${size}` &&
                  icon.type === "image/png" &&
                  icon.purpose === purpose &&
                  new URL(icon.src, location.origin).origin === location.origin,
              ),
            ),
          );
          setManifestStatus(
            valid && manifest.name
              ? `Available: ${manifest.name} · 192/512 PNG and maskable icons`
              : "Manifest needs review",
          );
        })
        .catch(() =>
          setManifestStatus("Manifest unavailable; reconnect and reload"),
        );
      window.addEventListener("tsl:install-readiness", handlePrompt);
      return () => {
        disposed = true;
        window.removeEventListener("tsl:install-readiness", handlePrompt);
        registration?.removeEventListener("updatefound", onUpdateFound);
        installing?.removeEventListener("statechange", onWorkerState);
        navigator.serviceWorker?.removeEventListener(
          "controllerchange",
          onWorkerState,
        );
      };
    }
  }, [settings.pwa_name]);

  // Forms
  const generalForm = useForm({
    group: "general",
    settings: {
      default_theme: settings.default_theme || "system",
    },
  });

  const locForm = useForm({
    group: "localization",
    settings: {
      locale: settings.locale || "en-NG",
      timezone: settings.timezone || companyRecord?.timezone || "Africa/Lagos",
    },
  });

  const mailForm = useForm({
    group: "mail",
    settings: {
      smtp_host: settings.smtp_host || "",
      smtp_port: settings.smtp_port || 587,
      smtp_username: settings.smtp_username || "",
      smtp_password: "", // Blank preserves existing server secret
      from_email: settings.from_email || "",
      from_name: settings.from_name || companyRecord?.name || "TSL Business",
    },
  });

  const pwaForm = useForm({
    group: "pwa",
    settings: {
      pwa_name: settings.pwa_name || "TSL Business",
    },
  });

  const aiForm = useForm({
    ai_mode: settings.ai_mode || "off",
    ai_chat_enabled: settings.ai_chat_enabled !== false,
    ai_provider: settings.ai_provider || "custom_proxy",
    ai_model: settings.ai_model || "",
    ai_api_key: "",
    clear_ai_api_key: false,
  });

  const regForm = useForm({
    registration_enabled: globalSettings?.registration_enabled !== false,
  });

  const twoFactorForm = useForm({
    enabled: twoFactorPolicy.enabled === true,
    required_for_non_admins: twoFactorPolicy.required_for_non_admins === true,
  });

  const submitTwoFactorPolicy = (e: React.FormEvent) => {
    e.preventDefault();
    twoFactorForm.put("/admin/settings/two-factor", { preserveScroll: true });
  };

  const ocrForm = useForm({
    browser_ocr_enabled: ocrSettings.browser_ocr_enabled !== false,
    browser_ocr_page_limit: ocrSettings.browser_ocr_page_limit || 12,
  });

  const submitOcrSettings = (e: React.FormEvent) => {
    e.preventDefault();
    ocrForm.put("/admin/settings/ocr", { preserveScroll: true });
  };

  // Actions
  const submitGeneral = (e: React.FormEvent) => {
    e.preventDefault();
    generalForm.put("/admin/settings");
  };

  const submitLocalization = (e: React.FormEvent) => {
    e.preventDefault();
    locForm.put("/admin/settings");
  };

  const submitMail = (e: React.FormEvent) => {
    e.preventDefault();
    mailForm.put("/admin/settings");
  };

  const submitPwa = (e: React.FormEvent) => {
    e.preventDefault();
    pwaForm.put("/admin/settings");
  };

  const submitAI = (e: React.FormEvent) => {
    e.preventDefault();
    aiForm.put("/admin/settings/ai", {
      preserveScroll: true,
      onSuccess: () => {
        aiForm.setData((prev) => ({
          ...prev,
          ai_api_key: "",
          clear_ai_api_key: false,
        }));
      },
    });
  };

  const submitRegistration = (e: React.FormEvent) => {
    e.preventDefault();
    regForm.put("/admin/settings/registration");
  };

  const handleLogoUpload = (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;
    logoForm.setData("logo", file);
  };

  const submitLogo = (e: React.FormEvent) => {
    e.preventDefault();
    logoForm.post("/admin/settings/company-logo", {
      forceFormData: true,
      onSuccess: () => {
        if (logoInput.current) logoInput.current.value = "";
        logoForm.reset();
      },
    });
  };

  const removeLogo = () => {
    if (
      !confirm("Remove the company logo? The default brand emblem will be displayed.")
    )
      return;
    router.delete("/admin/settings/company-logo");
  };

  const handlePortalLogoUpload = (e: React.ChangeEvent<HTMLInputElement>) => {
    const file = e.target.files?.[0];
    if (!file) return;
    portalLogoForm.setData("logo", file);
  };

  const submitPortalLogo = (e: React.FormEvent) => {
    e.preventDefault();
    portalLogoForm.post("/admin/settings/portal-logo", {
      forceFormData: true,
      onSuccess: () => {
        if (portalLogoInput.current) portalLogoInput.current.value = "";
        portalLogoForm.reset();
      },
    });
  };

  const resetPortalLogo = () => {
    if (
      !confirm("Reset the site & login logo back to the default Technovative Solutions logo?")
    )
      return;
    router.delete("/admin/settings/portal-logo");
  };

  const submitPortalBranding = (e: React.FormEvent) => {
    e.preventDefault();
    portalForm.put("/admin/settings/portal-branding");
  };

  const handleInstallClick = async () => {
    if (!installPromptEvent) return;
    try {
      await installPromptEvent.prompt();
      const choiceResult = await installPromptEvent.userChoice;
      setInstallOutcome(
        choiceResult.outcome === "accepted"
          ? "Install request accepted. Your browser will confirm when installation finishes."
          : "Installation prompt dismissed.",
      );
    } catch {
      setInstallOutcome(
        "The browser could not open this install prompt. Check its app installation menu.",
      );
    } finally {
      clearInstallPrompt();
      setInstallPromptEvent(null);
    }
  };

  const handleCheckForUpdates = async () => {
    if (!("serviceWorker" in navigator)) {
      setUpdateStatus("Service workers are not supported in this browser.");
      return;
    }
    setUpdateStatus("Checking the service worker for updates...");
    try {
      const reg = await navigator.serviceWorker.getRegistration();
      if (reg) {
        await reg.update();
        setWaitingUpdate(Boolean(reg.waiting));
        if (reg.waiting) {
          setUpdateStatus(
            'A new build is ready. Click "Reload App" to activate it.',
          );
        } else {
          setUpdateStatus(
            "Update check completed. No waiting update detected; an update may still be downloading.",
          );
        }
      } else {
        setUpdateStatus("No active service worker registered.");
      }
    } catch (err: any) {
      setUpdateStatus(`Update check failed: ${err.message || "Network error"}`);
    }
  };

  const handleCleanPublicCache = async () => {
    if (!("caches" in window)) {
      setCacheCleanMessage("Cache storage is not available.");
      return;
    }
    try {
      const reg = await navigator.serviceWorker.getRegistration();
      const current = await workerCacheName(reg);
      if (!current) {
        setCacheCleanMessage(
          "Active worker version unavailable. No caches changed.",
        );
        return;
      }
      const cleared = await cleanSupersededPublicCaches(current);
      setCacheCleanMessage(
        `Removed ${cleared} superseded public cache(s). Current public cache and other browser storage retained.`,
      );
    } catch (err: any) {
      setCacheCleanMessage(`Cache cleanup error: ${err.message}`);
    }
  };

  const timezones = [
    {
      value: "Africa/Lagos",
      label: "West Africa Time (Lagos, GMT+1) — Default",
    },
    { value: "Africa/Accra", label: "Greenwich Mean Time (Accra, GMT)" },
    {
      value: "Africa/Johannesburg",
      label: "South Africa Standard Time (Johannesburg, GMT+2)",
    },
    { value: "Africa/Nairobi", label: "East Africa Time (Nairobi, GMT+3)" },
    {
      value: "Europe/London",
      label: "Western European Time (London, GMT/BST)",
    },
    { value: "UTC", label: "Coordinated Universal Time (UTC)" },
    { value: "America/New_York", label: "Eastern Time (New York, EST/EDT)" },
  ];
  if (
    !timezones.some((zone) => zone.value === locForm.data.settings.timezone)
  ) {
    timezones.push({
      value: locForm.data.settings.timezone,
      label: locForm.data.settings.timezone,
    });
  }

  const locales = [
    { value: "en-NG", label: "English (Nigeria)" },
    { value: "en-GB", label: "English (United Kingdom)" },
    { value: "en-US", label: "English (United States)" },
  ];

  return (
    <AppLayout>
      <Head title="Company Settings & System Preferences — TSL Business" />

      <Title
        title="Company Settings & System Preferences"
        sub="Manage your company identity, localized business defaults, installable app settings, and data governance."
        actions={
          <Link href="/admin/settings/documents" className="btn btn-primary">
            <Building2 size={16} />
            Document control centre
          </Link>
        }
      />

      <Card
        title="Documents, currencies & company defaults"
        subtitle="Manage company and tax details, document branding, reusable templates, payment terms, bank selections, signatories and manual exchange rates."
      >
        <Link href="/admin/settings/documents" className="btn btn-secondary">
          Open document control centre
        </Link>
      </Card>
      <Card
        title="Business controls"
        subtitle="One place to reach the existing finance, policy, access and intake controls."
      >
        <div className="workflow-actions">
          {auth.permissions.includes("accounting.view") && (
            <Link className="btn btn-secondary" href="/admin/settings/finance">
              Classification defaults & TaxCodes
            </Link>
          )}
          {auth.permissions.includes("assets.view") && (
            <Link className="btn btn-secondary" href="/assets">
              Asset classes & policy history
            </Link>
          )}
          {auth.permissions.includes("tax.view") && (
            <Link className="btn btn-secondary" href="/tax">
              Statutory policy & calculation history
            </Link>
          )}
          {auth.permissions.includes("roles.manage") &&
            auth.permissions.includes("users.manage") && (
              <Link className="btn btn-secondary" href="/admin/roles">
                Delegated roles & member access
              </Link>
            )}
          {auth.permissions.includes("intake.view") && (
            <Link className="btn btn-secondary" href="/intake">
              Receipt / bill intake controls
            </Link>
          )}
          {auth.permissions.includes("projects.view") && (
            <Link className="btn btn-secondary" href="/projects">
              Project lifecycle & defaults
            </Link>
          )}
          {canManageIntegrationKeys && (
            <Link className="btn btn-secondary" href="/admin/settings/integrations">
              Integration access
            </Link>
          )}
        </div>
      </Card>
      {canUsePortability && (
        <Card
          title="Backup & Data Portability"
          subtitle="Download authorised business data, inspect a backup, then explicitly review and confirm supported restore work. Uploading alone does not change your accounts."
        >
          <Link
            href="/admin/settings/portability"
            className="btn btn-secondary"
          >
            <Download size={16} />
            Open backup & data portability
          </Link>
        </Card>
      )}

      {/* Navigation Tabs */}
      <div
        className="tabs-header"
        style={{ flexWrap: "wrap", marginBottom: 20 }}
      >
        <button
          type="button"
          className={`tab-btn ${activeTab === "branding" ? "active" : ""}`}
          onClick={() => setActiveTab("branding")}
        >
          <Building2 size={15} /> Company Profile & Branding
        </button>
        <button
          type="button"
          className={`tab-btn ${activeTab === "appearance" ? "active" : ""}`}
          onClick={() => setActiveTab("appearance")}
        >
          <Palette size={15} /> Appearance & Accessibility
        </button>
        <button
          type="button"
          className={`tab-btn ${activeTab === "region" ? "active" : ""}`}
          onClick={() => setActiveTab("region")}
        >
          <Globe2 size={15} /> Region & Localization
        </button>
        <button
          type="button"
          className={`tab-btn ${activeTab === "pwa" ? "active" : ""}`}
          onClick={() => setActiveTab("pwa")}
        >
          <Smartphone size={15} /> Installable App / PWA
        </button>
        <button
          type="button"
          className={`tab-btn ${activeTab === "mail" ? "active" : ""}`}
          onClick={() => setActiveTab("mail")}
        >
          <Mail size={15} /> Email Delivery (SMTP)
        </button>
        <button
          type="button"
          className={`tab-btn ${activeTab === "ai" ? "active" : ""}`}
          onClick={() => setActiveTab("ai")}
        >
          <Bot size={15} /> AI & Data Governance
        </button>
        <button
          type="button"
          className={`tab-btn ${activeTab === "team" ? "active" : ""}`}
          onClick={() => setActiveTab("team")}
        >
          <Users size={15} /> Team & User Roles
        </button>
        <button
          type="button"
          className={`tab-btn ${activeTab === "security" ? "active" : ""}`}
          onClick={() => setActiveTab("security")}
        >
          <ShieldCheck size={15} /> Account & Security
        </button>
        <button
          type="button"
          className={`tab-btn ${activeTab === "integrations" ? "active" : ""}`}
          onClick={() => setActiveTab("integrations")}
        >
          <Database size={15} /> Data Safety & Audit
        </button>
        {canManageRegistration && (
          <button
            type="button"
            className={`tab-btn ${activeTab === "registration" ? "active" : ""}`}
            onClick={() => setActiveTab("registration")}
          >
            <Lock size={15} /> Platform Registration
          </button>
        )}
      </div>

      {/* TAB 1: Company Profile & Branding */}
      {activeTab === "branding" && (
        <div style={{ display: "flex", flexDirection: "column", gap: 20 }}>
          <Card
            title="Company Logo & Visual Identity"
            subtitle="Upload a private company logo for the sidebar and this settings page."
          >
            <form
              onSubmit={submitLogo}
              style={{ display: "flex", flexDirection: "column", gap: 16 }}
            >
              <div
                style={{
                  display: "flex",
                  alignItems: "center",
                  gap: 20,
                  flexWrap: "wrap",
                }}
              >
                <div
                  style={{
                    width: 80,
                    height: 80,
                    borderRadius: "var(--tsl-radius-card)",
                    border: "2px dashed var(--tsl-border-strong)",
                    display: "flex",
                    alignItems: "center",
                    justifyContent: "center",
                    background: "var(--tsl-surface-soft)",
                    overflow: "hidden",
                  }}
                >
                  {companyRecord?.logo_url ? (
                    <img
                      src={companyRecord.logo_url}
                      alt={companyRecord.name}
                      style={{
                        width: "100%",
                        height: "100%",
                        objectFit: "contain",
                      }}
                    />
                  ) : (
                    <img
                      src={resolvedPortal.emblem_url}
                      alt={resolvedPortal.brand_name}
                      style={{
                        width: "78%",
                        height: "78%",
                        objectFit: "contain",
                      }}
                    />
                  )}
                </div>
                <div style={{ flex: 1, minWidth: 240 }}>
                  <label
                    htmlFor="company_logo_input"
                    style={{
                      fontWeight: 600,
                      display: "block",
                      marginBottom: 4,
                    }}
                  >
                    Choose New Logo
                  </label>
                  <input
                    id="company_logo_input"
                    ref={logoInput}
                    type="file"
                    accept="image/png,image/jpeg,image/webp"
                    onChange={handleLogoUpload}
                    style={{ fontSize: 13 }}
                  />
                  <div className="field-hint" style={{ marginTop: 4 }}>
                    PNG, JPEG or WebP. Up to 2 MiB and 2048 × 2048 pixels.
                  </div>
                  <FieldError error={logoForm.errors.logo} />
                </div>
              </div>

              <div style={{ display: "flex", gap: 10, marginTop: 8 }}>
                <button
                  type="submit"
                  className="btn btn-primary"
                  disabled={!logoForm.data.logo || logoForm.processing}
                >
                  {logoForm.processing ? "Uploading..." : "Save Company Logo"}
                </button>
                {companyRecord?.logo_url && (
                  <button
                    type="button"
                    className="btn btn-outline"
                    onClick={removeLogo}
                    style={{ color: "var(--tsl-danger)" }}
                  >
                    <Trash2 size={14} /> Remove Logo
                  </button>
                )}
              </div>
            </form>
          </Card>

          {canManagePortalBranding && (
            <>
              <Card
                title="Site & Login Logo"
                subtitle="Manage the main brand logo displayed on the Sign In, Registration, and Password Reset pages."
              >
                <form
                  onSubmit={submitPortalLogo}
                  style={{ display: "flex", flexDirection: "column", gap: 16 }}
                >
                  <div
                    style={{
                      display: "flex",
                      alignItems: "center",
                      gap: 20,
                      flexWrap: "wrap",
                    }}
                  >
                    <div
                      style={{
                        minWidth: 200,
                        maxWidth: 280,
                        height: 84,
                        padding: "10px 16px",
                        borderRadius: "var(--tsl-radius-card)",
                        border: "1px solid var(--tsl-border-strong)",
                        display: "flex",
                        alignItems: "center",
                        justifyContent: "center",
                        background: "#ffffff",
                        overflow: "hidden",
                      }}
                    >
                      <img
                        src={resolvedPortal.logo_url}
                        alt={resolvedPortal.brand_name}
                        style={{
                          maxWidth: "100%",
                          maxHeight: "100%",
                          objectFit: "contain",
                        }}
                      />
                    </div>
                    <div style={{ flex: 1, minWidth: 240 }}>
                      <label
                        htmlFor="portal_logo_input"
                        style={{
                          fontWeight: 600,
                          display: "block",
                          marginBottom: 4,
                        }}
                      >
                        Upload Site / Login Logo
                      </label>
                      <input
                        id="portal_logo_input"
                        ref={portalLogoInput}
                        type="file"
                        accept="image/png,image/jpeg,image/webp"
                        onChange={handlePortalLogoUpload}
                        style={{ fontSize: 13 }}
                      />
                      <div className="field-hint" style={{ marginTop: 4 }}>
                        Transparent PNG recommended. Up to 2 MiB and 2048 × 2048 pixels.
                      </div>
                      <FieldError error={portalLogoForm.errors.logo} />
                    </div>
                  </div>

                  <div style={{ display: "flex", gap: 10, flexWrap: "wrap" }}>
                    <button
                      type="submit"
                      className="btn btn-primary"
                      disabled={!portalLogoForm.data.logo || portalLogoForm.processing}
                    >
                      {portalLogoForm.processing ? "Uploading..." : "Save Site Logo"}
                    </button>
                    {resolvedPortal.has_custom_logo && (
                      <button
                        type="button"
                        className="btn btn-outline"
                        onClick={resetPortalLogo}
                        style={{ color: "var(--tsl-danger)" }}
                      >
                        <Trash2 size={14} /> Reset to Default Logo
                      </button>
                    )}
                  </div>
                </form>
              </Card>

              <Card
                title="Login Screen Management"
                subtitle="Customize the Sign In screen layout, backdrop theme, headline, subtitle, and recovery options."
              >
                <form
                  onSubmit={submitPortalBranding}
                  style={{ display: "flex", flexDirection: "column", gap: 16 }}
                >
                  <div className="grid grid-cols-2" style={{ gap: 16 }}>
                    <div className="form-group">
                      <label htmlFor="portal_login_layout">Login Screen Layout</label>
                      <select
                        id="portal_login_layout"
                        value={portalForm.data.login_layout}
                        onChange={(e) =>
                          portalForm.setData(
                            "login_layout",
                            e.target.value as "centered" | "split",
                          )
                        }
                      >
                        <option value="split">Executive Split Screen (Default)</option>
                        <option value="centered">Centered Card</option>
                      </select>
                      <FieldError error={portalForm.errors.login_layout} />
                    </div>

                    <div className="form-group">
                      <label htmlFor="portal_login_theme">Backdrop Theme</label>
                      <select
                        id="portal_login_theme"
                        value={portalForm.data.login_theme}
                        onChange={(e) =>
                          portalForm.setData(
                            "login_theme",
                            e.target.value as "slate" | "navy" | "ocean",
                          )
                        }
                      >
                        <option value="slate">Clean Slate (Light)</option>
                        <option value="navy">Midnight Navy (Dark)</option>
                        <option value="ocean">Subtle Ocean Gradient</option>
                      </select>
                      <FieldError error={portalForm.errors.login_theme} />
                    </div>

                    <div className="form-group">
                      <label htmlFor="portal_brand_name">Portal Brand Name</label>
                      <input
                        id="portal_brand_name"
                        type="text"
                        value={portalForm.data.brand_name}
                        onChange={(e) =>
                          portalForm.setData("brand_name", e.target.value)
                        }
                        required
                      />
                      <FieldError error={portalForm.errors.brand_name} />
                    </div>

                    <div className="form-group">
                      <label htmlFor="portal_login_heading">Sign-In Card Heading</label>
                      <input
                        id="portal_login_heading"
                        type="text"
                        value={portalForm.data.login_heading}
                        onChange={(e) =>
                          portalForm.setData("login_heading", e.target.value)
                        }
                        required
                      />
                      <FieldError error={portalForm.errors.login_heading} />
                    </div>
                  </div>

                  <div className="form-group">
                    <label htmlFor="portal_login_subtitle">Sign-In Subtitle</label>
                    <input
                      id="portal_login_subtitle"
                      type="text"
                      value={portalForm.data.login_subtitle}
                      onChange={(e) =>
                        portalForm.setData("login_subtitle", e.target.value)
                      }
                      required
                    />
                    <FieldError error={portalForm.errors.login_subtitle} />
                  </div>

                  {portalForm.data.login_layout === "split" && (
                    <div style={{ display: "flex", flexDirection: "column", gap: 14 }}>
                      <div className="grid grid-cols-2" style={{ gap: 16 }}>
                        <div className="form-group">
                          <label htmlFor="portal_hero_badge">Top-Right Showcase Chip (leave blank to hide)</label>
                          <input
                            id="portal_hero_badge"
                            type="text"
                            maxLength={60}
                            value={portalForm.data.hero_badge}
                            onChange={(e) =>
                              portalForm.setData("hero_badge", e.target.value)
                            }
                          />
                          <FieldError error={portalForm.errors.hero_badge} />
                        </div>
                        <div className="form-group">
                          <label htmlFor="portal_hero_eyebrow">Eyebrow Label (leave blank to hide)</label>
                          <input
                            id="portal_hero_eyebrow"
                            type="text"
                            maxLength={80}
                            value={portalForm.data.hero_eyebrow}
                            onChange={(e) =>
                              portalForm.setData("hero_eyebrow", e.target.value)
                            }
                          />
                          <FieldError error={portalForm.errors.hero_eyebrow} />
                        </div>
                        <div className="form-group">
                          <label htmlFor="portal_hero_headline">Split-Panel Headline</label>
                          <input
                            id="portal_hero_headline"
                            type="text"
                            value={portalForm.data.hero_headline}
                            onChange={(e) =>
                              portalForm.setData("hero_headline", e.target.value)
                            }
                            required
                          />
                          <FieldError error={portalForm.errors.hero_headline} />
                        </div>
                        <div className="form-group">
                          <label htmlFor="portal_hero_description">Split-Panel Description</label>
                          <input
                            id="portal_hero_description"
                            type="text"
                            value={portalForm.data.hero_description}
                            onChange={(e) =>
                              portalForm.setData("hero_description", e.target.value)
                            }
                            required
                          />
                          <FieldError error={portalForm.errors.hero_description} />
                        </div>
                      </div>

                      <label
                        style={{
                          display: "inline-flex",
                          alignItems: "center",
                          gap: 8,
                          cursor: "pointer",
                          fontSize: 13,
                          fontWeight: 600,
                        }}
                      >
                        <input
                          type="checkbox"
                          checked={portalForm.data.show_hero_cards}
                          onChange={(e) =>
                            portalForm.setData("show_hero_cards", e.target.checked)
                          }
                          style={{ width: "auto", minHeight: "auto" }}
                        />
                        Show highlight cards on the left split panel
                      </label>

                      {portalForm.data.show_hero_cards && (
                        <div
                          style={{
                            display: "flex",
                            flexDirection: "column",
                            gap: 10,
                            padding: 14,
                            borderRadius: 10,
                            background: "var(--tsl-surface-soft)",
                            border: "1px solid var(--tsl-border)",
                          }}
                        >
                          <div style={{ fontSize: 12.5, fontWeight: 600, color: "var(--tsl-text-muted)" }}>
                            Split-Panel Highlight Cards (edit any card or clear both fields to hide it)
                          </div>
                          {portalForm.data.hero_cards.map((card, idx) => (
                            <div key={idx} className="grid grid-cols-2" style={{ gap: 12 }}>
                              <div className="form-group" style={{ margin: 0 }}>
                                <label htmlFor={`hero_card_title_${idx}`}>Card {idx + 1} Title</label>
                                <input
                                  id={`hero_card_title_${idx}`}
                                  type="text"
                                  maxLength={80}
                                  value={card.title}
                                  onChange={(e) => {
                                    const next = portalForm.data.hero_cards.map((c, i) =>
                                      i === idx ? { ...c, title: e.target.value } : c,
                                    );
                                    portalForm.setData("hero_cards", next);
                                  }}
                                />
                              </div>
                              <div className="form-group" style={{ margin: 0 }}>
                                <label htmlFor={`hero_card_sub_${idx}`}>Card {idx + 1} Subtitle</label>
                                <input
                                  id={`hero_card_sub_${idx}`}
                                  type="text"
                                  maxLength={160}
                                  value={card.subtitle}
                                  onChange={(e) => {
                                    const next = portalForm.data.hero_cards.map((c, i) =>
                                      i === idx ? { ...c, subtitle: e.target.value } : c,
                                    );
                                    portalForm.setData("hero_cards", next);
                                  }}
                                />
                              </div>
                            </div>
                          ))}
                        </div>
                      )}
                    </div>
                  )}

                  <div className="grid grid-cols-2" style={{ gap: 16, alignItems: "center" }}>
                    <div className="form-group">
                      <label htmlFor="portal_footer_note">Footer / Copyright Note</label>
                      <input
                        id="portal_footer_note"
                        type="text"
                        value={portalForm.data.footer_note}
                        onChange={(e) =>
                          portalForm.setData("footer_note", e.target.value)
                        }
                      />
                      <FieldError error={portalForm.errors.footer_note} />
                    </div>
                    <label
                      style={{
                        display: "flex",
                        alignItems: "center",
                        gap: 8,
                        marginTop: 18,
                        cursor: "pointer",
                        fontSize: 13,
                        fontWeight: 500,
                      }}
                    >
                      <input
                        type="checkbox"
                        checked={portalForm.data.show_forgot_password}
                        onChange={(e) =>
                          portalForm.setData(
                            "show_forgot_password",
                            e.target.checked,
                          )
                        }
                        style={{ width: "auto", minHeight: "auto" }}
                      />
                      Show “Forgot password?” link on Sign In
                    </label>
                  </div>

                  <div style={{ display: "flex", gap: 10 }}>
                    <button
                      type="submit"
                      className="btn btn-primary"
                      disabled={portalForm.processing}
                    >
                      {portalForm.processing
                        ? "Saving..."
                        : "Save Login Screen Settings"}
                    </button>
                  </div>
                </form>
              </Card>
            </>
          )}

          <Card
            title="Company Details"
            subtitle="Read-only company details recorded when this workspace was created."
          >
            <div className="grid grid-cols-2" style={{ gap: 16 }}>
              <div className="form-group">
                <label>Company Name</label>
                <input
                  type="text"
                  value={companyRecord?.name || ""}
                  disabled
                  style={{ background: "var(--tsl-surface-soft)" }}
                />
              </div>
              <div className="form-group">
                <label>Company Identifier (Slug)</label>
                <input
                  type="text"
                  value={companyRecord?.slug || ""}
                  disabled
                  style={{ background: "var(--tsl-surface-soft)" }}
                />
              </div>
              <div className="form-group">
                <label>Country Code</label>
                <input
                  type="text"
                  value={companyRecord?.country_code || "NG"}
                  disabled
                  style={{ background: "var(--tsl-surface-soft)" }}
                />
              </div>
              <div className="form-group">
                <label>Functional Base Currency</label>
                <input
                  type="text"
                  value={companyRecord?.base_currency || "NGN"}
                  disabled
                  style={{ background: "var(--tsl-surface-soft)" }}
                />
              </div>
            </div>
            <div
              style={{
                marginTop: 16,
                padding: 12,
                background: "var(--tsl-info-soft)",
                color: "var(--tsl-info-dark)",
                borderRadius: "var(--tsl-radius-input)",
                fontSize: 13,
                display: "flex",
                alignItems: "center",
                gap: 10,
              }}
            >
              <Info size={18} style={{ flexShrink: 0 }} />
              <span>
                Company identifiers and base currency cannot be changed on this
                page. Existing ledger currency and exchange rates remain
                authoritative.
              </span>
            </div>
          </Card>
        </div>
      )}

      {/* TAB 2: Appearance & Accessibility */}
      {activeTab === "appearance" && (
        <div style={{ display: "flex", flexDirection: "column", gap: 20 }}>
          <Card
            title="Company Default Theme"
            subtitle="Used by staff who have not selected a personal theme. Personal preferences take priority."
          >
            <ErrorSummary errors={generalForm.errors} />
            <form
              onSubmit={submitGeneral}
              style={{ display: "flex", flexDirection: "column", gap: 16 }}
            >
              <div className="form-group" style={{ maxWidth: 400 }}>
                <label htmlFor="default_theme">Default Theme</label>
                <select
                  id="default_theme"
                  value={generalForm.data.settings.default_theme}
                  onChange={(e) =>
                    generalForm.setData("settings", {
                      ...generalForm.data.settings,
                      default_theme: e.target.value as
                        "light" | "dark" | "system",
                    })
                  }
                >
                  <option value="light">
                    Light Mode — High clarity for daylight operations
                  </option>
                  <option value="dark">
                    Dark Mode — Reduced eye strain for low light
                  </option>
                  <option value="system">
                    System Preference — Matches device settings
                  </option>
                </select>
                <div className="field-hint">
                  Individual staff members can customize their personal theme
                  under Profile & Preferences.
                </div>
              </div>

              <div>
                <button
                  type="submit"
                  className="btn btn-primary"
                  disabled={generalForm.processing}
                >
                  {generalForm.processing
                    ? "Saving..."
                    : "Save Appearance Settings"}
                </button>
              </div>
            </form>
          </Card>

          <Card
            title="Accessibility & Layout Controls"
            subtitle="Keyboard navigation and responsive layouts are supported. This is not an accessibility certification."
          >
            <div
              style={{
                display: "flex",
                flexDirection: "column",
                gap: 12,
                fontSize: 13,
              }}
            >
              <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
                <CheckCircle2
                  size={18}
                  style={{ color: "var(--tsl-success)" }}
                />
                <span>
                  <strong>Touch Target Size:</strong> Report explanation
                  controls provide at least 44 × 44px targets.
                </span>
              </div>
              <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
                <CheckCircle2
                  size={18}
                  style={{ color: "var(--tsl-success)" }}
                />
                <span>
                  <strong>Color Contrast:</strong> Choose light, dark or system
                  appearance under Profile & Preferences.
                </span>
              </div>
              <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
                <CheckCircle2
                  size={18}
                  style={{ color: "var(--tsl-success)" }}
                />
                <span>
                  <strong>Screen Reader Support:</strong> Document and journal
                  line inputs have row-specific accessible names.
                </span>
              </div>
            </div>
          </Card>
        </div>
      )}

      {/* TAB 3: Region & Localization */}
      {activeTab === "region" && (
        <div style={{ display: "flex", flexDirection: "column", gap: 20 }}>
          <Card
            title="Timezone & Regional Formatting"
            subtitle="Set the company calendar timezone and money display locale. The interface remains in English."
          >
            <ErrorSummary errors={locForm.errors} />
            <form
              onSubmit={submitLocalization}
              style={{ display: "flex", flexDirection: "column", gap: 16 }}
            >
              <div className="grid grid-cols-2" style={{ gap: 16 }}>
                <div className="form-group">
                  <label htmlFor="company_timezone">Company Timezone</label>
                  <select
                    id="company_timezone"
                    value={locForm.data.settings.timezone}
                    onChange={(e) =>
                      locForm.setData("settings", {
                        ...locForm.data.settings,
                        timezone: e.target.value,
                      })
                    }
                  >
                    {timezones.map((tz) => (
                      <option key={tz.value} value={tz.value}>
                        {tz.label}
                      </option>
                    ))}
                  </select>
                  <div className="field-hint">
                    Used for the company’s default calendar date and reporting
                    date ranges. Existing posting dates are unchanged.
                  </div>
                </div>

                <div className="form-group">
                  <label htmlFor="company_locale">Money Display Locale</label>
                  <select
                    id="company_locale"
                    value={locForm.data.settings.locale}
                    onChange={(e) =>
                      locForm.setData("settings", {
                        ...locForm.data.settings,
                        locale: e.target.value,
                      })
                    }
                  >
                    {locales.map((loc) => (
                      <option key={loc.value} value={loc.value}>
                        {loc.label}
                      </option>
                    ))}
                  </select>
                  <div className="field-hint">
                    Changes currency number presentation. Date inputs use your
                    browser format and submit ISO dates; reports retain accepted
                    ISO dates.
                  </div>
                </div>
              </div>

              <div>
                <button
                  type="submit"
                  className="btn btn-primary"
                  disabled={locForm.processing}
                >
                  {locForm.processing
                    ? "Saving..."
                    : "Save Regional Preferences"}
                </button>
              </div>
            </form>
          </Card>

          <Card
            title="Guarded Accounting Rules"
            subtitle="Fixed monetary safeguards enforced across every transaction."
          >
            <div
              style={{
                display: "flex",
                flexDirection: "column",
                gap: 10,
                fontSize: 13,
              }}
            >
              <p style={{ margin: 0 }}>
                <strong>Base Currency:</strong>{" "}
                {companyRecord?.base_currency || "NGN"}. Ledger balances use
                this base currency. Foreign transactions use their saved
                exchange rates; earlier postings remain unchanged.
              </p>
              <p style={{ margin: 0, color: "var(--tsl-text-muted)" }}>
                Manage period checklists, locks and year close in the Financial
                Close workspace.
              </p>
            </div>
          </Card>
        </div>
      )}

      {/* TAB 4: Installable App / PWA */}
      {activeTab === "pwa" && (
        <div style={{ display: "flex", flexDirection: "column", gap: 20 }}>
          {/* Real Installation Readiness Card */}
          <Card
            title="Progressive Web App (PWA) Diagnostics"
            subtitle="Observed manifest, worker and browser installation status on this device."
            actions={
              <span
                className={`badge ${isStandalone ? "badge-success" : "badge-neutral"}`}
              >
                {isStandalone
                  ? "✓ Running in Standalone App Window"
                  : "Running in Web Browser"}
              </span>
            }
          >
            <div className="grid grid-cols-2" style={{ gap: 16 }}>
              <div
                style={{
                  padding: 14,
                  background: "var(--tsl-surface-soft)",
                  borderRadius: "var(--tsl-radius-card)",
                }}
              >
                <div
                  style={{
                    fontSize: 12,
                    color: "var(--tsl-text-muted)",
                    marginBottom: 4,
                  }}
                >
                  Application Manifest
                </div>
                <div
                  style={{
                    display: "flex",
                    alignItems: "center",
                    gap: 8,
                    fontWeight: 600,
                  }}
                >
                  {manifestStatus.startsWith("Available:") ? (
                    <CheckCircle2
                      size={16}
                      style={{ color: "var(--tsl-success)" }}
                    />
                  ) : (
                    <Info size={16} />
                  )}
                  <span>{manifestStatus}</span>
                </div>
              </div>

              <div
                style={{
                  padding: 14,
                  background: "var(--tsl-surface-soft)",
                  borderRadius: "var(--tsl-radius-card)",
                }}
              >
                <div
                  style={{
                    fontSize: 12,
                    color: "var(--tsl-text-muted)",
                    marginBottom: 4,
                  }}
                >
                  Security Context
                </div>
                <div
                  style={{
                    display: "flex",
                    alignItems: "center",
                    gap: 8,
                    fontWeight: 600,
                  }}
                >
                  {isSecure ? (
                    <>
                      <CheckCircle2
                        size={16}
                        style={{ color: "var(--tsl-success)" }}
                      />
                      <span>Secure Context Verified (HTTPS / Localhost)</span>
                    </>
                  ) : (
                    <>
                      <AlertTriangle
                        size={16}
                        style={{ color: "var(--tsl-warning)" }}
                      />
                      <span>
                        Insecure Context (PWA requires HTTPS or localhost)
                      </span>
                    </>
                  )}
                </div>
              </div>

              <div
                style={{
                  padding: 14,
                  background: "var(--tsl-surface-soft)",
                  borderRadius: "var(--tsl-radius-card)",
                }}
              >
                <div
                  style={{
                    fontSize: 12,
                    color: "var(--tsl-text-muted)",
                    marginBottom: 4,
                  }}
                >
                  Service Worker Status
                </div>
                <div
                  style={{
                    display: "flex",
                    alignItems: "center",
                    gap: 8,
                    fontWeight: 600,
                  }}
                >
                  {swActive ? (
                    <>
                      <CheckCircle2
                        size={16}
                        style={{ color: "var(--tsl-success)" }}
                      />
                      <span>
                        Active (Cache: {swVersion || "version unavailable"})
                      </span>
                    </>
                  ) : (
                    <>
                      <Info size={16} style={{ color: "var(--tsl-info)" }} />
                      <span>Initializing or Not Supported</span>
                    </>
                  )}
                </div>
              </div>

              <div
                style={{
                  padding: 14,
                  background: "var(--tsl-surface-soft)",
                  borderRadius: "var(--tsl-radius-card)",
                }}
              >
                <div
                  style={{
                    fontSize: 12,
                    color: "var(--tsl-text-muted)",
                    marginBottom: 4,
                  }}
                >
                  Installation Readiness
                </div>
                <div
                  style={{
                    display: "flex",
                    alignItems: "center",
                    gap: 8,
                    fontWeight: 600,
                  }}
                >
                  {isStandalone ? (
                    <>
                      <Check
                        size={16}
                        style={{ color: "var(--tsl-success)" }}
                      />
                      <span>Already Installed on This Device</span>
                    </>
                  ) : installPromptEvent ? (
                    <>
                      <Sparkles
                        size={16}
                        style={{ color: "var(--tsl-blue)" }}
                      />
                      <span>Install Prompt Available</span>
                    </>
                  ) : (
                    <>
                      <Info
                        size={16}
                        style={{ color: "var(--tsl-text-muted)" }}
                      />
                      <span>
                        No native install prompt observed; availability depends
                        on your browser
                      </span>
                    </>
                  )}
                </div>
              </div>
            </div>

            {/* Conditional Install Action */}
            {!isStandalone && (
              <div
                style={{
                  marginTop: 20,
                  padding: 16,
                  border: "1px solid var(--tsl-border)",
                  borderRadius: "var(--tsl-radius-card)",
                  background: "var(--tsl-surface-soft)",
                }}
              >
                <h4 style={{ margin: "0 0 8px", fontSize: 15 }}>
                  Install TSL Business as an App
                </h4>
                <p
                  style={{
                    fontSize: 13,
                    color: "var(--tsl-text-muted)",
                    margin: "0 0 12px",
                  }}
                >
                  Launch directly from your home screen or desktop without
                  browser address bars.
                </p>

                {installPromptEvent ? (
                  <button
                    type="button"
                    className="btn btn-primary"
                    onClick={handleInstallClick}
                  >
                    <Download size={14} /> Install TSL Business Now
                  </button>
                ) : (
                  <div
                    style={{
                      fontSize: 13,
                      color: "var(--tsl-text)",
                      lineHeight: 1.6,
                    }}
                  >
                    <p style={{ margin: "0 0 6px" }}>
                      <strong>How to install manually on your device:</strong>
                    </p>
                    <ul style={{ margin: 0, paddingLeft: 20 }}>
                      <li>
                        <strong>
                          Google Chrome / Microsoft Edge (Desktop):
                        </strong>{" "}
                        Click the <em>Install</em> icon on the right side of
                        your address bar or choose{" "}
                        <em>
                          Menu → Cast, Save & Share → Install TSL Business
                        </em>
                        .
                      </li>
                      <li>
                        <strong>Apple Safari (iOS / iPadOS):</strong> Tap the{" "}
                        <em>Share</em> button (
                        <span style={{ fontFamily: "monospace" }}>↑</span>) and
                        choose <em>Add to Home Screen</em>.
                      </li>
                      <li>
                        <strong>Google Chrome (Android):</strong> Tap the
                        three-dot menu (
                        <span style={{ fontFamily: "monospace" }}>⋮</span>) and
                        select <em>Install app</em> or{" "}
                        <em>Add to Home Screen</em>.
                      </li>
                    </ul>
                  </div>
                )}

                {installOutcome && (
                  <div
                    style={{
                      marginTop: 10,
                      fontSize: 13,
                      color: "var(--tsl-success)",
                    }}
                  >
                    {installOutcome}
                  </div>
                )}
              </div>
            )}
          </Card>

          {/* Version & Update Detection Card */}
          <Card
            title="Version & Safe Update Management"
            subtitle="Check the worker for updates. Save or leave any open entry before reloading."
          >
            <p style={{ fontSize: 13 }}>
              Loaded build fingerprint: <code>{pwaBuild || "unavailable"}</code>
            </p>
            <div
              style={{
                display: "flex",
                alignItems: "center",
                gap: 12,
                flexWrap: "wrap",
              }}
            >
              <button
                type="button"
                className="btn btn-secondary"
                onClick={handleCheckForUpdates}
              >
                <RefreshCw size={14} /> Check for Updates
              </button>
              <button
                type="button"
                className="btn btn-outline"
                onClick={handleCleanPublicCache}
              >
                <Trash2 size={14} /> Clean Public Asset Cache
              </button>
            </div>

            {waitingUpdate && (
              <button
                type="button"
                className="btn btn-secondary"
                onClick={async () => {
                  if (
                    !confirm("Save any open entry first. Reload this app now?")
                  )
                    return;
                  const registration =
                    await navigator.serviceWorker.getRegistration();
                  if (registration?.waiting) {
                    navigator.serviceWorker.addEventListener(
                      "controllerchange",
                      () => location.reload(),
                      { once: true },
                    );
                    registration.waiting.postMessage({ type: "SKIP_WAITING" });
                  } else location.reload();
                }}
              >
                Reload App
              </button>
            )}
            {updateStatus && (
              <div
                style={{
                  marginTop: 12,
                  fontSize: 13,
                  color: "var(--tsl-blue-dark)",
                }}
              >
                {updateStatus}
              </div>
            )}

            {cacheCleanMessage && (
              <div
                style={{
                  marginTop: 12,
                  fontSize: 13,
                  color: "var(--tsl-success)",
                }}
              >
                {cacheCleanMessage}
              </div>
            )}

            <div
              style={{
                marginTop: 16,
                padding: 14,
                background: "var(--tsl-warning-soft)",
                color: "var(--tsl-warning-dark)",
                borderRadius: "var(--tsl-radius-input)",
                fontSize: 13,
                display: "flex",
                alignItems: "flex-start",
                gap: 10,
              }}
            >
              <ShieldCheck size={20} style={{ flexShrink: 0, marginTop: 1 }} />
              <div>
                <strong>Offline Limitations:</strong>
                <div style={{ marginTop: 4 }}>
                  The service worker caches only approved public icons, scripts,
                  styles and a generic offline page. It never caches financial
                  responses or private company logos. Viewing private pages and
                  posting require a connection. Financial writes are not queued
                  offline. An open page can remain visible in memory until it is
                  closed or signed out.
                </div>
              </div>
            </div>
          </Card>

          {/* Tenant PWA Application Name */}
          <Card
            title="Company Application Label"
            subtitle="Custom display title stored for your company workspace."
          >
            <ErrorSummary errors={pwaForm.errors} />
            <form
              onSubmit={submitPwa}
              style={{ display: "flex", flexDirection: "column", gap: 16 }}
            >
              <div className="form-group" style={{ maxWidth: 400 }}>
                <label htmlFor="pwa_name">Company App Label</label>
                <input
                  id="pwa_name"
                  type="text"
                  value={pwaForm.data.settings.pwa_name}
                  onChange={(e) =>
                    pwaForm.setData("settings", {
                      ...pwaForm.data.settings,
                      pwa_name: e.target.value,
                    })
                  }
                />
                <div className="field-hint">
                  Used by the authenticated company manifest. Generic public
                  icons stay unchanged. Browser-managed installed names may
                  require reinstalling; a label can remain visible on your
                  device after logout. Use a non-sensitive label.
                </div>
              </div>

              <div>
                <button
                  type="submit"
                  className="btn btn-primary"
                  disabled={pwaForm.processing}
                >
                  {pwaForm.processing ? "Saving..." : "Save App Label"}
                </button>
              </div>
            </form>
          </Card>
        </div>
      )}

      {/* TAB 5: Email Delivery (SMTP) */}
      {activeTab === "mail" && (
        <div style={{ display: "flex", flexDirection: "column", gap: 20 }}>
          <Card
            title="Email Delivery Configuration (SMTP)"
            subtitle="Save the company SMTP configuration. Delivery and document email workflows are not verified here."
            actions={
              mailStatus.configured ? (
                <StatusBadge
                  status="active"
                  label="Configuration Saved — Delivery Not Verified"
                />
              ) : (
                <StatusBadge status="warning" label="Not Fully Configured" />
              )
            }
          >
            <ErrorSummary errors={mailForm.errors} />
            <form
              onSubmit={submitMail}
              style={{ display: "flex", flexDirection: "column", gap: 16 }}
            >
              <div className="grid grid-cols-2" style={{ gap: 16 }}>
                <div className="form-group">
                  <label htmlFor="smtp_host">SMTP Host</label>
                  <input
                    id="smtp_host"
                    type="text"
                    placeholder="e.g. mail.yourdomain.com or smtp.sendgrid.net"
                    value={mailForm.data.settings.smtp_host}
                    onChange={(e) =>
                      mailForm.setData("settings", {
                        ...mailForm.data.settings,
                        smtp_host: e.target.value,
                      })
                    }
                  />
                  <FieldError error={mailForm.errors["settings.smtp_host"]} />
                </div>

                <div className="form-group">
                  <label htmlFor="smtp_port">SMTP Port</label>
                  <input
                    id="smtp_port"
                    type="number"
                    placeholder="587"
                    value={mailForm.data.settings.smtp_port}
                    onChange={(e) =>
                      mailForm.setData("settings", {
                        ...mailForm.data.settings,
                        smtp_port: Number(e.target.value),
                      })
                    }
                  />
                  <FieldError error={mailForm.errors["settings.smtp_port"]} />
                </div>

                <div className="form-group">
                  <label htmlFor="smtp_username">SMTP Username</label>
                  <input
                    id="smtp_username"
                    type="text"
                    placeholder="e.g. invoices@yourdomain.com"
                    value={mailForm.data.settings.smtp_username}
                    onChange={(e) =>
                      mailForm.setData("settings", {
                        ...mailForm.data.settings,
                        smtp_username: e.target.value,
                      })
                    }
                  />
                  <FieldError
                    error={mailForm.errors["settings.smtp_username"]}
                  />
                </div>

                <div className="form-group">
                  <label htmlFor="smtp_password">
                    SMTP Password
                    {settings.smtp_password_configured && (
                      <span
                        style={{
                          fontWeight: 400,
                          color: "var(--tsl-success)",
                          marginLeft: 8,
                        }}
                      >
                        (Secret stored on server)
                      </span>
                    )}
                  </label>
                  <input
                    id="smtp_password"
                    type="password"
                    placeholder={
                      settings.smtp_password_configured
                        ? "•••••••••••••••• (Leave blank to keep current password)"
                        : "Enter SMTP password"
                    }
                    value={mailForm.data.settings.smtp_password}
                    onChange={(e) =>
                      mailForm.setData("settings", {
                        ...mailForm.data.settings,
                        smtp_password: e.target.value,
                      })
                    }
                  />
                  <div className="field-hint">
                    Leave this field blank to preserve your existing stored
                    server password.
                  </div>
                  <FieldError
                    error={mailForm.errors["settings.smtp_password"]}
                  />
                </div>

                <div className="form-group">
                  <label htmlFor="from_email">Sender Email (From)</label>
                  <input
                    id="from_email"
                    type="email"
                    placeholder="invoices@yourdomain.com"
                    value={mailForm.data.settings.from_email}
                    onChange={(e) =>
                      mailForm.setData("settings", {
                        ...mailForm.data.settings,
                        from_email: e.target.value,
                      })
                    }
                  />
                  <FieldError error={mailForm.errors["settings.from_email"]} />
                </div>

                <div className="form-group">
                  <label htmlFor="from_name">Sender Display Name</label>
                  <input
                    id="from_name"
                    type="text"
                    placeholder="e.g. TSL Invoicing"
                    value={mailForm.data.settings.from_name}
                    onChange={(e) =>
                      mailForm.setData("settings", {
                        ...mailForm.data.settings,
                        from_name: e.target.value,
                      })
                    }
                  />
                  <FieldError error={mailForm.errors["settings.from_name"]} />
                </div>
              </div>

              <div
                style={{
                  display: "flex",
                  alignItems: "center",
                  gap: 12,
                  marginTop: 8,
                }}
              >
                <button
                  type="submit"
                  className="btn btn-primary"
                  disabled={mailForm.processing}
                >
                  {mailForm.processing ? "Saving..." : "Save SMTP Settings"}
                </button>
              </div>
            </form>

            <div
              style={{
                marginTop: 16,
                padding: 12,
                background: "var(--tsl-surface-soft)",
                border: "1px solid var(--tsl-border)",
                borderRadius: "var(--tsl-radius-input)",
                fontSize: 13,
                color: "var(--tsl-text-muted)",
              }}
            >
              <strong>Outbound Delivery:</strong> Saved values apply to the
              configured SMTP transport when selected by the server. Current
              transport: <strong>{mailStatus.transport}</strong>. Delivery is
              not verified. Test sending is unavailable until the owner
              authorizes a controlled email test. Saving does not send a
              message.
            </div>
          </Card>
        </div>
      )}

      {/* TAB 6: AI & Data Governance */}
      {activeTab === "ai" && (
        <div style={{ display: "flex", flexDirection: "column", gap: 20 }}>
          {/* Read-Only Status Panel */}
          <Card
            title="AI System Readiness & Privacy Ceiling"
            subtitle="Server-enforced policy boundaries governing artificial intelligence in this accounting system."
            actions={
              <span className="badge badge-neutral">
                Server Ceiling: {aiAvailableModes.join(", ").toUpperCase()}
              </span>
            }
          >
            <p style={{ fontSize: 13 }}>
              Provider configuration:{" "}
              {aiPolicy.provider_configured
                ? "Present; connection not tested"
                : "Not configured"}
              . Paid fallback:{" "}
              {aiPolicy.paid_fallback_enabled
                ? "Allowed by server"
                : "Disabled"}
              . Company AI request records: {aiPolicy.activity_count}.
            </p>
            <div className="grid grid-cols-2" style={{ gap: 16 }}>
              <div
                style={{
                  padding: 14,
                  background: "var(--tsl-surface-soft)",
                  borderRadius: "var(--tsl-radius-card)",
                }}
              >
                <div
                  style={{
                    fontSize: 12,
                    color: "var(--tsl-text-muted)",
                    marginBottom: 4,
                  }}
                >
                  External AI Network Calls
                </div>
                <div
                  style={{
                    display: "flex",
                    alignItems: "center",
                    gap: 8,
                    fontWeight: 600,
                  }}
                >
                  <CheckCircle2
                    size={16}
                    style={{ color: "var(--tsl-success)" }}
                  />
                  <span>
                    {aiPolicy.effective_mode === "off"
                      ? "Disabled by server policy"
                      : "Advisory mode permitted by server"}
                  </span>
                </div>
              </div>

              <div
                style={{
                  padding: 14,
                  background: "var(--tsl-surface-soft)",
                  borderRadius: "var(--tsl-radius-card)",
                }}
              >
                <div
                  style={{
                    fontSize: 12,
                    color: "var(--tsl-text-muted)",
                    marginBottom: 4,
                  }}
                >
                  Accounting Posting Boundary
                </div>
                <div
                  style={{
                    display: "flex",
                    alignItems: "center",
                    gap: 8,
                    fontWeight: 600,
                  }}
                >
                  <CheckCircle2
                    size={16}
                    style={{ color: "var(--tsl-success)" }}
                  />
                  <span>Strict Rule: AI Cannot Post to Ledger</span>
                </div>
              </div>
            </div>

            <div
              style={{
                marginTop: 16,
                padding: 14,
                background: "var(--tsl-surface-soft)",
                borderRadius: "var(--tsl-radius-input)",
                fontSize: 13,
                lineHeight: 1.6,
              }}
            >
              <p style={{ margin: "0 0 8px" }}>
                <strong>Advisory Only:</strong> In TSL Business, your financial
                books follow deterministic accounting rules. Optional AI
                features provide natural-language explanations of verified
                ledger numbers, but{" "}
                <strong>
                  cannot create, post, edit, or reverse financial records
                </strong>
                .
              </p>
              <p style={{ margin: 0, color: "var(--tsl-text-muted)" }}>
                Every number shown on reports is computed directly from
                double-entry journal lines, never generated by a language model.
              </p>
            </div>
          </Card>

          {/* AI Policy Control Form */}
          <Card
            title="Workspace AI Mode"
            subtitle="Configure the permitted AI assistance level for authorized staff members."
          >
            <ErrorSummary errors={aiForm.errors} />
            <form
              onSubmit={submitAI}
              style={{ display: "flex", flexDirection: "column", gap: 16 }}
            >
              <div className="form-group" style={{ maxWidth: 450 }}>
                <label htmlFor="ai_mode">Operating Mode</label>
                <select
                  id="ai_mode"
                  value={aiForm.data.ai_mode}
                  disabled={!canManageAI}
                  onChange={(e) =>
                    aiForm.setData(
                      "ai_mode",
                      e.target.value as "off" | "chat" | "assist",
                    )
                  }
                >
                  <option value="off">Off — Accounting works without AI</option>
                  {aiAvailableModes.includes("chat") && (
                    <option value="chat">
                      Chat — Natural language assistance on verified records
                    </option>
                  )}
                  {aiAvailableModes.includes("assist") && (
                    <option value="assist">
                      Assist — Read-only analysis and report provenance
                    </option>
                  )}
                </select>
                <div className="field-hint">
                  The server limits which modes are available. Agent execution
                  is unavailable; AI cannot authorize or post financial entries.
                </div>
                <FieldError error={aiForm.errors.ai_mode} />
              </div>

              <div style={{ display: "flex", alignItems: "center", gap: 8 }}>
                <input
                  id="ai_chat_enabled"
                  type="checkbox"
                  checked={aiForm.data.ai_chat_enabled}
                  disabled={!canManageAI || aiForm.data.ai_mode === "off"}
                  onChange={(e) =>
                    aiForm.setData("ai_chat_enabled", e.target.checked)
                  }
                />
                <label
                  htmlFor="ai_chat_enabled"
                  style={{ margin: 0, cursor: "pointer" }}
                >
                  Enable AI assistant chat bar for authorized staff members
                </label>
              </div>

              <hr style={{ border: 0, borderTop: "1px solid var(--tsl-border)", margin: "4px 0" }} />

              <div>
                <h4 style={{ margin: "0 0 4px", fontSize: 15 }}>
                  $0 Free-Tier AI Provider (Optional · Encrypted Key)
                </h4>
                <p style={{ margin: 0, fontSize: 13, color: "var(--tsl-text-muted)" }}>
                  Connect a free API key from Google AI Studio (Gemini), Groq, or OpenRouter (<code>:free</code> models only). Keys are stored encrypted and never displayed back. Paid fallback remains disabled.
                </p>
              </div>

              <div className="grid grid-cols-2" style={{ gap: 14, maxWidth: 760 }}>
                <div className="form-group">
                  <label htmlFor="ai_provider">Free AI Provider</label>
                  <select
                    id="ai_provider"
                    value={aiForm.data.ai_provider}
                    disabled={!canManageAI}
                    onChange={(e) => {
                      const nextProvider = e.target.value;
                      const nextModels = aiPolicy.providers?.[nextProvider]?.models || {};
                      const firstModel = Object.keys(nextModels)[0] || "";
                      aiForm.setData((prev) => ({
                        ...prev,
                        ai_provider: nextProvider,
                        ai_model: firstModel,
                      }));
                    }}
                  >
                    {Object.entries(
                      aiPolicy.providers || {
                        custom_proxy: { label: "Server Default / Custom Proxy", models: {} },
                      },
                    ).map(([key, info]) => (
                      <option key={key} value={key}>
                        {info.label}
                      </option>
                    ))}
                  </select>
                  <FieldError error={aiForm.errors.ai_provider} />
                </div>

                {aiForm.data.ai_provider !== "custom_proxy" && (
                  <div className="form-group">
                    <label htmlFor="ai_model">Free Model ID (pick preset or type any free model)</label>
                    <input
                      id="ai_model"
                      list={`ai_models_${aiForm.data.ai_provider}`}
                      type="text"
                      value={aiForm.data.ai_model}
                      disabled={!canManageAI}
                      placeholder="Select or enter free model ID"
                      onChange={(e) => aiForm.setData("ai_model", e.target.value)}
                    />
                    <datalist id={`ai_models_${aiForm.data.ai_provider}`}>
                      {Object.entries(
                        aiPolicy.providers?.[aiForm.data.ai_provider]?.models || {},
                      ).map(([modelKey, modelLabel]) => (
                        <option key={modelKey} value={modelKey}>
                          {modelLabel}
                        </option>
                      ))}
                    </datalist>
                    <div className="field-hint">
                      {aiForm.data.ai_provider === "openrouter_free"
                        ? "Pick a preset or type any OpenRouter :free model ID (must end in :free)."
                        : "Pick a recommended free model or type a newer free model ID anytime."}
                    </div>
                    <FieldError error={aiForm.errors.ai_model} />
                  </div>
                )}
              </div>

              {aiForm.data.ai_provider !== "custom_proxy" && (
                <div className="form-group" style={{ maxWidth: 520 }}>
                  <label htmlFor="ai_api_key">
                    Provider API Key{" "}
                    {settings.ai_api_key_configured ? "(Saved encrypted · leave blank to keep)" : "(Stored encrypted)"}
                  </label>
                  <input
                    id="ai_api_key"
                    type="password"
                    autoComplete="off"
                    disabled={!canManageAI || aiForm.data.clear_ai_api_key}
                    placeholder={
                      settings.ai_api_key_configured
                        ? "•••••••••••••••• (enter new key to replace)"
                        : "Paste your free-tier API key here"
                    }
                    value={aiForm.data.ai_api_key}
                    onChange={(e) => aiForm.setData("ai_api_key", e.target.value)}
                  />
                  <div className="field-hint">
                    {aiForm.data.ai_provider === "gemini" &&
                      "Free key: aistudio.google.com → Get API Key (free tier, no card needed)."}
                    {aiForm.data.ai_provider === "groq" &&
                      "Free key: console.groq.com → API Keys (fast free Llama models)."}
                    {aiForm.data.ai_provider === "openrouter_free" &&
                      "Free key: openrouter.ai → Keys. Only :free zero-cost models are allowed."}
                  </div>
                  <FieldError error={aiForm.errors.ai_api_key} />
                  {settings.ai_api_key_configured && (
                    <label
                      style={{
                        display: "inline-flex",
                        alignItems: "center",
                        gap: 8,
                        marginTop: 8,
                        fontSize: 13,
                        cursor: "pointer",
                      }}
                    >
                      <input
                        type="checkbox"
                        checked={aiForm.data.clear_ai_api_key}
                        onChange={(e) =>
                          aiForm.setData("clear_ai_api_key", e.target.checked)
                        }
                      />
                      Clear saved API key
                    </label>
                  )}
                </div>
              )}

              {aiPolicy.server_mode === "off" && (
                <div
                  style={{
                    padding: "10px 12px",
                    borderRadius: "var(--tsl-radius-input)",
                    background: "var(--tsl-surface-soft)",
                    border: "1px solid var(--tsl-border)",
                    fontSize: 12.5,
                    color: "var(--tsl-text-muted)",
                  }}
                >
                  <strong>Server ceiling is OFF:</strong> You can save your free provider &amp; key now safely. Outbound AI stays completely inactive until <code>AI_MODE=assist</code> is enabled in the server <code>.env</code> file.
                </div>
              )}

              <div>
                <button
                  type="submit"
                  className="btn btn-primary"
                  disabled={!canManageAI || aiForm.processing}
                >
                  {aiForm.processing ? "Saving..." : "Save AI Policy"}
                </button>
              </div>
            </form>
          </Card>
        </div>
      )}

      {/* TAB 7: Team & User Roles */}
      {activeTab === "team" && (
        <div style={{ display: "flex", flexDirection: "column", gap: 20 }}>
          <Card
            title="Team Access & Role Administration"
            subtitle="Create company users with existing roles and manage membership status."
            actions={
              auth.permissions.includes("users.manage") ? (
                <Link href="/admin/users" className="btn btn-primary">
                  <Users size={14} /> Open User Management
                </Link>
              ) : undefined
            }
          >
            <p
              style={{
                fontSize: 13,
                color: "var(--tsl-text)",
                margin: "0 0 16px",
              }}
            >
              Server permissions control each action. Role definitions and the
              permissions shown in User Management are authoritative.
            </p>

            <p
              style={{
                fontSize: 13,
                color: "var(--tsl-text-muted)",
                margin: 0,
              }}
            >
              Open User Management → Roles &amp; Permissions to inspect the
              roles configured for this company. Administrators can assign only
              existing roles within their own permissions. Role editing, company
              deletion and subscription management are unavailable here.
            </p>
          </Card>
        </div>
      )}

      {/* TAB 8: Account & Security */}
      {activeTab === "security" && (
        <div style={{ display: "flex", flexDirection: "column", gap: 20 }}>
          <Card
            title="Two-Factor Authentication (2FA) Policy"
            subtitle="Control authenticator-app 2FA (Google Authenticator / Authy) for this company. Disabled by default; administrators are always exempt from compulsory 2FA."
            actions={
              <span
                className={`badge ${
                  twoFactorPolicy.enabled ? "badge-success" : "badge-neutral"
                }`}
              >
                {!twoFactorPolicy.enabled
                  ? "Disabled (Default)"
                  : twoFactorPolicy.required_for_non_admins
                    ? "Enabled · Compulsory for Non-Admins"
                    : "Enabled · Optional"}
              </span>
            }
          >
            <ErrorSummary errors={twoFactorForm.errors} />
            <form
              onSubmit={submitTwoFactorPolicy}
              style={{ display: "flex", flexDirection: "column", gap: 14 }}
            >
              <div style={{ display: "flex", alignItems: "flex-start", gap: 10 }}>
                <input
                  id="two_factor_enabled"
                  type="checkbox"
                  checked={twoFactorForm.data.enabled}
                  onChange={(e) => {
                    const checked = e.target.checked;
                    twoFactorForm.setData({
                      enabled: checked,
                      required_for_non_admins: checked
                        ? twoFactorForm.data.required_for_non_admins
                        : false,
                    });
                  }}
                  style={{ marginTop: 3 }}
                />
                <label
                  htmlFor="two_factor_enabled"
                  style={{ margin: 0, cursor: "pointer" }}
                >
                  <strong>Enable Two-Factor Authentication (2FA) for this company</strong>
                  <div className="field-hint">
                    When disabled (default), no users are prompted for 2FA codes at sign-in and 2FA setup stays off.
                  </div>
                </label>
              </div>

              <div
                style={{
                  display: "flex",
                  alignItems: "flex-start",
                  gap: 10,
                  opacity: twoFactorForm.data.enabled ? 1 : 0.55,
                }}
              >
                <input
                  id="two_factor_required_for_non_admins"
                  type="checkbox"
                  disabled={!twoFactorForm.data.enabled}
                  checked={
                    twoFactorForm.data.enabled &&
                    twoFactorForm.data.required_for_non_admins
                  }
                  onChange={(e) =>
                    twoFactorForm.setData(
                      "required_for_non_admins",
                      e.target.checked,
                    )
                  }
                  style={{ marginTop: 3 }}
                />
                <label
                  htmlFor="two_factor_required_for_non_admins"
                  style={{ margin: 0, cursor: twoFactorForm.data.enabled ? "pointer" : "not-allowed" }}
                >
                  <strong>Make 2FA compulsory for all non-admin staff</strong>
                  <div className="field-hint">
                    Non-admin staff must set up an authenticator app before using workspace modules.{" "}
                    <strong>Administrators and Company Owners remain exempt</strong> (optional only — never compulsory for admins). You can also require or reset 2FA per individual staff member in{" "}
                    <Link href="/admin/users">Users &amp; Roles</Link>.
                  </div>
                </label>
              </div>

              <div
                style={{
                  fontSize: 13,
                  color: "var(--tsl-text-muted)",
                  padding: "10px 12px",
                  background: "var(--tsl-surface-soft)",
                  borderRadius: "var(--tsl-radius-input)",
                }}
              >
                Enrolled active members:{" "}
                <strong>
                  {twoFactorPolicy.enrolled_users_count} of{" "}
                  {twoFactorPolicy.total_users_count}
                </strong>
                . Cost: <strong>$0</strong> (standard offline TOTP; works with AI OFF).
              </div>

              <div>
                <button
                  type="submit"
                  className="btn btn-primary"
                  disabled={twoFactorForm.processing}
                >
                  {twoFactorForm.processing ? "Saving…" : "Save 2FA Policy"}
                </button>
              </div>
            </form>
          </Card>

          <Card
            title="Document & Receipt OCR Settings ($0 Browser OCR)"
            subtitle="Control free browser-side PDF & receipt photo OCR (pdf.js + Tesseract.js) for Review Inbox."
            actions={
              <span
                className={`badge ${
                  ocrSettings.browser_ocr_enabled ? "badge-success" : "badge-neutral"
                }`}
              >
                {ocrSettings.browser_ocr_enabled
                  ? `Enabled · Up to ${ocrSettings.browser_ocr_page_limit} pages`
                  : "Disabled"}
              </span>
            }
          >
            <ErrorSummary errors={ocrForm.errors} />
            <form
              onSubmit={submitOcrSettings}
              style={{ display: "flex", flexDirection: "column", gap: 14 }}
            >
              <div style={{ display: "flex", alignItems: "flex-start", gap: 10 }}>
                <input
                  id="browser_ocr_enabled"
                  type="checkbox"
                  checked={ocrForm.data.browser_ocr_enabled}
                  onChange={(e) =>
                    ocrForm.setData("browser_ocr_enabled", e.target.checked)
                  }
                  style={{ marginTop: 3 }}
                />
                <label htmlFor="browser_ocr_enabled" style={{ margin: 0, cursor: "pointer" }}>
                  <strong>Enable free browser OCR for scanned PDFs and receipt photos</strong>
                  <div className="field-hint">
                    Runs locally inside the user&apos;s browser ($0 cost, AI OFF). Turn off to require manual entry on scanned uploads.
                  </div>
                </label>
              </div>

              <div className="form-group" style={{ maxWidth: 260 }}>
                <label htmlFor="browser_ocr_page_limit">Max Scanned PDF Pages per File (1–30)</label>
                <input
                  id="browser_ocr_page_limit"
                  type="number"
                  min={1}
                  max={30}
                  disabled={!ocrForm.data.browser_ocr_enabled}
                  value={ocrForm.data.browser_ocr_page_limit}
                  onChange={(e) =>
                    ocrForm.setData(
                      "browser_ocr_page_limit",
                      Math.max(1, Math.min(30, Number(e.target.value) || 12)),
                    )
                  }
                />
                <FieldError error={ocrForm.errors.browser_ocr_page_limit} />
              </div>

              <div>
                <button
                  type="submit"
                  className="btn btn-primary"
                  disabled={ocrForm.processing}
                >
                  {ocrForm.processing ? "Saving…" : "Save OCR Settings"}
                </button>
              </div>
            </form>
          </Card>

          <Card
            title="Personal Account & Session Security"
            subtitle="Security controls for your personal login, active devices, and credentials."
            actions={
              <Link href="/profile" className="btn btn-secondary">
                <ShieldCheck size={14} /> Open Profile & Sessions
              </Link>
            }
          >
            <div
              style={{
                display: "flex",
                flexDirection: "column",
                gap: 12,
                fontSize: 13,
              }}
            >
              <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
                <CheckCircle2
                  size={18}
                  style={{ color: "var(--tsl-success)" }}
                />
                <span>
                  <strong>Password Security:</strong> Minimum 10 characters
                  required with automatic session invalidation upon password
                  update.
                </span>
              </div>
              <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
                <CheckCircle2
                  size={18}
                  style={{ color: "var(--tsl-success)" }}
                />
                <span>
                  <strong>Session Invalidation:</strong> Changing your password
                  immediately signs out all other devices and mobile sessions.
                </span>
              </div>
              <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
                <CheckCircle2
                  size={18}
                  style={{ color: "var(--tsl-success)" }}
                />
                <span>
                  <strong>Device Auditing:</strong> Inspect authenticated IP
                  addresses and user agents under your profile page.
                </span>
              </div>
            </div>
          </Card>
        </div>
      )}

      {/* TAB 9: Data Safety & Audit */}
      {activeTab === "integrations" && (
        <div style={{ display: "flex", flexDirection: "column", gap: 20 }}>
          {auth.permissions.includes("audit.view") && (
            <Card title="Audit Trail" subtitle="Review access, exports, master-data changes and financial actions.">
              <Link href="/admin/audit" className="btn btn-primary">Open Audit Trail</Link>
            </Card>
          )}
          {canUsePortability && (
            <Card
              title="Backup & Data Portability"
              subtitle="Company data archives are separate from operator disaster-recovery backups. Complete mapping review and controlled master/draft/historical restore require a separately confirmed supported-mode plan."
            >
              <Link
                href="/admin/settings/portability"
                className="btn btn-primary"
              >
                Open backup & data portability
              </Link>
            </Card>
          )}
          <Card
            title="Financial Data Safety & Ledger Auditability"
            subtitle="Built-in safeguards maintaining financial integrity across all transactions."
          >
            <div
              style={{
                display: "flex",
                flexDirection: "column",
                gap: 12,
                fontSize: 13,
              }}
            >
              <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
                <CheckCircle2
                  size={18}
                  style={{ color: "var(--tsl-success)" }}
                />
                <span>
                  <strong>Immutable Double-Entry Ledger:</strong> Posted journal
                  entries cannot be deleted; adjustments require reversible
                  counter-entries.
                </span>
              </div>
              <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
                <CheckCircle2
                  size={18}
                  style={{ color: "var(--tsl-success)" }}
                />
                <span>
                  <strong>Audit Trail Tracking:</strong> Supported financial
                  actions record audit events with their source and user
                  context.
                </span>
              </div>
              <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
                <CheckCircle2
                  size={18}
                  style={{ color: "var(--tsl-success)" }}
                />
                <span>
                  <strong>Period Lock Controls:</strong> Closed fiscal periods
                  reject back-dated postings and prevent retroactive balance
                  alterations.
                </span>
              </div>
            </div>
          </Card>
        </div>
      )}

      {/* TAB 10: Platform Registration (Only for Platform Admins) */}
      {canManageRegistration && activeTab === "registration" && (
        <div style={{ display: "flex", flexDirection: "column", gap: 20 }}>
          <Card
            title="Platform-Wide Self-Registration"
            subtitle="Controls whether new visitors may register new accounts from the login page."
          >
            <ErrorSummary errors={regForm.errors} />
            <form
              onSubmit={submitRegistration}
              style={{ display: "flex", flexDirection: "column", gap: 16 }}
            >
              <div style={{ display: "flex", alignItems: "center", gap: 10 }}>
                <input
                  id="registration_enabled"
                  type="checkbox"
                  checked={regForm.data.registration_enabled}
                  onChange={(e) =>
                    regForm.setData("registration_enabled", e.target.checked)
                  }
                />
                <label
                  htmlFor="registration_enabled"
                  style={{ margin: 0, cursor: "pointer", fontWeight: 600 }}
                >
                  Allow Public Account Registration
                </label>
              </div>
              <div className="field-hint">
                When disabled, public registration stops. Authorized company
                administrators can still create users using existing roles.
              </div>

              <div>
                <button
                  type="submit"
                  className="btn btn-primary"
                  disabled={regForm.processing}
                >
                  {regForm.processing
                    ? "Saving..."
                    : "Save Registration Policy"}
                </button>
              </div>
            </form>
          </Card>
        </div>
      )}
    </AppLayout>
  );
}
