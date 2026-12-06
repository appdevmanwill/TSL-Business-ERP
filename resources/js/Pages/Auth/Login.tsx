import React, { useState } from "react";
import { Head, Link, useForm } from "@inertiajs/react";
import AuthLayout, {
  DEFAULT_PORTAL_BRANDING,
  PortalBrandingProps,
} from "@/Layouts/AuthLayout";
import { Eye, EyeOff } from "lucide-react";

interface LoginProps {
  registrationEnabled: boolean;
  portalBranding?: Partial<PortalBrandingProps> | null;
}

export default function Login({
  registrationEnabled,
  portalBranding,
}: LoginProps) {
  const b: PortalBrandingProps = {
    ...DEFAULT_PORTAL_BRANDING,
    ...(portalBranding || {}),
  };
  const [showPassword, setShowPassword] = useState(false);

  const form = useForm({
    login: "",
    password: "",
    remember: false,
  });

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    form.post("/login");
  };

  return (
    <AuthLayout branding={b}>
      <Head title={`Sign In — ${b.brand_name}`} />

      <h2>{b.login_heading}</h2>
      <p>{b.login_subtitle}</p>

      {form.errors.login && (
        <div
          className="flash-banner error"
          style={{ padding: "10px 12px", fontSize: 13, marginBottom: 16 }}
        >
          {form.errors.login}
        </div>
      )}

      <form
        onSubmit={handleSubmit}
        style={{ display: "flex", flexDirection: "column", gap: 16 }}
      >
        <div className="form-group">
          <label htmlFor="login">Email or Username</label>
          <div style={{ position: "relative" }}>
            <input
              id="login"
              type="text"
              value={form.data.login}
              onChange={(e) => form.setData("login", e.target.value)}
              className={form.errors.login ? "is-invalid" : ""}
              placeholder="e.g. director@company.com or username"
              autoComplete="username"
              required
              autoFocus
            />
          </div>
          {form.errors.login && (
            <div className="field-error">{form.errors.login}</div>
          )}
        </div>

        <div className="form-group">
          <div
            style={{
              display: "flex",
              justifyContent: "space-between",
              alignItems: "center",
            }}
          >
            <label htmlFor="password" style={{ margin: 0 }}>
              Password
            </label>
            {b.show_forgot_password && (
              <Link
                href="/forgot-password"
                style={{
                  fontSize: 12,
                  color: "var(--tsl-blue)",
                  fontWeight: 600,
                }}
              >
                Forgot password?
              </Link>
            )}
          </div>
          <div style={{ position: "relative" }}>
            <input
              id="password"
              type={showPassword ? "text" : "password"}
              value={form.data.password}
              onChange={(e) => form.setData("password", e.target.value)}
              className={form.errors.password ? "is-invalid" : ""}
              placeholder="••••••••••••"
              autoComplete="current-password"
              required
              style={{ paddingRight: 52 }}
            />
            <button
              type="button"
              onClick={() => setShowPassword(!showPassword)}
              style={{
                position: "absolute",
                right: 6,
                top: "50%",
                transform: "translateY(-50%)",
                background: "none",
                border: "none",
                color: "var(--tsl-text-muted)",
                cursor: "pointer",
                display: "flex",
                alignItems: "center",
                justifyContent: "center",
                padding: 4,
                minWidth: 40,
                minHeight: 40,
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

        <div style={{ display: "flex", alignItems: "center", gap: 8 }}>
          <input
            id="remember"
            type="checkbox"
            checked={form.data.remember}
            onChange={(e) => form.setData("remember", e.target.checked)}
            style={{ width: "auto", minHeight: "auto", cursor: "pointer" }}
          />
          <label
            htmlFor="remember"
            style={{ margin: 0, cursor: "pointer", fontWeight: 500 }}
          >
            Remember me on this device
          </label>
        </div>

        <button
          type="submit"
          className="btn btn-primary btn-lg"
          disabled={form.processing}
          style={{ width: "100%", marginTop: 6 }}
        >
          {form.processing ? "Signing In..." : "Sign In"}
        </button>
      </form>

      {registrationEnabled && (
        <div
          style={{
            marginTop: 22,
            paddingTop: 16,
            borderTop: "1px solid var(--tsl-border)",
            textAlign: "center",
            fontSize: 13,
            color: "var(--tsl-text-muted)",
          }}
        >
          New to {b.brand_name}?{" "}
          <Link
            href="/register"
            style={{ color: "var(--tsl-blue)", fontWeight: 600 }}
          >
            Create an account
          </Link>
        </div>
      )}
    </AuthLayout>
  );
}
