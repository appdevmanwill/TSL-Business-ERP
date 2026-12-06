import React, { useState } from "react";
import { Head, useForm, Link, usePage, router } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import {
  Title,
  Card,
  Pagination,
  Modal,
  ErrorSummary,
  FieldError,
  EmptyState,
} from "@/Components/UI";
import ContextHelp from "@/Components/ContextHelp";
import { Contact, PageList, SharedProps, ALLOWED_CURRENCIES } from "@/types";
import { Users, Plus, Pencil, Search, Mail, Phone } from "lucide-react";

type DirectoryContact = Contact & {
  tax_id?: string | null;
  registration_number?: string | null;
  entity_type?: string | null;
  payment_terms_days?: number;
  metadata?: { contact_person?: string | null };
};
type ContactForm = {
  type: "customer" | "supplier" | "both";
  name: string;
  contact_person: string;
  email: string;
  phone: string;
  address: string;
  tax_id: string;
  registration_number: string;
  entity_type: string;
  currency: string;
  payment_terms_days: number;
};
interface Props {
  contacts: PageList<DirectoryContact>;
  entityTypes: Record<string, string>;
  filters?: { type?: "customer" | "supplier"; q?: string };
}

export default function ContactsIndex({ contacts, entityTypes, filters = {} }: Props) {
  const { company, auth } = usePage<SharedProps>().props;
  const canManage = auth.permissions.includes("contacts.manage");
  const canCreateDocuments = auth.permissions.includes("documents.create");
  const baseCurrency = company?.base_currency || "NGN";
  const [editing, setEditing] = useState<DirectoryContact | null>(null);
  const [showEditor, setShowEditor] = useState(false);
  const [search, setSearch] = useState(filters.q || "");
  const form = useForm<ContactForm>({
    type: "customer",
    name: "",
    contact_person: "",
    email: "",
    phone: "",
    address: "",
    tax_id: "",
    registration_number: "",
    entity_type: "",
    currency: baseCurrency,
    payment_terms_days: 30,
  });
  const openEditor = (contact?: DirectoryContact) => {
    form.clearErrors();
    setEditing(contact || null);
    form.setData({
      type: contact?.type || "customer",
      name: contact?.name || "",
      contact_person: contact?.metadata?.contact_person || "",
      email: contact?.email || "",
      phone: contact?.phone || "",
      address: contact?.address || "",
      tax_id: contact?.tax_id || "",
      registration_number: contact?.registration_number || "",
      entity_type: contact?.entity_type || "",
      currency: contact ? contact.currency || "" : baseCurrency,
      payment_terms_days: contact?.payment_terms_days ?? 30,
    });
    setShowEditor(true);
  };
  const closeEditor = () => {
    if (!form.processing) setShowEditor(false);
  };
  const submit = (event: React.FormEvent) => {
    event.preventDefault();
    if (!canManage) return;
    const options = {
      preserveScroll: true,
      onSuccess: () => {
        setShowEditor(false);
        setEditing(null);
        form.reset();
      },
    };
    if (editing) form.put(`/contacts/${editing.id}`, options);
    else form.post("/contacts", options);
  };
  const actionLinks = (contact: DirectoryContact) => (
    <div
      className="buttons"
      style={{ display: "flex", flexWrap: "wrap", gap: 8 }}
    >
      {canManage && (
        <button
          type="button"
          className="btn btn-secondary btn-sm"
          style={{ minHeight: 44 }}
          aria-label={`Edit ${contact.name}`}
          onClick={() => openEditor(contact)}
        >
          <Pencil size={14} />
          Edit
        </button>
      )}
      {canCreateDocuments &&
        (contact.type === "customer" || contact.type === "both") && (
          <>
            <Link
              href={`/documents/quote/create?contact_id=${contact.id}`}
              className="btn btn-secondary btn-sm"
              style={{ minHeight: 44 }}
            >
              Create quote
            </Link>
            <Link
              href={`/documents/proforma/create?contact_id=${contact.id}`}
              className="btn btn-secondary btn-sm"
              style={{ minHeight: 44 }}
            >
              Create proforma
            </Link>
            <Link
              href={`/documents/invoice/create?contact_id=${contact.id}`}
              className="btn btn-primary btn-sm"
              style={{ minHeight: 44 }}
            >
              Create invoice
            </Link>
          </>
        )}
      {canCreateDocuments &&
        (contact.type === "supplier" || contact.type === "both") && (
          <Link
            href={`/documents/bill/create?contact_id=${contact.id}`}
            className="btn btn-secondary btn-sm"
            style={{ minHeight: 44 }}
          >
            Create bill
          </Link>
        )}
    </div>
  );

  return (
    <AppLayout>
      <Head title="Contacts & Directory — TSL Business" />
      <Title
        title="Contacts & Directory"
        sub="Keep reusable customer and supplier details, then start a document with the right recipient already selected."
        actions={
          <div className="buttons">
            <ContextHelp topic="contact-management" />
            {canManage && (
              <button
                type="button"
                className="btn btn-primary"
                onClick={() => openEditor()}
              >
                <Plus size={16} />
                Add Contact
              </button>
            )}
          </div>
        }
      />
      <nav
        className="tabs-header"
        style={{ flexWrap: "wrap" }}
        aria-label="Contact type"
      >
        {(
          [
            { value: "", label: "All contacts" },
            { value: "customer", label: "Customers" },
            { value: "supplier", label: "Suppliers" },
          ] as const
        ).map((tab) => (
          <Link
            key={tab.value}
            href={`/contacts${tab.value ? `?type=${tab.value}` : ""}${filters.q ? `${tab.value ? "&" : "?"}q=${encodeURIComponent(filters.q)}` : ""}`}
            className={`tab-btn ${(filters.type || "") === tab.value ? "active" : ""}`}
            aria-current={
              (filters.type || "") === tab.value ? "page" : undefined
            }
          >
            {tab.label}
          </Link>
        ))}
      </nav>
      <Card>
        <form
          onSubmit={(event) => {
            event.preventDefault();
            router.get(
              "/contacts",
              {
                ...(filters.type ? { type: filters.type } : {}),
                ...(search.trim() ? { q: search.trim() } : {}),
              },
              { preserveState: true },
            );
          }}
          style={{
            display: "flex",
            gap: 12,
            flexWrap: "wrap",
            marginBottom: 20,
            alignItems: "end",
          }}
        >
          <div className="form-group" style={{ flex: "1 1 200px", margin: 0 }}>
            <label htmlFor="contact-search">Search name, email or phone</label>
            <input
              id="contact-search"
              type="search"
              maxLength={100}
              value={search}
              aria-describedby="contact-search-identifiers"
              onChange={(event) => setSearch(event.target.value)}
              style={{ width: "100%" }}
            />
            <p id="contact-search-identifiers" className="field-hint">Tax ID and registration number also work.</p>
          </div>
          <button className="btn btn-secondary" style={{ minHeight: 44 }}>
            <Search size={16} />
            Search
          </button>
          {filters.q && (
            <Link
              href={`/contacts${filters.type ? `?type=${filters.type}` : ""}`}
              className="btn btn-secondary"
              onClick={() => setSearch("")}
            >
              Clear search
            </Link>
          )}
        </form>
        {contacts.data.length === 0 ? (
          <EmptyState
            title="No contacts found"
            description={
              filters.q
                ? "Check the spelling or try another contact detail."
                : "Add a customer or supplier, or enter their details while creating a document."
            }
            icon={Users}
            action={
              canManage && (
                <button
                  type="button"
                  className="btn btn-primary"
                  onClick={() => openEditor()}
                >
                  <Plus size={16} />
                  Add Contact
                </button>
              )
            }
          />
        ) : (
          <>
            <p className="field-hint" role="status">
              {contacts.total} matching{" "}
              {contacts.total === 1 ? "contact" : "contacts"}
            </p>
            <div
              style={{
                display: "grid",
                gridTemplateColumns:
                  "repeat(auto-fit, minmax(min(100%, 380px), 1fr))",
                gap: 16,
              }}
            >
              {contacts.data.map((contact) => (
                <article
                  key={contact.id}
                  aria-label={contact.name}
                  style={{
                    minWidth: 0,
                    border: "1px solid var(--tsl-border)",
                    borderRadius: "var(--tsl-radius-card)",
                    padding: 16,
                    display: "flex",
                    flexDirection: "column",
                    gap: 12,
                  }}
                >
                  <div
                    style={{
                      display: "flex",
                      alignItems: "start",
                      justifyContent: "space-between",
                      gap: 10,
                    }}
                  >
                    <h2
                      style={{
                        margin: 0,
                        fontSize: 17,
                        overflowWrap: "anywhere",
                      }}
                    >
                      {contact.name}
                    </h2>
                    <span
                      className={`badge ${contact.type === "supplier" ? "badge-warning" : "badge-info"}`}
                    >
                      {contact.type === "both"
                        ? "Customer & supplier"
                        : contact.type === "customer"
                          ? "Customer"
                          : "Supplier"}
                    </span>
                  </div>
                  {contact.metadata?.contact_person && (
                    <p style={{ margin: 0, fontSize: 13 }}>
                      Contact person: {contact.metadata.contact_person}
                    </p>
                  )}
                  <div
                    style={{
                      fontSize: 13,
                      display: "flex",
                      flexDirection: "column",
                      gap: 8,
                      overflowWrap: "anywhere",
                    }}
                  >
                    {contact.email && (
                      <span>
                        <Mail
                          size={14}
                          aria-hidden="true"
                          style={{ verticalAlign: "middle", marginRight: 6 }}
                        />
                        {contact.email}
                      </span>
                    )}
                    {contact.phone && (
                      <span>
                        <Phone
                          size={14}
                          aria-hidden="true"
                          style={{ verticalAlign: "middle", marginRight: 6 }}
                        />
                        {contact.phone}
                      </span>
                    )}
                    {contact.address && (
                      <span style={{ whiteSpace: "pre-line" }}>
                        {contact.address}
                      </span>
                    )}
                    <span>
                      {contact.currency || baseCurrency} ·{" "}
                      {contact.payment_terms_days === 0
                        ? "Due on issue"
                        : `${contact.payment_terms_days ?? 30} payment days`}
                    </span>
                    {contact.tax_id && <span>Tax ID: {contact.tax_id}</span>}
                    {contact.registration_number && <span>Registration number: {contact.registration_number}</span>}
                    {contact.entity_type && entityTypes[contact.entity_type] && <span>Entity type: {entityTypes[contact.entity_type]}</span>}
                  </div>
                  <div style={{ marginTop: "auto" }}>
                    {actionLinks(contact)}
                  </div>
                </article>
              ))}
            </div>
            <Pagination p={contacts} />
          </>
        )}
      </Card>
      <Modal
        isOpen={showEditor && canManage}
        onClose={closeEditor}
        title={editing ? "Edit contact" : "Add new contact"}
      >
        <ErrorSummary errors={form.errors} />
        <form
          onSubmit={submit}
          style={{ display: "flex", flexDirection: "column", gap: 14 }}
        >
          <p className="field-hint">
            {editing
              ? "Changes apply to the reusable contact. Saved document snapshots keep the customer details captured with them."
              : "Save reusable details here or enter one-time customer details in Document Studio."}
          </p>
          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="contact_type">Contact type</label>
              <select
                id="contact_type"
                value={form.data.type}
                onChange={(event) =>
                  form.setData(
                    "type",
                    event.target.value as ContactForm["type"],
                  )
                }
                required
              >
                <option value="customer">Customer (sales)</option>
                <option value="supplier">Supplier (purchases)</option>
                <option value="both">Customer & supplier</option>
              </select>
              <FieldError error={form.errors.type} />
            </div>
            <div className="form-group">
              <label htmlFor="contact_currency">Preferred currency</label>
              <select
                id="contact_currency"
                value={form.data.currency}
                onChange={(event) =>
                  form.setData("currency", event.target.value)
                }
              >
                <option value="">Use company default</option>
                {ALLOWED_CURRENCIES.map((currency) => (
                  <option key={currency}>{currency}</option>
                ))}
              </select>
              <FieldError error={form.errors.currency} />
            </div>
          </div>
          <div className="form-group">
            <label htmlFor="contact_name">Contact / company name</label>
            <input
              id="contact_name"
              required
              maxLength={255}
              value={form.data.name}
              onChange={(event) => form.setData("name", event.target.value)}
            />
            <FieldError error={form.errors.name} />
          </div>
          <div className="form-group">
            <label htmlFor="contact_person">Contact person</label>
            <input
              id="contact_person"
              maxLength={255}
              value={form.data.contact_person}
              onChange={(event) =>
                form.setData("contact_person", event.target.value)
              }
            />
            <FieldError error={form.errors.contact_person} />
          </div>
          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="contact_email">Email address</label>
              <input
                id="contact_email"
                type="email"
                maxLength={255}
                value={form.data.email}
                onChange={(event) => form.setData("email", event.target.value)}
              />
              <FieldError error={form.errors.email} />
            </div>
            <div className="form-group">
              <label htmlFor="contact_phone">Phone number</label>
              <input
                id="contact_phone"
                type="tel"
                maxLength={100}
                value={form.data.phone}
                onChange={(event) => form.setData("phone", event.target.value)}
              />
              <FieldError error={form.errors.phone} />
            </div>
          </div>
          <div className="form-group">
            <label htmlFor="contact_address">Business address</label>
            <textarea
              id="contact_address"
              rows={3}
              maxLength={2000}
              value={form.data.address}
              onChange={(event) => form.setData("address", event.target.value)}
            />
            <FieldError error={form.errors.address} />
          </div>
          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="contact_tax_id">Customer / supplier tax ID</label>
              <input
                id="contact_tax_id"
                maxLength={100}
                value={form.data.tax_id}
                onChange={(event) => form.setData("tax_id", event.target.value)}
              />
              <FieldError error={form.errors.tax_id} />
            </div>
            <div className="form-group">
              <label htmlFor="contact_registration_number">Registration number (CAC/RC)</label>
              <input
                id="contact_registration_number"
                maxLength={100}
                value={form.data.registration_number}
                onChange={(event) => form.setData("registration_number", event.target.value)}
              />
              <FieldError error={form.errors.registration_number} />
            </div>
            <div className="form-group">
              <label htmlFor="contact_entity_type">Entity type</label>
              <select id="contact_entity_type" value={form.data.entity_type} onChange={(event) => form.setData("entity_type", event.target.value)}>
                <option value="">Unspecified</option>
                {Object.entries(entityTypes).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
              </select>
              <FieldError error={form.errors.entity_type} />
            </div>
            <div className="form-group">
              <label htmlFor="contact_payment_days">Usual payment days</label>
              <input
                id="contact_payment_days"
                type="number"
                min={0}
                max={365}
                value={form.data.payment_terms_days}
                onChange={(event) =>
                  form.setData("payment_terms_days", Number(event.target.value))
                }
              />
              <p className="field-hint">
                0 means due on the issue date. Individual documents can use
                another due date.
              </p>
              <FieldError error={form.errors.payment_terms_days} />
            </div>
          </div>
          <div className="modal-footer">
            <button
              type="button"
              className="btn btn-secondary"
              disabled={form.processing}
              onClick={closeEditor}
            >
              Cancel
            </button>
            <button className="btn btn-primary" disabled={form.processing}>
              {form.processing
                ? "Saving…"
                : editing
                  ? "Save contact changes"
                  : "Add Contact"}
            </button>
          </div>
        </form>
      </Modal>
    </AppLayout>
  );
}
