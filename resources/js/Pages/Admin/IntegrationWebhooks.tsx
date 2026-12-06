import { Head, Link, router, useForm } from '@inertiajs/react';
import { type FormEvent, useState } from 'react';
import { Card, EmptyState, ErrorSummary, Pagination, StatusBadge, Title } from '@/Components/UI';
import AppLayout from '@/Layouts/AppLayout';
import type { PageList } from '@/types';
import '../../../css/business-workflows.css';

type Subscription = { id: number; name: string; url: string; events: string[]; active: boolean };
type Delivery = {
  delivery_uuid: string;
  event: string;
  status: string;
  attempts: number;
  response_code: number | null;
  next_attempt_at: string | null;
  delivered_at: string | null;
  failure_reason: string | null;
};

const path = '/admin/settings/integrations/webhooks';

const outcomes: Record<string, string> = {
  attempt_interrupted: 'The last attempt was interrupted.',
  destination_rejected: 'The receiver address no longer meets the approved destination policy.',
  receiver_response: 'The receiver returned an unsuccessful response.',
  signing_unavailable: 'The signing secret is unavailable.',
  subscription_inactive: 'The subscription or company is inactive.',
  transport_unavailable: 'The receiver could not be reached securely.',
};

function RevokeSubscription({ id }: { id: number }) {
  const form = useForm({ confirmed: false });
  return <details>
    <summary>Revoke subscription</summary>
    <form className="workflow-form" onSubmit={event => {
      event.preventDefault();
      form.delete(`${path}/${id}`, { preserveScroll: true });
    }}>
      <ErrorSummary errors={form.errors} />
      <label className="inline-check"><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} /> Stop sending events to this receiver.</label>
      <button type="submit" className="btn btn-outline" disabled={form.processing || !form.data.confirmed}>Revoke webhook</button>
    </form>
  </details>;
}

