# Changelog

## 0.1.4 – 2026-12-09

Fixes from the code review of PR #1, plus one found while testing them.

Security
- An existing EspoCRM email is no longer shared with a user just because a message in their mailbox carries the same
  Message-ID (which the sender chooses). It is reused only if the user can already see it, or if sender, subject and
  sent time match; otherwise the message is skipped and logged.

Sync correctness
- Sync runs hold an expiring lease with an ownership token, renewed while they work; a run that lost its lease stops,
  and can no longer release another run's lock.
- Each sync link has a revision. Work completed by an in-flight request no longer wipes edits or deletions queued
  meanwhile; repeated edits while a push is pending are all recorded.
- Saving a record while its owner's sync is paused (or needs reconnecting) no longer queues deletion of the Outlook
  copy. Reassigning A → B → A before the job runs no longer deletes A's copy.
- The retry budget (5 attempts) resets on success and on every new change.
- Requests that may already have been carried out (send mail, create a contact) are not repeated after a lost
  connection or a 502/504; throttling (429/503) is still retried. Event creation stays retryable (transactionId).
- Mail: Max Messages per Run now limits all work and sizes Graph pages accordingly; a per-folder watermark is kept so
  a rebuilt delta cursor does not skip mail received during a long pause; a failed token refresh during a download
  no longer skips messages.
- A network failure or Microsoft outage while refreshing the token no longer marks the account "Reconnect required";
  only a token rejected by Microsoft does.

Administration
- Sending through Microsoft 365 stops when the user switches Mail off or the administrator removes Mail from the
  allowed features.
- **Configure Microsoft 365** validates everything before saving, and requires the client secret when the client ID
  changes, so a rejected request no longer leaves a half-applied configuration.

Development
- `symfony/mailer` added as a dev dependency; the test bootstrap prefers an explicit `ESPOCRM_DIR`.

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
