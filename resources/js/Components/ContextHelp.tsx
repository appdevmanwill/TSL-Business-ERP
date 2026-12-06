import React, { useEffect, useId, useRef, useState } from "react";
import { Link } from "@inertiajs/react";
import { CircleHelp, X } from "lucide-react";
import "../../css/help.css";

const HINTS: Record<string, { title: string; text: string }> = {
  "comments-flags": {
    title: "Review internal notes and flags",
    text: "Team comments and review flags are private discussion, not financial approval or a customer message.",
  },
  "account-security": {
    title: "Manage your password and sessions",
    text: "Use your own authenticated account. Password changes revoke other sessions; recovery needs your registered email and configured mail delivery.",
  },
  "quote-conversion": {
    title: "Convert an accepted quotation",
    text: "An accepted quote becomes one linked invoice draft; it still needs invoice approval.",
  },
  "proforma-conversion": {
    title: "Convert a proforma to an invoice",
    text: "A proforma requests money prospectively and is not an accounting invoice.",
  },
  "pending-approval": {
    title: "Understand Pending Approval invoices",
    text: "A saved invoice draft is not yet posted to the accounts.",
  },
  "approve-post": {
    title: "Approve and post an invoice",
    text: "Posting records the earned sale and the customer receivable once.",
  },
  "approve-paid": {
    title: "Approve, then record payment",
    text: "Approval, posting and recording a full or partial receipt are separate actions.",
  },
  "partial-payment": {
    title: "Record part of an invoice payment",
    text: "Record the amount actually collected and retain the remainder as receivable.",
  },
  "delete-draft": {
    title: "Delete Draft / Archive safely",
    text: "An unused unposted draft can be cancelled while its number and evidence remain auditable.",
  },
  "safe-corrections": {
    title: "Correct posted records without deleting history",
    text: "Posted documents use source credits; posted quick transactions use dated exact reversals.",
  },
  "restore-execution": {
    title: "Execute a reviewed restore safely",
    text: "Upload/inspection and planning create no business records; execution is a separate confirmed action.",
  },
  "import-conflicts": {
    title: "Resolve import conflicts and duplicate candidates",
    text: "Similar names and source identifiers are suggestions, never overwrite instructions.",
  },
  "receipt-scanning": {
    title: "Capture and review receipt sources",
    text: "Photo, image, PDF, DOCX and structured rows become private review candidates.",
  },
  "vendor-bill-review": {
    title: "Review a supplier invoice into a bill draft",
    text: "The reviewed vendor bill remains unposted until normal bill approval.",
  },
  projects: {
    title: "Manage a project through its lifecycle",
    text: "A project links customer work, budget, planned contract and actual activity.",
  },
  "project-actuals": {
    title: "Compare project budget and actuals",
    text: "Revenue/cost/profit use posted source journals; pipeline and receivables remain separate.",
  },
  aging: {
    title: "Read receivables and payables aging",
    text: "Outstanding posted invoices/bills are grouped by overdue days at an explicit date.",
  },
  "sales-pipeline": {
    title: "Understand prospective sales pipeline",
    text: "Open unconverted quotes/proformas are potential work, separate from the ledger.",
  },
  "cash-accrual": {
    title: "Compare cash and accrual profit",
    text: "Accrual tracks earned/incurred activity; cash tracks actual money movements.",
  },
  "equity-notes": {
    title: "Review equity movements and notes to accounts",
    text: "Opening equity plus direct movements and profit should reconcile to closing equity.",
  },
  "role-delegation": {
    title: "Delegate company roles and permissions",
    text: "Give a member only powers that you currently hold in the company.",
  },
  "asset-lifecycle": {
    title: "Acquire, depreciate and dispose of assets",
    text: "Book assets retain acquisition cost, policy snapshot and actual depreciation history.",
  },
  "asset-policies": {
    title: "Version asset-class defaults",
    text: "A new policy version supplies defaults for newly selected acquisitions.",
  },
  "statutory-tax": {
    title: "Prepare an effective-dated Nigerian tax calculation",
    text: "A researched policy produces a transparent, saved review report without posting tax journals.",
  },
  "finance-defaults": {
    title: "Manage classifications and TaxCode versions",
    text: "Defaults govern new work; posted classifications and saved tax snapshots remain unchanged.",
  },
  "offline-pwa": {
    title: "Install and use TSL Business with privacy",
    text: "The installable shell retains public assets; private accounts and financial actions require a connection.",
  },

  "backup-basics": {
    title: "Business backups",
    text: "Download an authorised copy of your company records. The original records remain in place, and uploading a backup only inspects it.",
  },
  "business-data-export": {
    title: "Business data export",
    text: "Choose an authorised scope and prepare a portable archive. Supporting references may be included; server secrets and unrelated companies are excluded.",
  },
  "user-scoped-export": {
    title: "Records created by a user",
    text: "Filter records by creator while preserving company ownership and supporting references. This does not permit removal or reposting of company accounts.",
  },
  "restore-inspection": {
    title: "Inspect before import",
    text: "Check the archive, source company, counts, files and conflicts. Uploading only inspects. A separately reviewed and confirmed restore plan is required to create supported records.",
  },
  "duplicate-detection": {
    title: "Duplicate candidates",
    text: "Exact matches, likely duplicates, conflicts and new records require different review. Similar names alone do not prove that two records are the same.",
  },
  "conflict-resolution": {
    title: "Dry-run mapping choices",
    text: "Choose only the server-approved mappings. Saving or checking a plan creates no records. A changed package or target state requires review again.",
  },
  "posted-record-protection": {
    title: "Protect posted accounts",
    text: "Backups cannot overwrite issued snapshots, posted journals, receipts or allocations here. Reposting an existing transaction could count the same financial event twice.",
  },
  "backup-file-safety": {
    title: "Protect downloaded archives",
    text: "Archives can contain private company information. Keep downloaded copies in trusted storage. Download permission does not encrypt a file outside the application.",
  },
  "synced-folder-backups": {
    title: "Download and synced folders",
    text: "Save the downloaded file into your usual private Drive, OneDrive or Dropbox folder. TSL Business does not connect directly to those providers.",
  },
  "operator-vs-company-backup": {
    title: "Two different backup purposes",
    text: "Company portability preserves supported business records. Operator disaster recovery also covers the running server, database and private storage under separate controls.",
  },
  "document-search": {
    title: "Find a document",
    text: "Search numbers, customers, titles or internal references. Dates, type, currency and status narrow the matching company records.",
  },
  "document-status": {
    title: "Document status",
    text: "Drafts are editable. Approved proposals have no ledger effect. Posted invoices settle through payments or credits; overdue and converted labels follow recorded facts.",
  },
  "document-signing": {
    title: "Confirm signature presentation",
    text: "Review your authorised representative’s signature preview, then confirm to finalise the draft. This is a facsimile presentation, not cryptographic certification.",
  },
  "record-payment": {
    title: "Receive invoice payment",
    text: "Record money actually received. Full or partial receipts create payment allocations and balanced accounting, with the payment-date rate.",
  },
  "contact-management": {
    title: "Maintain contacts",
    text: "Edit a customer or supplier and start a document from their card. Issued document snapshots keep their original details.",
  },
  "transaction-export": {
    title: "Transaction reports",
    text: "Filter quick income and expense history, then download Excel or PDF. Original currencies remain separate and saved rates determine base amounts.",
  },
  studio: {
    title: "Document Studio",
    text: "Prepare the document, check the customer-facing preview, then save and approve or post when appropriate.",
  },
  customers: {
    title: "Customer details",
    text: "Choose a saved customer or enter details for this document. Save a new contact only when you want to reuse it.",
  },
  "line-items": {
    title: "Goods and services",
    text: "Enter what you are supplying, how many units, and the price for one unit. The server confirms the totals.",
  },
  vat: {
    title: "VAT and tax",
    text: "Apply one document discount, then choose the document tax code below the items. Showing TIN and VAT registration numbers is configured independently.",
  },
  "exchange-rates": {
    title: "Exchange rate",
    text: "Enter how much of the company base currency equals one unit of this foreign currency. Saved postings keep their original rate.",
  },
  "payment-terms": {
    title: "Advance and balance",
    text: "Choose a preset or custom percentages totaling 100%. Amounts are calculated from the final document total.",
  },
  banks: {
    title: "Payment instructions",
    text: "Select only the bank accounts the customer should see. Review the account name and number before issuing.",
  },
  signatories: {
    title: "Company representative",
    text: "Choose an active representative. A displayed signature image alone is not certified electronic signing.",
  },
  templates: {
    title: "Layout and defaults",
    text: "Start from the company defaults, then adjust the permitted sections and columns. Check the preview after changes.",
  },
  "preview-export": {
    title: "Preview and PDF",
    text: "Review the final layout and confirmed amounts before saving or exporting. Resolve errors and check any warnings.",
  },
  snapshots: {
    title: "Issued document history",
    text: "Finalised documents preserve the details used at issuance. Later changes to customers or company settings must not rewrite them.",
  },
  "document-types": {
    title: "Choose the document type",
    text: "A quotation proposes a price, a proforma is preliminary, and a posted sales invoice records the sale.",
  },
  "document-numbering": {
    title: "Document number",
    text: "The company assigns a unique reference. New copies receive their own number and do not copy payments or postings.",
  },
};

