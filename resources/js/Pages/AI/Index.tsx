import React, { useEffect, useRef, useState } from 'react';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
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
  providerInfo?: {
    provider: string;
    provider_label: string;
    model: string;
    configured: boolean;
  };
  contextScopes?: string[];
  activity: AIActivity[];
}

const STARTER_PROMPTS = [
  'Summarize our revenue, expenses, and net profit this month.',
  'Which customer invoices are currently overdue and what is the total owed?',
  'Draft a polite payment reminder message for an overdue customer invoice.',
  'Explain our current cash balance and open supplier bills.',
  'Explain our Input VAT vs Output VAT position in plain English.',
  'What should I check before closing this accounting period?',
];

interface ChatTurn {
  question: string;
  answer: string;
  model?: string;
  provider?: string;
  notice?: string;
}

export default function AIIndex({
  mode = 'off',
  providerInfo,
  contextScopes = [],
  activity = [],
}: AIPageProps) {
  const { auth, flash, errors } = usePage<SharedProps>().props;
  const [history, setHistory] = useState<ChatTurn[]>([]);
  const lastQuestionRef = useRef<string>('');
  const lastAnswerRef = useRef<string>('');

  const form = useForm({
    message: '',
  });

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (!form.data.message.trim() || mode === 'off') return;
    lastQuestionRef.current = form.data.message.trim();
    form.post('/ai', {
      preserveScroll: true,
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

  useEffect(() => {
    if (aiResponse?.answer && aiResponse.answer !== lastAnswerRef.current) {
      lastAnswerRef.current = aiResponse.answer;
      setHistory((prev) => [
        ...prev,
        {
          question: lastQuestionRef.current || 'Question',
          answer: aiResponse.answer || '',
          model: aiResponse.model,
          provider: aiResponse.provider,
          notice: aiResponse.notice,
        },
      ]);
    }
  }, [aiResponse]);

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
              {auth.permissions.includes('ai.manage') && (
                <Link href="/admin/settings" className="btn btn-secondary btn-sm">
                  Configure $0 Free-Tier AI in Settings
                </Link>
              )}
            </div>
          ) : (
            <div style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
              {providerInfo && (
                <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6, alignItems: 'center', fontSize: 12 }}>
                  <span className="badge badge-info">
                    {providerInfo.provider_label}
                    {providerInfo.model ? ` · ${providerInfo.model}` : ''}
                  </span>
                  {contextScopes.map((scope) => (
                    <span key={scope} className="badge badge-neutral">
                      Read-only: {scope}
                    </span>
                  ))}
                </div>
              )}

              <div style={{ display: 'flex', flexWrap: 'wrap', gap: 6 }}>
                {STARTER_PROMPTS.map((prompt) => (
                  <button
                    key={prompt}
                    type="button"
                    className="btn btn-outline btn-sm"
                    style={{ fontSize: 12, textAlign: 'left' }}
                    disabled={form.processing}
                    onClick={() => form.setData('message', prompt)}
                  >
                    {prompt}
                  </button>
                ))}
              </div>

              <div
                style={{
                  minHeight: 240,
                  maxHeight: 420,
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
                    maxWidth: '90%',
                  }}
                >
                  Hello! I am your TSL Business advisory assistant. Pick one of the starter
                  questions above or ask your own question about your posted numbers.
                </div>

                {history.map((turn, idx) => (
                  <React.Fragment key={idx}>
                    <div
                      style={{
                        alignSelf: 'flex-end',
                        padding: '8px 12px',
                        borderRadius: 'var(--tsl-radius-card)',
                        background: 'var(--tsl-primary, #1d4ed8)',
                        color: '#fff',
                        fontSize: 13,
                        maxWidth: '85%',
                      }}
                    >
                      {turn.question}
                    </div>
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
                          flexWrap: 'wrap',
                          gap: 6,
                          fontSize: 11,
                          color: 'var(--tsl-info-dark)',
                          fontWeight: 600,
                        }}
                      >
                        <span style={{ display: 'flex', alignItems: 'center', gap: 4 }}>
                          <Sparkles size={12} /> Untrusted Advisory Explanation
                        </span>
                        {turn.model && (
                          <span>
                            Model: {turn.model} ({turn.provider || 'Free Tier'})
                          </span>
                        )}
                      </div>

                      <div style={{ whiteSpace: 'pre-wrap', lineHeight: 1.6, color: 'var(--tsl-text)' }}>
                        {turn.answer}
                      </div>

                      {turn.notice && (
                        <div
                          style={{
                            fontSize: 11,
                            color: 'var(--tsl-text-muted)',
                            borderTop: '1px dashed var(--tsl-border)',
                            paddingTop: 6,
                            fontStyle: 'italic',
                          }}
                        >
                          {turn.notice}
                        </div>
                      )}
                    </div>
                  </React.Fragment>
                ))}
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
