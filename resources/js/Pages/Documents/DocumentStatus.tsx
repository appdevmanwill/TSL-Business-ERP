import React from "react";
import ContextHelp from "@/Components/ContextHelp";

export type DocumentDisplayStatus = {
  key: string;
  label: string;
  tone: "neutral" | "danger" | "success" | "warning" | "info";
  secondary: { key: string; label: string }[];
  is_overdue: boolean;
  total_minor?: number;
  paid_minor?: number;
  outstanding_minor?: number;
  credited_minor?: number;
  paid_percentage?: string;
  outstanding_percentage?: string;
  signature_status?: "signed" | "pending_signature";
  signed_at?: string | null;
  payment_history?: { id: number; payment_no: string; payment_date: string; currency: string; reference: string | null; amount_minor: number }[];
};

/** The server derives all states from saved postings, payments, credits and conversion links. */
export default function DocumentStatus({
  status,
  help = false,
}: {
  status: DocumentDisplayStatus;
  help?: boolean;
}) {
  const tones: Record<DocumentDisplayStatus["tone"], string> = {
    neutral: "var(--tsl-text-muted)",
    danger: "var(--tsl-danger)",
    success: "var(--tsl-success)",
    warning: "var(--tsl-warning)",
    info: "var(--tsl-blue)",
  };
  return (
    <div
      style={{
        display: "flex",
        flexDirection: "column",
        alignItems: "flex-start",
        gap: 4,
      }}
    >
      <span style={{ display: "inline-flex", alignItems: "center", gap: 4 }}>
        <span
          className="badge"
          style={{
            color: tones[status.tone],
            background: "var(--tsl-bg-secondary)",
            border: `1px solid ${tones[status.tone]}`,
            whiteSpace: "nowrap",
          }}
        >
          {status.label}
        </span>
        {help && (
          <ContextHelp
            topic="document-status"
            label="Understand document status"
          />
        )}
      </span>
      {status.secondary.map((item) => (
        <span key={item.key} className="text-muted" style={{ fontSize: 11 }}>
          {item.label}
        </span>
      ))}
    </div>
  );
}
