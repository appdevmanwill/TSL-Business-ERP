import React, { useEffect, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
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
} from 'lucide-react';
import { SharedProps } from '../types';
import { ErrorSummary } from '@/Components/UI';

interface NavItem {
  href: string;
  label: string;
  icon: React.ComponentType<{ size?: number; className?: string }>;
  permission: string;
  simpleAllowed: boolean;
}

const ALL_NAV_ITEMS: NavItem[] = [
  { href: '/dashboard', label: 'Dashboard', icon: LayoutDashboard, permission: 'dashboard.view', simpleAllowed: true },
  { href: '/transactions', label: 'Income & Expenses', icon: WalletCards, permission: 'transactions.view', simpleAllowed: true },
  { href: '/documents/invoice', label: 'Sales & Invoices', icon: ReceiptText, permission: 'documents.view', simpleAllowed: true },
  { href: '/documents/bill', label: 'Bills & Purchases', icon: ShoppingCart, permission: 'documents.view', simpleAllowed: true },
  { href: '/payments', label: 'Payments & Allocations', icon: WalletCards, permission: 'payments.view', simpleAllowed: true },
  { href: '/banking', label: 'Banking & Cash', icon: Landmark, permission: 'banking.view', simpleAllowed: true },
  { href: '/accounting', label: 'Accounting Core', icon: BookOpen, permission: 'accounting.view', simpleAllowed: false },
  { href: '/accounting/close', label: 'Financial Close', icon: FileCheck2, permission: 'periods.manage', simpleAllowed: false },
  { href: '/reports', label: 'Reports & Statements', icon: BarChart3, permission: 'reports.view', simpleAllowed: true },
  { href: '/migration', label: 'Migration Studio', icon: Upload, permission: 'migration.view', simpleAllowed: false },
  { href: '/projects', label: 'Projects', icon: FolderKanban, permission: 'projects.view', simpleAllowed: true },
  { href: '/assets', label: 'Fixed Assets', icon: Boxes, permission: 'assets.view', simpleAllowed: false },
  { href: '/tax', label: 'Tax & Compliance', icon: Calculator, permission: 'tax.view', simpleAllowed: false },
  { href: '/contacts', label: 'Contacts', icon: Users, permission: 'contacts.view', simpleAllowed: true },
  { href: '/ai', label: 'AI Assistant', icon: Bot, permission: 'ai.chat', simpleAllowed: true },
  { href: '/admin/users', label: 'Users & Roles', icon: ShieldCheck, permission: 'users.manage', simpleAllowed: false },
  { href: '/admin/settings', label: 'Settings', icon: Settings, permission: 'settings.manage', simpleAllowed: false },
];

