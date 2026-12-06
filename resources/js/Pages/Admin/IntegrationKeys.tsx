import { Head, Link, router, useForm } from '@inertiajs/react';
import { FormEvent, useState } from 'react';
import { Card, EmptyState, ErrorSummary, Pagination, StatusBadge, Title } from '@/Components/UI';
import AppLayout from '@/Layouts/AppLayout';
import type { PageList } from '@/types';
import '../../../css/business-workflows.css';

type IntegrationKey = {
  id: number;
  name: string;
  prefix: string;
  abilities: string[] | null;
  last_used_at: string | null;
  expires_at: string | null;
  active: boolean;
  expired: boolean;
};

const path = '/admin/settings/integrations';

function RevokeKey({ id }: { id: number }) {
  const form = useForm({ confirmed: false });
  return <details>
    <summary>Revoke access</summary>
    <form className="workflow-form" onSubmit={event => {
      event.preventDefault();
      form.delete(`${path}/${id}`, { preserveScroll: true });
    }}>
      <ErrorSummary errors={form.errors} />
      <label><input type="checkbox" checked={form.data.confirmed} onChange={event => form.setData('confirmed', event.target.checked)} /> Disable this key for all its integrations.</label>
      <button type="submit" className="btn btn-outline" disabled={form.processing || !form.data.confirmed}>Revoke key</button>
    </form>
  </details>;
}

export default function IntegrationKeys({ keys, scopes }: { keys: PageList<IntegrationKey>; scopes: Record<string, string> }) {
  const [name, setName] = useState('');
  const [days, setDays] = useState('30');
  const [selected, setSelected] = useState<string[]>([]);
  const [confirmed, setConfirmed] = useState(false);
  const [token, setToken] = useState('');
  const [errors, setErrors] = useState<Record<string, string>>({});
  const [pending, setPending] = useState(false);

  async function issue(event: FormEvent) {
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
        body: JSON.stringify({ name, days, scopes: selected, confirmed }),
      });
      if (response.status === 422) {
        const result = await response.json();
        setErrors(Object.fromEntries(Object.entries(result.errors as Record<string, string[]>).map(([key, messages]) => [key, messages[0]])));
      } else if (response.status === 201) {
        const result = await response.json();
        setToken(result.token);
        setName('');
        setSelected([]);
        setConfirmed(false);
        router.reload({ only: ['keys'] });
      } else {
        setErrors({ request: 'The key could not be issued. Check your session and try again.' });
      }
    } catch {
      setErrors({ request: 'The response was interrupted. Check the key list before requesting another key.' });
    } finally {
      setPending(false);
    }
  }

  return <AppLayout>
    <Head title="Integration access" />
    <Title title="Integration access" actions={<>
      <Link className="btn btn-secondary" href={`${path}/webhooks`}>Webhooks</Link>
      <Link className="btn btn-secondary" href="/admin/settings">Back to settings</Link>
    </>} />
    <Card title="Issue a read-only API key">
      {token ? <div className="workflow-form" role="status">
        <label>New API key<input readOnly value={token} onFocus={event => event.target.select()} autoComplete="off" spellCheck={false} /></label>
        <p>Save this key in your integration’s secret store. The full key is shown only here.</p>
        <button className="btn btn-secondary" type="button" onClick={() => setToken('')}>Hide key</button>
      </div> : <form className="workflow-form" onSubmit={issue}>
        <ErrorSummary errors={errors} />
        <label>Integration name<input required maxLength={100} value={name} onChange={event => { setName(event.target.value); setConfirmed(false); }} /></label>
        <label>Expires in days<input required type="number" min={1} max={365} value={days} onChange={event => { setDays(event.target.value); setConfirmed(false); }} /></label>
        <fieldset>
          <legend>Data this integration can read</legend>
          {Object.entries(scopes).map(([scope, label]) => <label className="inline-check" key={scope}>
            <input type="checkbox" checked={selected.includes(scope)} onChange={event => {
              setSelected(event.target.checked ? [...selected, scope] : selected.filter(value => value !== scope));
              setConfirmed(false);
            }} /> {label}
          </label>)}
        </fieldset>
        <label className="inline-check"><input type="checkbox" checked={confirmed} onChange={event => setConfirmed(event.target.checked)} /> I authorise this integration to read the selected company data.</label>
        <button className="btn btn-primary" type="submit" disabled={pending || !confirmed || !selected.length}>Issue key</button>
      </form>}
    </Card>
    <Card title="API keys">
      {!keys.data.length && <EmptyState title="No integration keys" description="Issue a separate key for each approved integration." />}
      {keys.data.map(key => <section className="workflow-row" key={key.id}>
        <h3>{key.name}</h3>
        <p><code>{key.prefix}…</code> <StatusBadge value={!key.active ? 'revoked' : key.expired ? 'expired' : 'active'} /></p>
        <p>{(key.abilities ?? []).map(scope => scopes[scope]).filter(Boolean).join(' · ') || 'No current read permissions'}</p>
        <p>{key.expires_at ? `Expires ${new Date(key.expires_at).toLocaleString()}` : 'No expiry recorded'}
          {key.last_used_at && ` · Last used ${new Date(key.last_used_at).toLocaleString()}`}</p>
        {key.active && <RevokeKey id={key.id} />}
      </section>)}
      <Pagination p={keys} />
    </Card>
  </AppLayout>;
}
