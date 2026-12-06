import React, { useEffect, useRef, useState } from "react";
import { Link, router, usePage } from "@inertiajs/react";
import {
  LayoutDashboard,
  WalletCards,
  ReceiptText,
  ShoppingCart,
  Landmark,
  BookOpen,
  BarChart3,
  Upload,
  FolderKanban,
  Boxes,
  Calculator,
  Users,
  Bot,
  Settings,
  Menu,
  Moon,
  Sun,
  X,
  LogOut,
  User,
  ShieldCheck,
  ChevronDown,
  Sparkles,
  WifiOff,
  CheckCircle2,
  AlertCircle,
  FileCheck2,
  CircleHelp,
  Download as DownloadIcon,
} from "lucide-react";
import { SharedProps } from "../types";
import { ErrorSummary } from "@/Components/UI";

interface NavItem {
  href: string;
  label: string;
  icon: React.ComponentType<{ size?: number; className?: string }>;
  permission: string;
  simpleAllowed: boolean;
}

const ALL_NAV_ITEMS: NavItem[] = [
  {
    href: "/dashboard",
    label: "Dashboard",
    icon: LayoutDashboard,
    permission: "dashboard.view",
    simpleAllowed: true,
  },
  {
    href: "/intake",
    label: "Review Inbox",
    icon: Upload,
    permission: "intake.view",
    simpleAllowed: true,
  },
  {
    href: "/transactions",
    label: "Income & Expenses",
    icon: WalletCards,
    permission: "transactions.view",
    simpleAllowed: true,
  },
  {
    href: "/staff-expenses",
    label: "Staff Expenses",
    icon: ReceiptText,
    permission: "staff_expenses.view",
    simpleAllowed: true,
  },
  {
    href: "/payroll",
    label: "Payroll",
    icon: ReceiptText,
    permission: "payroll.view",
    simpleAllowed: true,
  },
  {
    href: "/timesheets",
    label: "Timesheets",
    icon: ReceiptText,
    permission: "timesheets.view",
    simpleAllowed: true,
  },
  {
    href: "/service-contracts",
    label: "Service Contracts",
    icon: ReceiptText,
    permission: "contracts.view",
    simpleAllowed: true,
  },
  {
    href: "/documents/invoice",
    label: "Sales & Invoices",
    icon: ReceiptText,
    permission: "documents.view",
    simpleAllowed: true,
  },
  {
    href: "/recurring-invoices",
    label: "Recurring Invoices",
    icon: ReceiptText,
    permission: "billing.view",
    simpleAllowed: true,
  },
  {
    href: "/documents/bill",
    label: "Bills & Purchases",
    icon: ShoppingCart,
    permission: "documents.view",
    simpleAllowed: true,
  },
  {
    href: "/procurement",
    label: "Procurement",
    icon: ShoppingCart,
    permission: "procurement.view",
    simpleAllowed: true,
  },
  {
    href: "/inventory",
    label: "Inventory",
    icon: Boxes,
    permission: "inventory.view",
    simpleAllowed: true,
  },
  {
    href: "/payments",
    label: "Payments & Allocations",
    icon: WalletCards,
    permission: "payments.view",
    simpleAllowed: true,
  },
  {
    href: "/banking",
    label: "Banking & Cash",
    icon: Landmark,
    permission: "banking.view",
    simpleAllowed: true,
  },
  {
    href: "/accounting",
    label: "Accounting Core",
    icon: BookOpen,
    permission: "accounting.view",
    simpleAllowed: false,
  },
  {
    href: "/accounting/close",
    label: "Financial Close",
    icon: FileCheck2,
    permission: "periods.manage",
    simpleAllowed: false,
  },
  {
    href: "/reports",
    label: "Reports & Statements",
    icon: BarChart3,
    permission: "reports.view",
    simpleAllowed: true,
  },
  {
    href: "/migration",
    label: "Migration Studio",
    icon: Upload,
    permission: "migration.view",
    simpleAllowed: false,
  },
  {
    href: "/projects",
    label: "Projects",
    icon: FolderKanban,
    permission: "projects.view",
    simpleAllowed: true,
  },
  {
    href: "/assets",
    label: "Fixed Assets",
    icon: Boxes,
    permission: "assets.view",
    simpleAllowed: false,
  },
  {
    href: "/tax",
    label: "Tax overview",
    icon: Calculator,
    permission: "tax.view",
    simpleAllowed: false,
  },
  {
    href: "/contacts",
    label: "Contacts",
    icon: Users,
    permission: "contacts.view",
    simpleAllowed: true,
  },
  {
    href: "/ai",
    label: "AI Assistant",
    icon: Bot,
    permission: "ai.chat",
    simpleAllowed: true,
  },
  {
    href: "/admin/users",
    label: "Users & Roles",
    icon: ShieldCheck,
    permission: "users.manage",
    simpleAllowed: false,
  },
  {
    href: "/admin/settings",
    label: "Settings",
    icon: Settings,
    permission: "settings.manage",
    simpleAllowed: false,
  },
  {
    href: "/help",
    label: "Help & Tutorials",
    icon: CircleHelp,
    permission: "",
    simpleAllowed: true,
  },
];

