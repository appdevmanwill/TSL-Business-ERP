import React, { useMemo, useRef, useEffect, useState } from "react";
import { Head, Link } from "@inertiajs/react";
import {
  BookOpen,
  Search,
  ArrowRight,
  Briefcase,
  Calculator,
  ShieldCheck,
  UserCheck,
  Sparkles,
} from "lucide-react";
import AppLayout from "@/Layouts/AppLayout";
import InteractiveTutorialPlayer, {
  VISUAL_TUTORIALS,
} from "@/Components/InteractiveTutorialPlayer";
import "../../../css/help.css";

interface HelpTopic {
  id: string;
  title: string;
  summary: string;
  why: string;
  when: string;
  steps: string[];
  example: string;
  screenHref: string | null;
  media?: { kind: "image" | "video"; src: string; alt: string }[];
}

interface RoleQuickStart {
  id: string;
  label: string;
  tagline: string;
  tutorialId: string;
  checklist: { label: string; topicId: string }[];
}

const ROLE_PLAYBOOKS: RoleQuickStart[] = [
  {
    id: "sales",
    label: "Sales & Billing Staff",
    tagline: "Create quotes & invoices and track customer payments.",
    tutorialId: "invoice-payment",
    checklist: [
      { label: "1. Create your first quotation or invoice", topicId: "studio" },
      { label: "2. Convert an accepted quote into an invoice", topicId: "quote-conversion" },
      { label: "3. Record full or partial payment received", topicId: "record-payment" },
    ],
  },
  {
    id: "accountant",
    label: "Accountant / Bookkeeper",
    tagline: "Scan receipts for free, log daily expenses, and verify statements.",
    tutorialId: "browser-ocr",
    checklist: [
      { label: "1. Scan paper receipts & PDFs with free Browser OCR", topicId: "browser-ocr-scanning" },
      { label: "2. Review a supplier bill before posting", topicId: "vendor-bill-review" },
      { label: "3. Read aging, cash vs accrual profit & equity notes", topicId: "cash-accrual" },
    ],
  },
  {
    id: "owner",
    label: "Owner / Approver",
    tagline: "Approve drafts, inspect profit, and trace every ledger figure.",
    tutorialId: "reports-explain",
    checklist: [
      { label: "1. Approve & post pending invoices safely", topicId: "approve-post" },
      { label: "2. Check overdue receivables & payables aging", topicId: "aging" },
      { label: "3. Correct posted records cleanly without deleting history", topicId: "safe-corrections" },
    ],
  },
  {
    id: "admin",
    label: "Administrator",
    tagline: "Customize logo & login design, manage team roles, and control 2FA.",
    tutorialId: "branding-login",
    checklist: [
      { label: "1. Upload company logo & customize login screen", topicId: "branding-login-setup" },
      { label: "2. Manage optional or staff 2FA (admins exempt)", topicId: "two-factor-security" },
      { label: "3. Delegate company roles & least-privilege permissions", topicId: "role-delegation" },
    ],
  },
];

