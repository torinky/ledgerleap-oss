# Roles, Permissions, and Folder Access

## Summary

LedgerLeap uses a two-layer access control model built on Spatie's permission framework. System permissions control what a user can do globally (create ledgers, manage users), while folder permissions control which folders a user can access and at what level (read, write, inspect, approve, admin). Roles tie these together: each role carries a set of system permissions and folder-level access grants.

This page is for administrators who configure the role–permission–folder access matrix.

## Prerequisites

- An administrator account that can open the Filament administration panel.
- The system permissions for the task, such as `create_roles`, `update_roles`, or `delete_roles`.

```
Role: Editor
System permissions: view_ledgers, create_ledgers, update_ledgers
Folder permission: write on /Sales
```

## Admin Surface

All role and permission management is performed through the Filament admin panel.

### Roles

The role resource provides a table view of all roles with:

- **Name**: Role identifier (for example `Member`, `Inspector`, `Admin`)
- **Folders**: Folders the role can access, with the permission on each
- **Organizations**: Organizations the role is scoped to
- **Permissions**: System permissions assigned to the role
- **Guard**: Authentication guard (normally `web`)
- **Description**: Free-text description

Each role edit page includes these relation managers:

| Relation Manager | Purpose |
|---|---|
| Users | Assign or remove users from the role |
| Organizations | Limit the role to specific organizations |
| Folder Permissions | Grant folder-level access |
| Notification Settings | Configure notification preferences per role |

System permissions are chosen in the role form's Permissions field, not in a relation manager.

### System Permissions

System permissions are global capabilities that apply across all tenants. They are assigned to roles via Spatie's `permissions` table. Examples include:

- `create_ledgers` — Create new ledger records
- `update_ledgers` — Edit existing ledger records
- `create_ledger_defines` — Create ledger definition templates
- `create_folders` — Create new folders
- `manage_users` — Administer user accounts
- `view_activity_logs` — View activity history

A user's effective permissions are the union of all permissions from all their assigned roles. Direct permissions can also be granted to individual users from the User edit page.

### Organizations

The Organization resource provides both a table view and a tree view (`/app/organizations/tree`) for managing the organizational hierarchy. Each organization can have parent-child relationships to model company structures.

The Organization edit page includes two relation managers:

| Relation Manager | Purpose |
|---|---|
| Children | View and manage child organizations |
| Users | Assign users to the organization |

Organizations can be linked to roles to scope the role's applicability, and to users to define their organizational affiliation.

### Folder Permissions

Folder permissions are the second access layer. They define which folders a role can access and at what level.

The relation manager lists the entries for the current role. The create action selects one or more folders in the folder tree and one or more access permissions. A role can hold several permissions on the same folder.

Permission type capabilities:

| Type | Capabilities |
|---|---|
| **Read** | View the folder and the ledgers in it |
| **Write** | Read, plus create, edit, and delete ledgers |
| **Inspect** | Write, plus act as inspector in the approval workflow |
| **Approve** | Inspect, plus approve workflow steps |
| **Admin** | Approve, plus create, edit, and delete subfolders and manage folder settings |

A higher type includes the lower types; the inclusion order is defined by `FolderPermissionType::HIERARCHY`.

Folder permissions are stored in the `role_folder_permissions` table and read through the `WritableFolderRepository`.

### Permission Inheritance

Folder permissions are **inherited**: a role granted access to a folder has the same access to all of its descendant folders. When a folder is checked, `Folder::getAllPermissionsWithInheritance()` merges the permissions set directly on the folder with the permissions set on its ancestors.

The merge is a union, so a permission set on a child folder only adds access. It cannot remove a permission inherited from an ancestor. For example, if a role has `admin` on `/Projects`, setting `read` on `/Projects/Confidential` leaves the role with `admin` there as well. To reduce access in a subtree, change or remove the permission on the ancestor, or use a different role.

## Effects

### Role changes

- **Permission grant/revoke**: `UserService::flushAllUserPermissionsCache()` clears cached system permissions, and `TenantAccessService::clearAllCache()` clears the cached tenant list. Saving or deleting a role also clears the folder caches for the role's users.
- **User assignment**: When a user is added to a role, they inherit all of that role's system permissions and folder access immediately.
- **Folder permission changes**: After changing the folder permission matrix, the `WritableFolderRepository` cache must be cleared for affected users.

### User Tokens

The User edit page includes a relation manager for API tokens.
Each user can have multiple tokens for programmatic access (MCP, REST API).

The issue action asks for a name, an ability (`read:*`, `mcp:*`, or `*`), and an expiry of 30, 90, or 365 days. The plain-text value is shown once; only its hash is stored. The ability narrows what the key can do and never widens folder access.

### Cache management

Four caches are involved in the access control system:

| Cache | Scope | Clear Method |
|---|---|---|
| User permissions | Per-user system permissions | `UserService::flushAllUserPermissionsCache()` |
| Tenant access | Tenants the user can enter | `TenantAccessService::clearAllCache()` |
| Folder access | Per-user readable, writable, inspect, and approve folder IDs | `WritableFolderRepository::clearAllCache($user)` |
| Manageable folders | Per-user admin folder IDs | `WritableFolderRepository::clearAllCache($user)` |

## Constraints

- Roles and system permissions are **system-level** (central tables), while folder permissions reference **tenant-level** folders. A role can grant folder access across multiple tenants.
- Deleting a role removes all associated folder permissions. Users who relied solely on that role will lose access.
- The `admin` folder permission is the highest tier and allows the holder to manage the folder and its subfolders.
- Direct user permissions (granted on the User edit page) apply in addition to role-based permissions but do not affect folder access.
- For MCP access, the key must carry the `mcp:*` or `*` ability (`read:*` is enough for read tools); additionally, the user must have current-tenant access enforced by middleware.

## Related Resources

- [Users and Organizations](users-and-organizations.md) — User account and organization management
- [Folders and Access](../features/folders-and-access.md) — End-user view of folder permissions
- [Permission and Folder Access Model](../architecture/permission-and-folder-access-model.md) — Technical architecture details
- [Getting Started Overview](../getting-started/overview.md) — End-user concepts
