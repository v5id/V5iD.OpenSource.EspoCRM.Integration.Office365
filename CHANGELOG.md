# Changelog

## 0.1.3 – 2026-12-09

- Fix: occurrences of recurring meetings were created as "(no subject)" Meetings. Graph's calendarView delta sends
  occurrences with only their ID, series ID and times; they are now completed from their series master (subject,
  body, Teams link, organizer, attendees, response), fetched by ID when it is not on the same page.
- Fix: an event that arrives without some properties no longer blanks or renames the EspoCRM record; only properties
  Graph sent are written.
- Renaming or editing a recurring series in Outlook now updates all of its occurrences in EspoCRM.
- Occurrences get a stable ID shared by every attendee, so a series that several connected users attend still
  becomes one Meeting per occurrence.
- Switching Calendar or Contacts sync off now pauses it instead of discarding the mappings, so switching it back on
  no longer duplicates items in Outlook.
- Upgrade: the calendar runs one full re-sync, which repairs the "(no subject)" Meetings in place (no duplicates).

## 0.1.2 – 2026-12-09

- Fix: the email composer showed no **From** address for users whose address has capital letters (typical for users
  created by Microsoft sign-in), so saving an email failed with "Field: from, Validation: required". The managed
  sending account now uses the user's own spelling of the address; EspoCRM matches these case-sensitively. Existing
  connections are repaired on the next sync run.

## 0.1.1 – 2026-12-09

- Fix: re-running **Configure Microsoft 365** with Microsoft sign-in ticked no longer resets sign-in policy settings
  the administrator changed afterwards (**Allow OIDC login for admin users**, fallback login, user sync, username
  claim, scopes, prompt, and the tenant restriction). The defaults are now written only when sign-in is first set up
  for an app registration.
- Fix: the **Create EspoCRM users on first sign-in** checkbox now shows the current setting, so re-running the setup
  no longer switches automatic user creation off.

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
