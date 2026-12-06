import ContextHelp from "@/Components/ContextHelp";
import React, { useState } from "react";
import { Head, Link, useForm, usePage, router } from "@inertiajs/react";
import AppLayout from "@/Layouts/AppLayout";
import { Card, ErrorSummary, Title } from "@/Components/UI";
import { SharedProps } from "@/types";
import "../../../css/business-workflows.css";
type Role = {
  id: number;
  name: string;
  slug: string;
  system: boolean;
  permissions: { slug: string }[];
};
type Member = { id: number; name: string; roles: Role[] };
function MemberRoles({
  member,
  roles,
  canAssignOwner,
}: {
  member: Member;
  roles: Role[];
  canAssignOwner: boolean;
}) {
  const { auth } = usePage<SharedProps>().props;
  const form = useForm<{ role_ids: number[]; confirmed: boolean }>({
    role_ids: member.roles.map((role) => role.id),
    confirmed: false,
  });
  return (
    <details className="workflow-row">
      <summary>
        {member.name} · {member.roles.map((role) => role.name).join(", ")}
      </summary>
      <form
        className="workflow-form"
        onSubmit={(e) => {
          e.preventDefault();
          form.put(`/admin/members/${member.id}/roles`);
        }}
      >
        <ErrorSummary errors={form.errors} />
        {roles.map((role) => (
          <label className="workflow-actions" key={role.id}>
            <input
              type="checkbox"
              checked={form.data.role_ids.includes(role.id)}
              disabled={
                (role.slug === "owner" && !canAssignOwner) ||
                !role.permissions.every((p) =>
                  auth.permissions.includes(p.slug),
                )
              }
              onChange={(e) =>
                form.setData(
                  "role_ids",
                  e.target.checked
                    ? [...form.data.role_ids, role.id]
                    : form.data.role_ids.filter((id) => id !== role.id),
                )
              }
            />
            {role.name}
            {role.system ? " · protected system role" : " · delegated role"}
          </label>
        ))}
        <label className="workflow-actions">
          <input
            type="checkbox"
            checked={form.data.confirmed}
            onChange={(e) => form.setData("confirmed", e.target.checked)}
          />
          I confirm this member's company-role changes.
        </label>
        <button
          className="btn btn-primary"
          disabled={form.processing || !form.data.confirmed}
        >
          Save member roles
        </button>
      </form>
    </details>
  );
}
export default function Roles({
  roles,
  members,
  permissions,
  canAssignOwner,
}: {
  roles: Role[];
  members: { data: Member[]; current_page: number; last_page: number };
  permissions: {
    slug: string;
    name: string;
    module: string;
    delegatable: boolean;
  }[];
  canAssignOwner: boolean;
}) {
  const [editing, setEditing] = useState<Role | null>(null);
  const form = useForm<{
    name: string;
    slug: string;
    permissions: string[];
    confirmed: boolean;
  }>({ name: "", slug: "", permissions: [], confirmed: false });
  const groups = permissions.reduce<Record<string, typeof permissions>>(
    (all, permission) => {
      (all[permission.module] ??= []).push(permission);
      return all;
    },
    {},
  );
  const edit = (role: Role | null) => {
    setEditing(role);
    form.setData({
      name: role?.name || "",
      slug: role?.slug || "",
      permissions: role?.permissions.map((p) => p.slug) || [],
      confirmed: false,
    });
    form.clearErrors();
  };
  return (
    <AppLayout>
      <Head title="Roles & delegated permissions" />
      <div className="workflow-section">
        <div className="workflow-actions">
          <span>
            Role Delegation <ContextHelp topic="role-delegation" />
          </span>
        </div>
        <Title
          title="Roles & delegated permissions"
          sub="Give each person only the company powers needed for their work."
          actions={
            <Link className="btn btn-secondary" href="/admin/users">
              Users & access status
            </Link>
          }
        />
        <Card title="Delegation rules">
          <p>
            Protected owner/system roles cannot be edited. You may delegate only
            permissions you currently hold. The last active owner is protected.
            Platform authority is managed separately.
          </p>
          <p>
            For individual delegation, create a role for that member and assign
            it below. Editing a role changes access for every member assigned to
            it.
          </p>
        </Card>
        <div className="workflow-grid">
          {roles.map((role) => (
            <Card key={role.id} title={role.name}>
              <p>
                {role.system
                  ? "Protected system role"
                  : "Delegated company role"}{" "}
                · {role.permissions.length} permissions
              </p>
              <button
                className="btn btn-secondary"
                disabled={role.system}
                onClick={() => edit(role)}
              >
                Edit delegated permissions
              </button>
            </Card>
          ))}
        </div>
        <Card
          title={editing ? `Edit ${editing.name}` : "Create a delegated role"}
        >
          <form
            className="workflow-form"
            onSubmit={(e) => {
              e.preventDefault();
              editing
                ? form.put(`/admin/roles/${editing.id}`)
                : form.post("/admin/roles");
            }}
          >
            <ErrorSummary errors={form.errors} />
            <div className="workflow-grid">
              <label>
                Role name
                <input
                  required
                  maxLength={100}
                  value={form.data.name}
                  onChange={(e) => form.setData("name", e.target.value)}
                />
              </label>
              <label>
                Role reference
                <input
                  required
                  pattern="[a-z][a-z0-9_-]{1,49}"
                  value={form.data.slug}
                  onChange={(e) => form.setData("slug", e.target.value)}
                />
                <small>
                  Lowercase letters, numbers, dash or underscore. Protected role
                  references are reserved.
                </small>
              </label>
            </div>
            {Object.entries(groups).map(([group, items]) => (
              <details key={group}>
                <summary>{group.replaceAll("_", " ")} permissions</summary>
                {items?.map((permission) => (
                  <label
                    className="workflow-actions workflow-row"
                    key={permission.slug}
                  >
                    <input
                      type="checkbox"
                      checked={form.data.permissions.includes(permission.slug)}
                      disabled={!permission.delegatable}
                      onChange={(e) =>
                        form.setData(
                          "permissions",
                          e.target.checked
                            ? [...form.data.permissions, permission.slug]
                            : form.data.permissions.filter(
                                (slug) => slug !== permission.slug,
                              ),
                        )
                      }
                    />
                    <span>
                      {permission.name}
                      <small style={{ display: "block" }}>
                        {permission.slug}
                        {!permission.delegatable
                          ? " · outside your delegation ceiling"
                          : ""}
                      </small>
                    </span>
                  </label>
                ))}
              </details>
            ))}
            <label className="workflow-actions">
              <input
                type="checkbox"
                checked={form.data.confirmed}
                onChange={(e) => form.setData("confirmed", e.target.checked)}
              />
              I understand permission changes apply to all members assigned this
              role.
            </label>
            <div className="workflow-actions">
              <button
                className="btn btn-primary"
                disabled={form.processing || !form.data.confirmed}
              >
                Save delegated role
              </button>
              {editing && (
                <button
                  type="button"
                  className="btn btn-secondary"
                  onClick={() => edit(null)}
                >
                  Create a different role
                </button>
              )}
            </div>
          </form>
        </Card>
        <Card title="Member role assignments">
          {members.data.map((member) => (
            <MemberRoles
              key={member.id}
              member={member}
              roles={roles}
              canAssignOwner={canAssignOwner}
            />
          ))}
          <div className="workflow-actions">
            <button
              className="btn btn-secondary"
              disabled={members.current_page <= 1}
              onClick={() =>
                router.get("/admin/roles", { page: members.current_page - 1 })
              }
            >
              Previous members
            </button>
            <span>
              Page {members.current_page} of {members.last_page}
            </span>
            <button
              className="btn btn-secondary"
              disabled={members.current_page >= members.last_page}
              onClick={() =>
                router.get("/admin/roles", { page: members.current_page + 1 })
              }
            >
              Next members
            </button>
          </div>
        </Card>
      </div>
    </AppLayout>
  );
}
