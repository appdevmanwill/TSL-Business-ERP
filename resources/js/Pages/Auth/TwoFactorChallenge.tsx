import React, { useState } from "react";
import { Head, Link, useForm } from "@inertiajs/react";
import AuthLayout, { PortalBrandingProps } from "@/Layouts/AuthLayout";
import { ShieldCheck, KeyRound, ArrowLeft } from "lucide-react";

interface Props {
  portalBranding?: Partial<PortalBrandingProps>;
  accountLabel?: string;
}

export default function TwoFactorChallenge({
  portalBranding,
  accountLabel,
}: Props) {
  const [useRecovery, setUseRecovery] = useState(false);
  const { data, setData, post, processing, errors, clearErrors } = useForm({
    code: "",
    recovery_code: "",
  });

  const submit = (e: React.FormEvent) => {
    e.preventDefault();
    post("/two-factor-challenge");
  };

  const toggleMode = () => {
    clearErrors();
    setData({ code: "", recovery_code: "" });
    setUseRecovery((prev) => !prev);
  };

  return (
    <AuthLayout branding={portalBranding}>
      <Head title="Two-Factor Verification" />

      <div style={{ marginBottom: 20 }}>
        <h2 style={{ margin: "0 0 6px", fontSize: 22, fontWeight: 700 }}>
          Two-Factor Verification
        </h2>
        <p style={{ margin: 0, fontSize: 14, color: "var(--tsl-text-muted, #64748b)" }}>
          {accountLabel
            ? `Enter your verification code for ${accountLabel}`
            : "Enter the verification code from your authenticator app"}
        </p>
      </div>

      <form onSubmit={submit} style={{ display: "flex", flexDirection: "column", gap: 16 }}>
        {!useRecovery ? (
          <div className="form-group">
            <label htmlFor="two-factor-code" style={{ display: "flex", alignItems: "center", gap: 6 }}>
              <ShieldCheck size={15} /> 6-Digit Authenticator Code
            </label>
            <input
              id="two-factor-code"
              type="text"
              inputMode="numeric"
              autoComplete="one-time-code"
              placeholder="123456"
              maxLength={12}
              autoFocus
              required
              value={data.code}
              onChange={(e) => setData("code", e.target.value)}
              style={{
                letterSpacing: "0.22em",
                fontFamily: "monospace",
                fontSize: 18,
                textAlign: "center",
              }}
            />
            {errors.code && (
              <div style={{ color: "#b91c1c", fontSize: 13, marginTop: 4 }}>
                {errors.code}
              </div>
            )}
          </div>
        ) : (
          <div className="form-group">
            <label htmlFor="two-factor-recovery" style={{ display: "flex", alignItems: "center", gap: 6 }}>
              <KeyRound size={15} /> Single-Use Recovery Code
            </label>
            <input
              id="two-factor-recovery"
              type="text"
              autoComplete="off"
              placeholder="ABCD-EFGH-1234"
              maxLength={32}
              autoFocus
              required
              value={data.recovery_code}
              onChange={(e) => setData("recovery_code", e.target.value)}
              style={{
                letterSpacing: "0.1em",
                fontFamily: "monospace",
                fontSize: 16,
                textAlign: "center",
              }}
            />
            {errors.recovery_code && (
              <div style={{ color: "#b91c1c", fontSize: 13, marginTop: 4 }}>
                {errors.recovery_code}
              </div>
            )}
          </div>
        )}

        <button
          type="submit"
          className="btn btn-primary"
          disabled={processing}
          style={{ width: "100%", justifyContent: "center", padding: "11px 16px" }}
        >
          {processing ? "Verifying…" : "Verify & Continue"}
        </button>

        <div
          style={{
            display: "flex",
            justifyContent: "space-between",
            alignItems: "center",
            flexWrap: "wrap",
            gap: 10,
            paddingTop: 6,
            fontSize: 13,
          }}
        >
          <button
            type="button"
            onClick={toggleMode}
            style={{
              background: "none",
              border: "none",
              padding: 0,
              color: "var(--tsl-primary, #1d4ed8)",
              cursor: "pointer",
              fontWeight: 500,
            }}
          >
            {useRecovery
              ? "Use 6-digit authenticator code instead"
              : "Lost phone? Use a recovery code"}
          </button>

          <Link
            href="/login"
            style={{
              display: "inline-flex",
              alignItems: "center",
              gap: 4,
              color: "var(--tsl-text-muted, #64748b)",
              textDecoration: "none",
            }}
          >
            <ArrowLeft size={14} /> Back to sign in
          </Link>
        </div>
      </form>
    </AuthLayout>
  );
}
