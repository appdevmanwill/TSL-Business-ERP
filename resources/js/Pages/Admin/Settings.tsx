import React, { useRef, useState } from 'react';
import { Head, useForm, router, usePage } from '@inertiajs/react';
import { SharedProps } from '@/types';
import AppLayout from '@/Layouts/AppLayout';
import { Card, Title, StatusBadge, ErrorSummary, FieldError } from '@/Components/UI';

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

export default function Settings({
    settings,
    global: globalSettings,
    companyRecord,
    canManagePlatformRegistration = false,
    aiAvailableModes = ['off', 'chat', 'assist'],
}: Props) {
    const {auth} = usePage<SharedProps>().props;
    const canManageAI = auth.permissions.includes('ai.manage');
    const canManageRegistration = canManagePlatformRegistration && auth.permissions.includes('auth.manage');
    const [activeTab, setActiveTab] = useState<'general' | 'localization' | 'mail' | 'pwa' | 'ai' | 'registration'>('general');
    const logoForm = useForm<{ logo: File | null }>({ logo: null });
    const logoInput = useRef<HTMLInputElement>(null);

    // General Settings Form
    const generalForm = useForm({
        group: 'general',
        settings: {
            default_theme: settings.default_theme || 'light',
        },
    });

    // Localization Settings Form
    const locForm = useForm({
        group: 'localization',
        settings: {
            locale: settings.locale || 'en',
            timezone: settings.timezone || companyRecord?.timezone || 'Africa/Lagos',
        },
    });

    // Mail / SMTP Settings Form
    const mailForm = useForm({
        group: 'mail',
        settings: {
            smtp_host: settings.smtp_host || '',
            smtp_port: settings.smtp_port || 587,
            smtp_username: settings.smtp_username || '',
            smtp_password: '', // Blank preserves existing server credential
            from_email: settings.from_email || '',
            from_name: settings.from_name || companyRecord?.name || 'TSL Business',
        },
    });

    // PWA & Navigation Settings Form
    const pwaForm = useForm({
        group: 'pwa',
        settings: {
            pwa_name: settings.pwa_name || 'TSL Business',
            menu_configuration: settings.menu_configuration || [],
        },
    });

    // AI Policy Form
    const aiForm = useForm({
        ai_mode: settings.ai_mode || 'off',
        ai_chat_enabled: settings.ai_chat_enabled !== false,
    });

    // Platform Registration Form
    const regForm = useForm({
        registration_enabled: globalSettings?.registration_enabled !== false,
    });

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

    const submitAi = (e: React.FormEvent) => {
        e.preventDefault();
        if (!canManageAI) return;
        aiForm.put('/admin/settings/ai');
    };

    const submitRegistration = (e: React.FormEvent) => {
        e.preventDefault();
        regForm.put('/admin/settings/registration');
    };

    return (
        <AppLayout>
            <Head title="System Settings" />
            <div className="stack" style={{ gap: '1.5rem' }}>
                <Title
                    title="System Settings"
                    sub="Configure theme, localization, mail transport, PWA navigation, AI security boundaries, and registration policies."
                />

                {/* Tab Navigation */}
                <div style={{ display: 'flex', gap: '0.5rem', flexWrap: 'wrap', borderBottom: '1px solid var(--border-color)', paddingBottom: '0.5rem' }}>
                    <button
                        type="button"
                        className={`btn ${activeTab === 'general' ? 'primary' : 'secondary'}`}
                        onClick={() => setActiveTab('general')}
                    >
                        General & Theme
                    </button>
                    <button
                        type="button"
                        className={`btn ${activeTab === 'localization' ? 'primary' : 'secondary'}`}
                        onClick={() => setActiveTab('localization')}
                    >
                        Localization
                    </button>
                    <button
                        type="button"
                        className={`btn ${activeTab === 'mail' ? 'primary' : 'secondary'}`}
                        onClick={() => setActiveTab('mail')}
                    >
                        Email (SMTP)
                    </button>
                    <button
                        type="button"
                        className={`btn ${activeTab === 'pwa' ? 'primary' : 'secondary'}`}
                        onClick={() => setActiveTab('pwa')}
                    >
                        PWA & Navigation
                    </button>
                    <button
                        type="button"
                        className={`btn ${activeTab === 'ai' ? 'primary' : 'secondary'}`}
                        disabled={!canManageAI}
                        onClick={() => setActiveTab('ai')}
                    >
                        AI Policy
                    </button>
                    {canManageRegistration && (
                        <button
                            type="button"
                            className={`btn ${activeTab === 'registration' ? 'primary' : 'secondary'}`}
                            onClick={() => setActiveTab('registration')}
                        >
                            Platform Registration
                        </button>
                    )}
                </div>

                {/* General Tab */}
                {activeTab === 'general' && (
                    <>
                    <Card title="Company logo" subtitle="Branding for the selected company">
                        <form className="form stack" onSubmit={event => {
                            event.preventDefault();
                            logoForm.post('/admin/settings/company-logo', { forceFormData: true, preserveScroll: true,
                                onSuccess: () => { logoForm.reset(); if (logoInput.current) logoInput.current.value = ''; } });
                        }}>
                            <p className="text-muted">Choose a PNG, JPEG or WebP image up to 2 MiB and 2048 × 2048 pixels. Without a logo, navigation shows the company name.</p>
                            <label htmlFor="company-logo">Company logo image</label>
                            <input ref={logoInput} id="company-logo" type="file" accept="image/png,image/jpeg,image/webp" onChange={event => logoForm.setData('logo', event.target.files?.[0] || null)} />
                            <FieldError message={logoForm.errors.logo} />
                            <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                                <button type="submit" className="btn primary" disabled={!logoForm.data.logo || logoForm.processing}>Save company logo</button>
                                {companyRecord?.logo_url && <button type="button" className="btn secondary" disabled={logoForm.processing} onClick={() => {
                                    if (window.confirm('Remove this company logo? The company name will remain visible.')) router.delete('/admin/settings/company-logo', { preserveScroll: true });
                                }}>Remove company logo</button>}
                            </div>
                        </form>
                    </Card>
                    <Card title="General & Theme Defaults">
                        <ErrorSummary errors={generalForm.errors} />
                        <form className="form stack" onSubmit={submitGeneral}>
                            <p style={{ color: 'var(--text-secondary)', fontSize: '0.875rem' }}>
                                Set system-wide defaults for the company. Individual users can still select their personal preferred theme in their profile.
                            </p>
                            <label>
                                Default Company Theme
                                <select
                                    value={generalForm.data.settings.default_theme}
                                    onChange={(e) =>
                                        generalForm.setData('settings', {
                                            ...generalForm.data.settings,
                                            default_theme: e.target.value as 'light' | 'dark' | 'system',
                                        })
                                    }
                                >
                                    <option value="light">Light Mode</option>
                                    <option value="dark">Dark Mode</option>
                                    <option value="system">System Preference</option>
                                </select>
                            </label>
                            <FieldError message={generalForm.errors['settings.default_theme']} />

                            <div>
                                <button type="submit" className="btn primary" disabled={generalForm.processing}>
                                    {generalForm.processing ? 'Saving...' : 'Save General Settings'}
                                </button>
                            </div>
                        </form>
                    </Card>
                    </>
                )}

                {/* Localization Tab */}
                {activeTab === 'localization' && (
                    <Card title="Regional & Localization Settings">
                        <ErrorSummary errors={locForm.errors} />
                        <form className="form stack" onSubmit={submitLocalization}>
                            <p style={{ color: 'var(--text-secondary)', fontSize: '0.875rem' }}>
                                Ensure accurate timestamp normalization and transaction date handling across financial ledgers and reports.
                            </p>
                            <label>
                                Locale
                                <input
                                    type="text"
                                    value={locForm.data.settings.locale}
                                    maxLength={20}
                                    onChange={(e) =>
                                        locForm.setData('settings', {
                                            ...locForm.data.settings,
                                            locale: e.target.value,
                                        })
                                    }
                                />
                            </label>
                            <FieldError message={locForm.errors['settings.locale']} />

                            <label>
                                Company Timezone
                                <input
                                    type="text"
                                    value={locForm.data.settings.timezone}
                                    placeholder="e.g. Africa/Lagos, UTC, Europe/London"
                                    onChange={(e) =>
                                        locForm.setData('settings', {
                                            ...locForm.data.settings,
                                            timezone: e.target.value,
                                        })
                                    }
                                />
                            </label>
                            <FieldError message={locForm.errors['settings.timezone']} />

                            <div>
                                <button type="submit" className="btn primary" disabled={locForm.processing}>
                                    {locForm.processing ? 'Saving...' : 'Save Localization Settings'}
                                </button>
                            </div>
                        </form>
                    </Card>
                )}

                {/* Email (SMTP) Tab */}
                {activeTab === 'mail' && (
                    <Card title="Outbound Email & SMTP Transport">
                        <ErrorSummary errors={mailForm.errors} />
                        <form className="form stack" onSubmit={submitMail}>
                            <div style={{ display: 'flex', alignItems: 'center', gap: '0.75rem', marginBottom: '0.5rem' }}>
                                <span style={{ fontSize: '0.875rem', fontWeight: 600 }}>Stored Secret Status:</span>
                                {settings.smtp_password_configured ? (
                                    <StatusBadge status="active" label="SMTP Password Configured (Stored Privately)" />
                                ) : (
                                    <StatusBadge status="warning" label="No SMTP Password Stored" />
                                )}
                            </div>
                            <p style={{ color: 'var(--text-secondary)', fontSize: '0.875rem' }}>
                                Configure SMTP server details for sending notifications and reports. Blank password preserves any existing privately stored credential.
                            </p>

                            <div className="grid g2">
                                <label>
                                    SMTP Host
                                    <input
                                        type="text"
                                        value={mailForm.data.settings.smtp_host}
                                        placeholder="smtp.mailgun.org or email-smtp.us-east-1.amazonaws.com"
                                        maxLength={255}
                                        onChange={(e) =>
                                            mailForm.setData('settings', {
                                                ...mailForm.data.settings,
                                                smtp_host: e.target.value,
                                            })
                                        }
                                    />
                                    <FieldError message={mailForm.errors['settings.smtp_host']} />
                                </label>

                                <label>
                                    SMTP Port
                                    <input
                                        type="number"
                                        value={mailForm.data.settings.smtp_port}
                                        min={1}
                                        max={65535}
                                        onChange={(e) =>
                                            mailForm.setData('settings', {
                                                ...mailForm.data.settings,
                                                smtp_port: parseInt(e.target.value, 10) || 587,
                                            })
                                        }
                                    />
                                    <FieldError message={mailForm.errors['settings.smtp_port']} />
                                </label>
                            </div>

                            <div className="grid g2">
                                <label>
                                    SMTP Username
                                    <input
                                        type="text"
                                        value={mailForm.data.settings.smtp_username}
                                        maxLength={255}
                                        onChange={(e) =>
                                            mailForm.setData('settings', {
                                                ...mailForm.data.settings,
                                                smtp_username: e.target.value,
                                            })
                                        }
                                    />
                                    <FieldError message={mailForm.errors['settings.smtp_username']} />
                                </label>

                                <label>
                                    SMTP Password
                                    <input
                                        type="password"
                                        value={mailForm.data.settings.smtp_password}
                                        placeholder={settings.smtp_password_configured ? '•••••••• (Leave blank to keep existing)' : 'Enter SMTP password'}
                                        maxLength={1000}
                                        autoComplete="new-password"
                                        onChange={(e) =>
                                            mailForm.setData('settings', {
                                                ...mailForm.data.settings,
                                                smtp_password: e.target.value,
                                            })
                                        }
                                    />
                                    <FieldError message={mailForm.errors['settings.smtp_password']} />
                                </label>
                            </div>

                            <div className="grid g2">
                                <label>
                                    From Email Address
                                    <input
                                        type="email"
                                        value={mailForm.data.settings.from_email}
                                        placeholder="billing@example.com"
                                        maxLength={255}
                                        onChange={(e) =>
                                            mailForm.setData('settings', {
                                                ...mailForm.data.settings,
                                                from_email: e.target.value,
                                            })
                                        }
                                    />
                                    <FieldError message={mailForm.errors['settings.from_email']} />
                                </label>

                                <label>
                                    From Sender Name
                                    <input
                                        type="text"
                                        value={mailForm.data.settings.from_name}
                                        placeholder="TSL Accounts"
                                        maxLength={100}
                                        onChange={(e) =>
                                            mailForm.setData('settings', {
                                                ...mailForm.data.settings,
                                                from_name: e.target.value,
                                            })
                                        }
                                    />
                                    <FieldError message={mailForm.errors['settings.from_name']} />
                                </label>
                            </div>

                            <div>
                                <button type="submit" className="btn primary" disabled={mailForm.processing}>
                                    {mailForm.processing ? 'Saving...' : 'Save Email Configuration'}
                                </button>
                            </div>
                        </form>
                    </Card>
                )}

                {/* PWA & Navigation Tab */}
                {activeTab === 'pwa' && (
                    <Card title="PWA App Identity & Navigation">
                        <ErrorSummary errors={pwaForm.errors} />
                        <form className="form stack" onSubmit={submitPwa}>
                            <p style={{ color: 'var(--text-secondary)', fontSize: '0.875rem' }}>
                                Customize progressive web app manifest settings and navigation defaults.
                            </p>
                            <label>
                                PWA Application Name
                                <input
                                    type="text"
                                    value={pwaForm.data.settings.pwa_name}
                                    maxLength={100}
                                    onChange={(e) =>
                                        pwaForm.setData('settings', {
                                            ...pwaForm.data.settings,
                                            pwa_name: e.target.value,
                                        })
                                    }
                                />
                            </label>
                            <FieldError message={pwaForm.errors['settings.pwa_name']} />

                            <div>
                                <button type="submit" className="btn primary" disabled={pwaForm.processing}>
                                    {pwaForm.processing ? 'Saving...' : 'Save PWA Settings'}
                                </button>
                            </div>
                        </form>
                    </Card>
                )}

                {/* AI Policy Tab */}
                {activeTab === 'ai' && (
                    <Card title="AI Intelligence & Financial Safeguards">
                        <ErrorSummary errors={aiForm.errors} />
                        <form className="form stack" onSubmit={submitAi}>
                            <div style={{ padding: '0.75rem 1rem', background: 'var(--bg-secondary)', borderRadius: '6px', borderLeft: '3px solid var(--primary-color)' }}>
                                <strong style={{ display: 'block', marginBottom: '0.25rem' }}>Strict Financial Governance: Rules First, AI Second</strong>
                                <p style={{ fontSize: '0.875rem', color: 'var(--text-secondary)', margin: 0 }}>
                                    AI is strictly advisory and cannot post journal entries, override approval controls, or alter company balances without verified human approval.
                                    Autonomous agent mode is permanently disabled by system security ceiling.
                                </p>
                            </div>

                            <label>
                                AI Operating Mode
                                <select
                                    value={aiForm.data.ai_mode}
                                    onChange={(e) => aiForm.setData('ai_mode', e.target.value as 'off' | 'chat' | 'assist')}
                                >
                                    {aiAvailableModes.map((mode) => (
                                        <option key={mode} value={mode}>
                                            {mode === 'off' && 'Off (Strict Manual Operations Only)'}
                                            {mode === 'chat' && 'Chat (Natural Language Assistance)'}
                                            {mode === 'assist' && 'Assist (Read-Only Analysis & Provenance)'}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <FieldError message={aiForm.errors.ai_mode} />

                            <label style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', cursor: 'pointer' }}>
                                <input
                                    type="checkbox"
                                    checked={aiForm.data.ai_chat_enabled}
                                    onChange={(e) => aiForm.setData('ai_chat_enabled', e.target.checked)}
                                />
                                Enable AI chat bar for authorized staff
                            </label>
                            <FieldError message={aiForm.errors.ai_chat_enabled} />

                            <div>
                                <button type="submit" className="btn primary" disabled={aiForm.processing}>
                                    {aiForm.processing ? 'Saving...' : 'Save AI Policy'}
                                </button>
                            </div>
                        </form>
                    </Card>
                )}

                {/* Platform Registration Tab */}
                {canManageRegistration && activeTab === 'registration' && (
                    <Card title="Global Platform Registration Control">
                        <ErrorSummary errors={regForm.errors} />
                        <form className="form stack" onSubmit={submitRegistration}>
                            <div style={{ padding: '0.75rem 1rem', background: 'var(--bg-secondary)', borderRadius: '6px', borderLeft: '3px solid var(--warning-color)' }}>
                                <strong style={{ display: 'block', marginBottom: '0.25rem' }}>Platform Administrator Authority</strong>
                                <p style={{ fontSize: '0.875rem', color: 'var(--text-secondary)', margin: 0 }}>
                                    Disabling new registrations prevents self-service account and company creation across the entire system.
                                    Existing users and companies will continue normal operation.
                                </p>
                            </div>

                            <label style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', cursor: 'pointer', marginTop: '0.5rem' }}>
                                <input
                                    type="checkbox"
                                    checked={regForm.data.registration_enabled}
                                    onChange={(e) => regForm.setData('registration_enabled', e.target.checked)}
                                />
                                Allow public registration of new accounts and companies
                            </label>
                            <FieldError message={regForm.errors.registration_enabled} />

                            <div style={{ marginTop: '0.5rem' }}>
                                <button type="submit" className="btn primary" disabled={regForm.processing}>
                                    {regForm.processing ? 'Saving...' : 'Update Registration Policy'}
                                </button>
                            </div>
                        </form>
                    </Card>
                )}
            </div>
        </AppLayout>
    );
}
