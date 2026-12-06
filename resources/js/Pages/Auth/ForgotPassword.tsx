import React from 'react';
import { Head, Link, useForm } from '@inertiajs/react';
import AuthLayout, { PortalBrandingProps } from '@/Layouts/AuthLayout';
import { ArrowLeft } from 'lucide-react';

export default function ForgotPassword({ portalBranding }: { portalBranding?: Partial<PortalBrandingProps> | null }) {
  const form = useForm({ email: '' });

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    form.post('/forgot-password');
  };

  return (
    <AuthLayout branding={portalBranding}>
      <Head title="Forgot Password — TSL Business" />

      <h2>Reset Your Password</h2>
      <p>Enter your account email to receive secure recovery instructions.</p>

      {form.wasSuccessful && (
        <div className="flash-banner success" style={{ fontSize: 13 }}>
          If an account exists with this email address, password reset instructions have been sent.
        </div>
      )}

      <form onSubmit={handleSubmit} style={{ display: 'flex', flexDirection: 'column', gap: 16 }}>
        <div className="form-group">
          <label htmlFor="email">Registered Email</label>
          <input
            id="email"
            type="email"
            value={form.data.email}
            onChange={e => form.setData('email', e.target.value)}
            className={form.errors.email ? 'is-invalid' : ''}
            placeholder="name@company.com"
            required
            autoFocus
          />
          {form.errors.email && <div className="field-error">{form.errors.email}</div>}
        </div>

        <button
          type="submit"
          className="btn btn-primary btn-lg"
          disabled={form.processing}
          style={{ width: '100%' }}
        >
          {form.processing ? 'Sending Link...' : 'Send Password Reset Link'}
        </button>
      </form>

      <div style={{ marginTop: 20, textAlign: 'center' }}>
        <Link
          href="/login"
          style={{
            display: 'inline-flex',
            alignItems: 'center',
            gap: 6,
            fontSize: 13,
            color: 'var(--tsl-blue)',
            fontWeight: 600,
          }}
        >
          <ArrowLeft size={14} /> Back to Sign In
        </Link>
      </div>
    </AuthLayout>
  );
}