import React, { useState } from "react";
import { Head, Link, useForm } from "@inertiajs/react";
import AuthLayout, { PortalBrandingProps } from "@/Layouts/AuthLayout";
import { Eye, EyeOff } from "lucide-react";

export default function ResetPassword({
  token,
  email,
  portalBranding,
}: {
  token: string;
  email: string;
  portalBranding?: Partial<PortalBrandingProps> | null;
}) {
  const [showPassword, setShowPassword] = useState(false);

  const form = useForm({
    token,
    email: email || "",
    password: "",
    password_confirmation: "",
  });

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    form.post("/reset-password");
  };

  return (
    <AuthLayout branding={portalBranding}>
      <Head title="Reset Password — TSL Business" />

      <h2>Choose a New Password</h2>
      <p>Set a strong password with at least 10 characters.</p>

      <form
        onSubmit={handleSubmit}
        style={{ display: "flex", flexDirection: "column", gap: 14 }}
      >
        <div className="form-group">
          <label htmlFor="email">Account Email</label>
          <input
            id="email"
            type="email"
            value={form.data.email}
            readOnly
            className="text-muted"
            style={{ background: "var(--tsl-surface-soft)" }}
          />
        </div>

        <div className="form-group">
          <label htmlFor="password">New Password (min 10 characters)</label>
          <div style={{ position: "relative" }}>
            <input
              id="password"
              type={showPassword ? "text" : "password"}
              value={form.data.password}
              onChange={(e) => form.setData("password", e.target.value)}
              className={form.errors.password ? "is-invalid" : ""}
              placeholder="••••••••••••"
              required
              autoFocus
              style={{ paddingRight: 52 }}
            />
            <button
              type="button"
              onClick={() => setShowPassword(!showPassword)}
              style={{
                position: "absolute",
                right: 8,
                top: "50%",
                transform: "translateY(-50%)",
                background: "none",
                border: "none",
                color: "var(--tsl-text-muted)",
                cursor: "pointer",
                padding: 4,
                minWidth: 44,
                minHeight: 44,
              }}
              aria-pressed={showPassword}
              aria-label={showPassword ? "Hide password" : "Show password"}
            >
              {showPassword ? <EyeOff size={16} /> : <Eye size={16} />}
            </button>
          </div>
          {form.errors.password && (
            <div className="field-error">{form.errors.password}</div>
          )}
        </div>

        <div className="form-group">
          <label htmlFor="password_confirmation">Confirm New Password</label>
          <input
            id="password_confirmation"
            type={showPassword ? "text" : "password"}
            value={form.data.password_confirmation}
            onChange={(e) =>
              form.setData("password_confirmation", e.target.value)
            }
            className={form.errors.password_confirmation ? "is-invalid" : ""}
            placeholder="••••••••••••"
            required
          />
          {form.errors.password_confirmation && (
            <div className="field-error">
              {form.errors.password_confirmation}
            </div>
          )}
        </div>

        <button
          type="submit"
          className="btn btn-primary btn-lg"
          disabled={form.processing}
          style={{ width: "100%", marginTop: 8 }}
        >
          {form.processing ? "Resetting Password..." : "Reset Password"}
        </button>
      </form>

      <div style={{ marginTop: 20, textAlign: "center" }}>
        <Link
          href="/login"
          style={{ fontSize: 13, color: "var(--tsl-blue)", fontWeight: 600 }}
        >
          Back to Sign In
        </Link>
      </div>
    </AuthLayout>
  );
}
