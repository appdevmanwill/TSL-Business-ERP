import React from "react";
import { Link } from "@inertiajs/react";
import { DocumentDraft } from "./studio-types";

export default function DraftSaveStatus({ status, savedAt, type, uuid, drafts = [], documentId, onRetry, onLatest, onSeparate }: {
  status: string; savedAt: string; type: string; uuid: string;
  drafts?: Omit<DocumentDraft, "payload">[]; documentId?: number;
  onRetry: () => void; onLatest: () => void; onSeparate: () => void;
}) {
  const messages: Record<string, string> = {
    blocked: "This document revision is no longer editable by you. Your unsaved edits remain in this browser; open the current document to continue.",
    saved: savedAt ? `Draft saved · ${new Date(savedAt).toLocaleTimeString([], { hour: "2-digit", minute: "2-digit" })}` : "Autosave ready",
    saving: "Saving draft…", waiting: "Changes waiting to save…",
    offline: "Server save unavailable. Your latest edits are kept in this browser and will retry when connected.",
    conflict: "This draft changed in another tab. Your edits are kept here; reload the saved version or preserve these edits as a separate draft.",
    consumed: "This draft has already been completed. Preserve these edits separately to create another document.",
  };
  return <div className="studio-draft-status" aria-label="Draft recovery">
    <p role="status" aria-live="polite">{messages[status]}</p>
    {status === "offline" && <button type="button" className="btn btn-secondary btn-sm" onClick={onRetry}>Retry save</button>}
    {["conflict", "consumed"].includes(status) && <div className="studio-draft-actions">
      {status === "conflict" && <button type="button" className="btn btn-secondary" onClick={onLatest}>Load saved version</button>}
      <button type="button" className="btn btn-secondary" onClick={onSeparate}>Save my edits separately</button>
    </div>}
    {status === "blocked" && documentId && <Link className="btn btn-secondary" href={`/documents/view/${documentId}`}>Open current document</Link>}
    {!documentId && <div className="studio-draft-actions">
      {drafts.filter(d => d.uuid !== uuid).length > 0 && <details>
        <summary>Other saved drafts</summary>
        <ul>{drafts.filter(d => d.uuid !== uuid).map(d => <li key={d.uuid}>
          <Link href={`/documents/${type}/create?draft_id=${encodeURIComponent(d.uuid)}`}>
            Draft {d.uuid.slice(0, 8)} · {d.updated_at ? new Date(d.updated_at).toLocaleString() : "Not yet saved"}
          </Link>
        </li>)}</ul>
      </details>}
      <Link href={`/documents/${type}/create?new_draft=1`} className="btn btn-secondary btn-sm">Start a separate draft</Link>
    </div>}
  </div>;
}