interface ContextHelpProps {
  topic: string;
  label?: string;
  title?: string;
  text?: string;
}

/** Non-modal help: available to pointer, keyboard and touch users, with an exact tutorial link. */
export default function ContextHelp({
  topic,
  label,
  title,
  text,
}: ContextHelpProps) {
  const hint = HINTS[topic];
  const heading = title || hint?.title || "Help";
  const [open, setOpen] = useState(false);
  const [pinned, setPinned] = useState(false);
  const [position, setPosition] = useState({ top: 0, left: 8 });
  const id = useId();
  const wrapper = useRef<HTMLSpanElement>(null);
  const trigger = useRef<HTMLButtonElement>(null);
  const popover = useRef<HTMLDivElement>(null);
  const hoverTimer = useRef<ReturnType<typeof setTimeout> | null>(null);

  const close = (restoreFocus = false) => {
    if (hoverTimer.current) clearTimeout(hoverTimer.current);
    if (restoreFocus) trigger.current?.focus();
    setOpen(false);
    setPinned(false);
  };

  useEffect(
    () => () => {
      if (hoverTimer.current) clearTimeout(hoverTimer.current);
    },
    [],
  );

  useEffect(() => {
    if (!open) return;
    const positionPopover = () => {
      const anchor = trigger.current?.getBoundingClientRect();
      if (!anchor) return;
      const width = Math.min(320, window.innerWidth - 24);
      const height = popover.current?.offsetHeight || 180;
      const below = anchor.bottom + 8;
      const top =
        below + height <= window.innerHeight - 12
          ? below
          : Math.max(12, anchor.top - height - 8);
      setPosition({
        top,
        left: Math.max(
          12,
          Math.min(anchor.left, window.innerWidth - width - 12),
        ),
      });
    };
    const escape = (event: KeyboardEvent) => {
      if (event.key === "Escape") {
        event.stopPropagation();
        close(true);
      }
    };
    const outside = (event: PointerEvent) => {
      if (!wrapper.current?.contains(event.target as Node)) close();
    };
    positionPopover();
    window.addEventListener("resize", positionPopover);
    window.addEventListener("scroll", positionPopover, true);
    document.addEventListener("keydown", escape);
    document.addEventListener("pointerdown", outside);
    return () => {
      window.removeEventListener("resize", positionPopover);
      window.removeEventListener("scroll", positionPopover, true);
      document.removeEventListener("keydown", escape);
      document.removeEventListener("pointerdown", outside);
    };
  }, [open]);

  return (
    <span
      ref={wrapper}
      className="tsl-context-help"
      onMouseEnter={() => {
        if (hoverTimer.current) clearTimeout(hoverTimer.current);
        setOpen(true);
      }}
      onMouseLeave={() => {
        if (!pinned && !wrapper.current?.contains(document.activeElement))
          hoverTimer.current = setTimeout(() => setOpen(false), 180);
      }}
      onBlur={(event) => {
        if (!event.currentTarget.contains(event.relatedTarget as Node | null))
          close();
      }}
    >
      <button
        ref={trigger}
        type="button"
        className="tsl-context-help-trigger"
        aria-label={label || `Help: ${heading}`}
        aria-expanded={open}
        aria-haspopup="dialog"
        aria-controls={open ? id : undefined}
        onFocus={() => setOpen(true)}
        onClick={() => {
          setPinned(!pinned);
          setOpen(!pinned);
        }}
      >
        <CircleHelp size={17} aria-hidden="true" />
      </button>
      {open && (
        <div
          ref={popover}
          id={id}
          role="dialog"
          aria-label={heading}
          className="tsl-help-popover"
          style={position}
        >
          <div className="tsl-help-popover-heading">
            <strong>{heading}</strong>
            <button
              type="button"
              aria-label="Close help"
              onClick={() => close(true)}
            >
              <X size={16} aria-hidden="true" />
            </button>
          </div>
          <p>
            {text ||
              hint?.text ||
              "Open the tutorial for a step-by-step explanation."}
          </p>
          <Link
            href={`/help/${encodeURIComponent(topic)}`}
            onClick={() => close()}
          >
            Show this tutorial
          </Link>
        </div>
      )}
    </span>
  );
}
