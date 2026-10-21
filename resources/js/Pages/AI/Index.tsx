import React from 'react';
import { Head, useForm, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import {
  Title,
  Card,
  StatusBadge,
  ErrorSummary,
  FieldError,
  EmptyState,
} from '@/Components/UI';
import { AIActivity, SharedProps } from '@/types';
import {
  Bot,
  Send,
  Sparkles,
  ShieldAlert,
  ShieldCheck,
  PowerOff,
  Clock,
  CheckCircle2,
  AlertCircle,
} from 'lucide-react';

interface AIPageProps {
  mode: 'off' | 'chat' | 'assist';
  activity: AIActivity[];
}

export default function AIIndex({ mode = 'off', activity = [] }: AIPageProps) {
  const { flash, errors } = usePage<SharedProps>().props;

  const form = useForm({
    message: '',
  });

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (!form.data.message.trim() || mode === 'off') return;
    form.post('/ai', {
      onSuccess: () => {
        form.reset('message');
      },
    });
  };

  const aiResponse = flash?.ai_response as
    | {
        answer?: string;
        model?: string;
        provider?: string;
        paid?: boolean;
        untrusted?: boolean;
        notice?: string;
      }
    | null
    | undefined;

  const isOff = mode === 'off';

  return (
    <AppLayout>
      <Head title="AI Assistant & Transparency — TSL Business" />

      <Title
        title="AI Assistant & Intelligence Transparency"
        sub="Optional advisory explanations and recent request activity. Accounting works with AI Off."
        actions={
          <span
            className={`badge ${
              isOff
                ? 'badge-neutral'
                : mode === 'assist'
                ? 'badge-purple'
                : 'badge-info'
            }`}
          >
            <Bot size={13} />
            <span>AI Status: {mode.toUpperCase()}</span>
          </span>
        }
      />

      {/* Rules-First Banner */}
      <div
        style={{
          background: 'var(--tsl-surface-soft)',
          border: '1px solid var(--tsl-border)',
          borderRadius: 'var(--tsl-radius-card)',
          padding: '14px 18px',
          marginBottom: 20,
          display: 'flex',
          alignItems: 'center',
          gap: 12,
          fontSize: 13,
        }}
      >
        <ShieldCheck size={20} className="text-primary" style={{ flexShrink: 0 }} />
        <div>
          <strong>Financial Safeguard Policy:</strong> Your financial records follow consistent double-entry
          accounting rules. Optional AI can explain information but cannot create, edit, or post financial records.
        </div>
      </div>

      {errors?.message && (
        <div className="flash-banner error" style={{ marginBottom: 20 }}>
          <AlertCircle size={18} />
          <span>{errors.message}</span>
        </div>
      )}

      <div className="grid grid-cols-2" style={{ alignItems: 'flex-start', marginBottom: 20 }}>
        {/* Chat / Query Card */}
        <Card
          title={isOff ? 'AI Assistant is Disabled' : 'Advisory Chat'}
          subtitle={
            isOff
              ? 'Platform or company policy has set the AI mode to OFF.'
              : 'Ask questions about your ledger numbers, overdue balances, or financial health.'
          }
        >
          {isOff ? (
            <div
              style={{
                padding: '36px 20px',
                textAlign: 'center',
                display: 'flex',
                flexDirection: 'column',
                alignItems: 'center',
                gap: 12,
              }}
            >
              <div
                style={{
                  width: 52,
                  height: 52,
                  borderRadius: '50%',
                  background: 'var(--tsl-surface-soft)',
                  border: '1px solid var(--tsl-border)',
                  display: 'flex',
                  alignItems: 'center',
                  justifyContent: 'center',
                  color: 'var(--tsl-text-muted)',
                }}
              >
                <PowerOff size={24} />
              </div>
              <h4 style={{ margin: 0, fontSize: 16 }}>AI Intelligence is Turned Off</h4>
              <p className="text-muted" style={{ margin: 0, maxWidth: 380, fontSize: 13 }}>
                All core accounting features—including invoicing, payments, bank reconciliation,
                migration, and financial reports—remain available without AI.
              </p>
            </div>
          ) : (
            <div style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
              <div
                style={{
                  minHeight: 240,
                  maxHeight: 380,
                  overflowY: 'auto',
                  display: 'flex',
                  flexDirection: 'column',
                  gap: 12,
                  padding: 12,
                  background: 'var(--tsl-surface-soft)',
                  borderRadius: 'var(--tsl-radius-input)',
                  border: '1px solid var(--tsl-border)',
                }}
              >
                {/* Default greeting */}
                <div
                  style={{
                    padding: '10px 14px',
                    borderRadius: 'var(--tsl-radius-card)',
                    background: 'var(--tsl-surface)',
                    border: '1px solid var(--tsl-border)',
                    fontSize: 13,
                    maxWidth: '85%',
                  }}
                >
                  Hello! I am your TSL Business financial assistant. You can ask me to explain
                  ledger balances, find overdue invoices, or summarize expense trends.
                </div>

                {/* Response from flash */}
                {aiResponse && (
                  <div
                    style={{
                      padding: '12px 16px',
                      borderRadius: 'var(--tsl-radius-card)',
                      background: 'var(--tsl-surface)',
                      border: '1px solid var(--tsl-info)',
                      fontSize: 13,
                      display: 'flex',
                      flexDirection: 'column',
                      gap: 8,
                    }}
                  >
                    <div
                      style={{
                        display: 'flex',
                        alignItems: 'center',
                        justifyContent: 'space-between',
                        fontSize: 11,
                        color: 'var(--tsl-info-dark)',
                        fontWeight: 600,
                      }}
                    >
                      <span style={{ display: 'flex', alignItems: 'center', gap: 4 }}>
                        <Sparkles size={12} /> Untrusted Advisory Explanation
                      </span>
                      {aiResponse.model && (
                        <span>
                          Model: {aiResponse.model} ({aiResponse.provider || 'Provider not reported'})
                        </span>
                      )}
                    </div>

                    <div style={{ whiteSpace: 'pre-wrap', lineHeight: 1.6, color: 'var(--tsl-text)' }}>
                      {aiResponse.answer}
                    </div>

                    {aiResponse.notice && (
                      <div
                        style={{
                          fontSize: 11,
                          color: 'var(--tsl-text-muted)',
                          borderTop: '1px dashed var(--tsl-border)',
                          paddingTop: 6,
                          fontStyle: 'italic',
                        }}
                      >
                        {aiResponse.notice}
                      </div>
                    )}
                  </div>
                )}
              </div>

              {/* Chat Input Form */}
              <form onSubmit={handleSubmit} style={{ display: 'flex', gap: 8 }}>
                <input
                  type="text"
                  value={form.data.message}
                  onChange={e => form.setData('message', e.target.value)}
                  placeholder="Ask a question about your accounts..."
                  disabled={form.processing}
                  required
                />
                <button
                  type="submit"
                  className="btn btn-primary"
                  disabled={form.processing || !form.data.message.trim()}
                >
                  <Send size={15} />
                  {form.processing ? 'Thinking...' : 'Send'}
                </button>
              </form>
            </div>
          )}
        </Card>

        {/* Policy & Guardrails Card */}
        <Card title="Intelligence Governance & Policy">
          <div style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
            <div
              style={{
                padding: 12,
                borderRadius: 'var(--tsl-radius-input)',
                border: '1px solid var(--tsl-border)',
                background: 'var(--tsl-surface-soft)',
              }}
            >
              <div className="font-semibold" style={{ fontSize: 13, marginBottom: 2 }}>
                1. Mode: OFF
              </div>
              <div className="text-muted" style={{ fontSize: 12 }}>
                No AI calls are dispatched. Completely manual, rule-based accounting operations.
              </div>
            </div>

            <div
              style={{
                padding: 12,
                borderRadius: 'var(--tsl-radius-input)',
                border: '1px solid var(--tsl-border)',
                background: 'var(--tsl-surface-soft)',
              }}
            >
              <div className="font-semibold" style={{ fontSize: 13, marginBottom: 2 }}>
                2. Mode: CHAT (Conversational)
              </div>
              <div className="text-muted" style={{ fontSize: 12 }}>
                Answers user questions regarding accounts and financial definitions. No actions
                taken.
              </div>
            </div>

            <div
              style={{
                padding: 12,
                borderRadius: 'var(--tsl-radius-input)',
                border: '1px solid var(--tsl-border)',
                background: 'var(--tsl-surface-soft)',
              }}
            >
              <div className="font-semibold" style={{ fontSize: 13, marginBottom: 2 }}>
                3. Mode: ASSIST (Advisory Suggestions)
              </div>
              <div className="text-muted" style={{ fontSize: 12 }}>
                Uses the advisory chat request for explanations. Inline category and tax-code suggestions
                during data entry are unavailable.
              </div>
            </div>

            <div
              style={{
                padding: 12,
                borderRadius: 'var(--tsl-radius-input)',
                border: '1px solid var(--tsl-border)',
                background: 'var(--tsl-surface-soft)',
              }}
            >
              <div className="font-semibold text-danger" style={{ fontSize: 13, marginBottom: 2 }}>
                4. Agent Mode (Unsupported & Blocked)
              </div>
              <div className="text-muted" style={{ fontSize: 12 }}>
                Autonomous ledger posting is strictly forbidden and rejected by server policy.
              </div>
            </div>
          </div>
        </Card>
      </div>

      {/* Activity Timeline Table */}
      <Card
        title="Recent AI Request Activity"
        subtitle="Up to 30 recorded requests for this company; safe status fields only"
      >
        {activity.length === 0 ? (
          <EmptyState
            title="No AI Activity Logged"
            description="No recent recorded requests are available. Requests rejected while AI is Off do not call a provider."
            icon={Bot}
          />
        ) : (
          <div className="table-wrapper">
            <table>
              <thead>
                <tr>
                  <th>Timestamp</th>
                  <th>Task Type</th>
                  <th>Mode</th>
                  <th>Model / Engine</th>
                  <th>Provider</th>
                  <th>Cost Routing</th>
                  <th>Status</th>
                </tr>
              </thead>
              <tbody>
                {activity.map(act => (
                  <tr key={act.id}>
                    <td>{act.created_at?.slice(0, 19).replace('T', ' ')}</td>
                    <td className="font-semibold capitalize">{act.task_type}</td>
                    <td>
                      <span className="badge badge-neutral uppercase">{act.mode}</span>
                    </td>
                    <td>{act.model || 'Not reported'}</td>
                    <td>{act.provider || 'Not reported'}</td>
                    <td>
                      {act.paid ? (
                        <span className="badge badge-warning">Paid flag recorded</span>
                      ) : (
                        <span className="badge badge-neutral">No paid flag recorded</span>
                      )}
                    </td>
                    <td>
                      <StatusBadge value={act.status} />
                    </td>
                  </tr>
                ))}
              </tbody>
            </table>
          </div>
        )}
      </Card>
    </AppLayout>
  );
}
