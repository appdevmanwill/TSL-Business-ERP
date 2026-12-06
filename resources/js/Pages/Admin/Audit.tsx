import React, { useState } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Card, EmptyState, ErrorSummary, Pagination, Title } from '@/Components/UI';
import AppLayout from '@/Layouts/AppLayout';
import { PageList, SharedProps } from '@/types';
import '../../../css/business-workflows.css';

const categories = {
  all: 'All events',
  access: 'Access and security',
  exports: 'Exports',
  master: 'Master data',
  finance: 'Financial actions',
} as const;

const eventNames: Record<string, string> = {
  'access.denied': 'Access denied',
  'auth.login.succeeded': 'Signed in',
  'auth.login.failed': 'Sign-in failed',
  'auth.logout': 'Signed out',
  'auth.company_switched': 'Switched company',
  'data.export_prepared': 'Export prepared',
  'account.created': 'Ledger account created',
  'company.bank.created': 'Bank profile created',
  'bank.statement.matched': 'Statement row matched',
  'bank.statement.unmatched': 'Statement match removed',
  'tax.withholding.rule_published': 'Withholding rule published',
  'tax.withholding.rule_ended': 'Withholding rule validity updated',
  'tax.withholding.recorded': 'Withholding recorded',
  'tax.withholding.remitted': 'Withholding remittance recorded',
  'company.settings.updated': 'Company settings updated',
};

type Event = {
  id: number;
  event: string;
  actor: string | null;
  record_id: number | null;
  created_at: string | null;
  details: {
    route?: string;
    method?: string;
    permission?: string;
    outcome?: string;
    export?: string;
    records?: Record<string, string | number>;
  };
};

export default function Audit({ events, category, from, to, platform, canViewPlatform, canViewCompany, timeZone }: {
  events: PageList<Event>;
  category: keyof typeof categories;
  from: string;
  to: string;
  platform: boolean;
  canViewPlatform: boolean;
  canViewCompany: boolean;
  timeZone: string;
}) {
  const { errors, company } = usePage<SharedProps>().props;
  const [filters, setFilters] = useState({ category, from, to });
  const path = platform ? '/platform/audit' : '/admin/audit';
  const title = platform ? 'Platform Audit Trail' : 'Audit Trail';

  return (
    <AppLayout>
      <Head title={title} />
      <Title title={title}
        sub={platform ? 'Authentication and security events recorded outside a company.' : `Recorded actions for ${company?.name || 'the selected company'}.`}
        actions={<>
          {platform && canViewCompany && <Link className="btn btn-secondary" href="/admin/audit">Company Audit Trail</Link>}
          {!platform && canViewPlatform && <Link className="btn btn-secondary" href="/platform/audit">Platform Audit Trail</Link>}
        </>}
      />
      <div className="workflow-section">
        <Card title="Filter events" subtitle={`Dates follow ${timeZone}.`}>
          <form className="workflow-form" onSubmit={event => { event.preventDefault(); router.get(path, filters, { preserveScroll: true }); }}>
            <ErrorSummary errors={errors} />
            <div className="workflow-grid">
              <div className="form-group">
                <label htmlFor="audit-category">Category</label>
                <select id="audit-category" value={filters.category} onChange={event => setFilters({ ...filters, category: event.target.value as keyof typeof categories })}>
                  {Object.entries(categories).map(([key, label]) => <option key={key} value={key}>{label}</option>)}
                </select>
              </div>
              <label>
                From date
                <input type="date" value={filters.from} onChange={event => setFilters({ ...filters, from: event.target.value })} />
              </label>
              <label>
                To date
                <input type="date" min={filters.from || undefined} value={filters.to} onChange={event => setFilters({ ...filters, to: event.target.value })} />
              </label>
            </div>
            <div className="workflow-actions">
              <button className="btn btn-primary">Apply Filters</button>
              <Link className="btn btn-secondary" href={path}>Clear Filters</Link>
            </div>
          </form>
        </Card>
        <Card title="Recorded events">
          {events.data.length === 0 ? <EmptyState title="No matching audit events" description="Choose another date range or category." /> : (
            <div className="table-responsive" role="region" aria-label="Recorded audit events" tabIndex={0}>
              <table className="data-table">
                <thead>
                  <tr><th scope="col">Event</th><th scope="col">Actor</th><th scope="col">Time</th><th scope="col">Details</th></tr>
                </thead>
                <tbody>
                  {events.data.map(event => (
                    <tr key={event.id}>
                      <td>{eventNames[event.event] ?? event.event.replace(/[._]/g, ' ')}</td>
                      <td>{event.actor ?? 'Unidentified or historical actor'}</td>
                      <td>{event.created_at && <time dateTime={event.created_at}>{new Date(event.created_at).toLocaleString(undefined, { timeZone })}</time>}</td>
                      <td>
                        {event.record_id !== null && <div>Record #{event.record_id}</div>}
                        {event.details.export && <div>{event.details.export}</div>}
                        {event.details.route && <div>{event.details.method} {event.details.route}</div>}
                        {event.details.permission && <div>Required permission {event.details.permission}</div>}
                        {event.details.outcome && <div>{event.details.outcome.replace(/_/g, ' ')}</div>}
                        {Object.entries(event.details.records ?? {}).map(([key, value]) => <div key={key}>{key.replace(/_/g, ' ')} #{value}</div>)}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
          <Pagination p={events} />
        </Card>
      </div>
    </AppLayout>
  );
}
