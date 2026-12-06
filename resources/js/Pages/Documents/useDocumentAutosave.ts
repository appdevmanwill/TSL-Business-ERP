import { useEffect, useRef, useState } from "react";
import { router } from "@inertiajs/react";
import axios from "axios";
import { generateUUID } from "@/Components/UI";
import { DocumentDraft } from "./studio-types";

const CACHE_PREFIX = "tsl-document-draft:";
type CachedDraft = { payload: Record<string, unknown>; revision: number; written_at: string; pending_payload?: string | null };

/** Laravel's historical request normalisation and JSON array casts can represent
 * empty controls/maps differently. Compare semantic snapshots, preserving row order. */
function canonicalSnapshot(value: unknown): string {
  const normalize = (item: unknown): unknown => {
    if (item === null || item === undefined) return "";
    if (typeof item === "string") return item;
    if (Array.isArray(item)) return item.map(normalize);
    if (typeof item === "object") {
      const entries = Object.entries(item as Record<string, unknown>).sort(([a], [b]) => a.localeCompare(b));
      return entries.length ? Object.fromEntries(entries.map(([key, child]) => [key, normalize(child)])) : [];
    }
    return item;
  };
  return JSON.stringify(normalize(value));
}

function restoreControls(initial: unknown, payload: unknown): unknown {
  if (payload === undefined) return initial;
  if (typeof initial === "string") return payload === null ? "" : String(payload);
  if (Array.isArray(initial) && Array.isArray(payload)) return payload.map(item => initial.length ? restoreControls(initial[0], item) : item);
  if (initial && typeof initial === "object" && !Array.isArray(initial) && payload && typeof payload === "object" && !Array.isArray(payload)) {
    const fields = { ...(payload as object) } as Record<string, unknown>;
    for (const [key, value] of Object.entries(initial)) fields[key] = restoreControls(value, (payload as Record<string, unknown>)[key]);
    return fields;
  }
  return payload;
}

export function draftCacheKey(userId: number | undefined, companyId: number | undefined, uuid: string) {
  return `${CACHE_PREFIX}${userId || 0}:${companyId || 0}:${uuid}`;
}

const activeKey = (userId: number | undefined, companyId: number | undefined, type: string, documentId?: number, documentRevision = 1) =>
  `${CACHE_PREFIX}active:${userId || 0}:${companyId || 0}:${type}:${documentId || "new"}${documentRevision > 1 ? `:revision:${documentRevision}` : ""}`;

/** Discover unpublished edits when a page closes before its first server request. */
export function selectRecoveryDraft(draft: DocumentDraft | undefined, userId: number | undefined, companyId: number | undefined, type: string, documentId?: number, documentRevision = 1): DocumentDraft | undefined {
  const query = new URLSearchParams(window.location.search);
  if (query.get("new_draft") === "1" || query.has("draft_id")) return draft;
  try {
    const uuid = localStorage.getItem(activeKey(userId, companyId, type, documentId, documentRevision));
    if (!uuid || uuid === draft?.uuid) return draft;
    const cached = JSON.parse(localStorage.getItem(draftCacheKey(userId, companyId, uuid)) || "null") as CachedDraft | null;
    if (cached?.revision === 0 && cached.payload && (!draft?.updated_at || Date.parse(cached.written_at) > Date.parse(draft.updated_at)))
      return { uuid, revision: 0, payload: cached.payload, updated_at: null, type, document_id: documentId || null, document_revision: documentRevision };
  } catch { /* Authenticated server recovery remains available. */ }
  return draft;
}

/** Authenticated server drafts are primary. This scoped cache covers interruption before debounce. */
export function recoverDraft<T extends object>(initial: T, draft: DocumentDraft | undefined, key: string): T {
  let payload = draft?.payload;
  try {
    const cached = JSON.parse(localStorage.getItem(key) || "null") as CachedDraft | null;
    const sameRevision = cached?.revision === (draft?.revision || 0);
    // If our in-flight request committed before interruption, only recover newer local
    // edits when the server contains that exact submitted snapshot. Another tab's
    // newer payload is never silently overwritten.
    const ownPendingCommit = cached?.revision !== undefined && draft?.revision === cached.revision + 1 && cached.pending_payload &&
      canonicalSnapshot(JSON.parse(cached.pending_payload)) === canonicalSnapshot(draft.payload);
    if (cached?.payload && ((sameRevision && (!draft?.updated_at || Date.parse(cached.written_at) > Date.parse(draft.updated_at))) || ownPendingCommit)) payload = cached.payload;
  } catch { /* Server recovery works when browser storage is unavailable. */ }
  return restoreControls(initial, payload || {}) as T;
}

