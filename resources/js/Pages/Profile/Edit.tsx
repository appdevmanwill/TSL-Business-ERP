import PasswordField from "@/Components/PasswordField";
import ContextHelp from "@/Components/ContextHelp";
import React, { useEffect, useState } from "react";
import { Head, Link, router, useForm, usePage } from "@inertiajs/react";
import QRCode from "qrcode";
import AppLayout from "@/Layouts/AppLayout";
import {
  Card,
  Title,
  StatusBadge,
  ErrorSummary,
  FieldError,
} from "@/Components/UI";
import { SharedProps } from "@/types";

interface SessionItem {
  ip_address: string;
  user_agent: string;
  last_activity: number;
  is_current: boolean;
}

interface TwoFactorProps {
  company_enabled: boolean;
  company_requires_non_admins: boolean;
  is_admin_exempt: boolean;
  is_compulsory: boolean;
  enabled: boolean;
  pending_enrollment: boolean;
  confirmed_at: string | null;
  remaining_recovery_codes: number;
  setup: {
    secret: string;
    otpauth_uri: string;
  } | null;
  recovery_codes?: string[] | null;
}

interface Props {
  sessions: SessionItem[];
  twoFactor?: TwoFactorProps;
}

export default function ProfileEdit({ sessions = [], twoFactor }: Props) {
  const { auth, company, errors: pageErrors } = usePage<SharedProps>().props;
  const user = auth.user;

  const [qrDataUrl, setQrDataUrl] = useState<string | null>(null);
  const [copiedKey, setCopiedKey] = useState(false);
  const [copiedCodes, setCopiedCodes] = useState(false);

  const confirmTwoFactorForm = useForm({ code: "" });
  const manageTwoFactorForm = useForm({ current_password: "" });

  useEffect(() => {
    const uri = twoFactor?.setup?.otpauth_uri;
    if (!uri) {
      setQrDataUrl(null);
      return;
    }
    let cancelled = false;
    QRCode.toDataURL(uri, { width: 200, margin: 1 })
      .then((url) => {
        if (!cancelled) setQrDataUrl(url);
      })
      .catch(() => {
        if (!cancelled) setQrDataUrl(null);
      });
    return () => {
      cancelled = true;
    };
  }, [twoFactor?.setup?.otpauth_uri]);

  const startTwoFactor = () => {
    router.post("/profile/two-factor/begin", {}, { preserveScroll: true });
  };

  const confirmTwoFactor = (e: React.FormEvent) => {
    e.preventDefault();
    confirmTwoFactorForm.post("/profile/two-factor/confirm", {
      preserveScroll: true,
      onSuccess: () => confirmTwoFactorForm.reset(),
    });
  };

  const cancelTwoFactorSetup = () => {
    router.post("/profile/two-factor/cancel", {}, { preserveScroll: true });
  };

  const regenerateRecoveryCodes = (e: React.FormEvent) => {
    e.preventDefault();
    manageTwoFactorForm.post("/profile/two-factor/recovery-codes", {
      preserveScroll: true,
      onSuccess: () => manageTwoFactorForm.reset(),
    });
  };

  const disableTwoFactor = () => {
    if (!manageTwoFactorForm.data.current_password) return;
    manageTwoFactorForm.delete("/profile/two-factor", {
      preserveScroll: true,
      onSuccess: () => manageTwoFactorForm.reset(),
    });
  };

  const profileForm = useForm({
    name: user?.name || "",
    display_name: user?.display_name || "",
    username: user?.username || "",
    email: user?.email || "",
    phone: user?.phone || "",
    job_title: user?.job_title || "",
    experience_mode: (user?.preferences?.experience_mode || "professional") as
      "simple" | "professional",
    theme: (user?.preferences?.theme ?? company?.default_theme ?? "system") as
      "light" | "dark" | "system",
  });

  const passwordForm = useForm({
    current_password: "",
    password: "",
    password_confirmation: "",
  });

  const submitProfile = (e: React.FormEvent) => {
    e.preventDefault();
    profileForm.put("/profile");
  };

  const submitPassword = (e: React.FormEvent) => {
    e.preventDefault();
    passwordForm.put("/profile/password", {
      onSuccess: () => {
        passwordForm.reset();
      },
    });
  };

  const formatActivity = (timestamp: number) => {
    try {
      return new Date(timestamp * 1000).toLocaleString(
        company?.locale || "en-NG",
        { timeZone: company?.timezone || "Africa/Lagos" },
      );
    } catch {
      return "Activity time unavailable";
    }
  };

  return (
    <AppLayout>
      <Head title="Profile & Security" />
      <div className="stack" style={{ gap: "1.5rem" }}>
        <Title
          title="User Profile & Security"
          actions={company && <Link className="btn btn-secondary" href="/payslips">My payslips</Link>}
          sub="Manage your personal contact details, UI experience mode, theme preferences, and credentials."
        />

        {twoFactor?.is_compulsory && !twoFactor.enabled && (
          <div
            role="alert"
            style={{
              padding: "1rem 1.25rem",
              borderRadius: "10px",
              background: "rgba(217, 119, 6, 0.12)",
              border: "1px solid rgba(217, 119, 6, 0.4)",
              color: "#92400e",
              fontSize: "0.92rem",
              fontWeight: 500,
            }}
          >
            <strong>Two-Factor Authentication Required:</strong> Your company
            administrator requires 2FA on your account before accessing other
            modules. Complete the authenticator app setup below to continue.
          </div>
        )}

        <div className="grid g2" style={{ alignItems: "start" }}>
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
                    onChange={(e) =>
                      profileForm.setData("name", e.target.value)
                    }
                  />
                  <FieldError message={profileForm.errors.name} />
                </label>

                <label>
                  Display Name
                  <input
                    type="text"
                    value={profileForm.data.display_name}
                    placeholder="Optional preferred name"
                    onChange={(e) =>
                      profileForm.setData("display_name", e.target.value)
                    }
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
                    onChange={(e) =>
                      profileForm.setData("username", e.target.value)
                    }
                  />
                  <FieldError message={profileForm.errors.username} />
                </label>

                <label>
                  Email Address
                  <input
                    type="email"
                    required
                    value={profileForm.data.email}
                    onChange={(e) =>
                      profileForm.setData("email", e.target.value)
                    }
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
                    onChange={(e) =>
                      profileForm.setData("phone", e.target.value)
                    }
                  />
                  <FieldError message={profileForm.errors.phone} />
                </label>

                <label>
                  Job Title
                  <input
                    type="text"
                    value={profileForm.data.job_title}
                    placeholder="e.g. Chief Accountant, Finance Manager"
                    onChange={(e) =>
                      profileForm.setData("job_title", e.target.value)
                    }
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
                      profileForm.setData(
                        "experience_mode",
                        e.target.value as "simple" | "professional",
                      )
                    }
                  >
                    <option value="simple">
                      Simple (Core Daily Business Workflows)
                    </option>
                    <option value="professional">
                      Professional (Full Double-Entry Financial Suite)
                    </option>
                  </select>
                  <FieldError message={profileForm.errors.experience_mode} />
                </label>

                <label>
                  Interface Theme
                  <select
                    value={profileForm.data.theme}
                    onChange={(e) =>
                      profileForm.setData(
                        "theme",
                        e.target.value as "light" | "dark" | "system",
                      )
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
                <button
                  type="submit"
                  className="btn primary"
                  disabled={profileForm.processing}
                >
                  {profileForm.processing ? "Saving..." : "Update Profile"}
                </button>
              </div>
            </form>
          </Card>

          {/* Change Password Form */}
          <Card
            title="Change Password"
            actions={<ContextHelp topic="account-security" />}
          >
            <ErrorSummary errors={passwordForm.errors} />
            <form className="form stack" onSubmit={submitPassword}>
              <p
                style={{ color: "var(--text-secondary)", fontSize: "0.875rem" }}
              >
                Changing your password will automatically sign out all other
                browser sessions across desktop and mobile devices.
              </p>

              <PasswordField
                id="profile-current-password"
                label="Current Password"
                required
                value={passwordForm.data.current_password}
                autoComplete="current-password"
                onChange={(e) =>
                  passwordForm.setData("current_password", e.target.value)
                }
                error={passwordForm.errors.current_password}
              />
              <PasswordField
                id="profile-new-password"
                label="New Password"
                required
                minLength={10}
                value={passwordForm.data.password}
                autoComplete="new-password"
                onChange={(e) =>
                  passwordForm.setData("password", e.target.value)
                }
                error={passwordForm.errors.password}
              />
              <small>
                Use at least 10 characters. Changing it signs out other browser
                sessions.
              </small>
              <PasswordField
                id="profile-confirm-password"
                label="Confirm New Password"
                required
                minLength={10}
                value={passwordForm.data.password_confirmation}
                autoComplete="new-password"
                onChange={(e) =>
                  passwordForm.setData("password_confirmation", e.target.value)
                }
                error={passwordForm.errors.password_confirmation}
              />

              <div>
                <button
                  type="submit"
                  className="btn primary"
                  disabled={passwordForm.processing}
                >
                  {passwordForm.processing ? "Updating..." : "Update Password"}
                </button>
              </div>
            </form>
          </Card>
        </div>

        {/* Two-Factor Authentication Card */}
        {twoFactor && (
          <Card
            title="Two-Factor Authentication (Authenticator App)"
            actions={
              !twoFactor.company_enabled ? (
                <StatusBadge status="neutral" label="Disabled by Admin" />
              ) : twoFactor.enabled ? (
                <StatusBadge status="active" label="2FA Active" />
              ) : twoFactor.is_compulsory ? (
                <StatusBadge status="warning" label="Setup Required" />
              ) : (
                <StatusBadge status="info" label="Optional · Off" />
              )
            }
          >
            <ErrorSummary
              errors={{
                ...confirmTwoFactorForm.errors,
                ...manageTwoFactorForm.errors,
                ...(pageErrors?.two_factor
                  ? { two_factor: pageErrors.two_factor }
                  : {}),
                ...(pageErrors?.two_factor_code
                  ? { two_factor_code: pageErrors.two_factor_code }
                  : {}),
                ...(pageErrors?.two_factor_password
                  ? { two_factor_password: pageErrors.two_factor_password }
                  : {}),
              }}
            />

            {!twoFactor.company_enabled ? (
              <div style={{ display: "flex", flexDirection: "column", gap: 10 }}>
                <p style={{ margin: 0, color: "var(--tsl-text-muted)", fontSize: "0.9rem" }}>
                  Two-Factor Authentication is currently <strong>disabled</strong> for this company. No verification code is required at sign-in.
                </p>
                {auth.permissions.includes("settings.manage") && (
                  <div>
                    <Link href="/admin/settings" className="btn btn-secondary btn-sm">
                      Manage 2FA Policy in Admin Settings
                    </Link>
                  </div>
                )}
              </div>
            ) : (
              <div className="stack" style={{ gap: "1rem" }}>
                <p style={{ margin: 0, color: "var(--tsl-text-muted)", fontSize: "0.9rem" }}>
                  Protect your account with free TOTP codes from Google Authenticator, Microsoft Authenticator, or Authy. Works offline with zero SMS fees.
                  {twoFactor.is_admin_exempt && (
                    <> As an administrator, 2FA is <strong>optional</strong> for your account.</>
                  )}
                </p>

                {twoFactor.recovery_codes && twoFactor.recovery_codes.length > 0 && (
                  <div
                    style={{
                      padding: "1rem",
                      borderRadius: "10px",
                      background: "rgba(22, 163, 74, 0.08)",
                      border: "1px solid rgba(22, 163, 74, 0.3)",
                    }}
                  >
                    <div style={{ fontWeight: 600, marginBottom: 6 }}>
                      Save Your Single-Use Recovery Codes (Shown Once)
                    </div>
                    <p style={{ margin: "0 0 10px", fontSize: "0.85rem", color: "var(--tsl-text-muted)" }}>
                      Keep these codes in a safe place. Each code works once if you lose access to your authenticator app.
                    </p>
                    <div
                      style={{
                        display: "grid",
                        gridTemplateColumns: "repeat(auto-fill, minmax(150px, 1fr))",
                        gap: 8,
                        fontFamily: "monospace",
                        fontSize: "0.9rem",
                        marginBottom: 10,
                      }}
                    >
                      {twoFactor.recovery_codes.map((code) => (
                        <div
                          key={code}
                          style={{
                            padding: "6px 10px",
                            background: "var(--tsl-surface, #fff)",
                            border: "1px solid var(--tsl-border, #e2e8f0)",
                            borderRadius: 6,
                            textAlign: "center",
                          }}
                        >
                          {code}
                        </div>
                      ))}
                    </div>
                    <button
                      type="button"
                      className="btn btn-secondary btn-sm"
                      onClick={() => {
                        navigator.clipboard?.writeText(
                          (twoFactor.recovery_codes || []).join("\n"),
                        );
                        setCopiedCodes(true);
                        setTimeout(() => setCopiedCodes(false), 2500);
                      }}
                    >
                      {copiedCodes ? "Copied Recovery Codes" : "Copy All Recovery Codes"}
                    </button>
                  </div>
                )}

                {!twoFactor.enabled && !twoFactor.pending_enrollment && (
                  <div>
                    <button
                      type="button"
                      className="btn btn-primary"
                      onClick={startTwoFactor}
                    >
                      Set up Authenticator App (2FA)
                    </button>
                  </div>
                )}

                {twoFactor.pending_enrollment && twoFactor.setup && (
                  <div
                    style={{
                      display: "flex",
                      flexWrap: "wrap",
                      gap: "1.5rem",
                      alignItems: "flex-start",
                      padding: "1rem",
                      borderRadius: "10px",
                      background: "var(--tsl-surface-soft, #f8fafc)",
                      border: "1px solid var(--tsl-border, #e2e8f0)",
                    }}
                  >
                    <div style={{ textAlign: "center" }}>
                      {qrDataUrl ? (
                        <img
                          src={qrDataUrl}
                          alt="Authenticator QR Code"
                          width={180}
                          height={180}
                          style={{
                            borderRadius: 8,
                            border: "1px solid var(--tsl-border, #e2e8f0)",
                            background: "#fff",
                            padding: 6,
                          }}
                        />
                      ) : (
                        <div style={{ width: 180, height: 180, display: "grid", placeItems: "center", fontSize: 12 }}>
                          Preparing QR…
                        </div>
                      )}
                    </div>

                    <div style={{ flex: "1 1 260px", display: "flex", flexDirection: "column", gap: 12 }}>
                      <div>
                        <strong>Step 1:</strong> Scan this QR code in Google Authenticator, Microsoft Authenticator, or Authy — or enter the manual key:
                      </div>
                      <div style={{ display: "flex", alignItems: "center", gap: 8, flexWrap: "wrap" }}>
                        <code
                          style={{
                            padding: "6px 10px",
                            background: "var(--tsl-surface, #fff)",
                            border: "1px solid var(--tsl-border, #cbd5e1)",
                            borderRadius: 6,
                            fontSize: "0.9rem",
                            letterSpacing: "0.08em",
                          }}
                        >
                          {twoFactor.setup.secret}
                        </code>
                        <button
                          type="button"
                          className="btn btn-secondary btn-sm"
                          onClick={() => {
                            navigator.clipboard?.writeText(twoFactor.setup?.secret || "");
                            setCopiedKey(true);
                            setTimeout(() => setCopiedKey(false), 2500);
                          }}
                        >
                          {copiedKey ? "Copied" : "Copy Key"}
                        </button>
                      </div>

                      <form onSubmit={confirmTwoFactor} style={{ display: "flex", flexDirection: "column", gap: 10 }}>
                        <label style={{ maxWidth: 260 }}>
                          <strong>Step 2:</strong> Enter 6-digit code to activate
                          <input
                            type="text"
                            inputMode="numeric"
                            autoComplete="one-time-code"
                            placeholder="123456"
                            maxLength={12}
                            required
                            value={confirmTwoFactorForm.data.code}
                            onChange={(e) =>
                              confirmTwoFactorForm.setData("code", e.target.value)
                            }
                            style={{ fontFamily: "monospace", letterSpacing: "0.18em" }}
                          />
                        </label>
                        <div style={{ display: "flex", gap: 8, flexWrap: "wrap" }}>
                          <button
                            type="submit"
                            className="btn btn-primary"
                            disabled={confirmTwoFactorForm.processing}
                          >
                            {confirmTwoFactorForm.processing
                              ? "Verifying…"
                              : "Confirm & Enable 2FA"}
                          </button>
                          <button
                            type="button"
                            className="btn btn-secondary"
                            onClick={cancelTwoFactorSetup}
                          >
                            Cancel
                          </button>
                        </div>
                      </form>
                    </div>
                  </div>
                )}

                {twoFactor.enabled && (
                  <form
                    onSubmit={regenerateRecoveryCodes}
                    style={{
                      display: "flex",
                      flexDirection: "column",
                      gap: 12,
                      maxWidth: 420,
                    }}
                  >
                    <div style={{ fontSize: "0.875rem", color: "var(--tsl-text-muted)" }}>
                      Authenticator app is active. Remaining single-use recovery codes:{" "}
                      <strong>{twoFactor.remaining_recovery_codes}</strong>.
                    </div>
                    <PasswordField
                      id="two-factor-current-password"
                      label="Confirm Current Password (to regenerate codes or disable)"
                      required
                      value={manageTwoFactorForm.data.current_password}
                      autoComplete="current-password"
                      onChange={(e) =>
                        manageTwoFactorForm.setData(
                          "current_password",
                          e.target.value,
                        )
                      }
                    />
                    <div style={{ display: "flex", gap: 10, flexWrap: "wrap" }}>
                      <button
                        type="submit"
                        className="btn btn-secondary"
                        disabled={manageTwoFactorForm.processing}
                      >
                        Regenerate Recovery Codes
                      </button>
                      {!twoFactor.is_compulsory ? (
                        <button
                          type="button"
                          className="btn btn-outline"
                          disabled={
                            manageTwoFactorForm.processing ||
                            !manageTwoFactorForm.data.current_password
                          }
                          onClick={disableTwoFactor}
                        >
                          Disable My 2FA
                        </button>
                      ) : (
                        <span style={{ fontSize: "0.82rem", color: "var(--tsl-text-muted)", alignSelf: "center" }}>
                          Required by admin policy (contact an admin to reset).
                        </span>
                      )}
                    </div>
                  </form>
                )}
              </div>
            )}
          </Card>
        )}

        {/* Active Sessions Card (V02 & V03) */}
        <Card title="Active Browser Sessions">
          <p
            style={{
              color: "var(--tsl-text-muted)",
              fontSize: "0.875rem",
              marginBottom: "1rem",
            }}
          >
            Devices currently or recently authenticated with your account.
          </p>
          {sessions.length === 0 ? (
            <p style={{ color: "var(--text-muted)" }}>
              No additional session data recorded.
            </p>
          ) : (
            <>
              {/* Mobile card view (V02) */}
              <div className="session-cards-mobile">
                {sessions.map((sess, idx) => (
                  <div key={idx} className="session-mobile-card">
                    <div className="session-mobile-header">
                      <span
                        style={{ fontFamily: "monospace", fontWeight: 600 }}
                      >
                        {sess.ip_address}
                      </span>
                      {sess.is_current === true ? (
                        <StatusBadge status="active" label="Current Session" />
                      ) : sess.is_current === false ? (
                        <StatusBadge status="info" label="Other Device" />
                      ) : (
                        <StatusBadge status="active" label="Active Session" />
                      )}
                    </div>
                    <div
                      style={{
                        color: "var(--tsl-text-muted)",
                        fontSize: 12,
                        wordBreak: "break-all",
                      }}
                    >
                      {sess.user_agent}
                    </div>
                    <div style={{ fontSize: 12, color: "var(--tsl-text)" }}>
                      Last active: {formatActivity(sess.last_activity)}
                    </div>
                  </div>
                ))}
              </div>

              {/* Desktop table view */}
              <div
                className="session-table-desktop table-responsive"
                role="region"
                aria-label="Active browser sessions table"
                tabIndex={0}
              >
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
                        <td style={{ fontFamily: "monospace" }}>
                          {sess.ip_address}
                        </td>
                        <td
                          style={{
                            maxWidth: "350px",
                            overflow: "hidden",
                            textOverflow: "ellipsis",
                            whiteSpace: "nowrap",
                          }}
                          title={sess.user_agent}
                        >
                          {sess.user_agent}
                        </td>
                        <td>{formatActivity(sess.last_activity)}</td>
                        <td>
                          {sess.is_current === true ? (
                            <StatusBadge
                              status="active"
                              label="Current Session"
                            />
                          ) : sess.is_current === false ? (
                            <StatusBadge status="info" label="Other Device" />
                          ) : (
                            <StatusBadge
                              status="active"
                              label="Active Session"
                            />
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
