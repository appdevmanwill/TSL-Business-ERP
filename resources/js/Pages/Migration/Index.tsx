import React, { useState } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import {
  Title,
  Card,
  StatusBadge,
  EmptyState,
  ErrorSummary,
  FieldError,
} from '@/Components/UI';
import { MigrationJob, SharedProps } from '@/types';
import {
  Upload,
  FileSpreadsheet,
  CheckCircle2,
  AlertTriangle,
  ArrowRight,
  ShieldCheck,
  FileCheck,
} from 'lucide-react';

interface MigrationIndexProps {
  jobs: MigrationJob[];
}

export default function MigrationIndex({ jobs = [] }: MigrationIndexProps) {
  const canCreate = usePage<SharedProps>().props.auth.permissions.includes('migration.create');
  const [dragOver, setDragOver] = useState(false);

  const form = useForm<{ file: File | null }>({
    file: null,
  });

  const handleDrop = (e: React.DragEvent) => {
    e.preventDefault();
    setDragOver(false);
    if (canCreate && e.dataTransfer.files?.[0]) {
      form.setData('file', e.dataTransfer.files[0]);
    }
  };

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (!canCreate || !form.data.file) return;
    form.post('/migration', {
      forceFormData: true,
    });
  };

  return (
    <AppLayout>
      <Head title="Financial Migration Studio — TSL Business" />

      <Title
        title="Financial Migration Studio"
        sub="Review a single-period trial balance from a workbook or CSV, confirm account mappings, then explicitly import historical balances."
      />

      <ErrorSummary errors={form.errors} />

      {/* Migration Pipeline Blueprint Steps */}
      <div
        className="card"
        style={{
          padding: '16px 20px',
          marginBottom: 20,
          background: 'var(--tsl-surface-soft)',
        }}
      >
        <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', flexWrap: 'wrap', gap: 12 }}>
          <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
            <span
              style={{
                width: 28,
                height: 28,
                borderRadius: '50%',
                background: 'var(--tsl-blue)',
                color: '#fff',
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'center',
                fontWeight: 700,
                fontSize: 12,
              }}
            >
              1
            </span>
            <span className="font-semibold" style={{ fontSize: 13 }}>Upload Source</span>
          </div>
          <span className="text-muted">→</span>
          <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
            <span
              style={{
                width: 28,
                height: 28,
                borderRadius: '50%',
                background: 'var(--tsl-surface)',
                border: '1px solid var(--tsl-border)',
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'center',
                fontWeight: 700,
                fontSize: 12,
              }}
            >
              2
            </span>
            <span className="font-semibold text-muted" style={{ fontSize: 13 }}>SHA256 & Structure</span>
          </div>
          <span className="text-muted">→</span>
          <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
            <span
              style={{
                width: 28,
                height: 28,
                borderRadius: '50%',
                background: 'var(--tsl-surface)',
                border: '1px solid var(--tsl-border)',
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'center',
                fontWeight: 700,
                fontSize: 12,
              }}
            >
              3
            </span>
            <span className="font-semibold text-muted" style={{ fontSize: 13 }}>Account Mapping</span>
          </div>
          <span className="text-muted">→</span>
          <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
            <span
              style={{
                width: 28,
                height: 28,
                borderRadius: '50%',
                background: 'var(--tsl-surface)',
                border: '1px solid var(--tsl-border)',
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'center',
                fontWeight: 700,
                fontSize: 12,
              }}
            >
              4
            </span>
            <span className="font-semibold text-muted" style={{ fontSize: 13 }}>Trial Balance Check</span>
          </div>
          <span className="text-muted">→</span>
          <div style={{ display: 'flex', alignItems: 'center', gap: 10 }}>
            <span
              style={{
                width: 28,
                height: 28,
                borderRadius: '50%',
                background: 'var(--tsl-surface)',
                border: '1px solid var(--tsl-border)',
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'center',
                fontWeight: 700,
                fontSize: 12,
              }}
            >
              5
            </span>
            <span className="font-semibold text-muted" style={{ fontSize: 13 }}>Immutable Import</span>
          </div>
        </div>
      </div>

      <div className="grid grid-cols-2" style={{ alignItems: 'flex-start' }}>
        {/* Upload Form */}
        <Card
          title="Upload Historical Accounting File"
          subtitle="Excel workbooks, CSV trial balances, PDF financials, and legacy exports"
        >
          <form onSubmit={handleSubmit}>
            <div
              className={`dropzone ${dragOver ? 'drag-over' : ''}`}
              onDragOver={e => {
                e.preventDefault();
                setDragOver(true);
              }}
              onDragLeave={() => setDragOver(false)}
              onDrop={handleDrop}
              onClick={() => canCreate && document.getElementById('migration_file')?.click()}
            >
              <FileSpreadsheet size={40} className="text-primary" />
              <div>
                <div style={{ fontSize: 15, fontWeight: 700, color: 'var(--tsl-text)' }}>
                  {form.data.file ? form.data.file.name : 'Select or drag your accounting file here'}
                </div>
                <div className="text-muted" style={{ fontSize: 12, marginTop: 4 }}>
                  XLSX, XLS, ODS, CSV, TSV, PDF, DOCX (Max 50MB)
                </div>
              </div>

              <input
                id="migration_file"
                type="file"
                disabled={!canCreate}
                aria-label="Historical accounting source file"
                accept=".xlsx,.xls,.ods,.csv,.tsv,.pdf,.docx"
                style={{ display: 'none' }}
                onChange={e => form.setData('file', e.target.files?.[0] || null)}
              />

              <button
                type="button"
                className="btn btn-secondary btn-sm"
                disabled={!canCreate}
                onClick={e => {
                  e.stopPropagation();
                  document.getElementById('migration_file')?.click();
                }}
              >
                Browse Files
              </button>
            </div>
            <FieldError error={form.errors.file} />

            <div style={{ marginTop: 16 }}>
              <button
                type="submit"
                className="btn btn-primary btn-lg"
                disabled={!canCreate || form.processing || !form.data.file}
                style={{ width: '100%' }}
              >
                {form.processing ? 'Analyzing Structure & Extracting Rows...' : 'Analyse & Process Source'}
              </button>
            </div>
          </form>
        </Card>

        {/* Migration Jobs History */}
        <Card
          title="Migration Jobs History"
          subtitle="Audit log of uploaded files and historical imports"
        >
          {jobs.length === 0 ? (
            <EmptyState
              title="No Migration Jobs Yet"
              description="Upload your previous year's Excel trial balance or accounts workbook to begin mapping."
              icon={FileSpreadsheet}
            />
          ) : (
            <div className="table-wrapper">
              <table>
                <thead>
                  <tr>
                    <th>Filename</th>
                    <th>Detected Periods</th>
                    <th>Extracted Items</th>
                    <th>Status</th>
                    <th>Action</th>
                  </tr>
                </thead>
                <tbody>
                  {jobs.map(job => (
                    <tr key={job.id}>
                      <td>
                        <Link
                          href={`/migration/${job.uuid}`}
                          className="font-semibold text-primary"
                        >
                          {job.source_filename || job.name}
                        </Link>
                        {job.source_sha256 && (
                          <div className="text-muted" style={{ fontSize: 11 }}>
                            SHA: {job.source_sha256.substring(0, 16)}...
                          </div>
                        )}
                      </td>
                      <td>
                        {job.detected_periods && job.detected_periods.length > 0 ? (
                          job.detected_periods.join(', ')
                        ) : (
                          <span className="text-muted">Auto-detect</span>
                        )}
                      </td>
                      <td className="font-medium">{job.items_count ?? job.items?.length ?? 0}</td>
                      <td>
                        <StatusBadge value={job.status} />
                      </td>
                      <td>
                        <Link
                          href={`/migration/${job.uuid}`}
                          className="btn btn-outline btn-sm"
                        >
                          Review <ArrowRight size={12} />
                        </Link>
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </Card>
      </div>
    </AppLayout>
  );
}
