# Changelog

## 0.1.0 – 2026-12-09

First release.

- Per-user Microsoft 365 connection: authorization code flow with PKCE and single-use state; tokens kept in
  EspoCRM's built-in, encrypted OAuth Account records.
- Mail: import of Inbox and Sent Items through Graph delta queries and EspoCRM's importer; sending through Graph,
  with Bcc support.
- Calendar: two-way Meeting/Call sync with the default Outlook calendar, de-duplicated across users by iCalUId.
- Contacts: two-way sync with a dedicated Outlook contact folder.
- Microsoft sign-in: one-click OIDC configuration for Entra ID, plus a tenant check on every sign-in.
- Administration page with status, redirect URIs and permissions; read-only list of connected accounts.
- Scheduled job "Microsoft 365 Sync" (every 5 minutes) and per-user "Sync now".
