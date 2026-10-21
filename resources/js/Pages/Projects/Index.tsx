import React, { useState } from 'react';
import { Head, useForm, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import {
  Title,
  Card,
  StatCard,
  Money,
  StatusBadge,
  Modal,
  ErrorSummary,
  FieldError,
  EmptyState,
} from '@/Components/UI';
import { Project, Contact, SharedProps, ALLOWED_CURRENCIES } from '@/types';
import { FolderKanban, Plus, Briefcase, DollarSign } from 'lucide-react';

interface ProjectsIndexProps {
  projects: Project[];
  customers: Contact[];
}

export default function ProjectsIndex({
  projects = [],
  customers = [],
}: ProjectsIndexProps) {
  const { company, auth } = usePage<SharedProps>().props;
  const canManage = auth.permissions.includes('projects.manage');
  const baseCurrency = company?.base_currency || 'NGN';

  const [showCreateModal, setShowCreateModal] = useState(false);

  const form = useForm({
    code: '',
    name: '',
    contact_id: '',
    currency: baseCurrency,
    budget: '',
    contract_value: '',
  });

  const handleCreate = (e: React.FormEvent) => {
    e.preventDefault();
    if (!canManage) return;
    form.post('/projects', {
      onSuccess: () => {
        setShowCreateModal(false);
        form.reset();
      },
    });
  };

  // Aggregates
  const totals = new Map<string,{contract:bigint;budget:bigint}>();
  projects.forEach(p => {
    const group = totals.get(p.currency) || {contract:0n,budget:0n};
    group.contract += BigInt(p.contract_value_minor);
    group.budget += BigInt(p.budget_minor);
    totals.set(p.currency, group);
  });

  return (
    <AppLayout>
      <Head title="Projects & Contracts — TSL Business" />

      <Title
        title="Projects & Contracts"
        sub="Register projects, customer links, budgets and contract values by currency."
        actions={canManage &&
          <button
            type="button"
            className="btn btn-primary"
            onClick={() => setShowCreateModal(true)}
          >
            <Plus size={14} /> Create Project
          </button>
        }
      />

      <ErrorSummary errors={form.errors} />

      <div className="grid grid-cols-3" style={{ marginBottom: 20 }}>
        <StatCard
          label="Registered Projects"
          value={String(projects.length)}
          isMoney={false}
          meta={<span className="text-muted">Project register</span>}
        />
        <Card title="Contract Values by Currency">{Array.from(totals, ([currency,total]) => <p key={currency}><Money amount={total.contract.toString()} currency={currency}/></p>)}</Card>
        <Card title="Budgets by Currency">{Array.from(totals, ([currency,total]) => <p key={currency}><Money amount={total.budget.toString()} currency={currency}/></p>)}</Card>
      </div>

      <Card>
        {projects.length === 0 ? (
          <EmptyState
            title="No Projects Configured"
            description="Create a project with its customer, budget and contract value. Time tracking and profitability reports are unavailable."
            action={canManage &&
              <button
                type="button"
                className="btn btn-primary btn-sm"
                onClick={() => setShowCreateModal(true)}
              >
                <Plus size={14} /> Create Project
              </button>
            }
            icon={FolderKanban}
          />
        ) : (
          <div className="table-wrapper">
            <table>
              <thead>
                <tr>
                  <th>Code</th>
                  <th>Project Name</th>
                  <th>Customer</th>
                  <th className="text-right">Budget</th>
                  <th className="text-right">Contract Value</th>
                  <th>Status</th>
                </tr>
              </thead>
              <tbody>
                {projects.map(p => (
                  <tr key={p.id}>
                    <td className="font-semibold">{p.code}</td>
                    <td>
                      <div className="font-semibold">{p.name}</div>
                    </td>
                    <td>{p.contact?.name || 'Internal / General'}</td>
                    <td className="text-right font-medium tabular">
                      <Money amount={p.budget_minor} currency={p.currency} />
                    </td>
                    <td className="text-right font-bold tabular text-primary">
                      <Money amount={p.contract_value_minor} currency={p.currency} />
                    </td>
                    <td>
                      <StatusBadge value={p.status} />
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>

      {/* Create Project Modal */}
      <Modal
        isOpen={showCreateModal && canManage}
        onClose={() => setShowCreateModal(false)}
        title="Create New Project"
      >
        <ErrorSummary errors={form.errors} />
        <form onSubmit={handleCreate} style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="code">Project Code</label>
              <input
                id="code"
                type="text"
                value={form.data.code}
                onChange={e => form.setData('code', e.target.value)}
                placeholder="e.g. PRJ-2026-001"
                required
              />
              <FieldError error={form.errors.code} />
            </div>

            <div className="form-group">
              <label htmlFor="currency">Currency</label>
              <select
                id="currency"
                value={form.data.currency}
                onChange={e => form.setData('currency', e.target.value)}
              >
                {ALLOWED_CURRENCIES.map(curr => (
                  <option key={curr} value={curr}>
                    {curr}
                  </option>
                ))}
              </select>
              <FieldError error={form.errors.currency} />
            </div>
          </div>

          <div className="form-group">
            <label htmlFor="name">Project Name</label>
            <input
              id="name"
              type="text"
              value={form.data.name}
              onChange={e => form.setData('name', e.target.value)}
              placeholder="e.g. ERP Implementation Phase 1"
              required
            />
            <FieldError error={form.errors.name} />
          </div>

          <div className="form-group">
            <label htmlFor="contact_id">Client / Customer (Optional)</label>
            <select
              id="contact_id"
              value={form.data.contact_id}
              onChange={e => form.setData('contact_id', e.target.value)}
            >
              <option value="">Internal / Unassigned</option>
              {customers.map(c => (
                <option key={c.id} value={c.id}>
                  {c.name}
                </option>
              ))}
            </select>
            <FieldError error={form.errors.contact_id} />
          </div>

          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="budget">Budget ({form.data.currency})</label>
              <input
                id="budget"
                type="number"
                step="0.01"
                min="0"
                value={form.data.budget}
                onChange={e => form.setData('budget', e.target.value)}
                placeholder="0.00"
              />
              <FieldError error={form.errors.budget} />
            </div>

            <div className="form-group">
              <label htmlFor="contract_value">Contract Value ({form.data.currency})</label>
              <input
                id="contract_value"
                type="number"
                step="0.01"
                min="0"
                value={form.data.contract_value}
                onChange={e => form.setData('contract_value', e.target.value)}
                placeholder="0.00"
              />
              <FieldError error={form.errors.contract_value} />
            </div>
          </div>

          <div className="modal-footer">
            <button
              type="button"
              className="btn btn-secondary"
              onClick={() => setShowCreateModal(false)}
            >
              Cancel
            </button>
            <button
              type="submit"
              className="btn btn-primary"
              disabled={form.processing}
            >
              {form.processing ? 'Creating...' : 'Create Project'}
            </button>
          </div>
        </form>
      </Modal>
    </AppLayout>
  );
}
