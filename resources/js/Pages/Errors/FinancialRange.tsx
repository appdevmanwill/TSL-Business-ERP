import React from 'react';
import { Head } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';

export default function FinancialRange({ message }: { message: string }) {
  return (
    <AppLayout>
      <Head title="Financial view unavailable" />
      <section className="card" role="alert" aria-labelledby="financial-range-title" style={{ padding: 24 }}>
        <h1 id="financial-range-title">Financial view unavailable</h1>
        <p>{message}</p>
        <p>The requested figures could not be displayed. Use the navigation to continue working, then review the reporting scope before trying again.</p>
      </section>
    </AppLayout>
  );
}
