import React, { useState } from "react";
import { Head, Link, useForm } from "@inertiajs/react";
import AuthLayout, { PortalBrandingProps } from "@/Layouts/AuthLayout";
import { Eye, EyeOff } from "lucide-react";

export default function Register({
  portalBranding,
}: {
  portalBranding?: Partial<PortalBrandingProps> | null;
}) {
  const [showPassword, setShowPassword] = useState(false);

  const form = useForm({
    name: "",
    company_name: "",
    username: "",
    email: "",
    password: "",
    password_confirmation: "",
  });

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    form.post("/register");
  };

  return (
    <AuthLayout branding={portalBranding}>
      <Head title="Create Account — TSL Business" />

      <h2>Create Your Account</h2>
      <p>
        Set up your business workspace, owner account, and default chart of
        accounts.
      </p>

      <form
        onSubmit={handleSubmit}
        style={{ display: "flex", flexDirection: "column", gap: 14 }}
      >
        <div className="form-group">
          <label htmlFor="name">Full Name</label>
          <input
            id="name"
            type="text"
            value={form.data.name}
            onChange={(e) => form.setData("name", e.target.value)}
            className={form.errors.name ? "is-invalid" : ""}
            placeholder="e.g. Adebayo Ogunlesi"
            required
            autoFocus
          />
          {form.errors.name && (
            <div className="field-error">{form.errors.name}</div>
          )}
        </div>

        <div className="form-group">
          <label htmlFor="company_name">Company / Business Name</label>
          <input
            id="company_name"
            type="text"
            value={form.data.company_name}
            onChange={(e) => form.setData("company_name", e.target.value)}
            className={form.errors.company_name ? "is-invalid" : ""}
            placeholder="e.g. Acme Industries Ltd"
            required
          />
          {form.errors.company_name && (
            <div className="field-error">{form.errors.company_name}</div>
          )}
        </div>

        <div className="form-group">
          <label htmlFor="username">Username (Letters, numbers, dashes)</label>
          <input
            id="username"
            type="text"
            value={form.data.username}
            onChange={(e) => form.setData("username", e.target.value)}
            className={form.errors.username ? "is-invalid" : ""}
            placeholder="e.g. adebayo_director"
            required
          />
          {form.errors.username && (
            <div className="field-error">{form.errors.username}</div>
          )}
        </div>

        <div className="form-group">
          <label htmlFor="email">Work Email</label>
          <input
            id="email"
            type="email"
            value={form.data.email}
            onChange={(e) => form.setData("email", e.target.value)}
            className={form.errors.email ? "is-invalid" : ""}
            placeholder="name@company.com"
            required
          />
          {form.errors.email && (
            <div className="field-error">{form.errors.email}</div>
          )}
        </div>

        <div className="form-group">
          <label htmlFor="password">Password (minimum 10 characters)</label>
          <div style={{ position: "relative" }}>
            <input
              id="password"
              type={showPassword ? "text" : "password"}
              value={form.data.password}
              onChange={(e) => form.setData("password", e.target.value)}
              className={form.errors.password ? "is-invalid" : ""}
              placeholder="••••••••••••"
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
          <label htmlFor="password_confirmation">Confirm Password</label>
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
          {form.processing ? "Creating Company Ledger..." : "Create Account"}
        </button>
      </form>

      <div
        style={{
          marginTop: 20,
          paddingTop: 16,
          borderTop: "1px solid var(--tsl-border)",
          textAlign: "center",
          fontSize: 13,
          color: "var(--tsl-text-muted)",
        }}
      >
        Already registered?{" "}
        <Link
          href="/login"
          style={{ color: "var(--tsl-blue)", fontWeight: 600 }}
        >
          Sign in
        </Link>
      </div>
    </AuthLayout>
  );
}