export function useDocumentAutosave<T extends object>({ draft, type, documentId, documentRevision = 1, userId, companyId, data, onRecover }: {
  draft?: DocumentDraft;
  type: string;
  documentId?: number;
  documentRevision?: number;
  userId?: number;
  companyId?: number;
  data: T;
  onRecover: (payload: T) => void;
}) {
  const [uuid, setUuid] = useState(draft?.uuid || generateUUID);
  const [status, setStatus] = useState<"saved" | "waiting" | "saving" | "offline" | "conflict" | "consumed" | "blocked">("saved");
  const [savedAt, setSavedAt] = useState(draft?.updated_at || "");
  const revision = useRef(draft?.revision || 0);
  const current = useRef(data), activeUuid = useRef(uuid), complete = useRef(false), conflict = useRef(false);
  const lastSaved = useRef(draft?.revision ? JSON.stringify(draft.payload || data) : "");
  const pendingPayload = useRef<string | null>(null);
  const ownSubmissions = useRef<{ revision: number; payload: string }[] | null>(null);
  if (ownSubmissions.current === null) {
    ownSubmissions.current = [];
    try {
      const prior = JSON.parse(localStorage.getItem(draftCacheKey(userId, companyId, uuid)) || "null") as CachedDraft | null;
      if (prior?.pending_payload) ownSubmissions.current.push({ revision: prior.revision, payload: prior.pending_payload });
    } catch { /* No interrupted request proof is available. */ }
  }
  const inFlight = useRef<Promise<boolean> | null>(null), recover = useRef(onRecover);
  current.current = data;
  recover.current = onRecover;
  const key = draftCacheKey(userId, companyId, uuid), serialized = JSON.stringify(data);

  function clearFreshNavigation() {
    const location = new URL(window.location.href);
    location.searchParams.delete("new_draft");
    location.searchParams.delete("draft_id");
    // Keep Inertia's encrypted page history and the visible URL in agreement.
    router.replace({ url: location.pathname + location.search + location.hash, preserveState: true, preserveScroll: true });
  }
  useEffect(() => {
    // Starting a new form is a one-time action. Retaining this query on refresh
    // would request another empty draft instead of recovering the current work.
    if (new URLSearchParams(window.location.search).get("new_draft") === "1") clearFreshNavigation();
  }, []);

  function cache() {
    try {
      localStorage.setItem(draftCacheKey(userId, companyId, activeUuid.current), JSON.stringify({ payload: current.current, revision: revision.current, written_at: new Date().toISOString(), pending_payload: pendingPayload.current }));
      localStorage.setItem(activeKey(userId, companyId, type, documentId, documentRevision), activeUuid.current);
    }
    catch { /* A full or disabled cache never prevents authenticated server saves. */ }
  }

  async function flush(): Promise<boolean> {
    if (complete.current || conflict.current) return false;
    if (inFlight.current) return inFlight.current.then(() => flush());
    if (JSON.stringify(current.current) === lastSaved.current) return true;
    const snapshot = JSON.stringify(current.current), savingUuid = activeUuid.current;
    ownSubmissions.current = [...(ownSubmissions.current || []), { revision: revision.current, payload: snapshot }].slice(-4);
    pendingPayload.current = snapshot;
    cache();
    setStatus("saving");
    const operation = axios.put<DocumentDraft>(`/document-drafts/${savingUuid}`, {
      type, document_id: documentId || null, document_revision: documentRevision, payload: current.current, expected_revision: revision.current,
    }, { headers: { Accept: "application/json" }, timeout: 20000 }).then(response => {
      if (complete.current || activeUuid.current !== savingUuid) return false;
      revision.current = response.data.revision;
      lastSaved.current = snapshot;
      pendingPayload.current = null;
      setSavedAt(response.data.updated_at || new Date().toISOString());
      cache();
      setStatus(JSON.stringify(current.current) === snapshot ? "saved" : "waiting");
      return true;
    }).catch(async error => {
      const statusCode = error.response?.status;
      if (statusCode === 409) {
        // A page-close request can commit after the next page reads its version.
        // Adopt only an exactly matching submitted snapshot, then save newer edits.
        // Different content remains a visible cross-tab conflict.
        try {
          const latest = (await axios.get<DocumentDraft>(`/document-drafts/${savingUuid}`, { timeout: 20000 })).data;
          const matchesOwnCommit = ownSubmissions.current?.some(proof => latest.revision === proof.revision + 1 &&
            canonicalSnapshot(latest.payload) === canonicalSnapshot(JSON.parse(proof.payload)));
          if (matchesOwnCommit || canonicalSnapshot(latest.payload) === canonicalSnapshot(current.current)) {
            revision.current = latest.revision;
            lastSaved.current = JSON.stringify(latest.payload);
            pendingPayload.current = null;
            setSavedAt(latest.updated_at || "");
            cache();
            setStatus(JSON.stringify(current.current) === lastSaved.current ? "saved" : "waiting");
            return true;
          }
        } catch { /* An unavailable or different server version stays protected. */ }
      }
      if (statusCode === 403 || statusCode === 422 || (statusCode === 410 && documentId)) {
        conflict.current = true;
        setStatus("blocked");
      } else if (statusCode === 409 || statusCode === 410) {
        conflict.current = true;
        setStatus(statusCode === 410 ? "consumed" : "conflict");
      } else setStatus("offline");
      return false;
    }).finally(() => { inFlight.current = null; });
    inFlight.current = operation;
    const saved = await operation;
    return saved && JSON.stringify(current.current) !== lastSaved.current ? flush() : saved;
  }
  const flushRef = useRef(flush);
  flushRef.current = flush;

  useEffect(() => {
    if (complete.current || conflict.current || serialized === lastSaved.current) return;
    cache();
    setStatus("waiting");
    const timer = window.setTimeout(() => { void flushRef.current(); }, 900);
    return () => window.clearTimeout(timer);
  }, [serialized, uuid]);

  useEffect(() => {
    const retry = () => { void flushRef.current(); };
    const preserve = () => {
      if (complete.current || conflict.current || JSON.stringify(current.current) === lastSaved.current) return;
      cache();
      // Keep the exact request snapshot while it is in flight. Replacing it with
      // newer unsent edits would prevent identifying our committed server version.
      if (inFlight.current) return;
      // A short keepalive body survives normal tab closing; larger drafts recover from the cache.
      pendingPayload.current = JSON.stringify(current.current);
      ownSubmissions.current = [...(ownSubmissions.current || []), { revision: revision.current, payload: pendingPayload.current }].slice(-4);
      cache();
      const body = JSON.stringify({ type, document_id: documentId || null, document_revision: documentRevision, payload: current.current, expected_revision: revision.current });
      if (new Blob([body]).size > 60000) return;
      const csrf = window.document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content || "";
      void fetch(`/document-drafts/${activeUuid.current}`, { method: "PUT", credentials: "same-origin", keepalive: true,
        headers: { "Content-Type": "application/json", "Accept": "application/json", "X-CSRF-TOKEN": csrf }, body }).catch(() => {});
    };
    const visibility = () => { if (window.document.visibilityState === "hidden") void flushRef.current(); };
    let resuming = false;
    const stopNavigation = router.on("before", event => {
      if (resuming || event.detail.visit.method !== "get" || complete.current || JSON.stringify(current.current) === lastSaved.current) return;
      event.preventDefault();
      const visit = event.detail.visit;
      cache();
      void flushRef.current().finally(() => {
        resuming = true;
        router.visit(visit.url, { ...visit, preserveState: false, onFinish: () => { resuming = false; } });
      });
    });
    window.addEventListener("online", retry);
    window.addEventListener("pagehide", preserve);
    window.document.addEventListener("visibilitychange", visibility);
    return () => {
      preserve();
      stopNavigation();
      window.removeEventListener("online", retry);
      window.removeEventListener("pagehide", preserve);
      window.document.removeEventListener("visibilitychange", visibility);
    };
  }, [type, documentId, documentRevision, userId, companyId]);

  async function loadLatest() {
    try {
      const response = await axios.get<DocumentDraft>(`/document-drafts/${activeUuid.current}`, { timeout: 20000 });
      revision.current = response.data.revision;
      lastSaved.current = JSON.stringify(response.data.payload);
      conflict.current = false;
      recover.current(response.data.payload as T);
      pendingPayload.current = null;
      current.current = response.data.payload as T;
      cache();
      setSavedAt(response.data.updated_at || "");
      setStatus("saved");
    } catch { setStatus("offline"); }
  }
  function saveSeparately() {
    clearFreshNavigation();
    activeUuid.current = generateUUID();
    revision.current = 0;
    pendingPayload.current = null;
    lastSaved.current = "";
    conflict.current = false;
    complete.current = false;
    setUuid(activeUuid.current);
    setStatus("waiting");
  }
  function consumed() {
    complete.current = true;
    try {
      localStorage.removeItem(key);
      if (localStorage.getItem(activeKey(userId, companyId, type, documentId, documentRevision)) === activeUuid.current)
        localStorage.removeItem(activeKey(userId, companyId, type, documentId, documentRevision));
    } catch { /* No local state to remove. */ }
  }
  return { uuid, status, savedAt, flush, consumed, loadLatest, saveSeparately };
}
