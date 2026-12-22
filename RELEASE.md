> v2.1.0 ~ "The API behind the window UI, system admin and carriers"

# v2.1.0 — the window UI, system admin and carriers

## New

### Window UI storage
- **Workspaces per user and organization**: tabs keep the console's own ids, the active tab, a badge and status, their split view and their window (snap zone, minimized).
- **Dock defaults per role** (`dock_role_defaults`).

### System admin (`int/v1/admin/`)
- **Foundation**: admin capabilities, an audit log (list, show, CSV export) and 2FA re-confirmation for sensitive actions (`admin.confirmed` middleware). Existing admin writes are now audited too: system settings saves (changed keys, secrets masked), platform token rotate/revoke and rate-limit changes.
- **Moderation**: organizations (suspend and unsuspend, archive and restore, cancel a scheduled deletion, edit and set limits, with an impact preview), users, and impersonation with its own record. Retention and security policies are configurable, and metrics summarize the platform.
- **Operations**: health checks (extensions may register their own), queues and failed jobs, running a scheduled task now, and database backups — download, verify and restore.
- `users/me` carries `admin_two_fa` for system admins (required, enabled, grace end, blocked). Users carry their role (admin, owner, staff, driver, customer, contact) and filter by role and 2FA.

### Carriers (`Fleetbase\Carriers`)
- **The carrier framework**: the driver contract extensions implement (`CarrierDriver` / `BaseCarrier`: rates, booking, labels, tracking, pickups, address checks), value objects (`ShipmentRequest`, `Parcel`, `Rate`, `Booking`, `Label`, `Pickup`, …), the `Carriers` registry, carrier accounts per organization (`carrier_accounts`, with shared credentials) and inbound carrier webhooks.

### Accounts and sign-up
- **Invitations waiting for a user**: list, find by code, turn down; joining uses one up; organizations carry the user's role.
- The sign-up code email is also the welcome email, and Fleetbase's own apps sign in without a consent screen.

### Developers
- **Resend a failed webhook delivery**: `POST int/v1/webhook-request-logs/{id}/resend` queues the logged payload to the endpoint's current URL.
- Developer search results for webhooks, logs and events open their sheets over the list.

---
## Faster

- The chat channel list loads messages, participants and counts together: 912 queries become 21 for the same answer.
- Model writes bump cache versions instead of flushing shared tags, and invalidate once per save.
- A request's required permissions and directives resolve once, from a worker copy of the permissions table.
- The per-request settings merge reads from a versioned cache and no longer queries `information_schema`.
- New indexes on `api_credentials(key)`, `api_credentials(secret)`, `files(type, company_uuid)` and `monitored_scheduled_tasks(name)`.
- `lookup/countries` is cached for a day on the server and in browsers.
- A personal access token's `last_used_at` is written at most every 5 minutes.

---
## Fixed

- Two-factor sign-in finishes again: the final step no longer requires a password.
- Signing out deletes the token the session was made with.
- Only a comment's author can change or delete it from the console.

---
## Security

- `giggsey/libphonenumber-for-php` stays at `^9.0.46` (every earlier version has an advisory), as in 2.0.14.

---
## Upgrade Steps

- **Run the migrations** (`php artisan migrate`): workspaces, dock role defaults, the admin audit log, database restores and backup verification, company moderation columns, admin impersonations, carrier accounts and the new lookup indexes.
- Extensions that ship a carrier implement the `Fleetbase\Carriers` driver contract and register it with the carrier registry.
- No configuration changes are required.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
---