export default function AppLayout({ children }: { children: React.ReactNode }) {
  const { auth, company, companies, flash, menuConfig, errors } = usePage<SharedProps>().props;

  const [drawerOpen, setDrawerOpen] = useState(false);
  const [userDropdownOpen, setUserDropdownOpen] = useState(false);
  const [isOnline, setIsOnline] = useState(true);

  // Theme management: light / dark / system
  const preferenceTheme = auth.user?.preferences?.theme || 'system';
  const [theme, setTheme] = useState<'light' | 'dark' | 'system'>(preferenceTheme);
  const [systemDark, setSystemDark] = useState(() => typeof window !== 'undefined' && window.matchMedia('(prefers-color-scheme: dark)').matches);
  const effectiveTheme = theme === 'system' ? (systemDark ? 'dark' : 'light') : theme;
  useEffect(() => setTheme(preferenceTheme), [preferenceTheme, auth.user?.id]);
  useEffect(() => {
    const media = window.matchMedia('(prefers-color-scheme: dark)');
    const changed = () => setSystemDark(media.matches);
    changed(); media.addEventListener('change', changed);
    return () => media.removeEventListener('change', changed);
  }, []);

  useEffect(() => {
    document.documentElement.dataset.theme = effectiveTheme;
  }, [effectiveTheme]);

  // Online / Offline monitor for PWA
  useEffect(() => {
    const handleOnline = () => setIsOnline(true);
    const handleOffline = () => setIsOnline(false);
    window.addEventListener('online', handleOnline);
    window.addEventListener('offline', handleOffline);
    setIsOnline(navigator.onLine);
    return () => {
      window.removeEventListener('online', handleOnline);
      window.removeEventListener('offline', handleOffline);
    };
  }, []);

  const currentPath = typeof window !== 'undefined' ? window.location.pathname : '';
  const experienceMode = auth.user?.preferences?.experience_mode || 'professional';

  // Toggle Experience Mode
  const toggleExperienceMode = () => {
    const nextMode = experienceMode === 'simple' ? 'professional' : 'simple';
    router.put(
      '/profile',
      {
        name: auth.user?.name,
        username: auth.user?.username,
        email: auth.user?.email,
        experience_mode: nextMode,
      },
      { preserveScroll: true }
    );
  };

  const toggleTheme = () => {
    const next = theme === 'light' ? 'dark' : theme === 'dark' ? 'system' : 'light';
    setTheme(next);
    router.put('/profile', {
      name:auth.user?.name, username:auth.user?.username, email:auth.user?.email, theme:next,
    }, {preserveScroll:true});
  };

  const handleCompanySwitch = (companyId: string) => {
    if (!companyId) return;
    router.post(`/companies/${companyId}/switch`);
  };

  // Filter allowed navigation links
  const userPermissions = auth.permissions || [];
  const cfg = menuConfig || [];

  const visibleNavItems = ALL_NAV_ITEMS.map((item, index) => {
    const customConfig = cfg.find(c => c.href === item.href);
    return {
      ...item,
      label: customConfig?.label || item.label,
      visible: customConfig?.visible !== false,
      order: customConfig?.order ?? index,
    };
  })
    .filter(item => {
      if (!item.visible) return false;
      const hasPerm = userPermissions.includes(item.permission);
      if (!hasPerm) return false;
      if (experienceMode === 'simple' && !item.simpleAllowed) return false;
      return true;
    })
    .sort((a, b) => a.order - b.order);

  return (
    <div className="tsl-shell">
      {/* Offline Status Banner */}
      {!isOnline && (
        <div className="offline-banner">
          <WifiOff size={14} />
          <span>You are currently offline. Ledger modifications require an active connection.</span>
        </div>
      )}

      {/* Desktop / Drawer Sidebar */}
      <aside id="tsl-navigation" className={`tsl-sidebar ${drawerOpen ? 'drawer-open' : ''}`}>
        <div className="tsl-brand">
          <div className="tsl-brand-title">
            <span style={{ fontSize: 20 }}>â–¥</span>
            <span>TSL Business</span>
          </div>
          <span className="tsl-brand-badge">
            {experienceMode === 'simple' ? 'Simple View' : 'Professional Accounting'}
          </span>
        </div>

        <nav className="tsl-nav-group" aria-label="Main Navigation">
          <div className="tsl-nav-heading">Main Modules</div>
          {visibleNavItems.map(item => {
            const Icon = item.icon;
            const isActive =
              item.href === '/dashboard'
                ? currentPath === '/dashboard' || currentPath === '/'
                : currentPath.startsWith(item.href);

            return (
              <Link
                key={item.href}
                href={item.href}
                className={`tsl-nav-link ${isActive ? 'active' : ''}`}
                onClick={() => setDrawerOpen(false)}
              >
                <Icon size={18} />
                <span>{item.label}</span>
              </Link>
            );
          })}
        </nav>

        <div className="tsl-sidebar-footer">
          <button
            type="button"
            onClick={toggleExperienceMode}
            className={`tsl-exp-toggle ${experienceMode === 'simple' ? 'simple' : 'pro'}`}
            title="Switch between Simple Mode and Professional Double-Entry Mode"
          >
            <Sparkles size={12} />
            <span>Mode: {experienceMode === 'simple' ? 'Simple' : 'Professional'}</span>
          </button>
        </div>
      </aside>

      {/* Main Content Area */}
      <div className="tsl-main">
        {/* Sticky Top Header */}
        <header className="tsl-header">
          <div className="tsl-header-left">
            <button
              type="button"
              className="tsl-btn-icon"
              onClick={() => setDrawerOpen(!drawerOpen)}
              aria-label="Toggle navigation menu"
              aria-expanded={drawerOpen}
              aria-controls="tsl-navigation"
            >
              {drawerOpen ? <X size={20} /> : <Menu size={20} />}
            </button>

            <div className="tsl-search-bar">
              <span className="text-muted">âŒ•</span>
              <input
                type="text"
                placeholder="Global search is not available yet"
                aria-label="Global search unavailable"
                disabled
              />
            </div>
          </div>

          <div className="tsl-header-right">
            {/* Experience Mode Toggle */}
            <button
              type="button"
              onClick={toggleExperienceMode}
              className={`tsl-exp-toggle ${experienceMode === 'simple' ? 'simple' : 'pro'}`}
            >
              <Sparkles size={12} />
              <span>{experienceMode === 'simple' ? 'Simple' : 'Pro Mode'}</span>
            </button>

            {/* Company Switcher */}
            {companies && companies.length > 0 && (
              <select
                className="tsl-company-select"
                value={company?.id || ''}
                onChange={e => handleCompanySwitch(e.target.value)}
                aria-label="Switch active company"
              >
                {companies.map(c => (
                  <option key={c.id} value={c.id}>
                    {c.name}
                  </option>
                ))}
              </select>
            )}

            {/* Theme Toggle Button */}
            <button
              type="button"
              className="tsl-btn-icon"
              onClick={toggleTheme}
              title={`Theme: ${theme}. Choose ${theme === 'light' ? 'dark' : theme === 'dark' ? 'system' : 'light'}`}
              aria-label="Toggle theme"
            >
              {effectiveTheme === 'light' ? <Moon size={18} /> : <Sun size={18} />}
            </button>

            {/* User Dropdown */}
            <div className="tsl-user-menu">
              <button
                type="button"
                className="tsl-user-badge"
                onClick={() => setUserDropdownOpen(!userDropdownOpen)}
                aria-label="Open user menu"
                aria-expanded={userDropdownOpen}
              >
                <div className="tsl-avatar-circle">
                  {(auth.user?.display_name || auth.user?.name || 'U').charAt(0).toUpperCase()}
                </div>
                <span>{auth.user?.display_name || auth.user?.name}</span>
                <ChevronDown size={14} className="text-muted" />
              </button>

              {userDropdownOpen && (
                <div
                  className="tsl-user-dropdown"
                  onMouseLeave={() => setUserDropdownOpen(false)}
                >
                  <Link
                    href="/profile"
                    onClick={() => setUserDropdownOpen(false)}
                  >
                    <User size={15} />
                    Profile & Preferences
                  </Link>
                  <button
                    type="button"
                    onClick={() => {
                      setUserDropdownOpen(false);
                      toggleExperienceMode();
                    }}
                  >
                    <Sparkles size={15} />
                    Switch to {experienceMode === 'simple' ? 'Professional' : 'Simple'}
                  </button>
                  <hr style={{ border: 'none', borderTop: '1px solid var(--tsl-border)', margin: '4px 0' }} />
                  <button
                    type="button"
                    onClick={() => router.post('/logout')}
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
      <nav className="mobile-bottom-nav" aria-label="Mobile Navigation">
        {visibleNavItems.filter(item => ['/dashboard','/transactions','/documents/invoice','/reports'].includes(item.href)).map(item => <Link key={item.href} href={item.href} className={`mobile-nav-item ${currentPath === item.href ? 'active' : ''}`}><item.icon size={18}/><span>{item.href === '/dashboard' ? 'Home' : item.href === '/transactions' ? 'Income' : item.href === '/documents/invoice' ? 'Sales' : 'Reports'}</span></Link>)}
        <button
          type="button"
          className="mobile-nav-item"
          onClick={() => setDrawerOpen(true)}
          style={{ background: 'transparent', border: 'none', cursor: 'pointer' }}
        >
          <Menu size={18} />
          <span>More</span>
        </button>
      </nav>
    </div>
  );
}
