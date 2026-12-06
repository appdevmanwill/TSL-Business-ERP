import React from "react";
import { Head, Link, useForm, usePage } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import { Card, ErrorSummary, Money, Pagination, Title } from "@/Components/UI";
import type { PageList, SharedProps } from "@/types";
import type { SoftwareAsset } from "./Software";
import SoftwareLifecycle, { type SoftwareLifecycleProps } from "./SoftwareLifecycle";
import "../../../css/business-workflows.css";

type Cost = { id: number; source_line_id: number; incurred_on: string; amount_minor: number };
type Posting = { id: number; journal_entry_id: number; posting_on: string; amount_minor: number };
type Props = SoftwareLifecycleProps & {
  asset: SoftwareAsset;
  costs: Cost[];
  postings: PageList<Posting>;
  canReview: boolean;
  canAmortise: boolean;
  scheduleEnd: string;
};

export default function SoftwareDetail({ asset, costs, postings, canReview, canAmortise, scheduleEnd, ...lifecycle }: Props) {
  const { company } = usePage<SharedProps>().props;
  const currency = company?.base_currency || "NGN";
  const today = company?.today || new Date().toISOString().slice(0, 10);
  const url = "/assets/software/" + asset.id;
  const review = useForm({ decision: "approve", confirmed: false, review_reference: "" });
  const amortise = useForm({ posting_on: today, confirmed: false });
  const carrying = asset.status === "disposed" ? 0 : asset.cost_minor - asset.amortised_minor - asset.impairment_minor;
  return (
    <AppLayout>
      <Head title={asset.name} />
      <div className="workflow-section">
        <Title title={asset.name} sub={asset.origin === "developed" ? "Internally developed software" : "Purchased software"}
          actions={<Link className="btn btn-secondary" href="/assets/software">Software intangibles</Link>} />
        <Card title="Recognition evidence">
          <dl className="workflow-facts">
            <dt>Status</dt><dd>{asset.status}</dd>
            {asset.disposed_on && <><dt>Disposal date</dt><dd>{asset.disposed_on.slice(0, 10)}</dd></>}
            <dt>Evidence reference</dt><dd>{asset.reference}</dd>
            <dt>Recognition basis</dt><dd>{asset.recognition_basis}</dd>
            {asset.criteria_met_on && <><dt>Development criteria met</dt><dd>{asset.criteria_met_on.slice(0, 10)}</dd></>}
            <dt>Available for use</dt><dd>{asset.available_on.slice(0, 10)}</dd>
            <dt>Useful life</dt><dd>{asset.useful_life_months} months</dd>
            <dt>{["active", "disposed"].includes(asset.status) ? "Recognised cost" : "Proposed cost"}</dt><dd><Money amount={asset.cost_minor} currency={currency} /></dd>
            {asset.review_reference && <><dt>Review reference</dt><dd>{asset.review_reference}</dd></>}
            {asset.recognition_journal_id && <><dt>Recognition journal</dt><dd>#{asset.recognition_journal_id}</dd></>}
          </dl>
          {costs.length > 0 && <ul>{costs.map((cost) => (
            <li key={cost.id}>Journal line #{cost.source_line_id} · {cost.incurred_on.slice(0, 10)} · <Money amount={cost.amount_minor} currency={currency} /></li>
          ))}</ul>}
        </Card>
        {canReview && (
          <Card title="Review software recognition">
            <form className="workflow-form" onSubmit={(event) => { event.preventDefault(); review.post(url + "/review"); }}>
              <ErrorSummary errors={review.errors} />
              <div>
                <label htmlFor="software-decision">Decision</label>
                <select id="software-decision" value={review.data.decision} onChange={(event) => review.setData("decision", event.target.value)}>
                  <option value="approve">{asset.origin === "developed" ? "Approve and transfer eligible development cost" : "Approve recorded acquisition"}</option>
                  <option value="decline">Decline</option>
                </select>
              </div>
              <label>Review reference<textarea required minLength={8} maxLength={500} value={review.data.review_reference}
                onChange={(event) => review.setData("review_reference", event.target.value)} /></label>
              <label><input type="checkbox" required checked={review.data.confirmed}
                onChange={(event) => review.setData("confirmed", event.target.checked)} />I confirm the decision and supporting evidence.</label>
              <div><button className="btn btn-primary" disabled={review.processing}>Record review</button></div>
            </form>
          </Card>
        )}
        {["active", "disposed"].includes(asset.status) && (
          <Card title="Amortisation">
            <dl className="workflow-facts">
              <dt>Accumulated amortisation</dt><dd><Money amount={asset.amortised_minor} currency={currency} /></dd>
              <dt>Recorded net impairment</dt><dd><Money amount={asset.impairment_minor} currency={currency} /></dd>
              <dt>Carrying amount</dt><dd><Money amount={carrying} currency={currency} /></dd>
              {asset.status === "active" && <><dt>Last day of scheduled amortisation</dt>
                <dd>{scheduleEnd}</dd></>}
            </dl>
            <p>Straight-line cost over the useful life begins on the available-for-use date.</p>
            {canAmortise && (
              <form className="workflow-form" onSubmit={(event) => {
                event.preventDefault();
                amortise.post(url + "/amortise", { onSuccess: () => amortise.reset("confirmed") });
              }}>
                <ErrorSummary errors={amortise.errors} />
                <label>Post amortisation through<input type="date" required min={asset.available_on.slice(0, 10)} max={today}
                  value={amortise.data.posting_on} onChange={(event) => amortise.setData("posting_on", event.target.value)} /></label>
                <label><input type="checkbox" required checked={amortise.data.confirmed}
                  onChange={(event) => amortise.setData("confirmed", event.target.checked)} />I checked the period and approve posting the amount due.</label>
                <div><button className="btn btn-primary" disabled={amortise.processing}>Post amortisation</button></div>
              </form>
            )}
            {postings.data.map((posting) => (
              <p key={posting.id}>{posting.posting_on.slice(0, 10)} · Journal #{posting.journal_entry_id} · <Money amount={posting.amount_minor} currency={currency} /></p>
            ))}
            <Pagination p={postings} />
          </Card>
        )}
        <SoftwareLifecycle {...lifecycle} url={url} carrying={carrying} />
      </div>
    </AppLayout>
  );
}
