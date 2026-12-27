# Admin Announcement Banner

## Summary

The admin announcement banner system lets administrators publish site-wide notifications that appear at the top of every page in the LedgerLeap application. Banners support three urgency levels, scheduled visibility windows, per-tenant or cross-tenant scope, sticky positioning, and optional call-to-action links. Users can dismiss non-critical banners, and critical banners remain visible until archived by an administrator.

This page is for administrators who manage the announcement banner lifecycle.

## Prerequisites

- An administrator account that can open the Filament administration panel.
- One of `create_admin_announcements`, `update_admin_announcements`, or `delete_admin_announcements`.
- A tenant context when the banner scope includes the current tenant.

```
https://{domain}/app/admin-announcements
```

## Admin Surface

Banner management is performed through the Filament admin panel. The main resource and both legacy pages set `shouldRegisterNavigation = false`, so they do not appear in the Filament sidebar. The application sidebar and the dashboard links widget link to the resource, and it can also be opened by direct URL.

### Admin Announcement Resource (Primary)

The `AdminAnnouncementResource` provides full CRUD management of announcements with a table index, create form, and edit form. The resource requires one of three permissions: `create_admin_announcements`, `update_admin_announcements`, or `delete_admin_announcements`.

**Table columns:**

| Column | Description |
|---|---|
| **Status** | Display status badge with color and icon: `published` (green), `scheduled` (blue), `draft` (gray), `ended` (secondary), `archived` (warning) |
| **Title** | Searchable and sortable banner title |
| **Level** | Badge: `info`, `warning`, or `critical` |
| **Scope** | Badge: labels for the selected scopes joined by ` / `, or `None` when empty |
| **Starts At** | Scheduled visibility start (sortable datetime) |
| **Ends At** | Scheduled visibility end (sortable datetime) |
| **Updated At** | Last modification (sortable datetime) |
| **Creator** | User who created the banner |
| **Modifier** | User who last modified the banner |

**Record actions:**
- **Edit** — Available for users with `update_admin_announcements` permission
- **Duplicate (Replicate)** — Creates a copy with status reset to `draft` and clears `published_at`
- **Delete** — Available for users with `delete_admin_announcements` permission

**Bulk actions:** Delete bulk action for users with `delete_admin_announcements`.

The create and edit form also has a **Priority** field (numeric, default 0) and a **Scope** checkbox list. The scope list can select the current tenant, all tenants, or both.

### Legacy Pages

Two standalone Filament pages remain at fixed slugs. The index page lists announcements. The settings page provides a two-column form with a live preview. The settings page's actions update the form state and the preview only; it has no model binding and does not write to the database. Create and edit announcements through the resource.

**Banner Index** (`AdminAnnouncementBannerIndex`, slug `admin-announcement-banners`): Lists all announcements and provides a **Create** action linking to the settings form.

**Banner Settings** (`AdminAnnouncementBannerSettings`, slug `admin-announcement-banner-settings`): Two-column form with live preview. The left column contains all editable fields; the right column renders the banner as it would appear to end users.

#### Fields

| Field | Type | Required | Description |
|---|---|---|---|
| **Status** | Select (disabled) | Read-only | Current lifecycle status: `draft`, `published`, or `archived` |
| **Title** | TextInput | Yes | Banner heading text. Maximum 120 characters. |
| **Body** | Textarea | Yes | Banner message body. Supports concise text. |
| **Level** | Select | Yes | Urgency level: `info` (blue), `warning` (amber), `critical` (red). Critical banners force sticky and non-dismissible behavior. |
| **Scope** | Select | On publish | Visibility scope: `current_tenant` (visible only in the tenant where the banner was created) or `all_tenants` (visible across all tenants). |
| **Sticky** | Toggle | No | When enabled, the banner uses `sticky top-0` positioning and remains visible during scroll. Disabled and forced on when level is `critical`. |
| **Starts At** | DateTimePicker | On publish | Visibility window start. The banner will not appear before this time. |
| **Ends At** | DateTimePicker | On publish | Visibility window end. The banner will not appear after this time. Must be after or equal to `starts_at`. |
| **CTA Label** | TextInput | No | Call-to-action button label. Maximum 80 characters. |
| **CTA URL** | TextInput | No | Call-to-action destination URL. Must be a valid URL. CTA only renders when both label and URL are filled. |

