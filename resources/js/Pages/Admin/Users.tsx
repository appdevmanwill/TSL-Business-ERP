import React, { useState } from "react";
import { Head, Link, useForm, router, usePage } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import {
  Title,
  Card,
  StatusBadge,
  Pagination,
  Modal,
  ConfirmDialog,
  ErrorSummary,
  FieldError,
  EmptyState,
} from "@/Components/UI";
import {
  AdminUser,
  Role,
  PermissionRecord,
  PageList,
  SharedProps,
} from "@/types";
import {
  ShieldCheck,
  UserPlus,
  Lock,
  Shield,
  AlertTriangle,
  Users,
} from "lucide-react";

interface UsersPageProps {
  users: PageList<AdminUser>;
  roles: Role[];
  permissions: PermissionRecord[];
  twoFactorPolicy?: {
    enabled: boolean;
    required_for_non_admins: boolean;
  };
}

export default function AdminUsers({
  users,
  roles = [],
  permissions = [],
  twoFactorPolicy = { enabled: false, required_for_non_admins: false },
}: UsersPageProps) {
  const { auth, company, errors } = usePage<SharedProps>().props;
  const assignableRoles = roles.filter((role) =>
    role.permissions.every((permission) =>
      auth.permissions.includes(permission.slug),
    ),
  );
  const currentUserId = auth.user?.id;

  const [showAddModal, setShowAddModal] = useState(false);
  const [activeTab, setActiveTab] = useState<"users" | "roles">("users");

  // Status change state
  const [statusUser, setStatusUser] = useState<AdminUser | null>(null);
  const [newStatus, setNewStatus] = useState<string>("active");
  const [updatingStatus, setUpdatingStatus] = useState(false);

  // Create User Form
  const form = useForm({
    name: "",
    username: "",
    email: "",
    password: "",
    role_id: "",
  });

  const handleCreateUser = (e: React.FormEvent) => {
    e.preventDefault();
    form.post("/admin/users", {
      onSuccess: () => {
        setShowAddModal(false);
        form.reset();
      },
    });
  };

  const handleStatusChange = () => {
    if (!statusUser) return;
    setUpdatingStatus(true);
    router.put(
      `/admin/users/${statusUser.id}/status`,
      { status: newStatus },
      {
        onSuccess: () => setStatusUser(null),
        onFinish: () => setUpdatingStatus(false),
      },
    );
  };

  const handleToggleUserTwoFactorRequired = (u: AdminUser) => {
    router.put(
      `/admin/users/${u.id}/two-factor-required`,
      { required: !u.two_factor_required },
      { preserveScroll: true },
    );
  };

  const handleResetUserTwoFactor = (u: AdminUser) => {
    if (!confirm(`Reset Two-Factor Authentication for ${u.name}? They will need to set it up again if required.`)) {
      return;
    }
    router.delete(`/admin/users/${u.id}/two-factor`, { preserveScroll: true });
  };

  return (
    <AppLayout>
      <Head title="Users & Permissions — TSL Business" />

      {auth.permissions.includes("roles.manage") && (
        <Link className="btn btn-secondary" href="/admin/roles">
          Manage delegated roles & member assignments
        </Link>
      )}
      <Title
        title="Users & Permissions Management"
        sub="Company user roles, permission policies, and account access controls."
        actions={
          <button
            type="button"
            className="btn btn-primary"
            onClick={() => setShowAddModal(true)}
          >
            <UserPlus size={14} /> Add Company User
          </button>
        }
      />

      <ErrorSummary errors={form.errors} />

      {/* Tabs */}
      <div className="tabs-header">
        <button
          type="button"
          className={`tab-btn ${activeTab === "users" ? "active" : ""}`}
          onClick={() => setActiveTab("users")}
        >
          Company Members ({users.total || 0})
        </button>
        <button
          type="button"
          className={`tab-btn ${activeTab === "roles" ? "active" : ""}`}
          onClick={() => setActiveTab("roles")}
        >
          Roles & Permissions Matrix ({roles.length})
        </button>
      </div>

      {/* 1. Users Tab */}
      {activeTab === "users" && (
        <Card
          title="Company Users"
          subtitle={`Active members for ${company?.name || "Company"}`}
        >
          <div className="table-wrapper">
            <table>
              <thead>
                <tr>
                  <th>User</th>
                  <th>Username</th>
                  <th>Assigned Company Role</th>
                  <th>Company Status</th>
                  <th>2FA Status</th>
                  <th>Global Status</th>
                  <th>Actions</th>
                </tr>
              </thead>
              <tbody>
                {users.data.map((u) => {
                  const isSelf = u.id === currentUserId;
                  return (
                    <tr key={u.id}>
                      <td>
                        <div className="font-semibold">{u.name}</div>
                        <div className="text-muted" style={{ fontSize: 11 }}>
                          {u.email}
                        </div>
                      </td>
                      <td>{u.username}</td>
                      <td>
                        {u.roles && u.roles.length > 0 ? (
                          u.roles.map((r) => (
                            <span
                              key={r.id}
                              className="badge badge-info"
                              style={{ marginRight: 4 }}
                            >
                              {r.name}
                            </span>
                          ))
                        ) : (
                          <span className="text-muted">Standard</span>
                        )}
                      </td>
                      <td>
                        <StatusBadge value={u.status} />
                      </td>
                      <td>
                        {u.two_factor_admin_exempt ? (
                          <span className="badge badge-neutral">
                            {u.two_factor_enabled
                              ? "Admin (Exempt · 2FA On)"
                              : "Admin (Exempt)"}
                          </span>
                        ) : !twoFactorPolicy.enabled ? (
                          <span className="badge badge-neutral">
                            {u.two_factor_required
                              ? "Marked Required (Policy Off)"
                              : "Policy Off"}
                          </span>
                        ) : u.two_factor_enabled ? (
                          <span className="badge badge-success">
                            {twoFactorPolicy.required_for_non_admins || u.two_factor_required
                              ? "Active (Required)"
                              : "Active"}
                          </span>
                        ) : twoFactorPolicy.required_for_non_admins || u.two_factor_required ? (
                          <span className="badge badge-warning">
                            Required (Pending)
                          </span>
                        ) : (
                          <span className="badge badge-neutral">Optional · Off</span>
                        )}
                      </td>
                      <td>
                        <span className="badge badge-neutral uppercase">
                          {u.account_status || "Active"}
                        </span>
                      </td>
                      <td>
                        {isSelf ? (
                          <span
                            className="text-muted"
                            style={{ fontSize: 12, fontStyle: "italic" }}
                          >
                            Current User (Protected)
                          </span>
                        ) : (
                          <div style={{ display: "flex", gap: 6, flexWrap: "wrap" }}>
                            <button
                              type="button"
                              className="btn btn-outline btn-sm"
                              onClick={() => {
                                setStatusUser(u);
                                setNewStatus(u.status || "active");
                              }}
                            >
                              Change Status
                            </button>
                            {!u.two_factor_admin_exempt && (
                              <button
                                type="button"
                                className="btn btn-outline btn-sm"
                                onClick={() => handleToggleUserTwoFactorRequired(u)}
                              >
                                {u.two_factor_required
                                  ? "Make 2FA Optional"
                                  : "Require 2FA"}
                              </button>
                            )}
                            {u.two_factor_enabled && (
                              <button
                                type="button"
                                className="btn btn-outline btn-sm"
                                onClick={() => handleResetUserTwoFactor(u)}
                              >
                                Reset 2FA
                              </button>
                            )}
                          </div>
                        )}
                      </td>
                    </tr>
                  );
                })}
              </tbody>
            </table>
          </div>
          <Pagination p={users} />
        </Card>
      )}

      {/* 2. Roles & Permissions Matrix Tab */}
      {activeTab === "roles" && (
        <Card
          title="Company Roles & Permission Matrix"
          subtitle="Read-only view of permissions granted to each company role"
        >
          <div
            style={{
              padding: 12,
              background: "var(--tsl-surface-soft)",
              borderRadius: "var(--tsl-radius-input)",
              fontSize: 12,
              color: "var(--tsl-text-muted)",
              marginBottom: 16,
            }}
          >
            Role permissions are bounded by server authorization policies.
            Delegated administrators cannot grant permissions they lack
            themselves. Super Admin roles are platform-managed.
          </div>

          <div style={{ display: "flex", flexDirection: "column", gap: 16 }}>
            {roles.map((role) => (
              <div
                key={role.id}
                style={{
                  border: "1px solid var(--tsl-border)",
                  borderRadius: "var(--tsl-radius-card)",
                  padding: 16,
                  background: "var(--tsl-surface)",
                }}
              >
                <div
                  style={{
                    display: "flex",
                    alignItems: "center",
                    justifyContent: "space-between",
                    marginBottom: 10,
                  }}
                >
                  <div
                    style={{ display: "flex", alignItems: "center", gap: 8 }}
                  >
                    <Shield size={18} className="text-primary" />
                    <span style={{ fontSize: 15, fontWeight: 700 }}>
                      {role.name}
                    </span>
                    <span
                      className="badge badge-neutral"
                      style={{ fontSize: 10 }}
                    >
                      Slug: {role.slug}
                    </span>
                  </div>
                  <span className="text-muted" style={{ fontSize: 12 }}>
                    {role.permissions?.length || 0} permissions
                  </span>
                </div>

                <div style={{ display: "flex", flexWrap: "wrap", gap: 6 }}>
                  {role.permissions && role.permissions.length > 0 ? (
                    role.permissions.map((perm) => (
                      <span
                        key={perm.id}
                        className="badge badge-neutral"
                        title={`Module: ${perm.module}`}
                      >
                        {perm.slug}
                      </span>
                    ))
                  ) : (
                    <span className="text-muted" style={{ fontSize: 12 }}>
                      No granular permissions assigned.
                    </span>
                  )}
                </div>
              </div>
            ))}
          </div>
        </Card>
      )}

      {/* Create User Modal */}
      <Modal
        isOpen={showAddModal}
        onClose={() => setShowAddModal(false)}
        title="Add Company User"
      >
        <ErrorSummary errors={form.errors} />
        <form
          onSubmit={handleCreateUser}
          style={{ display: "flex", flexDirection: "column", gap: 14 }}
        >
          <div className="form-group">
            <label htmlFor="user_name">Full Name</label>
            <input
              id="user_name"
              type="text"
              value={form.data.name}
              onChange={(e) => form.setData("name", e.target.value)}
              placeholder="e.g. Chinelo Okonkwo"
              required
            />
            <FieldError error={form.errors.name} />
          </div>

          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="user_username">
                Username (Letters & numbers)
              </label>
              <input
                id="user_username"
                type="text"
                value={form.data.username}
                onChange={(e) => form.setData("username", e.target.value)}
                placeholder="e.g. chinelo_finance"
                required
              />
              <FieldError error={form.errors.username} />
            </div>

            <div className="form-group">
              <label htmlFor="user_email">Email Address</label>
              <input
                id="user_email"
                type="email"
                value={form.data.email}
                onChange={(e) => form.setData("email", e.target.value)}
                placeholder="chinelo@company.com"
                required
              />
              <FieldError error={form.errors.email} />
            </div>
          </div>

          <div className="grid grid-cols-2">
            <div className="form-group">
              <label htmlFor="user_password">
                Initial Password (min 10 chars)
              </label>
              <input
                id="user_password"
                type="password"
                value={form.data.password}
                onChange={(e) => form.setData("password", e.target.value)}
                placeholder="••••••••••••"
                required
              />
              <FieldError error={form.errors.password} />
            </div>

            <div className="form-group">
              <label htmlFor="role_id">Company Role</label>
              <select
                id="role_id"
                value={form.data.role_id}
                onChange={(e) => form.setData("role_id", e.target.value)}
                required
              >
                <option value="">Select company role</option>
                {assignableRoles.map((r) => (
                  <option key={r.id} value={r.id}>
                    {r.name}
                  </option>
                ))}
              </select>
              <FieldError error={form.errors.role_id} />
            </div>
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
              {form.processing ? "Creating User..." : "Create User"}
            </button>
          </div>
        </form>
      </Modal>

      {/* Change Status Modal */}
      <Modal
        isOpen={statusUser !== null}
        onClose={() => setStatusUser(null)}
        title={`Change Membership Status: ${statusUser?.name || ""}`}
      >
        <ErrorSummary errors={errors} />
        {statusUser && (
          <div style={{ display: "flex", flexDirection: "column", gap: 14 }}>
            <div className="text-muted" style={{ fontSize: 13 }}>
              Update company membership access for{" "}
              <strong>{statusUser.name}</strong> ({statusUser.email}).
            </div>

            <div className="form-group">
              <label htmlFor="member_status">Membership Status</label>
              <select
                id="member_status"
                value={newStatus}
                onChange={(e) => setNewStatus(e.target.value)}
              >
                <option value="active">Active (Full permitted access)</option>
                <option value="suspended">
                  Suspended (Temporarily blocked)
                </option>
                <option value="inactive">Inactive (Dormant)</option>
                <option value="banned">Banned (Access revoked)</option>
              </select>
            </div>

            <div className="modal-footer">
              <button
                type="button"
                className="btn btn-secondary"
                onClick={() => setStatusUser(null)}
              >
                Cancel
              </button>
              <button
                type="button"
                className="btn btn-primary"
                onClick={handleStatusChange}
                disabled={updatingStatus}
              >
                {updatingStatus ? "Updating..." : "Save Status"}
              </button>
            </div>
          </div>
        )}
      </Modal>
    </AppLayout>
  );
}