export default function AppLayout({ children }: { children: React.ReactNode }) {
  const { auth, company, companies, flash, menuConfig, errors } =
    usePage<SharedProps>().props;

  const [drawerOpen, setDrawerOpen] = useState(false);
  const [userDropdownOpen, setUserDropdownOpen] = useState(false);
  const [isOnline, setIsOnline] = useState(true);
  const [failedLogo, setFailedLogo] = useState<string | null>(null);
  const userMenuRef = useRef<HTMLDivElement>(null);
  const userButtonRef = useRef<HTMLButtonElement>(null);
  const dropdownRef = useRef<HTMLDivElement>(null);
  const navigationRef = useRef<HTMLElement>(null);
  const navigationButtonRef = useRef<HTMLButtonElement>(null);

  const closeUserMenu = (restoreFocus = false) => {
    setUserDropdownOpen(false);
    if (restoreFocus) userButtonRef.current?.focus();
  };
  const closeDrawer = () => {
    setDrawerOpen(false);
    requestAnimationFrame(() => navigationButtonRef.current?.focus());
  };

  useEffect(
    () =>
      router.on("navigate", () => {
        setUserDropdownOpen(false);
        setDrawerOpen(false);
      }),
    [],
  );

  useEffect(() => {
    if (!userDropdownOpen) return;
    dropdownRef.current?.querySelector<HTMLElement>("a, button")?.focus();
    const outside = (event: PointerEvent) => {
      if (!userMenuRef.current?.contains(event.target as Node))
        setUserDropdownOpen(false);
    };
    const escape = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        event.preventDefault();
        setUserDropdownOpen(false);
        userButtonRef.current?.focus();
      }
    };
    document.addEventListener("pointerdown", outside);
    document.addEventListener("keydown", escape);
    return () => {
      document.removeEventListener("pointerdown", outside);
      document.removeEventListener("keydown", escape);
    };
  }, [userDropdownOpen]);

  useEffect(() => {
    const query = window.matchMedia("(min-width: 1025px)");
    const resized = () => {
      if (query.matches) setDrawerOpen(false);
    };
    query.addEventListener("change", resized);
    return () => query.removeEventListener("change", resized);
  }, []);

  useEffect(() => {
    if (!drawerOpen) return;
    const previousOverflow = document.body.style.overflow;
    document.body.style.overflow = "hidden";
    navigationRef.current?.querySelector<HTMLElement>("a, button")?.focus();
    const keys = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        event.preventDefault();
        setDrawerOpen(false);
        requestAnimationFrame(() => navigationButtonRef.current?.focus());
      }
      if (event.key === "Tab") {
        const items = Array.from(
          navigationRef.current?.querySelectorAll<HTMLElement>(
            "a[href], button:not([disabled])",
          ) || [],
        );
        const first = items[0],
          last = items[items.length - 1];
        if (event.shiftKey && document.activeElement === first) {
          event.preventDefault();
          last?.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
          event.preventDefault();
          first?.focus();
        }
      }
    };
    document.addEventListener("keydown", keys);
    return () => {
      document.body.style.overflow = previousOverflow;
      document.removeEventListener("keydown", keys);
    };
  }, [drawerOpen]);

  // Theme management: light / dark / system
  const preferenceTheme =
    auth.user?.preferences?.theme ?? company?.default_theme ?? "system";
  const [theme, setTheme] = useState<"light" | "dark" | "system">(
    preferenceTheme,
  );
  const [systemDark, setSystemDark] = useState(
    () =>
      typeof window !== "undefined" &&
      window.matchMedia("(prefers-color-scheme: dark)").matches,
  );
  const effectiveTheme =
    theme === "system" ? (systemDark ? "dark" : "light") : theme;
  useEffect(() => setTheme(preferenceTheme), [preferenceTheme, auth.user?.id]);
  useEffect(() => {
    const media = window.matchMedia("(prefers-color-scheme: dark)");
    const changed = () => setSystemDark(media.matches);
    changed();
    media.addEventListener("change", changed);
    return () => media.removeEventListener("change", changed);
  }, []);

  useEffect(() => {
    document.documentElement.dataset.theme = effectiveTheme;
  }, [effectiveTheme]);

  // Online / Offline monitor for PWA
  useEffect(() => {
    const handleOnline = () => setIsOnline(true);
    const handleOffline = () => setIsOnline(false);
    window.addEventListener("online", handleOnline);
    window.addEventListener("offline", handleOffline);
    setIsOnline(navigator.onLine);
    return () => {
      window.removeEventListener("online", handleOnline);
      window.removeEventListener("offline", handleOffline);
    };
  }, []);

  const currentPath =
    typeof window !== "undefined" ? window.location.pathname : "";
  const experienceMode =
    auth.user?.preferences?.experience_mode || "professional";

  // Toggle Experience Mode
  const toggleExperienceMode = () => {
    const nextMode = experienceMode === "simple" ? "professional" : "simple";
    router.put(
      "/profile",
      {
        name: auth.user?.name,
        username: auth.user?.username,
        email: auth.user?.email,
        experience_mode: nextMode,
      },
      { preserveScroll: true },
    );
  };

  const toggleTheme = () => {
    const next =
      theme === "light" ? "dark" : theme === "dark" ? "system" : "light";
    setTheme(next);
    router.put(
      "/profile",
      {
        name: auth.user?.name,
        username: auth.user?.username,
        email: auth.user?.email,
        theme: next,
      },
      { preserveScroll: true },
    );
  };

  const handleCompanySwitch = (companyId: string) => {
    if (!companyId) return;
    router.post(`/companies/${companyId}/switch`);
  };

  // Filter allowed navigation links
  const userPermissions = auth.permissions || [];
  const cfg = menuConfig || [];
  const logoUrl =
    company?.logo_url &&
    company.logo_url.split("?")[0] === `/companies/${company.id}/logo`
      ? company.logo_url
      : null;
  const showLogo = logoUrl && failedLogo !== logoUrl;
  const goHome = (event: React.MouseEvent<Element>) => {
    setDrawerOpen(false);
    if (
      currentPath === "/dashboard" &&
      !event.ctrlKey &&
      !event.metaKey &&
      !event.shiftKey &&
      !event.altKey
    ) {
      event.preventDefault();
      router.get(
        "/dashboard",
        {},
        { preserveState: false, preserveScroll: false },
      );
    }
  };

  const visibleNavItems = ALL_NAV_ITEMS.map((item, index) => {
    const customConfig = cfg.find((c) => c.href === item.href);
    return {
      ...item,
      label: customConfig?.label || item.label,
      visible: customConfig?.visible !== false,
      order: customConfig?.order ?? index,
    };
  })
    .filter((item) => {
      if (!item.visible) return false;
      const hasPerm =
        item.permission === "" || userPermissions.includes(item.permission);
      if (!hasPerm) return false;
      if (experienceMode === "simple" && !item.simpleAllowed) return false;
      return true;
    })
    .sort((a, b) => a.order - b.order);

  return (
    <div className="tsl-shell">
      {/* Offline Status Banner */}
      {!isOnline && (
        <div className="offline-banner">
          <WifiOff size={14} />
          <span>
            You are currently offline. Ledger modifications require an active
            connection.
          </span>
        </div>
      )}

      {/* Desktop / Drawer Sidebar */}
      {drawerOpen && (
        <button
          type="button"
          className="tsl-drawer-backdrop"
          aria-label="Close navigation"
          onClick={closeDrawer}
          tabIndex={-1}
        />
      )}
      <aside
        ref={navigationRef}
        id="tsl-navigation"
        className={`tsl-sidebar ${drawerOpen ? "drawer-open" : ""}`}
        aria-label="Company navigation"
      >
        <Link
          href="/dashboard"
          className="tsl-brand"
          onClick={goHome}
          aria-label={`${company?.name || "TSL Business"} — Dashboard`}
        >
          <div className="tsl-brand-title">
            {showLogo ? (
              <img
                src={logoUrl}
                alt=""
                className="tsl-company-logo"
                onError={() => setFailedLogo(logoUrl)}
              />
            ) : (
              <img
                src="/brand/tsl-emblem.png"
                alt=""
                className="tsl-company-logo tsl-brand-emblem"
              />
            )}
            <span className="tsl-brand-name">
              {company?.name || "TSL Business"}
            </span>
          </div>
        </Link>
        <button
          type="button"
          className="tsl-drawer-close tsl-btn-icon"
          onClick={closeDrawer}
          aria-label="Close navigation menu"
        >
          <X size={20} />
        </button>

        <nav
          className="tsl-nav-group"
          aria-label="Main Navigation"
          tabIndex={0}
        >
          <div className="tsl-nav-heading">Main Modules</div>
          {visibleNavItems.map((item) => {
            const Icon = item.icon;
            const isActive =
              item.href === "/dashboard"
                ? currentPath === "/dashboard" || currentPath === "/"
                : currentPath.startsWith(item.href);

            return (
              <Link
                key={item.href}
                href={item.href}
                className={`tsl-nav-link ${isActive ? "active" : ""}`}
                aria-current={isActive ? "page" : undefined}
                onClick={() => setDrawerOpen(false)}
              >
                <Icon size={18} />
                <span>{item.label}</span>
              </Link>
            );
          })}
        </nav>
      </aside>

      {/* Main Content Area */}
      <div className="tsl-main" inert={drawerOpen ? true : undefined}>
        {/* Sticky Top Header */}
        <header className="tsl-header">
          <div className="tsl-header-left">
            <button
              type="button"
              ref={navigationButtonRef}
              className="tsl-btn-icon tsl-navigation-toggle"
              onClick={() => setDrawerOpen(!drawerOpen)}
              aria-label="Toggle navigation menu"
              aria-expanded={drawerOpen}
              aria-controls="tsl-navigation"
            >
              {drawerOpen ? <X size={20} /> : <Menu size={20} />}
            </button>
          </div>

          <div className="tsl-header-right">
            {/* Company Switcher */}
            {companies && companies.length > 1 && (
              <label className="tsl-company-switcher">
                <span>Company</span>
                <select
                  className="tsl-company-select"
                  value={company?.id || ""}
                  onChange={(e) => handleCompanySwitch(e.target.value)}
                  aria-label="Switch active company"
                  title="Switch between separate company books"
                >
                  {companies.map((c) => (
                    <option key={c.id} value={c.id}>
                      {c.name}
                    </option>
                  ))}
                </select>
              </label>
            )}

            {/* Theme Toggle Button */}
            <button
              type="button"
              className="tsl-btn-icon"
              onClick={toggleTheme}
              title={`Theme: ${theme}. Choose ${theme === "light" ? "dark" : theme === "dark" ? "system" : "light"}`}
              aria-label="Toggle theme"
            >
              {effectiveTheme === "light" ? (
                <Moon size={18} />
              ) : (
                <Sun size={18} />
              )}
            </button>

            {/* User Dropdown */}
            <div
              className="tsl-user-menu"
              ref={userMenuRef}
              onBlur={(event) => {
                if (
                  event.relatedTarget &&
                  !event.currentTarget.contains(event.relatedTarget as Node)
                )
                  setUserDropdownOpen(false);
              }}
            >
              <button
                type="button"
                ref={userButtonRef}
                className="tsl-user-badge"
                onClick={() => setUserDropdownOpen(!userDropdownOpen)}
                aria-label="Open user menu"
                aria-expanded={userDropdownOpen}
                aria-controls="tsl-account-actions"
              >
                <div className="tsl-avatar-circle">
                  {(auth.user?.display_name || auth.user?.name || "U")
                    .charAt(0)
                    .toUpperCase()}
                </div>
                <span>{auth.user?.display_name || auth.user?.name}</span>
                <ChevronDown size={14} className="text-muted" />
              </button>

              {userDropdownOpen && (
                <div
                  ref={dropdownRef}
                  id="tsl-account-actions"
                  className="tsl-user-dropdown"
                  role="group"
                  aria-label="Account actions"
                >
                  <Link
                    href="/profile"
                    onClick={() => setUserDropdownOpen(false)}
                  >
                    <User size={15} />
                    Profile & Preferences
                  </Link>
                  {userPermissions.includes("settings.manage") && (
                    <Link
                      href="/admin/settings"
                      onClick={() => closeUserMenu()}
                    >
                      <Settings size={15} />
                      Settings
                    </Link>
                  )}
                  {userPermissions.includes("audit.view") && (
                    <Link href="/admin/audit" onClick={() => closeUserMenu()}>
                      Audit Trail
                    </Link>
                  )}
                  {auth.platform_audit && (
                    <Link href="/platform/audit" onClick={() => closeUserMenu()}>
                      Platform Audit Trail
                    </Link>
                  )}
                  {userPermissions.some((permission) =>
                    [
                      "portability.export_own",
                      "portability.export_user",
                      "portability.export_company",
                      "portability.inspect",
                      "portability.view_report",
                    ].includes(permission),
                  ) && (
                    <Link
                      href="/admin/settings/portability"
                      onClick={() => closeUserMenu()}
                    >
                      <DownloadIcon size={15} />
                      Backup & Data Portability
                    </Link>
                  )}
                  <Link href="/help" onClick={() => closeUserMenu()}>
                    <CircleHelp size={15} />
                    Help & Tutorials
                  </Link>
                  <button
                    type="button"
                    onClick={() => {
                      setUserDropdownOpen(false);
                      toggleExperienceMode();
                    }}
                  >
                    <Sparkles size={15} />
                    Switch to{" "}
                    {experienceMode === "simple" ? "Professional" : "Simple"}
                  </button>
                  <hr
                    style={{
                      border: "none",
                      borderTop: "1px solid var(--tsl-border)",
                      margin: "4px 0",
                    }}
                  />
                  <button
                    type="button"
                    onClick={() => {
                      closeUserMenu();
                      router.post("/logout");
                    }}
                    className="text-danger"
                  >
                    <LogOut size={15} />
                    Sign Out
                  </button>
                </div>
              )}
            </div>
          </div>
        </header>

        {/* Content Canvas */}
        <main className="tsl-content">
          <ErrorSummary errors={errors} />
          {/* Flash Messages */}
          {flash?.success && (
            <div className="flash-banner success" role="status">
              <CheckCircle2 size={18} />
              <span>{flash.success}</span>
            </div>
          )}
          {flash?.error && (
            <div className="flash-banner error" role="alert">
              <AlertCircle size={18} />
              <span>{flash.error}</span>
            </div>
          )}

          {children}
        </main>
      </div>

      {/* Mobile Bottom Navigation (< 640px) */}
      <nav
        className={`mobile-bottom-nav${drawerOpen ? " navigation-hidden" : ""}`}
        aria-label="Mobile Navigation"
        inert={drawerOpen ? true : undefined}
      >
        {visibleNavItems
          .filter((item) =>
            [
              "/dashboard",
              "/transactions",
              "/documents/invoice",
              "/reports",
            ].includes(item.href),
          )
          .map((item) => (
            <Link
              key={item.href}
              href={item.href}
              className={`mobile-nav-item ${currentPath === item.href ? "active" : ""}`}
            >
              <item.icon size={18} />
              <span>
                {item.href === "/dashboard"
                  ? "Home"
                  : item.href === "/transactions"
                    ? "Income"
                    : item.href === "/documents/invoice"
                      ? "Sales"
                      : "Reports"}
              </span>
            </Link>
          ))}
        <button
          type="button"
          className="mobile-nav-item"
          onClick={() => setDrawerOpen(true)}
          style={{
            background: "transparent",
            border: "none",
            cursor: "pointer",
          }}
        >
          <Menu size={18} />
          <span>More</span>
        </button>
      </nav>
    </div>
  );
}
