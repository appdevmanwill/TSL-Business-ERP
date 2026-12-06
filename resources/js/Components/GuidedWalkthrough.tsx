import React, { useEffect, useId, useRef, useState } from 'react';
import { Link, router, usePage } from '@inertiajs/react';
import { Compass, X } from 'lucide-react';
import { SharedProps, UserPreferences } from '@/types';
import '../../css/help.css';

const STEPS = [
  { anchor: 'studio-customer', title: 'Start with the customer', text: 'Choose an existing customer or enter the details for this document. Check who should receive it.', topic: 'customers' },
  { anchor: 'studio-items', title: 'Describe the goods or services', text: 'Add clear descriptions, quantities and unit prices. Use the line controls to edit or reorder items.', topic: 'line-items' },
  { anchor: 'studio-payment', title: 'Agree the payment terms', text: 'Check the advance and balance terms, then choose the bank details that should appear.', topic: 'payment-terms' },
  { anchor: 'studio-preview', title: 'Review before you issue', text: 'Open the preview to check the layout and confirmed amounts. Save and approve or post only when ready.', topic: 'preview-export' },
];

type TourRecord = { status: 'completed' | 'dismissed'; updated_at: string };

export default function GuidedWalkthrough({ tourId = 'first-document-v1' }: { tourId?: 'first-document-v1' }) {
  const { auth } = usePage<SharedProps>().props;
  const preferences = auth.user?.preferences as (UserPreferences & { help_tours?: Record<string, TourRecord> }) | null | undefined;
  const remembered = preferences?.help_tours?.[tourId]?.status;
  const [active, setActive] = useState(false);
  const [index, setIndex] = useState(0);
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState('');
  const [box, setBox] = useState<DOMRect | null>(null);
  const [available, setAvailable] = useState<typeof STEPS>([]);
  const launchButton = useRef<HTMLButtonElement>(null);
  const nextButton = useRef<HTMLButtonElement>(null);
  const id = useId();
  const step = available[index];

  useEffect(() => { setActive(false); setIndex(0); setError(''); }, [auth.user?.id]);

  const finish = (status: TourRecord['status'], tutorial?: string) => {
    setActive(false); setSaving(true); setError('');
    requestAnimationFrame(() => launchButton.current?.focus());
    router.patch('/profile/help-preferences', { tour_id: tourId, status }, {
      preserveScroll: true, preserveState: true,
      onError: () => setError('Your tour preference could not be saved. You can continue working and try again.'),
      onSuccess: () => { if (tutorial) router.visit(tutorial); },
      onFinish: () => setSaving(false),
    });
  };

  useEffect(() => {
    if (!active || !step) return;
    const anchor = document.querySelector<HTMLElement>(`[data-tour="${step.anchor}"]`);
    if (!anchor) { setBox(null); return; }
    anchor.scrollIntoView({ behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth', block: 'center' });
    const update = () => setBox(anchor.getBoundingClientRect());
    update(); nextButton.current?.focus({ preventScroll: true });
    const observer = new ResizeObserver(update); observer.observe(anchor);
    window.addEventListener('resize', update); window.addEventListener('scroll', update, true);
    return () => { observer.disconnect(); window.removeEventListener('resize', update); window.removeEventListener('scroll', update, true); };
  }, [active, step]);

  useEffect(() => {
    if (!active) return;
    const keys = (event: KeyboardEvent) => { if (event.key === 'Escape') { event.preventDefault(); finish('dismissed'); } };
    document.addEventListener('keydown', keys);
    return () => document.removeEventListener('keydown', keys);
  }, [active, tourId]);

  const start = () => {
    const shown = STEPS.filter(item => {
      const element = document.querySelector<HTMLElement>(`[data-tour="${item.anchor}"]`);
      return element && element.getClientRects().length > 0;
    });
    if (!shown.length) { setError('The guided controls are not visible here. Open the document tutorial for guidance.'); return; }
    setAvailable(shown); setIndex(0); setError(''); setActive(true);
  };

  return <div className="tsl-walkthrough-launch">
    <button ref={launchButton} type="button" className="btn btn-secondary" disabled={saving} onClick={start}><Compass size={16} aria-hidden="true" />{remembered ? 'Replay document tour' : 'Start document tour'}</button>
    {error && <p role="status">{error} <Link href="/help/studio">Open tutorial</Link></p>}
    {active && step && <>
      {box && <div aria-hidden="true" className="tsl-tour-spotlight" style={{ top: Math.max(0, box.top - 4), left: Math.max(4, box.left - 4), width: Math.min(box.width + 8, window.innerWidth - 8), height: Math.min(box.height + 8, window.innerHeight) }} />}
      <section className="tsl-tour-card" role="dialog" aria-labelledby={`${id}-title`} aria-describedby={`${id}-body`}>
        <div className="tsl-tour-card-heading"><span>Step {index + 1} of {available.length}</span><button type="button" onClick={() => finish('dismissed')} aria-label="Dismiss document tour"><X size={20} aria-hidden="true" /></button></div>
        <h2 id={`${id}-title`}>{step.title}</h2><p id={`${id}-body`}>{step.text}</p>
        <button type="button" className="tsl-tour-tutorial" onClick={() => finish('dismissed', `/help/${step.topic}`)}>Read the full tutorial</button>
        <div className="tsl-tour-actions"><button type="button" className="btn btn-secondary" disabled={index === 0} onClick={() => setIndex(index - 1)}>Back</button><button ref={nextButton} type="button" className="btn btn-primary" onClick={() => index + 1 < available.length ? setIndex(index + 1) : finish('completed')}>{index + 1 < available.length ? 'Next' : 'Finish tour'}</button></div>
      </section>
    </>}
  </div>;
}
