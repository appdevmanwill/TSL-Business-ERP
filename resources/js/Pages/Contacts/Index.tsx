import React, { useState } from 'react';
import { Head, useForm, Link, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import {
  Title,
  Card,
  StatusBadge,
  Pagination,
  Modal,
  ErrorSummary,
  FieldError,
  EmptyState,
} from '@/Components/UI';
import { Contact, PageList, SharedProps, ALLOWED_CURRENCIES } from '@/types';
import { Users, Plus, Mail, Phone, MapPin, Building2 } from 'lucide-react';

interface ContactsIndexProps {
  contacts: PageList<Contact>;
}

export default function ContactsIndex({ contacts }: ContactsIndexProps) {
  const { company, auth } = usePage<SharedProps>().props;
  const canManage = auth.permissions.includes('contacts.manage');
  const baseCurrency = company?.base_currency || 'NGN';

  const [activeTab, setActiveTab] = useState<'all' | 'customer' | 'supplier'>('all');
  const [showAddModal, setShowAddModal] = useState(false);

  const form = useForm({
    type: 'customer' as 'customer' | 'supplier' | 'both',
    name: '',
    email: '',
    phone: '',
    address: '',
    currency: baseCurrency,
  });

  const handleSubmit = (e: React.FormEvent) => {
    e.preventDefault();
    if (!canManage) return;
    form.post('/contacts', {
      onSuccess: () => {
        setShowAddModal(false);
        form.reset();
      },
    });
  };

  const filteredContacts = contacts.data.filter(c => {
    if (activeTab === 'customer') return c.type === 'customer' || c.type === 'both';
    if (activeTab === 'supplier') return c.type === 'supplier' || c.type === 'both';
    return true;
  });

  return (
    <AppLayout>
      <Head title="Contacts & Directory — TSL Business" />

      <Title
        title="Contacts & Directory"
        sub="Manage customers, suppliers, and trading partners with currency preferences."
        actions={canManage &&
          <button
            type="button"
            className="btn btn-primary"
            onClick={() => setShowAddModal(true)}
          >
            <Plus size={14} /> Add Contact
          </button>
        }
      />

      {/* Tabs */}
      <div className="tabs-header">
        <button
          type="button"
          className={`tab-btn ${activeTab === 'all' ? 'active' : ''}`}
          onClick={() => setActiveTab('all')}
        >
          All Contacts ({contacts.total || 0})
        </button>
        <button
          type="button"
          className={`tab-btn ${activeTab === 'customer' ? 'active' : ''}`}
          onClick={() => setActiveTab('customer')}
        >
          Customers
        </button>
        <button
          type="button"
          className={`tab-btn ${activeTab === 'supplier' ? 'active' : ''}`}
          onClick={() => setActiveTab('supplier')}
        >
          Suppliers
        </button>
      </div>

      <Card>
        {filteredContacts.length === 0 ? (
          <EmptyState
            title="No Contacts Found"
            description="Add your first customer or supplier to link with sales invoices and purchase bills."
            action={canManage &&
              <button
                type="button"
                className="btn btn-primary btn-sm"
                onClick={() => setShowAddModal(true)}
              >
                <Plus size={14} /> Add Contact
              </button>
            }
            icon={Users}
          />
        ) : (
          <>
            <div className="table-wrapper">
              <table>
                <thead>
                  <tr>
                    <th>Name</th>
                    <th>Type</th>
                    <th>Email</th>
                    <th>Phone</th>
                    <th>Currency</th>
                    <th>Address</th>
                    <th>Actions</th>
                  </tr>
                </thead>
                <tbody>
                  {filteredContacts.map(c => (
                    <tr key={c.id}>
                      <td className="font-semibold">{c.name}</td>
                      <td>
                        <span
                          className={`badge ${
                            c.type === 'customer'
                              ? 'badge-info'
                              : c.type === 'supplier'
                              ? 'badge-warning'
                              : 'badge-purple'
                          }`}
                        >
                          <span className="capitalize">{c.type}</span>
                        </span>
                      </td>
                      <td>{c.email || '—'}</td>
                      <td>{c.phone || '—'}</td>
                      <td>
                        <span className="badge badge-neutral">{c.currency || baseCurrency}</span>
                      </td>
                      <td className="text-muted">{c.address || '—'}</td>
                      <td>
                        {c.type === 'customer' || c.type === 'both' ? (
                          <Link
                            href={`/documents/invoice/create?contact_id=${c.id}`}
                            className="btn btn-outline btn-sm"
                          >
                            New Invoice
                          </Link>
                        ) : (
                          <Link
                            href={`/documents/bill/create?contact_id=${c.id}`}
                            className="btn btn-outline btn-sm"
                          >
                            New Bill
                          </Link>
                        )}
                      </td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <Pagination p={contacts} />
          </>
        )}
      </Card>

      {/* Add Contact Modal */}
      <Modal
        isOpen={showAddModal && canManage}
        onClose={() => setShowAddModal(false)}
        title="Add New Contact"
      >
        <ErrorSummary errors={form.errors} />
        <form onSubmit={handleSubmit} style={{ display: 'flex', flexDirection: 'column', gap: 14 }}>
          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="contact_type">Contact Type</label>
              <select
                id="contact_type"
                value={form.data.type}
                onChange={e => form.setData('type', e.target.value as any)}
                required
              >
                <option value="customer">Customer (Sales)</option>
                <option value="supplier">Supplier (Purchases)</option>
                <option value="both">Both (Customer & Supplier)</option>
              </select>
              <FieldError error={form.errors.type} />
            </div>

            <div className="form-group">
              <label htmlFor="currency">Preferred Currency</label>
              <select
                id="currency"
                value={form.data.currency}
                onChange={e => form.setData('currency', e.target.value)}
              >
                {ALLOWED_CURRENCIES.map(curr => (
                  <option key={curr} value={curr}>
                    {curr}
                  </option>
                ))}
              </select>
              <FieldError error={form.errors.currency} />
            </div>
          </div>

          <div className="form-group">
            <label htmlFor="contact_name">Contact / Company Name</label>
            <input
              id="contact_name"
              type="text"
              value={form.data.name}
              onChange={e => form.setData('name', e.target.value)}
              placeholder="e.g. Dangote Cement Plc, Adebayo Supplies"
              required
            />
            <FieldError error={form.errors.name} />
          </div>

          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="email">Email Address</label>
              <input
                id="email"
                type="email"
                value={form.data.email}
                onChange={e => form.setData('email', e.target.value)}
                placeholder="accounts@partner.com"
              />
              <FieldError error={form.errors.email} />
            </div>

            <div className="form-group">
              <label htmlFor="phone">Phone Number</label>
              <input
                id="phone"
                type="text"
                value={form.data.phone}
                onChange={e => form.setData('phone', e.target.value)}
                placeholder="+234 800 123 4567"
              />
              <FieldError error={form.errors.phone} />
            </div>
          </div>

          <div className="form-group">
            <label htmlFor="address">Physical Address</label>
            <textarea
              id="address"
              rows={2}
              value={form.data.address}
              onChange={e => form.setData('address', e.target.value)}
              placeholder="12 Marina, Lagos Island, Lagos"
            />
            <FieldError error={form.errors.address} />
          </div>

          <div className="modal-footer">
            <button
              type="button"
              className="btn btn-secondary"
              onClick={() => setShowAddModal(false)}
            >
              Cancel
            </button>
            <button
              type="submit"
              className="btn btn-primary"
              disabled={form.processing}
            >
              {form.processing ? 'Saving...' : 'Add Contact'}
            </button>
          </div>
        </form>
      </Modal>
    </AppLayout>
  );
}
