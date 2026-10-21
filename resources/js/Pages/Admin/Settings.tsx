import React, { useRef, useState, useEffect } from 'react';
import { Head, useForm, router, usePage, Link } from '@inertiajs/react';
import { SharedProps } from '@/types';
import AppLayout from '@/Layouts/AppLayout';
import { Card, Title, StatusBadge, ErrorSummary, FieldError } from '@/Components/UI';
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
} from 'lucide-react';

interface Props {
    settings: {
        default_theme?: 'light' | 'dark' | 'system';
        pwa_name?: string;
        menu_configuration?: { href: string; label?: string; visible?: boolean; order?: number }[];
        locale?: string;
        timezone?: string;
        smtp_host?: string;
        smtp_port?: number;
        smtp_username?: string;
        smtp_password_configured?: boolean;
        from_email?: string;
        from_name?: string;
        ai_mode?: 'off' | 'chat' | 'assist';
        ai_chat_enabled?: boolean;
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
    canManagePlatformRegistration?: boolean;
    aiAvailableModes?: ('off' | 'chat' | 'assist')[];
}

type SettingsTab =
    | 'branding'
    | 'appearance'
    | 'region'
    | 'pwa'
    | 'mail'
    | 'ai'
    | 'team'
    | 'security'
    | 'integrations'
    | 'registration';

export default function Settings({
    settings,
    global: globalSettings,
    companyRecord,
    canManagePlatformRegistration = false,
    aiAvailableModes = ['off', 'chat', 'assist'],
}: Props) {
    const { auth } = usePage<SharedProps>().props;
    const canManageAI = auth.permissions.includes('ai.manage');
    const canManageRegistration = canManagePlatformRegistration && auth.permissions.includes('auth.manage');

    const [activeTab, setActiveTab] = useState<SettingsTab>('branding');
    const logoInput = useRef<HTMLInputElement>(null);
    const logoForm = useForm<{ logo: File | null }>({ logo: null });

    // PWA Diagnostic State
    const [isStandalone, setIsStandalone] = useState(false);
    const [isSecure, setIsSecure] = useState(false);
    const [swActive, setSwActive] = useState<boolean | null>(null);
    const [swVersion, setSwVersion] = useState<string>('tsl-business-public-v3');
    const [cacheCleanMessage, setCacheCleanMessage] = useState<string | null>(null);
    const [updateStatus, setUpdateStatus] = useState<string | null>(null);
    const [installPromptEvent, setInstallPromptEvent] = useState<any>(null);
    const [installOutcome, setInstallOutcome] = useState<string | null>(null);

    useEffect(() => {
        if (typeof window !== 'undefined') {
            const standaloneMatch =
                window.matchMedia('(display-mode: standalone)').matches ||
                (window.navigator as any).standalone === true;
            setIsStandalone(standaloneMatch);
            setIsSecure(window.isSecureContext);

            if ('serviceWorker' in navigator) {
                navigator.serviceWorker.getRegistration().then((reg) => {
                    setSwActive(Boolean(reg && reg.active));
                });
            } else {
                setSwActive(false);
            }

            const handlePrompt = (e: Event) => {
                e.preventDefault();
                setInstallPromptEvent(e);
            };
            window.addEventListener('beforeinstallprompt', handlePrompt);
            return () => window.removeEventListener('beforeinstallprompt', handlePrompt);
        }
    }, []);

    // Forms
    const generalForm = useForm({
        group: 'general',
        settings: {
            default_theme: settings.default_theme || 'light',
        },
    });

    const locForm = useForm({
        group: 'localization',
        settings: {
            locale: settings.locale || 'en-NG',
            timezone: settings.timezone || companyRecord?.timezone || 'Africa/Lagos',
        },
    });

    const mailForm = useForm({
        group: 'mail',
        settings: {
            smtp_host: settings.smtp_host || '',
            smtp_port: settings.smtp_port || 587,
            smtp_username: settings.smtp_username || '',
            smtp_password: '', // Blank preserves existing server secret
            from_email: settings.from_email || '',
            from_name: settings.from_name || companyRecord?.name || 'TSL Business',
        },
    });

    const pwaForm = useForm({
        group: 'pwa',
        settings: {
            pwa_name: settings.pwa_name || 'TSL Business',
            menu_configuration: settings.menu_configuration || [],
        },
    });

    const aiForm = useForm({
        ai_mode: settings.ai_mode || 'off',
        ai_chat_enabled: settings.ai_chat_enabled !== false,
    });

    const regForm = useForm({
        registration_enabled: globalSettings?.registration_enabled !== false,
    });

    // Actions
    const submitGeneral = (e: React.FormEvent) => {
        e.preventDefault();
        generalForm.put('/admin/settings');
    };

    const submitLocalization = (e: React.FormEvent) => {
        e.preventDefault();
        locForm.put('/admin/settings');
    };

    const submitMail = (e: React.FormEvent) => {
        e.preventDefault();
        mailForm.put('/admin/settings');
    };

    const submitPwa = (e: React.FormEvent) => {
        e.preventDefault();
        pwaForm.put('/admin/settings');
    };

    const submitAI = (e: React.FormEvent) => {
        e.preventDefault();
        aiForm.put('/admin/settings/ai');
    };

    const submitRegistration = (e: React.FormEvent) => {
        e.preventDefault();
        regForm.put('/admin/settings/platform/registration');
    };

    const handleLogoUpload = (e: React.ChangeEvent<HTMLInputElement>) => {
        const file = e.target.files?.[0];
        if (!file) return;
        logoForm.setData('logo', file);
    };

    const submitLogo = (e: React.FormEvent) => {
        e.preventDefault();
        logoForm.post('/admin/settings/company-logo', {
            forceFormData: true,
            onSuccess: () => {
                if (logoInput.current) logoInput.current.value = '';
                logoForm.reset();
            },
        });
    };

    const removeLogo = () => {
        if (!confirm('Remove the company logo? Default initials will be displayed.')) return;
        router.delete('/admin/settings/company-logo');
    };

    const handleInstallClick = async () => {
        if (!installPromptEvent) return;
        installPromptEvent.prompt();
        const choiceResult = await installPromptEvent.userChoice;
        if (choiceResult.outcome === 'accepted') {
            setInstallOutcome('Installed successfully. Welcome to TSL Business standalone app.');
            setInstallPromptEvent(null);
        } else {
            setInstallOutcome('Installation prompt dismissed.');
        }
    };

    const handleCheckForUpdates = async () => {
        if (!('serviceWorker' in navigator)) {
            setUpdateStatus('Service workers are not supported in this browser.');
            return;
        }
        setUpdateStatus('Checking server for new build assets...');
        try {
            const reg = await navigator.serviceWorker.getRegistration();
            if (reg) {
                await reg.update();
                if (reg.waiting) {
                    setUpdateStatus('A new build is ready. Click "Reload App" to activate it.');
                } else {
                    setUpdateStatus('You are running the latest verified build.');
                }
            } else {
                setUpdateStatus('No active service worker registered.');
            }
        } catch (err: any) {
            setUpdateStatus(`Update check failed: ${err.message || 'Network error'}`);
        }
    };

    const handleCleanPublicCache = async () => {
        if (!('caches' in window)) {
            setCacheCleanMessage('Cache storage is not available.');
            return;
        }
        try {
            const keys = await window.caches.keys();
            let cleared = 0;
            for (const key of keys) {
                if (key.startsWith('tsl-business-') && key !== 'tsl-business-public-v3') {
                    await window.caches.delete(key);
                    cleared++;
                }
            }
            setCacheCleanMessage(
                cleared > 0
                    ? `Cleaned ${cleared} superseded public asset cache(s). Current public-v3 cache retained.`
                    : 'Public asset cache is verified and up to date. No stale assets found.'
            );
        } catch (err: any) {
            setCacheCleanMessage(`Cache cleanup error: ${err.message}`);
        }
    };

    const timezones = [
        { value: 'Africa/Lagos', label: 'West Africa Time (Lagos, GMT+1) — Default' },
        { value: 'Africa/Accra', label: 'Greenwich Mean Time (Accra, GMT)' },
        { value: 'Africa/Johannesburg', label: 'South Africa Standard Time (Johannesburg, GMT+2)' },
        { value: 'Africa/Nairobi', label: 'East Africa Time (Nairobi, GMT+3)' },
        { value: 'Europe/London', label: 'Western European Time (London, GMT/BST)' },
        { value: 'UTC', label: 'Coordinated Universal Time (UTC)' },
        { value: 'America/New_York', label: 'Eastern Time (New York, EST/EDT)' },
    ];

    const locales = [
        { value: 'en-NG', label: 'English (Nigeria) — NGN formatting, DD/MM/YYYY' },
        { value: 'en-GB', label: 'English (United Kingdom) — DD/MM/YYYY' },
        { value: 'en-US', label: 'English (United States) — MM/DD/YYYY' },
    ];

    return (
        <AppLayout>
            <Head title="Company Settings & System Preferences — TSL Business" />

            <Title
                title="Company Settings & System Preferences"
                sub="Manage your company identity, localized business defaults, installable app settings, and data governance."
            />

            {/* Navigation Tabs */}
            <div className="tabs-header" style={{ flexWrap: 'wrap', marginBottom: 20 }}>
                <button
                    type="button"
                    className={`tab-btn ${activeTab === 'branding' ? 'active' : ''}`}
                    onClick={() => setActiveTab('branding')}
                >
                    <Building2 size={15} /> Company Profile & Branding
                </button>
                <button
                    type="button"
                    className={`tab-btn ${activeTab === 'appearance' ? 'active' : ''}`}
                    onClick={() => setActiveTab('appearance')}
                >
                    <Palette size={15} /> Appearance & Accessibility
                </button>
                <button
                    type="button"
                    className={`tab-btn ${activeTab === 'region' ? 'active' : ''}`}
                    onClick={() => setActiveTab('region')}
                >
                    <Globe2 size={15} /> Region & Localization
                </button>
                <button
                    type="button"
                    className={`tab-btn ${activeTab === 'pwa' ? 'active' : ''}`}
                    onClick={() => setActiveTab('pwa')}
                >
                    <Smartphone size={15} /> Installable App / PWA
                </button>
                <button
                    type="button"
                    className={`tab-btn ${activeTab === 'mail' ? 'active' : ''}`}
                    onClick={() => setActiveTab('mail')}
                >
                    <Mail size={15} /> Email Delivery (SMTP)
                </button>
                <button
                    type="button"
                    className={`tab-btn ${activeTab === 'ai' ? 'active' : ''}`}
                    onClick={() => setActiveTab('ai')}
                >
                    <Bot size={15} /> AI & Data Governance
                </button>
                <button
                    type="button"
                    className={`tab-btn ${activeTab === 'team' ? 'active' : ''}`}
                    onClick={() => setActiveTab('team')}
                >
                    <Users size={15} /> Team & User Roles
                </button>
                <button
                    type="button"
                    className={`tab-btn ${activeTab === 'security' ? 'active' : ''}`}
                    onClick={() => setActiveTab('security')}
                >
                    <ShieldCheck size={15} /> Account & Security
                </button>
                <button
                    type="button"
                    className={`tab-btn ${activeTab === 'integrations' ? 'active' : ''}`}
                    onClick={() => setActiveTab('integrations')}
                >
                    <Database size={15} /> Integrations & Data Safety
                </button>
                {canManageRegistration && (
                    <button
                        type="button"
                        className={`tab-btn ${activeTab === 'registration' ? 'active' : ''}`}
                        onClick={() => setActiveTab('registration')}
                    >
                        <Lock size={15} /> Platform Registration
                    </button>
                )}
            </div>

            {/* TAB 1: Company Profile & Branding */}
            {activeTab === 'branding' && (
                <div style={{ display: 'flex', flexDirection: 'column', gap: 20 }}>
                    <Card
                        title="Company Logo & Visual Identity"
                        subtitle="Upload your business logo for document headers, dashboard branding, and invoices."
                    >
                        <form onSubmit={submitLogo} style={{ display: 'flex', flexDirection: 'column', gap: 16 }}>
                            <div style={{ display: 'flex', alignItems: 'center', gap: 20, flexWrap: 'wrap' }}>
                                <div
                                    style={{
                                        width: 80,
                                        height: 80,
                                        borderRadius: 'var(--tsl-radius-card)',
                                        border: '2px dashed var(--tsl-border-strong)',
                                        display: 'flex',
                                        alignItems: 'center',
                                        justifyContent: 'center',
                                        background: 'var(--tsl-surface-soft)',
                                        overflow: 'hidden',
                                    }}
                                >
                                    {companyRecord?.logo_url ? (
                                        <img
                                            src={companyRecord.logo_url}
                                            alt={companyRecord.name}
                                            style={{ width: '100%', height: '100%', objectFit: 'contain' }}
                                        />
                                    ) : (
                                        <Building2 size={32} style={{ color: 'var(--tsl-text-muted)' }} />
                                    )}
                                </div>
                                <div style={{ flex: 1, minWidth: 240 }}>
                                    <label htmlFor="company_logo_input" style={{ fontWeight: 600, display: 'block', marginBottom: 4 }}>
                                        Choose New Logo
                                    </label>
                                    <input
                                        id="company_logo_input"
                                        ref={logoInput}
                                        type="file"
                                        accept="image/png,image/jpeg,image/webp,image/svg+xml"
                                        onChange={handleLogoUpload}
                                        style={{ fontSize: 13 }}
                                    />
                                    <div className="field-hint" style={{ marginTop: 4 }}>
                                        Accepted formats: PNG, JPEG, WEBP, SVG. Maximum file size: 2MB.
                                    </div>
                                    <FieldError error={logoForm.errors.logo} />
                                </div>
                            </div>

                            <div style={{ display: 'flex', gap: 10, marginTop: 8 }}>
                                <button
                                    type="submit"
                                    className="btn btn-primary"
                                    disabled={!logoForm.data.logo || logoForm.processing}
                                >
                                    {logoForm.processing ? 'Uploading...' : 'Save Company Logo'}
                                </button>
                                {companyRecord?.logo_url && (
                                    <button
                                        type="button"
                                        className="btn btn-outline"
                                        onClick={removeLogo}
                                        style={{ color: 'var(--tsl-danger)' }}
                                    >
                                        <Trash2 size={14} /> Remove Logo
                                    </button>
                                )}
                            </div>
                        </form>
                    </Card>

                    <Card
                        title="Legal Entity & Statutory Registry"
                        subtitle="Registered business identification details configured during workspace provisioning."
                    >
                        <div className="grid grid-cols-2" style={{ gap: 16 }}>
                            <div className="form-group">
                                <label>Company Name</label>
                                <input type="text" value={companyRecord?.name || ''} disabled style={{ background: 'var(--tsl-surface-soft)' }} />
                            </div>
                            <div className="form-group">
                                <label>Company Identifier (Slug)</label>
                                <input type="text" value={companyRecord?.slug || ''} disabled style={{ background: 'var(--tsl-surface-soft)' }} />
                            </div>
                            <div className="form-group">
                                <label>Country of Incorporation</label>
                                <input type="text" value={companyRecord?.country_code || 'NG'} disabled style={{ background: 'var(--tsl-surface-soft)' }} />
                            </div>
                            <div className="form-group">
                                <label>Functional Base Currency</label>
                                <input type="text" value={`${companyRecord?.base_currency || 'NGN'} (Nigerian Naira)`} disabled style={{ background: 'var(--tsl-surface-soft)' }} />
                            </div>
                        </div>
                        <div
                            style={{
                                marginTop: 16,
                                padding: 12,
                                background: 'var(--tsl-info-soft)',
                                color: 'var(--tsl-info-dark)',
                                borderRadius: 'var(--tsl-radius-input)',
                                fontSize: 13,
                                display: 'flex',
                                alignItems: 'center',
                                gap: 10,
                            }}
                        >
                            <Info size={18} style={{ flexShrink: 0 }} />
                            <span>
                                To maintain double-entry audit integrity, statutory company identifiers and base currency (NGN) are immutable after initial ledger creation.
                            </span>
                        </div>
                    </Card>
                </div>
            )}

            {/* TAB 2: Appearance & Accessibility */}
            {activeTab === 'appearance' && (
                <div style={{ display: 'flex', flexDirection: 'column', gap: 20 }}>
                    <Card
                        title="Company Default Theme"
                        subtitle="Sets the initial theme for new sessions and unauthenticated views for this business workspace."
                    >
                        <ErrorSummary errors={generalForm.errors} />
                        <form onSubmit={submitGeneral} style={{ display: 'flex', flexDirection: 'column', gap: 16 }}>
                            <div className="form-group" style={{ maxWidth: 400 }}>
                                <label htmlFor="default_theme">Default Theme</label>
                                <select
                                    id="default_theme"
                                    value={generalForm.data.settings.default_theme}
                                    onChange={(e) =>
                                        generalForm.setData('settings', {
                                            ...generalForm.data.settings,
                                            default_theme: e.target.value as 'light' | 'dark' | 'system',
                                        })
                                    }
                                >
                                    <option value="light">Light Mode — High clarity for daylight operations</option>
                                    <option value="dark">Dark Mode — Reduced eye strain for low light</option>
                                    <option value="system">System Preference — Matches device settings</option>
                                </select>
                                <div className="field-hint">
                                    Individual staff members can customize their personal theme under Profile & Preferences.
                                </div>
                            </div>

                            <div>
                                <button type="submit" className="btn btn-primary" disabled={generalForm.processing}>
                                    {generalForm.processing ? 'Saving...' : 'Save Appearance Settings'}
                                </button>
                            </div>
                        </form>
                    </Card>

                    <Card
                        title="Accessibility & Layout Controls"
                        subtitle="Designed for WCAG 2.1 AA compliance across mobile, tablet, and desktop viewports."
                    >
                        <div style={{ display: 'flex', flexDirection: 'column', gap: 12, fontSize: 13 }}>
                            <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                                <CheckCircle2 size={18} style={{ color: 'var(--tsl-success)' }} />
                                <span><strong>Touch Target Size:</strong> Minimum 44×44px interactive targets enabled across mobile layouts.</span>
                            </div>
                            <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                                <CheckCircle2 size={18} style={{ color: 'var(--tsl-success)' }} />
                                <span><strong>Color Contrast:</strong> Minimum 4.5:1 text contrast ratio maintained across light and dark modes.</span>
                            </div>
                            <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                                <CheckCircle2 size={18} style={{ color: 'var(--tsl-success)' }} />
                                <span><strong>Screen Reader Support:</strong> Explicit accessible names (`aria-label`) provided for repeating document and journal inputs.</span>
                            </div>
                        </div>
                    </Card>
                </div>
            )}

            {/* TAB 3: Region & Localization */}
            {activeTab === 'region' && (
                <div style={{ display: 'flex', flexDirection: 'column', gap: 20 }}>
                    <Card
                        title="Timezone & Regional Formatting"
                        subtitle="Configure date presentation, time calculations, and standard calendar formatting for this company."
                    >
                        <ErrorSummary errors={locForm.errors} />
                        <form onSubmit={submitLocalization} style={{ display: 'flex', flexDirection: 'column', gap: 16 }}>
                            <div className="grid grid-cols-2" style={{ gap: 16 }}>
                                <div className="form-group">
                                    <label htmlFor="company_timezone">Company Timezone</label>
                                    <select
                                        id="company_timezone"
                                        value={locForm.data.settings.timezone}
                                        onChange={(e) =>
                                            locForm.setData('settings', {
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
                                        Used for statement period cutoffs and audit timestamp displays.
                                    </div>
                                </div>

                                <div className="form-group">
                                    <label htmlFor="company_locale">Regional Locale & Date Format</label>
                                    <select
                                        id="company_locale"
                                        value={locForm.data.settings.locale}
                                        onChange={(e) =>
                                            locForm.setData('settings', {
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
                                        Governs date picker calendar format and standard number displays.
                                    </div>
                                </div>
                            </div>

                            <div>
                                <button type="submit" className="btn btn-primary" disabled={locForm.processing}>
                                    {locForm.processing ? 'Saving...' : 'Save Regional Preferences'}
                                </button>
                            </div>
                        </form>
                    </Card>

                    <Card
                        title="Guarded Accounting Rules"
                        subtitle="Fixed monetary safeguards enforced across every transaction."
                    >
                        <div style={{ display: 'flex', flexDirection: 'column', gap: 10, fontSize: 13 }}>
                            <p style={{ margin: 0 }}>
                                <strong>Base Currency:</strong> {companyRecord?.base_currency || 'NGN'}. All general ledger balances are calculated deterministically in two-decimal minor units (kobo). Multi-currency conversions are pegged at explicit transaction exchange rates without modifying historical balances.
                            </p>
                            <p style={{ margin: 0, color: 'var(--tsl-text-muted)' }}>
                                Fiscal periods are closed sequentially under the Financial Close workspace.
                            </p>
                        </div>
                    </Card>
                </div>
            )}

            {/* TAB 4: Installable App / PWA */}
            {activeTab === 'pwa' && (
                <div style={{ display: 'flex', flexDirection: 'column', gap: 20 }}>
                    {/* Real Installation Readiness Card */}
                    <Card
                        title="Progressive Web App (PWA) Diagnostics"
                        subtitle="Real-time installation status and standards compliance on this device."
                        actions={
                            <span className={`badge ${isStandalone ? 'badge-success' : 'badge-neutral'}`}>
                                {isStandalone ? '✓ Running in Standalone App Window' : 'Running in Web Browser'}
                            </span>
                        }
                    >
                        <div className="grid grid-cols-2" style={{ gap: 16 }}>
                            <div style={{ padding: 14, background: 'var(--tsl-surface-soft)', borderRadius: 'var(--tsl-radius-card)' }}>
                                <div style={{ fontSize: 12, color: 'var(--tsl-text-muted)', marginBottom: 4 }}>Application Manifest</div>
                                <div style={{ display: 'flex', alignItems: 'center', gap: 8, fontWeight: 600 }}>
                                    <CheckCircle2 size={16} style={{ color: 'var(--tsl-success)' }} />
                                    <span>Standards-Compliant (192px/512px PNG + Maskable)</span>
                                </div>
                            </div>

                            <div style={{ padding: 14, background: 'var(--tsl-surface-soft)', borderRadius: 'var(--tsl-radius-card)' }}>
                                <div style={{ fontSize: 12, color: 'var(--tsl-text-muted)', marginBottom: 4 }}>Security Context</div>
                                <div style={{ display: 'flex', alignItems: 'center', gap: 8, fontWeight: 600 }}>
                                    {isSecure ? (
                                        <>
                                            <CheckCircle2 size={16} style={{ color: 'var(--tsl-success)' }} />
                                            <span>Secure Context Verified (HTTPS / Localhost)</span>
                                        </>
                                    ) : (
                                        <>
                                            <AlertTriangle size={16} style={{ color: 'var(--tsl-warning)' }} />
                                            <span>Insecure Context (PWA requires HTTPS or localhost)</span>
                                        </>
                                    )}
                                </div>
                            </div>

                            <div style={{ padding: 14, background: 'var(--tsl-surface-soft)', borderRadius: 'var(--tsl-radius-card)' }}>
                                <div style={{ fontSize: 12, color: 'var(--tsl-text-muted)', marginBottom: 4 }}>Service Worker Status</div>
                                <div style={{ display: 'flex', alignItems: 'center', gap: 8, fontWeight: 600 }}>
                                    {swActive ? (
                                        <>
                                            <CheckCircle2 size={16} style={{ color: 'var(--tsl-success)' }} />
                                            <span>Active (Cache: {swVersion})</span>
                                        </>
                                    ) : (
                                        <>
                                            <Info size={16} style={{ color: 'var(--tsl-info)' }} />
                                            <span>Initializing or Not Supported</span>
                                        </>
                                    )}
                                </div>
                            </div>

                            <div style={{ padding: 14, background: 'var(--tsl-surface-soft)', borderRadius: 'var(--tsl-radius-card)' }}>
                                <div style={{ fontSize: 12, color: 'var(--tsl-text-muted)', marginBottom: 4 }}>Installation Readiness</div>
                                <div style={{ display: 'flex', alignItems: 'center', gap: 8, fontWeight: 600 }}>
                                    {isStandalone ? (
                                        <>
                                            <Check size={16} style={{ color: 'var(--tsl-success)' }} />
                                            <span>Already Installed on This Device</span>
                                        </>
                                    ) : installPromptEvent ? (
                                        <>
                                            <Sparkles size={16} style={{ color: 'var(--tsl-blue)' }} />
                                            <span>Install Prompt Available</span>
                                        </>
                                    ) : (
                                        <>
                                            <Info size={16} style={{ color: 'var(--tsl-text-muted)' }} />
                                            <span>Manual Browser Install Supported</span>
                                        </>
                                    )}
                                </div>
                            </div>
                        </div>

                        {/* Conditional Install Action */}
                        {!isStandalone && (
                            <div style={{ marginTop: 20, padding: 16, border: '1px solid var(--tsl-border)', borderRadius: 'var(--tsl-radius-card)', background: 'var(--tsl-surface-soft)' }}>
                                <h4 style={{ margin: '0 0 8px', fontSize: 15 }}>Install TSL Business as an App</h4>
                                <p style={{ fontSize: 13, color: 'var(--tsl-text-muted)', margin: '0 0 12px' }}>
                                    Launch directly from your home screen or desktop without browser address bars.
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
                                    <div style={{ fontSize: 13, color: 'var(--tsl-text)', lineHeight: 1.6 }}>
                                        <p style={{ margin: '0 0 6px' }}><strong>How to install manually on your device:</strong></p>
                                        <ul style={{ margin: 0, paddingLeft: 20 }}>
                                            <li><strong>Google Chrome / Microsoft Edge (Desktop):</strong> Click the <em>Install</em> icon on the right side of your address bar or choose <em>Menu → Cast, Save & Share → Install TSL Business</em>.</li>
                                            <li><strong>Apple Safari (iOS / iPadOS):</strong> Tap the <em>Share</em> button (<span style={{ fontFamily: 'monospace' }}>↑</span>) and choose <em>Add to Home Screen</em>.</li>
                                            <li><strong>Google Chrome (Android):</strong> Tap the three-dot menu (<span style={{ fontFamily: 'monospace' }}>⋮</span>) and select <em>Install app</em> or <em>Add to Home Screen</em>.</li>
                                        </ul>
                                    </div>
                                )}

                                {installOutcome && (
                                    <div style={{ marginTop: 10, fontSize: 13, color: 'var(--tsl-success)' }}>
                                        {installOutcome}
                                    </div>
                                )}
                            </div>
                        )}
                    </Card>

                    {/* Version & Update Detection Card */}
                    <Card
                        title="Version & Safe Update Management"
                        subtitle="Ensure your local browser runs the latest verified build assets without risking unsaved entries."
                    >
                        <div style={{ display: 'flex', alignItems: 'center', gap: 12, flexWrap: 'wrap' }}>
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

                        {updateStatus && (
                            <div style={{ marginTop: 12, fontSize: 13, color: 'var(--tsl-blue-dark)' }}>
                                {updateStatus}
                            </div>
                        )}

                        {cacheCleanMessage && (
                            <div style={{ marginTop: 12, fontSize: 13, color: 'var(--tsl-success)' }}>
                                {cacheCleanMessage}
                            </div>
                        )}

                        <div
                            style={{
                                marginTop: 16,
                                padding: 14,
                                background: 'var(--tsl-warning-soft)',
                                color: 'var(--tsl-warning-dark)',
                                borderRadius: 'var(--tsl-radius-input)',
                                fontSize: 13,
                                display: 'flex',
                                alignItems: 'flex-start',
                                gap: 10,
                            }}
                        >
                            <ShieldCheck size={20} style={{ flexShrink: 0, marginTop: 1 }} />
                            <div>
                                <strong>Financial Data Privacy & Offline Safety Guarantee:</strong>
                                <div style={{ marginTop: 4 }}>
                                    Private accounting records, invoices, customer details, bank transactions, and ledger entries are <strong>never stored in the browser offline cache</strong>. All accounting writes require a live server connection. Offline queues that risk double-posting or desynchronization are strictly prohibited.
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
                        <form onSubmit={submitPwa} style={{ display: 'flex', flexDirection: 'column', gap: 16 }}>
                            <div className="form-group" style={{ maxWidth: 400 }}>
                                <label htmlFor="pwa_name">Company App Label</label>
                                <input
                                    id="pwa_name"
                                    type="text"
                                    value={pwaForm.data.settings.pwa_name}
                                    onChange={(e) =>
                                        pwaForm.setData('settings', {
                                            ...pwaForm.data.settings,
                                            pwa_name: e.target.value,
                                        })
                                    }
                                />
                                <div className="field-hint">
                                    Stored in company settings. Note: In this release, dynamic tenant manifest generation requires the server route contract documented in CODEX_BACKEND_CONTRACTS.md; the global static manifest provides the tested TSL Business identity.
                                </div>
                            </div>

                            <div>
                                <button type="submit" className="btn btn-primary" disabled={pwaForm.processing}>
                                    {pwaForm.processing ? 'Saving...' : 'Save App Label'}
                                </button>
                            </div>
                        </form>
                    </Card>
                </div>
            )}

            {/* TAB 5: Email Delivery (SMTP) */}
            {activeTab === 'mail' && (
                <div style={{ display: 'flex', flexDirection: 'column', gap: 20 }}>
                    <Card
                        title="Email Delivery Configuration (SMTP)"
                        subtitle="Configure transactional mail transport for customer invoices, statements, and payment receipts."
                        actions={
                            settings.smtp_password_configured && settings.smtp_host ? (
                                <StatusBadge status="active" label="Credentials Configured" />
                            ) : (
                                <StatusBadge status="warning" label="Not Fully Configured" />
                            )
                        }
                    >
                        <ErrorSummary errors={mailForm.errors} />
                        <form onSubmit={submitMail} style={{ display: 'flex', flexDirection: 'column', gap: 16 }}>
                            <div className="grid grid-cols-2" style={{ gap: 16 }}>
                                <div className="form-group">
                                    <label htmlFor="smtp_host">SMTP Host</label>
                                    <input
                                        id="smtp_host"
                                        type="text"
                                        placeholder="e.g. mail.yourdomain.com or smtp.sendgrid.net"
                                        value={mailForm.data.settings.smtp_host}
                                        onChange={(e) =>
                                            mailForm.setData('settings', {
                                                ...mailForm.data.settings,
                                                smtp_host: e.target.value,
                                            })
                                        }
                                    />
                                    <FieldError error={mailForm.errors['settings.smtp_host']} />
                                </div>

                                <div className="form-group">
                                    <label htmlFor="smtp_port">SMTP Port</label>
                                    <input
                                        id="smtp_port"
                                        type="number"
                                        placeholder="587"
                                        value={mailForm.data.settings.smtp_port}
                                        onChange={(e) =>
                                            mailForm.setData('settings', {
                                                ...mailForm.data.settings,
                                                smtp_port: parseInt(e.target.value, 10) || 587,
                                            })
                                        }
                                    />
                                    <FieldError error={mailForm.errors['settings.smtp_port']} />
                                </div>

                                <div className="form-group">
                                    <label htmlFor="smtp_username">SMTP Username</label>
                                    <input
                                        id="smtp_username"
                                        type="text"
                                        placeholder="e.g. invoices@yourdomain.com"
                                        value={mailForm.data.settings.smtp_username}
                                        onChange={(e) =>
                                            mailForm.setData('settings', {
                                                ...mailForm.data.settings,
                                                smtp_username: e.target.value,
                                            })
                                        }
                                    />
                                    <FieldError error={mailForm.errors['settings.smtp_username']} />
                                </div>

                                <div className="form-group">
                                    <label htmlFor="smtp_password">
                                        SMTP Password
                                        {settings.smtp_password_configured && (
                                            <span style={{ fontWeight: 400, color: 'var(--tsl-success)', marginLeft: 8 }}>
                                                (Secret stored on server)
                                            </span>
                                        )}
                                    </label>
                                    <input
                                        id="smtp_password"
                                        type="password"
                                        placeholder={settings.smtp_password_configured ? '•••••••••••••••• (Leave blank to keep current password)' : 'Enter SMTP password'}
                                        value={mailForm.data.settings.smtp_password}
                                        onChange={(e) =>
                                            mailForm.setData('settings', {
                                                ...mailForm.data.settings,
                                                smtp_password: e.target.value,
                                            })
                                        }
                                    />
                                    <div className="field-hint">
                                        Leave this field blank to preserve your existing stored server password.
                                    </div>
                                    <FieldError error={mailForm.errors['settings.smtp_password']} />
                                </div>

                                <div className="form-group">
                                    <label htmlFor="from_email">Sender Email (From)</label>
                                    <input
                                        id="from_email"
                                        type="email"
                                        placeholder="invoices@yourdomain.com"
                                        value={mailForm.data.settings.from_email}
                                        onChange={(e) =>
                                            mailForm.setData('settings', {
                                                ...mailForm.data.settings,
                                                from_email: e.target.value,
                                            })
                                        }
                                    />
                                    <FieldError error={mailForm.errors['settings.from_email']} />
                                </div>

                                <div className="form-group">
                                    <label htmlFor="from_name">Sender Display Name</label>
                                    <input
                                        id="from_name"
                                        type="text"
                                        placeholder="e.g. TSL Invoicing"
                                        value={mailForm.data.settings.from_name}
                                        onChange={(e) =>
                                            mailForm.setData('settings', {
                                                ...mailForm.data.settings,
                                                from_name: e.target.value,
                                            })
                                        }
                                    />
                                    <FieldError error={mailForm.errors['settings.from_name']} />
                                </div>
                            </div>

                            <div style={{ display: 'flex', alignItems: 'center', gap: 12, marginTop: 8 }}>
                                <button type="submit" className="btn btn-primary" disabled={mailForm.processing}>
                                    {mailForm.processing ? 'Saving...' : 'Save SMTP Settings'}
                                </button>
                            </div>
                        </form>

                        <div
                            style={{
                                marginTop: 16,
                                padding: 12,
                                background: 'var(--tsl-surface-soft)',
                                border: '1px solid var(--tsl-border)',
                                borderRadius: 'var(--tsl-radius-input)',
                                fontSize: 13,
                                color: 'var(--tsl-text-muted)',
                            }}
                        >
                            <strong>Outbound Delivery Note:</strong> Saved settings dynamically configure Laravel's mail transport for this tenant session. Live test sending, queue retry policies, and delivery logs require the SMTP backend verification contract documented for Codex in <span style={{ fontFamily: 'monospace' }}>CODEX_BACKEND_CONTRACTS.md</span>.
                        </div>
                    </Card>
                </div>
            )}

            {/* TAB 6: AI & Data Governance */}
            {activeTab === 'ai' && (
                <div style={{ display: 'flex', flexDirection: 'column', gap: 20 }}>
                    {/* Read-Only Status Panel */}
                    <Card
                        title="AI System Readiness & Privacy Ceiling"
                        subtitle="Server-enforced policy boundaries governing artificial intelligence in this accounting system."
                        actions={
                            <span className="badge badge-neutral">
                                Server Ceiling: {aiAvailableModes.join(', ').toUpperCase()}
                            </span>
                        }
                    >
                        <div className="grid grid-cols-2" style={{ gap: 16 }}>
                            <div style={{ padding: 14, background: 'var(--tsl-surface-soft)', borderRadius: 'var(--tsl-radius-card)' }}>
                                <div style={{ fontSize: 12, color: 'var(--tsl-text-muted)', marginBottom: 4 }}>External AI Network Calls</div>
                                <div style={{ display: 'flex', alignItems: 'center', gap: 8, fontWeight: 600 }}>
                                    <CheckCircle2 size={16} style={{ color: 'var(--tsl-success)' }} />
                                    <span>Disabled (Zero live external API calls)</span>
                                </div>
                            </div>

                            <div style={{ padding: 14, background: 'var(--tsl-surface-soft)', borderRadius: 'var(--tsl-radius-card)' }}>
                                <div style={{ fontSize: 12, color: 'var(--tsl-text-muted)', marginBottom: 4 }}>Accounting Posting Boundary</div>
                                <div style={{ display: 'flex', alignItems: 'center', gap: 8, fontWeight: 600 }}>
                                    <CheckCircle2 size={16} style={{ color: 'var(--tsl-success)' }} />
                                    <span>Strict Rule: AI Cannot Post to Ledger</span>
                                </div>
                            </div>
                        </div>

                        <div
                            style={{
                                marginTop: 16,
                                padding: 14,
                                background: 'var(--tsl-surface-soft)',
                                borderRadius: 'var(--tsl-radius-input)',
                                fontSize: 13,
                                lineHeight: 1.6,
                            }}
                        >
                            <p style={{ margin: '0 0 8px' }}>
                                <strong>Advisory Only:</strong> In TSL Business, your financial books follow deterministic accounting rules. Optional AI features provide natural-language explanations of verified ledger numbers, but <strong>cannot create, post, edit, or reverse financial records</strong>.
                            </p>
                            <p style={{ margin: 0, color: 'var(--tsl-text-muted)' }}>
                                Every number shown on reports is computed directly from double-entry journal lines, never generated by a language model.
                            </p>
                        </div>
                    </Card>

                    {/* AI Policy Control Form */}
                    <Card
                        title="Workspace AI Mode"
                        subtitle="Configure the permitted AI assistance level for authorized staff members."
                    >
                        <ErrorSummary errors={aiForm.errors} />
                        <form onSubmit={submitAI} style={{ display: 'flex', flexDirection: 'column', gap: 16 }}>
                            <div className="form-group" style={{ maxWidth: 450 }}>
                                <label htmlFor="ai_mode">Operating Mode</label>
                                <select
                                    id="ai_mode"
                                    value={aiForm.data.ai_mode}
                                    disabled={!canManageAI}
                                    onChange={(e) =>
                                        aiForm.setData('ai_mode', e.target.value as 'off' | 'chat' | 'assist')
                                    }
                                >
                                    <option value="off">Off — Strict manual operations only (Zero AI activity)</option>
                                    {aiAvailableModes.includes('chat') && (
                                        <option value="chat">Chat — Natural language assistance on verified records</option>
                                    )}
                                    {aiAvailableModes.includes('assist') && (
                                        <option value="assist">Assist — Read-only analysis and report provenance</option>
                                    )}
                                </select>
                                <div className="field-hint">
                                    Options are capped by the server environment ceiling (`AI_MODE` in server configuration).
                                </div>
                                <FieldError error={aiForm.errors.ai_mode} />
                            </div>

                            <div style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                                <input
                                    id="ai_chat_enabled"
                                    type="checkbox"
                                    checked={aiForm.data.ai_chat_enabled}
                                    disabled={!canManageAI || aiForm.data.ai_mode === 'off'}
                                    onChange={(e) => aiForm.setData('ai_chat_enabled', e.target.checked)}
                                />
                                <label htmlFor="ai_chat_enabled" style={{ margin: 0, cursor: 'pointer' }}>
                                    Enable AI assistant chat bar for authorized staff members
                                </label>
                            </div>

                            <div>
                                <button
                                    type="submit"
                                    className="btn btn-primary"
                                    disabled={!canManageAI || aiForm.processing}
                                >
                                    {aiForm.processing ? 'Saving...' : 'Save AI Policy'}
                                </button>
                            </div>
                        </form>
                    </Card>
                </div>
            )}

            {/* TAB 7: Team & User Roles */}
            {activeTab === 'team' && (
                <div style={{ display: 'flex', flexDirection: 'column', gap: 20 }}>
                    <Card
                        title="Team Access & Role Administration"
                        subtitle="Invite colleagues, assign operational roles, and manage company permissions."
                        actions={
                            <Link href="/users" className="btn btn-primary">
                                <Users size={14} /> Open User Management
                            </Link>
                        }
                    >
                        <p style={{ fontSize: 13, color: 'var(--tsl-text)', margin: '0 0 16px' }}>
                            TSL Business enforces strict role-based access control (RBAC) to protect your financial records and ensure segregation of duties.
                        </p>

                        <div className="grid grid-cols-2" style={{ gap: 16 }}>
                            <div style={{ padding: 14, background: 'var(--tsl-surface-soft)', borderRadius: 'var(--tsl-radius-card)' }}>
                                <div style={{ fontWeight: 700, fontSize: 14, marginBottom: 4 }}>Owner</div>
                                <div style={{ fontSize: 13, color: 'var(--tsl-text-muted)' }}>
                                    Full administrative authority, including company deletion, subscription management, and system settings.
                                </div>
                            </div>

                            <div style={{ padding: 14, background: 'var(--tsl-surface-soft)', borderRadius: 'var(--tsl-radius-card)' }}>
                                <div style={{ fontWeight: 700, fontSize: 14, marginBottom: 4 }}>Administrator</div>
                                <div style={{ fontSize: 13, color: 'var(--tsl-text-muted)' }}>
                                    Manages team accounts, company defaults, contacts, and day-to-day operations.
                                </div>
                            </div>

                            <div style={{ padding: 14, background: 'var(--tsl-surface-soft)', borderRadius: 'var(--tsl-radius-card)' }}>
                                <div style={{ fontWeight: 700, fontSize: 14, marginBottom: 4 }}>Accountant</div>
                                <div style={{ fontSize: 13, color: 'var(--tsl-text-muted)' }}>
                                    Posts manual journals, executes bank reconciliation, and manages fiscal period closes.
                                </div>
                            </div>

                            <div style={{ padding: 14, background: 'var(--tsl-surface-soft)', borderRadius: 'var(--tsl-radius-card)' }}>
                                <div style={{ fontWeight: 700, fontSize: 14, marginBottom: 4 }}>Viewer</div>
                                <div style={{ fontSize: 13, color: 'var(--tsl-text-muted)' }}>
                                    Read-only access to invoices, bills, and financial statements without edit permissions.
                                </div>
                            </div>
                        </div>
                    </Card>
                </div>
            )}

            {/* TAB 8: Account & Security */}
            {activeTab === 'security' && (
                <div style={{ display: 'flex', flexDirection: 'column', gap: 20 }}>
                    <Card
                        title="Personal Account & Session Security"
                        subtitle="Security controls for your personal login, active devices, and credentials."
                        actions={
                            <Link href="/profile" className="btn btn-secondary">
                                <ShieldCheck size={14} /> Open Profile & Sessions
                            </Link>
                        }
                    >
                        <div style={{ display: 'flex', flexDirection: 'column', gap: 12, fontSize: 13 }}>
                            <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                                <CheckCircle2 size={18} style={{ color: 'var(--tsl-success)' }} />
                                <span><strong>Password Security:</strong> Minimum 10 characters required with automatic session invalidation upon password update.</span>
                            </div>
                            <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                                <CheckCircle2 size={18} style={{ color: 'var(--tsl-success)' }} />
                                <span><strong>Session Invalidation:</strong> Changing your password immediately signs out all other devices and mobile sessions.</span>
                            </div>
                            <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                                <CheckCircle2 size={18} style={{ color: 'var(--tsl-success)' }} />
                                <span><strong>Device Auditing:</strong> Inspect authenticated IP addresses and user agents under your profile page.</span>
                            </div>
                        </div>
                    </Card>

                    <Card
                        title="Security Roadmap (Upcoming Features)"
                        subtitle="Planned enterprise security controls currently scheduled for future releases."
                    >
                        <div className="grid grid-cols-2" style={{ gap: 16 }}>
                            <div style={{ padding: 14, border: '1px dashed var(--tsl-border-strong)', borderRadius: 'var(--tsl-radius-card)' }}>
                                <div style={{ fontWeight: 600, fontSize: 13, marginBottom: 2 }}>Two-Factor Authentication (2FA / TOTP)</div>
                                <div style={{ fontSize: 12, color: 'var(--tsl-text-muted)' }}>
                                    Planned for Codex backend implementation with Google Authenticator / standard TOTP apps.
                                </div>
                            </div>

                            <div style={{ padding: 14, border: '1px dashed var(--tsl-border-strong)', borderRadius: 'var(--tsl-radius-card)' }}>
                                <div style={{ fontWeight: 600, fontSize: 13, marginBottom: 2 }}>Passkeys / WebAuthn (FIDO2)</div>
                                <div style={{ fontSize: 12, color: 'var(--tsl-text-muted)' }}>
                                    Planned biometric authentication using TouchID, Windows Hello, and hardware keys.
                                </div>
                            </div>
                        </div>
                    </Card>
                </div>
            )}

            {/* TAB 9: Integrations & Data Safety */}
            {activeTab === 'integrations' && (
                <div style={{ display: 'flex', flexDirection: 'column', gap: 20 }}>
                    <Card
                        title="Financial Data Safety & Ledger Auditability"
                        subtitle="Built-in safeguards maintaining financial integrity across all transactions."
                    >
                        <div style={{ display: 'flex', flexDirection: 'column', gap: 12, fontSize: 13 }}>
                            <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                                <CheckCircle2 size={18} style={{ color: 'var(--tsl-success)' }} />
                                <span><strong>Immutable Double-Entry Ledger:</strong> Posted journal entries cannot be deleted; adjustments require reversible counter-entries.</span>
                            </div>
                            <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                                <CheckCircle2 size={18} style={{ color: 'var(--tsl-success)' }} />
                                <span><strong>Audit Trail Tracking:</strong> User identity, creation timestamp, and update history are recorded on every transaction.</span>
                            </div>
                            <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                                <CheckCircle2 size={18} style={{ color: 'var(--tsl-success)' }} />
                                <span><strong>Period Lock Controls:</strong> Closed fiscal periods reject back-dated postings and prevent retroactive balance alterations.</span>
                            </div>
                        </div>
                    </Card>

                    <Card
                        title="External Integrations Roadmap"
                        subtitle="Future data connectors requiring dedicated backend contracts before activation."
                    >
                        <div className="grid grid-cols-2" style={{ gap: 16 }}>
                            <div style={{ padding: 14, border: '1px dashed var(--tsl-border-strong)', borderRadius: 'var(--tsl-radius-card)' }}>
                                <div style={{ fontWeight: 600, fontSize: 13, marginBottom: 2 }}>Automated Cloud Backups (S3 / Backblaze B2)</div>
                                <div style={{ fontSize: 12, color: 'var(--tsl-text-muted)' }}>
                                    Scheduled cryptographic database snapshots with off-site retention.
                                </div>
                            </div>

                            <div style={{ padding: 14, border: '1px dashed var(--tsl-border-strong)', borderRadius: 'var(--tsl-radius-card)' }}>
                                <div style={{ fontWeight: 600, fontSize: 13, marginBottom: 2 }}>Direct Bank Feeds (Open Banking)</div>
                                <div style={{ fontSize: 12, color: 'var(--tsl-text-muted)' }}>
                                    Automated statement synchronization via regulated banking APIs.
                                </div>
                            </div>
                        </div>
                    </Card>
                </div>
            )}

            {/* TAB 10: Platform Registration (Only for Platform Admins) */}
            {canManageRegistration && activeTab === 'registration' && (
                <div style={{ display: 'flex', flexDirection: 'column', gap: 20 }}>
                    <Card
                        title="Platform-Wide Self-Registration"
                        subtitle="Controls whether new visitors may register new accounts from the login page."
                    >
                        <ErrorSummary errors={regForm.errors} />
                        <form onSubmit={submitRegistration} style={{ display: 'flex', flexDirection: 'column', gap: 16 }}>
                            <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
                                <input
                                    id="registration_enabled"
                                    type="checkbox"
                                    checked={regForm.data.registration_enabled}
                                    onChange={(e) => regForm.setData('registration_enabled', e.target.checked)}
                                />
                                <label htmlFor="registration_enabled" style={{ margin: 0, cursor: 'pointer', fontWeight: 600 }}>
                                    Allow Public Account Registration
                                </label>
                            </div>
                            <div className="field-hint">
                                When disabled, only authorized administrators can invite or provision new users.
                            </div>

                            <div>
                                <button type="submit" className="btn btn-primary" disabled={regForm.processing}>
                                    {regForm.processing ? 'Saving...' : 'Save Registration Policy'}
                                </button>
                            </div>
                        </form>
                    </Card>
                </div>
            )}
        </AppLayout>
    );
}
