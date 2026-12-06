import React, { useState, useEffect } from "react";
import { Link, router, usePage } from "@inertiajs/react";
import axios from "axios";
import { Card, ErrorSummary, Money, generateUUID } from "@/Components/UI";
import ContextHelp from "@/Components/ContextHelp";
import { SharedProps } from "@/types";
import { configuredRate, CurrencyConfiguration } from "@/currency-rates";
import { StudioDocument } from "./studio-types";
import { DocumentPaper } from "./DocumentStudio";

export type DailyOptions = {
  signatories: { id: number; name: string; title?: string }[];
  cashAccounts: { id: number; name: string; code: string }[];
  paymentRate: string | null;
  paymentReviewRequired: boolean;
  canRecordPayment: boolean;
  today: string;
  baseCurrency: string;
  currencyConfiguration: CurrencyConfiguration;
};

export default function DailyActions({
  document,
  options,
}: {
  document: StudioDocument;
  options: DailyOptions;
}) {
  const { auth, errors } = usePage<SharedProps>().props;
  const [panel, setPanel] = useState<
    "sign" | "payment" | null
  >(null);
  const [signatory, setSignatory] = useState(
    String(options.signatories[0]?.id || ""),
  );
  const [review, setReview] = useState<{ html: string; hash: string } | null>(
    null,
  );
  const [ack, setAck] = useState(false),
    [busy, setBusy] = useState(false),
    [error, setError] = useState("");
  const [mode, setMode] = useState<"full" | "percentage" | "manual">("full");
  const [percentage, setPercentage] = useState("40");
  const [amount, setAmount] = useState(
    `${BigInt(document.balance_minor) / 100n}.${(BigInt(document.balance_minor) % 100n).toString().padStart(2, "0")}`,
  );
  const [cash, setCash] = useState(""),
    [date, setDate] = useState(options.today);
  const [rate, setRate] = useState(options.paymentRate || ""),
    [reference, setReference] = useState(""),
    [notes, setNotes] = useState("");
  const [key, setKey] = useState(generateUUID);
  useEffect(
    () =>
      setAmount(
        `${BigInt(document.balance_minor) / 100n}.${(BigInt(document.balance_minor) % 100n).toString().padStart(2, "0")}`,
      ),
    [document.balance_minor],
  );
  const canSign =
    ["draft", "approved", "posted", "paid"].includes(document.status) &&
    !document.signature_confirmation &&
    auth.permissions.includes("documents.sign");
  const canPay =
    document.type === "invoice" &&
    document.status === "posted" &&
    document.balance_minor > 0 &&
    options.canRecordPayment;
  const canOpenPaymentReview = document.type === "invoice" &&
    ["posted", "paid"].includes(document.status) &&
    options.paymentReviewRequired && options.canRecordPayment;
  const decimalMinor = (value: string): bigint | null => {
    if (!/^\d+(?:\.\d{1,2})?$/.test(value)) return null;
    const [whole, fraction = ""] = value.split(".");
    return BigInt(whole) * 100n + BigInt(fraction.padEnd(2, "0"));
  };
  const pctBasis = decimalMinor(percentage);
  const paymentMinor = mode === "full" ? BigInt(document.balance_minor) : mode === "manual" ? decimalMinor(amount) :
    pctBasis !== null && pctBasis > 0n && pctBasis <= 10000n ? (BigInt(document.total_minor) * pctBasis + 5000n) / 10000n : null;
  const validAmount = paymentMinor !== null && paymentMinor > 0n && paymentMinor <= BigInt(document.balance_minor);
  if (!canSign && !canPay && !canOpenPaymentReview && !document.signature_confirmation) return null;
  async function previewSignature() {
    setBusy(true);
    setError("");
    setReview(null);
    setAck(false);
    try {
      const response = await axios.post(
        `/documents/view/${document.id}/sign-review`,
        { signatory_id: Number(signatory) },
      );
      setReview(response.data);
    } catch (failure) {
      const response = axios.isAxiosError(failure) ? failure.response?.data : null;
      setError(
        typeof response?.message === "string" ? response.message : "The signature preview could not be prepared. Reload the document and check your signing authority.",
      );
    } finally {
      setBusy(false);
    }
  }
  function confirm() {
    setBusy(true);
    const body =
      panel === "sign"
        ? {
            signatory_id: Number(signatory),
            expected_signature_hash: review?.hash,
            facsimile_acknowledged: ack,
          }
        : {
            mode,
            amount,
            percentage,
            cash_account_id: Number(cash),
            payment_date: date,
            exchange_rate: rate,
            reference,
            notes,
            confirmed: ack,
            expected_balance_minor: document.balance_minor,
            request_review: options.paymentReviewRequired,
          };
    router.post(
      `/documents/view/${document.id}/${panel === "sign" ? "sign" : "record-payment"}`,
      { ...body, idempotency_key: key },
      {
        preserveScroll: true,
        onFinish: () => setBusy(false),
        onSuccess: () => {
          setPanel(null);
          setAck(false);
          setKey(generateUUID());
        },
      },
    );
  }
  return (
    <Card title="Signature & payments">
      {document.signature_confirmation && (
        <p>
          Signed by{" "}
          {document.signature_confirmation.actor_name} on{" "}
          {new Date(
            document.signature_confirmation.confirmed_at,
          ).toLocaleString()}
          .
        </p>
      )}
      <div className="daily-action-grid">
        {canSign && options.signatories.length > 0 && (
          <button
            className="btn btn-secondary"
            onClick={() => {
              setPanel(panel === "sign" ? null : "sign");
              setAck(false);
            }}
          >
            Sign
          </button>
        )}
        {canSign && !options.signatories.length && (
          <p className="field-hint">
            To sign, ask an administrator to assign your user to an active
            signatory in Settings. You can still approve using the normal
            approval action.
          </p>
        )}
        {canPay && (
          <button
            className="btn btn-primary"
            onClick={() => {
              setPanel(panel === "payment" ? null : "payment");
              setAck(false);
            }}
          >
            {options.paymentReviewRequired ? "Prepare Payment" : "Record Payment"}
          </button>
        )}
        {canOpenPaymentReview && (
          <Link className="btn btn-secondary" href="/payments/review">Payment Review</Link>
        )}
      </div>
      {panel && (
        <form
          onSubmit={(event) => {
            event.preventDefault();
            confirm();
          }}
          className="daily-action-form"
        >
          <ErrorSummary errors={errors} />
          {error && <p role="alert">{error}</p>}
          {panel === "sign" ? (
            <>
              <h3>
                Review signature presentation{" "}
                <ContextHelp topic="document-signing" />
              </h3>
              <label htmlFor="sign-authority">Authorised representative</label>
              <select
                id="sign-authority"
                value={signatory}
                onChange={(e) => {
                  setSignatory(e.target.value);
                  setReview(null);
                  setAck(false);
                }}
              >
                {options.signatories.map((s) => (
                  <option key={s.id} value={s.id}>
                    {s.name}
                    {s.title ? ` · ${s.title}` : ""}
                  </option>
                ))}
              </select>
              <p>Review the document and apply your configured signature. Signing records your name and timestamp. Approval, posting and payment remain separate actions.</p>
              <button
                type="button"
                className="btn btn-secondary"
                disabled={busy || !signatory}
                onClick={() => void previewSignature()}
              >
                Review signature preview
              </button>
              {review && (
                <>
                  <DocumentPaper html={review.html} />
                  <label className="document-settings-check">
                    <input
                      type="checkbox"
                      checked={ack}
                      onChange={(e) => setAck(e.target.checked)}
                    />
                    I reviewed this document and approve this facsimile
                    signature presentation. This is not cryptographic
                    certification.
                  </label>
                </>
              )}
            </>
          ) : (
            <>
              <h3>Receive invoice payment <ContextHelp topic="record-payment" /></h3>
              <p>Outstanding: <strong><Money amount={document.balance_minor} currency={document.currency} /></strong>. {options.paymentReviewRequired
                ? "The invoice balance updates after an authorised colleague posts the receipt."
                : "Only the money actually received is recorded and allocated."}</p>
              <div className="daily-fields">
                <div>
                  <label htmlFor="receipt-mode">Amount to receive</label>
                  <select
                    id="receipt-mode"
                    value={mode}
                    onChange={(e) => {
                      setMode(e.target.value as "full" | "percentage" | "manual");
                      setAck(false);
                    }}
                  >
                    <option value="full">Full outstanding balance</option>
                    <option value="percentage">Percentage of original invoice total</option>
                    <option value="manual">Manual amount (part payment)</option>
                  </select>
                </div>
                {mode === "percentage" && <div>
                  <label htmlFor="receipt-percentage">Percentage of original invoice (%)</label>
                  <input id="receipt-percentage" type="number" inputMode="decimal" min="0.01" max="100" step="0.01" required value={percentage} onChange={event => { setPercentage(event.target.value); setAck(false); }} />
                  <small>Calculated from the original invoice total. The amount cannot exceed the outstanding balance.</small>
                </div>}
                {mode === "manual" && (
                  <div>
                    <label htmlFor="receipt-amount">
                      Amount · {document.currency}
                    </label>
                    <input
                      id="receipt-amount"
                      required
                      type="number"
                      step="0.01"
                      min="0.01"
                      value={amount}
                      onChange={(e) => {
                        setAmount(e.target.value);
                        setAck(false);
                      }}
                    />
                  </div>
                )}
                <div>
                  <label htmlFor="receipt-account">Bank / cash account</label>
                  <select
                    id="receipt-account"
                    required
                    value={cash}
                    onChange={(e) => {
                      setCash(e.target.value);
                      setAck(false);
                    }}
                  >
                    <option value="">Choose where money was received</option>
                    {options.cashAccounts.map((a) => (
                      <option key={a.id} value={a.id}>
                        {a.code} · {a.name}
                      </option>
                    ))}
                  </select>
                </div>
                <div>
                  <label htmlFor="receipt-date">Payment date</label>
                  <input
                    id="receipt-date"
                    type="date"
                    required
                    min={document.issue_date.slice(0, 10)}
                    value={date}
                    onChange={(e) => {
                      setDate(e.target.value);
                      setRate(
                        configuredRate(
                          options.currencyConfiguration,
                          options.baseCurrency,
                          document.currency,
                          e.target.value,
                        ),
                      );
                      setAck(false);
                    }}
                  />
                </div>
                <div>
                  <label htmlFor="receipt-rate">
                    Base currency units per {document.currency}
                  </label>
                  <input
                    id="receipt-rate"
                    type="number"
                    step="0.00000001"
                    min="0.00000001"
                    required
                    value={rate}
                    onChange={(e) => {
                      setRate(e.target.value);
                      setAck(false);
                    }}
                  />
                  <small>
                    Check the actual payment-date rate. Invoice history keeps
                    its original rate.
                  </small>
                </div>
                <div>
                  <label htmlFor="receipt-reference">Payment reference</label>
                  <input
                    id="receipt-reference"
                    maxLength={255}
                    value={reference}
                    onChange={(e) => setReference(e.target.value)}
                  />
                </div>
              </div>
              <p aria-live="polite">Payment to record: <strong>{paymentMinor !== null ? <Money amount={Number(paymentMinor)} currency={document.currency} /> : "Enter a valid amount"}</strong>
                {validAmount && paymentMinor !== null && <> · Balance after payment: <Money amount={document.balance_minor - Number(paymentMinor)} currency={document.currency} /></>}
              </p>
              {!validAmount && <p className="studio-editor-warning">Enter a payment greater than zero and no more than the outstanding balance.</p>}
              <label htmlFor="receipt-notes">Internal note</label>
              <textarea
                id="receipt-notes"
                maxLength={2000}
                value={notes}
                onChange={(e) => setNotes(e.target.value)}
              />
              <label className="document-settings-check">
                <input
                  type="checkbox"
                  checked={ack}
                  onChange={(e) => setAck(e.target.checked)}
                />
                I confirm the payment was received in {document.currency} on
                this date into the selected account.
              </label>
            </>
          )}
          <div className="daily-action-grid">
            <button
              type="submit"
              className="btn btn-primary"
              disabled={busy || !ack || (panel === "sign" ? !review : !validAmount)}
            >
              {busy
                ? "Saving…"
                : panel === "sign"
                  ? "Sign document"
                    : options.paymentReviewRequired ? "Send Receipt for Review" : mode === "full"
                      ? "Confirm full payment"
                      : "Confirm partial payment"}
            </button>
            <button
              type="button"
              className="btn btn-secondary"
              disabled={busy}
              onClick={() => setPanel(null)}
            >
              Close
            </button>
          </div>
        </form>
      )}
    </Card>
  );
}
