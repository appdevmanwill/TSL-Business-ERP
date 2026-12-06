import React, { useMemo, useRef, useEffect, useState } from 'react';
import { Head, Link } from '@inertiajs/react';
import { BookOpen, Search, ArrowRight } from 'lucide-react';
import AppLayout from '@/Layouts/AppLayout';
import '../../../css/help.css';

interface HelpTopic {
  id: string; title: string; summary: string; why: string; when: string;
  steps: string[]; example: string; screenHref: string | null;
  media?: { kind: 'image' | 'video'; src: string; alt: string }[];
}

export default function HelpCentre({ topics, selectedTopic }: { topics: HelpTopic[]; selectedTopic?: string | null }) {
  const [query, setQuery] = useState('');
  const articleRef = useRef<HTMLElement>(null);
  const selected = topics.find(topic => topic.id === selectedTopic);
  const filtered = useMemo(() => {
    const words = query.trim().toLocaleLowerCase().split(/\s+/).filter(Boolean);
    return topics.filter(topic => words.every(word => `${topic.title} ${topic.summary} ${topic.why} ${topic.when} ${topic.steps.join(' ')} ${topic.example}`.toLocaleLowerCase().includes(word)));
  }, [topics, query]);

  useEffect(() => {
    if (selectedTopic) {
      if (window.matchMedia('(max-width: 640px)').matches) articleRef.current?.scrollIntoView({ block: 'start' });
      articleRef.current?.focus({ preventScroll: true });
    }
  }, [selectedTopic]);

  return <AppLayout>
    <Head title={selected ? `${selected.title} — Help` : 'Help & Tutorials'} />
    <div className="tsl-help-heading"><BookOpen size={26} aria-hidden="true" /><div><h1>Help & Tutorials</h1><p>Plain-language guidance for your next business task.</p></div></div>
    <div className="tsl-help-layout">
      <aside className="tsl-help-index" aria-label="Tutorial topics">
        <label htmlFor="help-search"><Search size={16} aria-hidden="true" /> Search tutorials</label>
        <input id="help-search" type="search" value={query} onChange={event => setQuery(event.target.value)} placeholder="Try payment terms or exchange rate" />
        <p className="tsl-help-count" role="status">{filtered.length} {filtered.length === 1 ? 'topic' : 'topics'}{query ? ' found' : ''}</p>
        <nav aria-label="Help topics">{filtered.map(topic => <Link key={topic.id} href={`/help/${topic.id}`} className={`tsl-help-topic-link ${selected?.id === topic.id ? 'is-active' : ''}`} aria-current={selected?.id === topic.id ? 'page' : undefined} preserveScroll>
          <strong>{topic.title}</strong><span>{topic.summary}</span>
        </Link>)}</nav>
        {filtered.length === 0 && <p>No matching topic. Try a shorter phrase such as “VAT” or “customer”.</p>}
      </aside>
      <article className="tsl-help-article" ref={articleRef} tabIndex={-1} aria-label={selected?.title || 'Welcome to Help'}>
        {selected ? <>
          <h2>{selected.title}</h2><p className="tsl-help-intro">{selected.summary}</p>
          <h3>Why this matters</h3><p>{selected.why}</p>
          <h3>When to use it</h3><p>{selected.when}</p>
          <h3>Step by step</h3><ol>{selected.steps.map((step, index) => <li key={index}>{step}</li>)}</ol>
          <div className="tsl-help-example"><strong>Example</strong><p>{selected.example}</p></div>
          {selected.media?.map(media => media.kind === 'image'
            ? <img key={media.src} src={media.src} alt={media.alt} loading="lazy" />
            : <video key={media.src} src={media.src} controls preload="none" aria-label={media.alt} />)}
          {selected.screenHref ? <Link className="btn btn-primary" href={selected.screenHref}>Open the related screen <ArrowRight size={16} aria-hidden="true" /></Link>
            : <p className="tsl-help-permission-note">An administrator can help if your role does not include the related screen.</p>}
        </> : <><h2>A little guidance, exactly where you need it</h2><p>Choose a topic or search for the task you want to complete. The small help buttons beside document controls open the relevant tutorial directly.</p><p>Start with <Link href="/help/studio">Create your first business document</Link> to work through a quotation, proforma or invoice.</p><p>Help explains the workflow. Your company permissions and the accounting rules still determine the actions available to you.</p></>}
      </article>
    </div>
  </AppLayout>;
}
