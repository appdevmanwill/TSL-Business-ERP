import React, { useEffect, useState } from "react";
import axios from "axios";
import { usePage } from "@inertiajs/react";
import { Card } from "./UI";
import { SharedProps } from "@/types";
import ContextHelp from "./ContextHelp";
import "../../css/business-workflows.css";
type Note = {
  id: number;
  user_id: number;
  body: string;
  author: string;
  flagged: boolean;
  status: string;
  created_at: string;
  resolved_at?: string;
};
type Notes = { data: Note[]; current_page: number; last_page: number };
export default function RecordCollaboration({
  type,
  recordId,
}: {
  type: "documents" | "transactions" | "projects";
  recordId: number;
}) {
  const { auth, company } = usePage<SharedProps>().props;
  const [notes, setNotes] = useState<Notes | null>(null),
    [body, setBody] = useState(""),
    [flagged, setFlagged] = useState(false),
    [busy, setBusy] = useState(false),
    [error, setError] = useState("");
  useEffect(() => {
    setNotes(null);
    setBody("");
    setError("");
  }, [type, recordId, company?.id]);
  const showError = (e: unknown) =>
    setError(
      axios.isAxiosError(e)
        ? String(
            e.response?.data?.message ||
              "Notes could not be updated. Check your connection and permissions.",
          )
        : "Notes could not be updated.",
    );
  async function load(page = 1) {
    setBusy(true);
    setError("");
    try {
      setNotes(
        (
          await axios.get<Notes>(
            `/collaboration/${type}/${recordId}?page=${page}`,
          )
        ).data,
      );
    } catch (e) {
      showError(e);
    } finally {
      setBusy(false);
    }
  }
  async function add() {
    setBusy(true);
    setError("");
    try {
      await axios.post(`/collaboration/${type}/${recordId}`, { body, flagged });
      setBody("");
      setFlagged(false);
      await load();
    } catch (e) {
      showError(e);
    } finally {
      setBusy(false);
    }
  }
  async function resolve(note: Note) {
    setBusy(true);
    setError("");
    try {
      await axios.patch(`/collaboration/annotations/${note.id}`, {
        status: note.status === "resolved" ? "open" : "resolved",
      });
      await load(notes?.current_page || 1);
    } catch (e) {
      showError(e);
    } finally {
      setBusy(false);
    }
  }
  return (
    <Card
      title="Internal notes & review flags"
      actions={<ContextHelp topic="comments-flags" />}
    >
      <div className="workflow-section">
        <p>
          These team comments remain internal and do not appear on customer
          documents or change accounting.
        </p>
        {error && <p role="alert">{error}</p>}
        {!notes && (
          <button
            className="btn btn-secondary"
            disabled={busy}
            onClick={() => void load()}
          >
            Open internal notes & review flags
          </button>
        )}
        {notes && (
          <>
            <div>
              {notes.data.map((note) => (
                <article className="workflow-row" key={note.id}>
                  <strong>
                    {note.flagged ? "Flagged for review · " : ""}
                    {note.author}
                  </strong>
                  <p>
                    {new Date(note.created_at).toLocaleString()} · {note.status}
                  </p>
                  <p style={{ whiteSpace: "pre-wrap" }}>{note.body}</p>
                  {(auth.permissions.includes("collaboration.moderate") ||
                    (auth.user?.id === note.user_id &&
                      auth.permissions.includes("collaboration.comment"))) && (
                    <button
                      className="btn btn-secondary"
                      disabled={busy}
                      onClick={() => void resolve(note)}
                    >
                      {note.status === "resolved"
                        ? "Reopen review"
                        : "Resolve review"}
                    </button>
                  )}
                </article>
              ))}
              {!notes.data.length && <p>No internal notes yet.</p>}
            </div>
            <div className="workflow-actions">
              <button
                className="btn btn-secondary"
                disabled={busy || notes.current_page <= 1}
                onClick={() => void load(notes.current_page - 1)}
              >
                Previous notes
              </button>
              <button
                className="btn btn-secondary"
                disabled={busy || notes.current_page >= notes.last_page}
                onClick={() => void load(notes.current_page + 1)}
              >
                Next notes
              </button>
            </div>
            {auth.permissions.includes("collaboration.comment") && (
              <form
                className="workflow-form"
                onSubmit={(e) => {
                  e.preventDefault();
                  void add();
                }}
              >
                <label>
                  Internal comment
                  <textarea
                    required
                    minLength={2}
                    maxLength={2000}
                    value={body}
                    onChange={(e) => setBody(e.target.value)}
                  />
                </label>
                <label className="workflow-actions">
                  <input
                    type="checkbox"
                    checked={flagged}
                    onChange={(e) => setFlagged(e.target.checked)}
                  />
                  Flag this record for review
                </label>
                <button
                  className="btn btn-primary"
                  disabled={busy || body.trim().length < 2}
                >
                  Add internal comment
                </button>
              </form>
            )}
          </>
        )}
      </div>
    </Card>
  );
}
