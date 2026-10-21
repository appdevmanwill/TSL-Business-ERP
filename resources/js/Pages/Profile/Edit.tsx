import React from 'react';
import { Head, useForm, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { Card, Title, StatusBadge, ErrorSummary, FieldError } from '@/Components/UI';
import { SharedProps } from '@/types';

interface SessionItem {
    ip_address: string;
    user_agent: string;
    last_activity: number;
    is_current: boolean;
}

interface Props {
    sessions: SessionItem[];
}

export default function ProfileEdit({ sessions = [] }: Props) {
    const { auth, company } = usePage<SharedProps>().props;
    const user = auth.user;

    const profileForm = useForm({
        name: user?.name || '',
        display_name: user?.display_name || '',
        username: user?.username || '',
        email: user?.email || '',
        phone: user?.phone || '',
        job_title: user?.job_title || '',
        experience_mode: (user?.preferences?.experience_mode || 'professional') as 'simple' | 'professional',
        theme: (user?.preferences?.theme ?? company?.default_theme ?? 'system') as 'light' | 'dark' | 'system',
    });

    const passwordForm = useForm({
        current_password: '',
        password: '',
        password_confirmation: '',
    });

    const submitProfile = (e: React.FormEvent) => {
        e.preventDefault();
        profileForm.put('/profile');
    };

    const submitPassword = (e: React.FormEvent) => {
        e.preventDefault();
        passwordForm.put('/profile/password', {
            onSuccess: () => {
                passwordForm.reset();
            },
        });
    };

    const formatActivity = (timestamp: number) => {
        try {
            return new Date(timestamp * 1000).toLocaleString(company?.locale || 'en-NG', { timeZone: company?.timezone || 'Africa/Lagos' });
        } catch {
            return 'Activity time unavailable';
        }
    };

    return (
        <AppLayout>
            <Head title="Profile & Security" />
            <div className="stack" style={{ gap: '1.5rem' }}>
                <Title
                    title="User Profile & Security"
                    sub="Manage your personal contact details, UI experience mode, theme preferences, and credentials."
                />

                <div className="grid g2" style={{ alignItems: 'start' }}>
                    {/* Profile Information Form */}
                    <Card title="Personal Information & Preferences">
                        <ErrorSummary errors={profileForm.errors} />
                        <form className="form stack" onSubmit={submitProfile}>
                            <div className="grid g2">
                                <label>
                                    Full Legal Name
                                    <input
                                        type="text"
                                        required
                                        value={profileForm.data.name}
                                        onChange={(e) => profileForm.setData('name', e.target.value)}
                                    />
                                    <FieldError message={profileForm.errors.name} />
                                </label>

                                <label>
                                    Display Name
                                    <input
                                        type="text"
                                        value={profileForm.data.display_name}
                                        placeholder="Optional preferred name"
                                        onChange={(e) => profileForm.setData('display_name', e.target.value)}
                                    />
                                    <FieldError message={profileForm.errors.display_name} />
                                </label>
                            </div>

                            <div className="grid g2">
                                <label>
                                    Username
                                    <input
                                        type="text"
                                        required
                                        value={profileForm.data.username}
                                        onChange={(e) => profileForm.setData('username', e.target.value)}
                                    />
                                    <FieldError message={profileForm.errors.username} />
                                </label>

                                <label>
                                    Email Address
                                    <input
                                        type="email"
                                        required
                                        value={profileForm.data.email}
                                        onChange={(e) => profileForm.setData('email', e.target.value)}
                                    />
                                    <FieldError message={profileForm.errors.email} />
                                </label>
                            </div>

                            <div className="grid g2">
                                <label>
                                    Phone Number
                                    <input
                                        type="text"
                                        value={profileForm.data.phone}
                                        placeholder="+234..."
                                        onChange={(e) => profileForm.setData('phone', e.target.value)}
                                    />
                                    <FieldError message={profileForm.errors.phone} />
                                </label>

                                <label>
                                    Job Title
                                    <input
                                        type="text"
                                        value={profileForm.data.job_title}
                                        placeholder="e.g. Chief Accountant, Finance Manager"
                                        onChange={(e) => profileForm.setData('job_title', e.target.value)}
                                    />
                                    <FieldError message={profileForm.errors.job_title} />
                                </label>
                            </div>

                            <div className="grid g2">
                                <label>
                                    Experience Mode
                                    <select
                                        value={profileForm.data.experience_mode}
                                        onChange={(e) =>
                                            profileForm.setData('experience_mode', e.target.value as 'simple' | 'professional')
                                        }
                                    >
                                        <option value="simple">Simple (Core Daily Business Workflows)</option>
                                        <option value="professional">Professional (Full Double-Entry Financial Suite)</option>
                                    </select>
                                    <FieldError message={profileForm.errors.experience_mode} />
                                </label>

                                <label>
                                    Interface Theme
                                    <select
                                        value={profileForm.data.theme}
                                        onChange={(e) =>
                                            profileForm.setData('theme', e.target.value as 'light' | 'dark' | 'system')
                                        }
                                    >
                                        <option value="system">Follow System Preference</option>
                                        <option value="light">Light Theme</option>
                                        <option value="dark">Dark Theme</option>
                                    </select>
                                    <FieldError message={profileForm.errors.theme} />
                                </label>
                            </div>

                            <div>
                                <button type="submit" className="btn primary" disabled={profileForm.processing}>
                                    {profileForm.processing ? 'Saving...' : 'Update Profile'}
                                </button>
                            </div>
                        </form>
                    </Card>

                    {/* Change Password Form */}
                    <Card title="Change Password">
                        <ErrorSummary errors={passwordForm.errors} />
                        <form className="form stack" onSubmit={submitPassword}>
                            <p style={{ color: 'var(--text-secondary)', fontSize: '0.875rem' }}>
                                Changing your password will automatically sign out all other browser sessions across desktop and mobile devices.
                            </p>

                            <label>
                                Current Password
                                <input
                                    type="password"
                                    required
                                    value={passwordForm.data.current_password}
                                    autoComplete="current-password"
                                    onChange={(e) => passwordForm.setData('current_password', e.target.value)}
                                />
                                <FieldError message={passwordForm.errors.current_password} />
                            </label>

                            <label>
                                New Password
                                <input
                                    type="password"
                                    required
                                    minLength={10}
                                    value={passwordForm.data.password}
                                    autoComplete="new-password"
                                    onChange={(e) => passwordForm.setData('password', e.target.value)}
                                />
                                <FieldError message={passwordForm.errors.password} />
                                <small style={{ color: 'var(--text-muted)' }}>Minimum 10 characters.</small>
                            </label>

                            <label>
                                Confirm New Password
                                <input
                                    type="password"
                                    required
                                    minLength={10}
                                    value={passwordForm.data.password_confirmation}
                                    autoComplete="new-password"
                                    onChange={(e) => passwordForm.setData('password_confirmation', e.target.value)}
                                />
                                <FieldError message={passwordForm.errors.password_confirmation} />
                            </label>

                            <div>
                                <button type="submit" className="btn primary" disabled={passwordForm.processing}>
                                    {passwordForm.processing ? 'Updating...' : 'Update Password'}
                                </button>
                            </div>
                        </form>
                    </Card>
                </div>

                {/* Active Sessions Card (V02 & V03) */}
                <Card title="Active Browser Sessions">
                    <p style={{ color: 'var(--tsl-text-muted)', fontSize: '0.875rem', marginBottom: '1rem' }}>
                        Devices currently or recently authenticated with your account.
                    </p>
                    {sessions.length === 0 ? (
                        <p style={{ color: 'var(--text-muted)' }}>No additional session data recorded.</p>
                    ) : (
                        <>
                            {/* Mobile card view (V02) */}
                            <div className="session-cards-mobile">
                                {sessions.map((sess, idx) => (
                                    <div key={idx} className="session-mobile-card">
                                        <div className="session-mobile-header">
                                            <span style={{ fontFamily: 'monospace', fontWeight: 600 }}>{sess.ip_address}</span>
                                            {sess.is_current === true ? (
                                                <StatusBadge status="active" label="Current Session" />
                                            ) : sess.is_current === false ? (
                                                <StatusBadge status="info" label="Other Device" />
                                            ) : (
                                                <StatusBadge status="active" label="Active Session" />
                                            )}
                                        </div>
                                        <div style={{ color: 'var(--tsl-text-muted)', fontSize: 12, wordBreak: 'break-all' }}>
                                            {sess.user_agent}
                                        </div>
                                        <div style={{ fontSize: 12, color: 'var(--tsl-text)' }}>
                                            Last active: {formatActivity(sess.last_activity)}
                                        </div>
                                    </div>
                                ))}
                            </div>

                            {/* Desktop table view */}
                            <div className="session-table-desktop table-responsive" role="region" aria-label="Active browser sessions table" tabIndex={0}>
                                <table className="table">
                                    <thead>
                                        <tr>
                                            <th>IP Address</th>
                                            <th>User Agent / Device</th>
                                            <th>Last Active</th>
                                            <th>Status</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {sessions.map((sess, idx) => (
                                            <tr key={idx}>
                                                <td style={{ fontFamily: 'monospace' }}>{sess.ip_address}</td>
                                                <td style={{ maxWidth: '350px', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }} title={sess.user_agent}>
                                                    {sess.user_agent}
                                                </td>
                                                <td>{formatActivity(sess.last_activity)}</td>
                                                <td>
                                                    {sess.is_current === true ? (
                                                        <StatusBadge status="active" label="Current Session" />
                                                    ) : sess.is_current === false ? (
                                                        <StatusBadge status="info" label="Other Device" />
                                                    ) : (
                                                        <StatusBadge status="active" label="Active Session" />
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        </>
                    )}
                </Card>
            </div>
        </AppLayout>
    );
}
