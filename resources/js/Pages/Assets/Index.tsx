import { companyToday } from '@/calendar';
import React, { useState } from 'react';
import { Head, useForm, router, usePage } from '@inertiajs/react';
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
import { FixedAsset, Account, SharedProps } from '@/types';
import { Boxes, Plus, TrendingDown, Calendar, AlertCircle, CheckCircle2 } from 'lucide-react';

interface AssetsIndexProps {
  assets: FixedAsset[];
  accounts: Account[];
}

/** Keep register totals exact even when many individually supported assets exceed Number's range. */
export const summarizeAssetTotals = (assets: FixedAsset[]) => {
  let totalCost = 0n;
  let totalDepr = 0n;
  for (const asset of assets) {
    if (!Number.isSafeInteger(asset.cost_minor) || !Number.isSafeInteger(asset.accumulated_depreciation_minor)) {
      throw new Error('Asset amounts exceed the supported monetary range.');
    }
    totalCost += BigInt(asset.cost_minor);
    totalDepr += BigInt(asset.accumulated_depreciation_minor);
  }
  return { totalCost: totalCost.toString(), totalDepr: totalDepr.toString(), netBookValue: (totalCost - totalDepr).toString() };
};

export default function AssetsIndex({
  assets = [],
  accounts = [],
}: AssetsIndexProps) {
  const { company, auth } = usePage<SharedProps>().props;
  const canManage = auth.permissions.includes('assets.manage');
  const canPost = auth.permissions.includes('assets.post');
  const baseCurrency = company?.base_currency || 'NGN';

  const [showCreateModal, setShowCreateModal] = useState(false);
  const [depreciatingAsset, setDepreciatingAsset] = useState<FixedAsset | null>(null);

  // Filter asset accounts
  const assetAccounts = accounts.filter(a => a.type === 'asset' && !!a.active);
  const contraAccounts = assetAccounts.filter(a => a.subtype === 'accumulated_depreciation' && a.normal_balance === 'credit');
  const expenseAccounts = accounts.filter(a => a.type === 'expense' && !!a.active);

  // Create Asset Form
  const form = useForm({
    name: '',
    category: 'Equipment',
    asset_account_id: '',
    accum_depr_account_id: '',
    depr_expense_account_id: '',
    acquired_on: companyToday(company?.timezone),
    cost: '',
    residual_value: '0.00',
    useful_life_months: '36',
  });

  const handleCreate = (e: React.FormEvent) => {
    e.preventDefault();
    if (!canManage) return;
    form.post('/assets', {
      onSuccess: () => {
        setShowCreateModal(false);
        form.reset();
      },
    });
  };

  // Depreciate Form
  const deprForm = useForm({
    date: companyToday(company?.timezone),
  });

  const handleDepreciate = (e: React.FormEvent) => {
    e.preventDefault();
    if (!depreciatingAsset || !canPost) return;

    deprForm.post(`/assets/${depreciatingAsset.id}/depreciate`, {
      onSuccess: () => {
        setDepreciatingAsset(null);
      },
    });
  };

  // Aggregates
  const { totalCost, totalDepr, netBookValue } = summarizeAssetTotals(assets);

  return (
    <AppLayout>
      <Head title="Fixed Assets & Depreciation — TSL Business" />

      <Title
        title="Fixed Asset Register"
        sub="Track physical assets, acquisition costs, useful lives, and deterministic straight-line depreciation."
        actions={canManage &&
          <button
            type="button"
            className="btn btn-primary"
            onClick={() => setShowCreateModal(true)}
          >
            <Plus size={14} /> Add Fixed Asset
          </button>
        }
      />

      <ErrorSummary errors={form.errors} />

      <div className="grid grid-cols-3" style={{ marginBottom: 20 }}>
        <StatCard
          label="Total Historical Cost"
          value={totalCost}
          currency={baseCurrency}
          meta={<span className="text-muted">{assets.length} registered assets</span>}
        />
        <StatCard
          label="Accumulated Depreciation"
          value={totalDepr}
          currency={baseCurrency}
          meta={<span className="text-danger">Total ledger write-down</span>}
        />
        <StatCard
          label="Net Book Value (Carrying)"
          value={netBookValue}
          currency={baseCurrency}
          meta={<span className="text-success font-semibold">Remaining balance sheet value</span>}
        />
      </div>

      <Card>
        {assets.length === 0 ? (
          <EmptyState
            title="No Fixed Assets Registered"
            description="Add equipment, vehicles, buildings or furniture to track monthly straight-line depreciation."
            action={canManage &&
              <button
                type="button"
                className="btn btn-primary btn-sm"
                onClick={() => setShowCreateModal(true)}
              >
                <Plus size={14} /> Add Fixed Asset
              </button>
            }
            icon={Boxes}
          />
        ) : (
          <div className="table-wrapper">
            <table>
              <thead>
                <tr>
                  <th>Asset Name</th>
                  <th>Category</th>
                  <th>Acquired</th>
                  <th>Useful Life</th>
                  <th className="text-right">Cost</th>
                  <th className="text-right">Accum. Depr.</th>
                  <th className="text-right">Net Book Value</th>
                  <th>Status</th>
                  <th>Action</th>
                </tr>
              </thead>
              <tbody>
                {assets.map(a => {
                  const nbv = a.cost_minor - a.accumulated_depreciation_minor;
                  return (
                    <tr key={a.id}>
                      <td className="font-semibold">{a.name}</td>
                      <td>
                        <span className="badge badge-neutral">{a.category}</span>
                      </td>
                      <td>{a.acquired_on}</td>
                      <td>{a.useful_life_months} months</td>
                      <td className="text-right font-medium tabular">
                        <Money amount={a.cost_minor} currency={baseCurrency} />
                      </td>
                      <td className="text-right font-medium tabular text-muted">
                        <Money amount={a.accumulated_depreciation_minor} currency={baseCurrency} />
                      </td>
                      <td className="text-right font-bold tabular text-primary">
                        <Money amount={nbv} currency={baseCurrency} />
                      </td>
                      <td>
                        <StatusBadge value={a.status} />
                      </td>
                      <td>
                        <button
                          type="button"
                          className="btn btn-secondary btn-sm"
                          onClick={() => setDepreciatingAsset(a)}
                          disabled={!canPost || a.status !== 'active'}
                          title="Preview and post deterministic monthly depreciation"
                        >
                          <TrendingDown size={13} /> Depreciate
                        </button>
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
        )}
      </Card>

      {/* Create Asset Modal */}
      <Modal
        isOpen={showCreateModal && canManage}
        onClose={() => setShowCreateModal(false)}
        title="Add Fixed Asset"
        size="large"
      >
        <ErrorSummary errors={form.errors} />
        <form onSubmit={handleCreate} style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="name">Asset Description / Name</label>
              <input
                id="name"
                type="text"
                value={form.data.name}
                onChange={e => form.setData('name', e.target.value)}
                placeholder="e.g. Dell PowerEdge Server, Toyota Hilux Van"
                required
              />
              <FieldError error={form.errors.name} />
            </div>

            <div className="form-group">
              <label htmlFor="category">Asset Category</label>
              <select
                id="category"
                value={form.data.category}
                onChange={e => form.setData('category', e.target.value)}
                required
              >
                <option value="Equipment">Office Equipment & Computers</option>
                <option value="Vehicles">Motor Vehicles</option>
                <option value="Furniture">Furniture & Fittings</option>
                <option value="Buildings">Buildings & Leasehold Improvements</option>
                <option value="Plant">Plant & Machinery</option>
              </select>
              <FieldError error={form.errors.category} />
            </div>
          </div>

          <div className="grid grid-cols-3">
            <div className="form-group">
              <label htmlFor="cost">Acquisition Cost ({baseCurrency})</label>
              <input
                id="cost"
                type="number"
                step="0.01"
                min="0.01"
                value={form.data.cost}
                onChange={e => form.setData('cost', e.target.value)}
                placeholder="0.00"
                required
              />
              <FieldError error={form.errors.cost} />
            </div>

            <div className="form-group">
              <label htmlFor="residual_value">Residual (Salvage) Value</label>
              <input
                id="residual_value"
                type="number"
                step="0.01"
                min="0"
                value={form.data.residual_value}
                onChange={e => form.setData('residual_value', e.target.value)}
                placeholder="0.00"
              />
              <FieldError error={form.errors.residual_value} />
            </div>

            <div className="form-group">
              <label htmlFor="useful_life_months">Useful Life (Months)</label>
              <input
                id="useful_life_months"
                type="number"
                min="1"
                value={form.data.useful_life_months}
                onChange={e => form.setData('useful_life_months', e.target.value)}
                placeholder="36"
                required
              />
              <FieldError error={form.errors.useful_life_months} />
            </div>
          </div>

          <div className="form-group">
            <label htmlFor="acquired_on">Acquisition Date</label>
            <input
              id="acquired_on"
              type="date"
              value={form.data.acquired_on}
              onChange={e => form.setData('acquired_on', e.target.value)}
              required
            />
            <FieldError error={form.errors.acquired_on} />
          </div>

          <div className="grid grid-cols-3">
            <div className="form-group">
              <label htmlFor="asset_account_id">Asset Balance Account</label>
              <select
                id="asset_account_id"
                value={form.data.asset_account_id}
                onChange={e => form.setData('asset_account_id', e.target.value)}
                required
              >
                <option value="">Select asset account (1500)</option>
                {assetAccounts.filter(a => a.subtype !== 'accumulated_depreciation').map(a => (
                  <option key={a.id} value={a.id}>
                    {a.code} · {a.name}
                  </option>
                ))}
              </select>
              <FieldError error={form.errors.asset_account_id} />
            </div>

            <div className="form-group">
              <label htmlFor="accum_depr_account_id">Accum. Depr. Account</label>
              <select
                id="accum_depr_account_id"
                value={form.data.accum_depr_account_id}
                onChange={e => form.setData('accum_depr_account_id', e.target.value)}
                required
              >
                <option value="">Select contra account (1510)</option>
                {contraAccounts.map(a => (
                  <option key={a.id} value={a.id}>
                    {a.code} · {a.name}
                  </option>
                ))}
              </select>
              <FieldError error={form.errors.accum_depr_account_id} />
            </div>

            <div className="form-group">
              <label htmlFor="depr_expense_account_id">Depr. Expense Account</label>
              <select
                id="depr_expense_account_id"
                value={form.data.depr_expense_account_id}
                onChange={e => form.setData('depr_expense_account_id', e.target.value)}
                required
              >
                <option value="">Select expense account (6100)</option>
                {expenseAccounts.map(a => (
                  <option key={a.id} value={a.id}>
                    {a.code} · {a.name}
                  </option>
                ))}
              </select>
              <FieldError error={form.errors.depr_expense_account_id} />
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
              {form.processing ? 'Registering...' : 'Register Asset'}
            </button>
          </div>
        </form>
      </Modal>

      {/* Depreciate Confirmation Modal */}
      <Modal
        isOpen={depreciatingAsset !== null && canPost}
        onClose={() => setDepreciatingAsset(null)}
        title={`Post Depreciation: ${depreciatingAsset?.name || ''}`}
      >
        <ErrorSummary errors={deprForm.errors} />
        {depreciatingAsset && (
          <form onSubmit={handleDepreciate} style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
            <div
              style={{
                background: 'var(--tsl-surface-soft)',
                border: '1px solid var(--tsl-border)',
                borderRadius: 'var(--tsl-radius-card)',
                padding: '12px 16px',
                fontSize: 13,
              }}
            >
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: 4 }}>
                <span className="text-muted">Historical Acquisition Cost:</span>
                <span className="font-semibold tabular">
                  <Money amount={depreciatingAsset.cost_minor} currency={baseCurrency} />
                </span>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: 4 }}>
                <span className="text-muted">Current Accumulated Depreciation:</span>
                <span className="font-semibold tabular text-danger">
                  <Money amount={depreciatingAsset.accumulated_depreciation_minor} currency={baseCurrency} />
                </span>
              </div>
              <div style={{ display: 'flex', justifyContent: 'space-between', marginBottom: 4 }}>
                <span className="text-muted">Useful Life:</span>
                <span className="font-semibold">{depreciatingAsset.useful_life_months} months (Straight-Line)</span>
              </div>
              <div
                style={{
                  display: 'flex',
                  justifyContent: 'space-between',
                  paddingTop: 6,
                  borderTop: '1px dashed var(--tsl-border)',
                  color: 'var(--tsl-blue)',
                  fontWeight: 700,
                }}
              >
                <span>Current Net Book Value:</span>
                <span className="tabular">
                  <Money
                    amount={depreciatingAsset.cost_minor - depreciatingAsset.accumulated_depreciation_minor}
                    currency={baseCurrency}
                  />
                </span>
              </div>
            </div>

            <div className="form-group">
              <label htmlFor="depr_date">Depreciation Posting Date</label>
              <input
                id="depr_date"
                type="date"
                value={deprForm.data.date}
                onChange={e => deprForm.setData('date', e.target.value)}
                required
              />
              <FieldError error={deprForm.errors.date} />
            </div>

            <div className="modal-footer">
              <button
                type="button"
                className="btn btn-secondary"
                onClick={() => setDepreciatingAsset(null)}
              >
                Cancel
              </button>
              <button
                type="submit"
                className="btn btn-primary"
                disabled={deprForm.processing}
              >
                {deprForm.processing ? 'Posting Depreciation...' : 'Confirm Depreciation Posting'}
              </button>
            </div>
          </form>
        )}
      </Modal>
    </AppLayout>
  );
}