export default function IntegrationWebhooks({ subscriptions, selected, deliveries, events, enabled, hosts }: {
  subscriptions: PageList<Subscription>;
  selected: Pick<Subscription, 'id' | 'name'> | null;
  deliveries: PageList<Delivery> | null;
  events: Record<string, string>;
  enabled: boolean;
  hosts: string[];
}) {
  const [name, setName] = useState('');
  const [url, setUrl] = useState('');
  const [selectedEvents, setSelectedEvents] = useState<string[]>([]);
  const [confirmed, setConfirmed] = useState(false);
  const [secret, setSecret] = useState('');
  const [pending, setPending] = useState(false);
  const [errors, setErrors] = useState<Record<string, string>>({});

  async function subscribe(event: FormEvent) {
    event.preventDefault();
    setPending(true);
    setErrors({});
    try {
      const response = await fetch(path, {
        method: 'POST', credentials: 'same-origin', cache: 'no-store',
        headers: {
          Accept: 'application/json', 'Content-Type': 'application/json',
          'X-CSRF-TOKEN': document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
        },
        body: JSON.stringify({ name, url, events: selectedEvents, confirmed }),
      });
      if (response.status === 422) {
        const result = await response.json();
        setErrors(result.errors ? Object.fromEntries(Object.entries(result.errors as Record<string, string[]>).map(([key, messages]) => [key, messages[0]]))
          : { url: result.message });
      } else if (response.status === 201) {
        setSecret((await response.json()).secret);
        setName('');
        setUrl('');
        setSelectedEvents([]);
        setConfirmed(false);
        router.reload({ only: ['subscriptions'] });
      } else {
        setErrors({ request: 'The webhook could not be created. Check your session and try again.' });
      }
    } catch {
      setErrors({ request: 'The response was interrupted. Check the subscription list before trying again.' });
    } finally {
      setPending(false);
    }
  }

  return <AppLayout>
    <Head title="Webhooks" />
    <Title title="Webhooks" actions={<Link className="btn btn-secondary" href="/admin/settings/integrations">Back to integration access</Link>} />
    <Card title="Create a webhook subscription">
      {!enabled && <p>Delivery is disabled. The hosting administrator can enable PHP cURL and approve receiver hostnames.</p>}
      {enabled && (secret ? <div className="workflow-form" role="status">
        <label>Webhook signing secret<input readOnly value={secret} onFocus={event => event.target.select()} autoComplete="off" spellCheck={false} /></label>
        <p>Save this secret in the receiver’s secret store. The full secret is shown only here.</p>
        <button type="button" className="btn btn-secondary" onClick={() => setSecret('')}>Hide secret</button>
      </div> : <form className="workflow-form" onSubmit={subscribe}>
        <ErrorSummary errors={errors} />
        <p>Approved hosts include {hosts.join(', ')}.</p>
        <label>Subscription name<input required maxLength={100} value={name} onChange={event => { setName(event.target.value); setConfirmed(false); }} /></label>
        <label>HTTPS receiver URL<input required type="url" maxLength={255} value={url} onChange={event => { setUrl(event.target.value); setConfirmed(false); }} /></label>
        <fieldset>
          <legend>Events to send</legend>
          {Object.entries(events).map(([key, label]) => <label key={key} className="inline-check">
            <input type="checkbox" checked={selectedEvents.includes(key)} onChange={event => {
              setSelectedEvents(event.target.checked ? [...selectedEvents, key] : selectedEvents.filter(value => value !== key));
              setConfirmed(false);
            }} /> {label}
          </label>)}
        </fieldset>
        <label className="inline-check"><input type="checkbox" checked={confirmed} onChange={event => setConfirmed(event.target.checked)} /> I authorise this receiver to receive the selected company events.</label>
        <button type="submit" className="btn btn-primary" disabled={pending || !confirmed || !selectedEvents.length}>Create webhook</button>
      </form>)}
    </Card>
    <Card title="Subscriptions">
      {!subscriptions.data.length && <EmptyState title="No webhook subscriptions" description="Use one subscription for each approved receiver." />}
      {subscriptions.data.map(subscription => <section key={subscription.id} className="workflow-row">
        <h3>{subscription.name}</h3>
        <p style={{ overflowWrap: 'anywhere' }}>{subscription.url}</p>
        <p><StatusBadge value={subscription.active ? 'active' : 'revoked'} /> {subscription.events.map(event => events[event]).filter(Boolean).join(' · ')}</p>
        <Link className="btn btn-secondary" href={`${path}?subscription=${subscription.id}`} preserveScroll>Delivery history</Link>
        {subscription.active && <RevokeSubscription id={subscription.id} />}
      </section>)}
      <Pagination p={subscriptions} />
    </Card>
    {selected && deliveries && <Card title={`Delivery history for ${selected.name}`}>
      {!deliveries.data.length && <EmptyState title="No deliveries" description="Posted events will appear after the subscription is created." />}
      {deliveries.data.map(delivery => <section key={delivery.delivery_uuid} className="workflow-row">
        <h3>{events[delivery.event] ?? delivery.event}</h3>
        <p><StatusBadge value={delivery.status} /> {delivery.attempts} {delivery.attempts === 1 ? 'attempt' : 'attempts'}
          {delivery.response_code !== null && ` · HTTP ${delivery.response_code}`}</p>
        <p><code style={{ overflowWrap: 'anywhere' }}>{delivery.delivery_uuid}</code></p>
        {delivery.failure_reason && <p>{outcomes[delivery.failure_reason]}</p>}
        {delivery.status === 'pending' && delivery.next_attempt_at && <p>Eligible from {new Date(delivery.next_attempt_at).toLocaleString()}</p>}
        {delivery.delivered_at && <p>Delivered {new Date(delivery.delivered_at).toLocaleString()}</p>}
      </section>)}
      <Pagination p={deliveries} />
    </Card>}
  </AppLayout>;
}