#### Header Actions

| Action | Icon | Description |
|---|---|---|
| **Back to List** | Arrow-uturn-left | Return to the banner index page |
| **Save Draft** | Pencil-square | Set the form status to `draft` |
| **Publish** | Megaphone | Validate the form and set its status to `published` |
| **Archive** | Archive-box | Set the form status to `archived`. Requires confirmation. |

These three actions change the on-page form state and the preview. Saving to the database is done from the resource's create and edit pages.

## Effects

### Lifecycle

Banners progress through three stored statuses: draft, published, and archived. A draft can move to published or archived; a published banner can move to archived. The table also shows `scheduled` and `ended` as display-only states, derived from a published banner's `starts_at` and `ends_at` values.

- **Draft**: The banner is saved but not yet visible to end users. Can be edited and previewed freely.
- **Published**: The banner is live and appears to end users within the configured scope and time window. The `published_at` timestamp is automatically set on the first publish. The `revision` hash is recalculated on every save to track content changes, ensuring users see updated banners even after dismissal.
- **Archived**: The banner is hidden from end users. Cannot be re-published (must create a new banner).

### Banner Rendering

Published banners render via the `components.admin.announcement-banner` Blade component. The `components.admin.announcement-stack` wrapper renders them in both `layouts.app` and `layouts.appWithDrawer`; the stack is skipped on the notifications index and on several ledger listing routes. The component supports:

- **Level-based styling**: `info` uses the info/blue palette, `warning` uses the warning/amber palette, `critical` uses the error/red palette (`bg-error/20`).
- **Dismissal**: Non-critical banners show a close button. Dismissal is persisted to the user's browser via a `dismiss_storage_key` derived from the banner content revision. When the banner content changes, the key changes and previously dismissed users see the updated banner again.
- **Sticky positioning**: When `sticky` is enabled (always true for critical), the banner uses `sticky top-0 z-50` positioning and publishes its height in the `--admin-announcement-banner-offset` CSS variable.
- **Multiple banners**: When multiple published announcements exist, they stack vertically, ordered by priority (descending), then start date (ascending), then update time (descending).

### Dismissal Behavior

| Level | Sticky | Dismissible | Notes |
|---|---|---|---|
| `info` | Optional | Yes | Standard informational banner |
| `warning` | Optional | Yes | Caution-level banner |
| `critical` | Always forced | No | Dismiss button hidden; must be archived to remove |

The banner component uses Alpine.js with `x-cloak` for progressive rendering and `localStorage` for dismiss persistence.

## Constraints

- **`shouldRegisterNavigation = false`**: The resource and both legacy pages are not in the Filament sidebar. Open the resource from the application sidebar, the dashboard links widget, or a direct URL.
- **Critical banners cannot be dismissed**: Users cannot close critical-level banners; only an administrator can archive them.
- **Time window enforcement**: `AdminAnnouncementService` filters out banners whose current time is outside the `starts_at` and `ends_at` window. Banners outside their window are not rendered regardless of status.
- **Config fallback**: When no database-published announcements exist, the system falls back to `ledgerleap.announcement_banner.current` (single banner) or `ledgerleap.announcement_banner.feed` (array of banners) from the application configuration. This is useful for environment-level overrides or testing.
- **Preview reset**: The preview panel uses a `previewResetNonce` counter to force re-rendering and reset dismissal state during editing.
- **Validation on publish**: The publish action validates all required fields (title, body, level, scope, starts_at, ends_at) and enforces that `ends_at` is after or equal to `starts_at`. CTA requires both label and URL to be present together.
- **Revision hash**: Content changes automatically regenerate the `revision` hash, which changes the `dismiss_storage_key`. Users who dismissed a previous version of the same banner will see it again after an update.

## Related Resources

- [Notifications, History, and Announcements](../features/notifications-history-and-announcements.md) — End-user notification and activity features
- [Users and Organizations](users-and-organizations.md) — User management
- [Getting Started Overview](../getting-started/overview.md) — End-user concept overview