export default function HelpCentre({
  topics,
  selectedTopic,
}: {
  topics: HelpTopic[];
  selectedTopic?: string | null;
}) {
  const [query, setQuery] = useState("");
  const [activeRole, setActiveRole] = useState<string>("sales");
  const articleRef = useRef<HTMLElement>(null);
  const selected = topics.find((topic) => topic.id === selectedTopic);

  const filtered = useMemo(() => {
    const words = query.trim().toLocaleLowerCase().split(/\s+/).filter(Boolean);
    return topics.filter((topic) =>
      words.every((word) =>
        `${topic.title} ${topic.summary} ${topic.why} ${topic.when} ${topic.steps.join(" ")} ${topic.example}`
          .toLocaleLowerCase()
          .includes(word),
      ),
    );
  }, [topics, query]);

  const roleGuide =
    ROLE_PLAYBOOKS.find((r) => r.id === activeRole) || ROLE_PLAYBOOKS[0];

  const matchingArticleTutorial = selected
    ? VISUAL_TUTORIALS.find((t) => t.relatedTopics.includes(selected.id))
    : null;

  useEffect(() => {
    if (selectedTopic) {
      if (window.matchMedia("(max-width: 640px)").matches) {
        articleRef.current?.scrollIntoView({ block: "start" });
      }
      articleRef.current?.focus({ preventScroll: true });
    }
  }, [selectedTopic]);

  const roleIcon = (id: string) => {
    if (id === "sales") return <Briefcase size={16} aria-hidden="true" />;
    if (id === "accountant") return <Calculator size={16} aria-hidden="true" />;
    if (id === "owner") return <UserCheck size={16} aria-hidden="true" />;
    return <ShieldCheck size={16} aria-hidden="true" />;
  };

  return (
    <AppLayout>
      <Head title={selected ? `${selected.title} — Help` : "Help & Tutorials"} />
      <div className="tsl-help-heading">
        <BookOpen size={26} aria-hidden="true" />
        <div>
          <h1>Help, Quick-Start Guides &amp; Visual Tutorials</h1>
          <p>
            Plain-language guides and step-by-step visual click animations built
            for first-time users and seasoned accountants alike.
          </p>
        </div>
      </div>

      <div className="tsl-help-layout">
        <aside className="tsl-help-index" aria-label="Tutorial topics">
          <label htmlFor="help-search">
            <Search size={16} aria-hidden="true" /> Search tutorials
          </label>
          <input
            id="help-search"
            type="search"
            value={query}
            onChange={(event) => setQuery(event.target.value)}
            placeholder="Try invoice, OCR, logo, 2FA, VAT..."
          />
          <p className="tsl-help-count" role="status">
            {filtered.length} {filtered.length === 1 ? "topic" : "topics"}
            {query ? " found" : ""}
          </p>
          {selected && (
            <Link
              href="/help"
              className="btn btn-secondary btn-sm"
              style={{ width: "100%", justifyContent: "center", marginBottom: 10 }}
            >
              <Sparkles size={14} aria-hidden="true" /> Back to Visual Walkthroughs
            </Link>
          )}
          <nav aria-label="Help topics">
            {filtered.map((topic) => (
              <Link
                key={topic.id}
                href={`/help/${topic.id}`}
                className={`tsl-help-topic-link ${
                  selected?.id === topic.id ? "is-active" : ""
                }`}
                aria-current={selected?.id === topic.id ? "page" : undefined}
                preserveScroll
              >
                <strong>{topic.title}</strong>
                <span>{topic.summary}</span>
              </Link>
            ))}
          </nav>
          {filtered.length === 0 && (
            <p>
              No matching topic. Try a shorter phrase such as “VAT”, “OCR”,
              “2FA”, or “customer”.
            </p>
          )}
        </aside>

        <article
          className="tsl-help-article"
          ref={articleRef}
          tabIndex={-1}
          aria-label={selected?.title || "Welcome to Help"}
        >
          {selected ? (
            <>
              <h2>{selected.title}</h2>
              <p className="tsl-help-intro">{selected.summary}</p>
              {matchingArticleTutorial && (
                <div style={{ margin: "18px 0 24px" }}>
                  <InteractiveTutorialPlayer
                    initialTutorialId={matchingArticleTutorial.id}
                    compact
                  />
                </div>
              )}
              <h3>Why this matters</h3>
              <p>{selected.why}</p>
              <h3>When to use it</h3>
              <p>{selected.when}</p>
              <h3>Step by step</h3>
              <ol>
                {selected.steps.map((step, index) => (
                  <li key={index}>{step}</li>
                ))}
              </ol>
              <div className="tsl-help-example">
                <strong>Example</strong>
                <p>{selected.example}</p>
              </div>
              {selected.media?.map((media) =>
                media.kind === "image" ? (
                  <img
                    key={media.src}
                    src={media.src}
                    alt={media.alt}
                    loading="lazy"
                  />
                ) : (
                  <video
                    key={media.src}
                    src={media.src}
                    controls
                    preload="none"
                    aria-label={media.alt}
                  />
                ),
              )}
              {selected.screenHref ? (
                <Link className="btn btn-primary" href={selected.screenHref}>
                  Open the related screen{" "}
                  <ArrowRight size={16} aria-hidden="true" />
                </Link>
              ) : (
                <p className="tsl-help-permission-note">
                  An administrator can help if your role does not include the
                  related screen.
                </p>
              )}
            </>
          ) : (
            <div className="tsl-help-home">
              <section className="tsl-role-quickstart" aria-label="Role quick-start guides">
                <div className="tsl-role-quickstart-head">
                  <h2>New to TSL Business? Pick Your Role</h2>
                  <p>
                    Choose what you do every day to see your 3 starter tasks and
                    watch the matching click-by-click animation below.
                  </p>
                </div>

                <div className="tsl-role-grid">
                  {ROLE_PLAYBOOKS.map((role) => (
                    <button
                      key={role.id}
                      type="button"
                      className={`tsl-role-card ${
                        activeRole === role.id ? "is-active" : ""
                      }`}
                      onClick={() => setActiveRole(role.id)}
                    >
                      <div className="tsl-role-card-title">
                        {roleIcon(role.id)}
                        <strong>{role.label}</strong>
                      </div>
                      <span>{role.tagline}</span>
                    </button>
                  ))}
                </div>

                <div className="tsl-role-checklist">
                  <strong>Starter checklist for {roleGuide.label}:</strong>
                  <div className="tsl-role-checklist-links">
                    {roleGuide.checklist.map((item) => (
                      <Link
                        key={item.topicId}
                        href={`/help/${item.topicId}`}
                        className="tsl-role-check-link"
                      >
                        <span>{item.label}</span>
                        <ArrowRight size={14} aria-hidden="true" />
                      </Link>
                    ))}
                  </div>
                </div>
              </section>

              <section aria-label="Interactive visual animation tutorials">
                <div className="tsl-anim-section-head">
                  <h2>Watch What To Press · Animated Visual Walkthroughs</h2>
                  <p>
                    Follow the moving pointer step-by-step to see exactly where
                    to click. Pause anytime or switch tutorials using the tabs
                    below.
                  </p>
                </div>
                <InteractiveTutorialPlayer initialTutorialId={roleGuide.tutorialId} />
              </section>

              <div className="tsl-help-example" style={{ marginBottom: 0 }}>
                <strong>Good to know for beginners</strong>
                <p>
                  Drafts never change your accounting numbers until an
                  authorized person approves and posts them. If you ever make a
                  mistake on a posted record, use the safe credit-note or
                  reversal button — nothing is silently lost.
                </p>
              </div>
            </div>
          )}
        </article>
      </div>
    </AppLayout>
  );
}
