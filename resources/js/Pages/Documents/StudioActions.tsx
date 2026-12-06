import React, { useState } from "react";
import { Link, router, usePage } from "@inertiajs/react";
import axios from "axios";
import { Copy, Download, Eye, Send } from "lucide-react";
import { Card, ConfirmDialog, generateUUID } from "@/Components/UI";
import { SharedProps } from "@/types";
import ContextHelp from "@/Components/ContextHelp";
import { StudioDocument } from "./studio-types";
import { DocumentPaper } from "./DocumentStudio";

export default function StudioActions({
  document,
  warnings = [],
  convertedInvoiceId,
  canEdit,
  canConvert = true,
}: {
  document: StudioDocument;
  warnings?: string[];
  convertedInvoiceId?: number | null;
  canEdit?: boolean;
  canConvert?: boolean;
}) {
  const { auth } = usePage<SharedProps>().props;
  const [action, setAction] = useState<"duplicate" | "convert" | null>(null),
    [busy, setBusy] = useState(false),
    [html, setHtml] = useState(""),
    [error, setError] = useState(""),
    [previewBusy, setPreviewBusy] = useState(false);
  const [keys] = useState(() => ({
    duplicate: generateUUID(),
    convert: generateUUID(),
  }));
  const canCreate = auth.permissions.includes("documents.create"),
    sales = ["invoice", "bill", "quote", "proforma"].includes(document.type);
  async function preview() {
    setPreviewBusy(true);
    setError("");
    try {
      const result = await axios.get<string>(
        `/documents/view/${document.id}/preview`,
        { headers: { Accept: "text/html" } },
      );
      setHtml(result.data);
    } catch {
      setError("Preview could not be opened. Please try again.");
    } finally {
      setPreviewBusy(false);
    }
  }
  async function share() {
    setBusy(true);
    setError("");
    try {
      const response = await axios.get<Blob>(
        `/documents/view/${document.id}/pdf`,
        { responseType: "blob" },
      );
      const file = new File(
        [response.data],
        `${document.number.replace(/[^A-Za-z0-9_-]/g, "_")}${(document.revision_number || 1) > 1 ? `-revision-${document.revision_number}` : ""}.pdf`,
        { type: "application/pdf" },
      );
      if (navigator.canShare?.({ files: [file] }))
        await navigator.share({ files: [file], title: document.number });
      else {
        const url = URL.createObjectURL(file),
          link = window.document.createElement("a");
        link.href = url;
        link.download = file.name;
        link.click();
        window.setTimeout(() => URL.revokeObjectURL(url), 30000);
      }
    } catch (failure) {
      if (!(failure instanceof DOMException && failure.name === "AbortError"))
        setError(
          "The file could not be shared. Use Download PDF to try again.",
        );
    } finally {
      setBusy(false);
    }
  }
  const confirm = () => {
    if (!action) return;
    setBusy(true);
    router.post(
      `/documents/view/${document.id}/${action}`,
      { idempotency_key: keys[action], expected_revision: document.draft_revision || "" },
      { onFinish: () => setBusy(false), onSuccess: () => setAction(null) },
    );
  };
  return (
    <Card
      title="Document Studio output"
      actions={<ContextHelp topic="preview-export" />}
    >
      <div style={{ display: "flex", flexWrap: "wrap", gap: 8 }}>
        {sales && document.status === "draft" && !document.signature_confirmation && canCreate && canEdit !== false && (
          <Link
            className="btn btn-primary"
            href={`/documents/view/${document.id}/edit`}
          >
            Edit in Document Studio
          </Link>
        )}
        <button
          className="btn btn-secondary"
          type="button"
          onClick={() => void preview()}
          disabled={previewBusy}
        >
          <Eye size={15} />
          {previewBusy ? "Opening…" : "Preview document"}
        </button>
        <a
          className="btn btn-secondary"
          href={`/documents/view/${document.id}/pdf`}
        >
          <Download size={15} /> Download PDF
        </a>
        <a
          className="btn btn-secondary"
          href={`/documents/view/${document.id}/preview`}
          target="_blank"
          rel="noopener noreferrer"
        >
          Open print view
        </a>
        <button
          className="btn btn-secondary"
          type="button"
          onClick={() => void share()}
          disabled={busy}
        >
          <Send size={15} /> Share / download
        </button>
        {sales && canCreate && (
          <button
            className="btn btn-secondary"
            type="button"
            disabled={busy}
            onClick={() => setAction("duplicate")}
          >
            <Copy size={15} /> Duplicate as draft
          </button>
        )}
        {["quote", "proforma"].includes(document.type) &&
          document.status === "approved" &&
          canCreate &&
          (convertedInvoiceId ? (
            <Link
              className="btn btn-secondary"
              href={`/documents/view/${convertedInvoiceId}`}
            >
              Open converted invoice
            </Link>
          ) : canConvert && (
            <button
              className="btn btn-primary"
              type="button"
              disabled={busy}
              onClick={() => setAction("convert")}
            >
              Create invoice from this document
            </button>
          ))}
        {document.converted_from_document_id && (
          <Link
            className="btn btn-secondary"
            href={`/documents/view/${document.converted_from_document_id}`}
          >
            View source document
          </Link>
        )}
      </div>
      {document.status === "draft" && (
        <p className="field-hint">
          Draft output is marked as a draft. Review and approve before sending a
          final document.
        </p>
      )}
      {warnings.length > 0 && (
        <ul className="studio-warnings">
          {warnings.map((warning, i) => (
            <li key={i}>{warning}</li>
          ))}
        </ul>
      )}
      {error && <p role="alert">{error}</p>}
      {html && (
        <div
          className="studio-preview-paper"
          style={{ maxWidth: 820, margin: "20px auto 0" }}
        >
          <DocumentPaper html={html} />
        </div>
      )}
      <ConfirmDialog
        isOpen={Boolean(action)}
        onClose={() => !busy && setAction(null)}
        onConfirm={confirm}
        title={
          action === "convert" ? "Create invoice draft" : "Duplicate document"
        }
        message={
          action === "convert"
            ? "Create one linked invoice draft using these details. Review it before posting. This action does not post revenue or move payments."
            : "Create a new draft with a new number. Payments, approvals and ledger postings are not copied."
        }
        confirmLabel={busy ? "Creating…" : "Create draft"}
        isLoading={busy}
      />
    </Card>
  );
}
