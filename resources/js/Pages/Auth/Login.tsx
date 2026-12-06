import React, { useState } from "react";
import { Head, Link, useForm } from "@inertiajs/react";
import AuthLayout from "@/Layouts/AuthLayout";
import { Eye, EyeOff, Lock, User, ArrowRight } from "lucide-react";

interface LoginProps {
  registrationEnabled: boolean;
}

export default function Login({ registrationEnabled }: LoginProps) {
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
    <AuthLayout>
      <Head title="Sign In — TSL Business" />

      <h2>Welcome Back</h2>
      <p>Sign in to access your company ledger, invoices and reports.</p>

      {form.errors.login && (
        <div
          className="flash-banner error"
          style={{ padding: "8px 12px", fontSize: 12 }}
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
                right: 8,
                top: "50%",
                transform: "translateY(-50%)",
                background: "none",
                border: "none",
                color: "var(--tsl-text-muted)",
                cursor: "pointer",
                display: "flex",
                alignItems: "center",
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
          style={{ width: "100%", marginTop: 8 }}
        >
          {form.processing ? "Signing In..." : "Sign In"}
        </button>
      </form>

      {registrationEnabled && (
        <div
          style={{
            marginTop: 24,
            paddingTop: 16,
            borderTop: "1px solid var(--tsl-border)",
            textAlign: "center",
            fontSize: 13,
            color: "var(--tsl-text-muted)",
          }}
        >
          New to TSL Business?{" "}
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
