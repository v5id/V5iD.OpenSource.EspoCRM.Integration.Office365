# Testing

## Unit tests

```bash
composer install && vendor/bin/phpunit
# or, without Composer, using an EspoCRM installation's vendor directory:
ESPOCRM_DIR=/var/www/espocrm phpunit
```

55 tests cover: event mapping (UTC, Windows time zones, all-day inclusive/exclusive, round trips, recurring occurrences completed from their series master, partial events), contact mapping and
additive merges, the tenant check, PKCE (RFC 7636 test vector), HTML-to-text, the Graph client (throttling retries,
error parsing, refusal of foreign, look-alike or other-port URLs, no repeat of non-idempotent requests after ambiguous failures), the Message-ID match rule, classification of token-refresh failures and the Graph mail transport (one-call send, Bcc via
draft, draft clean-up, size guard).

## What was verified for 0.1.0

Run on **EspoCRM 9.3.11** (official release build, PHP 8.3, MariaDB 10.11):

- Install, reinstall (upgrade path) and uninstall through `bin/command extension`. Uninstalling removes all files,
  switches off the managed email accounts and the scheduled job, and restores EspoCRM's stock OIDC user provider.
- API: admin-only setup endpoints, the user's own connection, a read-only admin record API, no API access to
  mappings, input validation.
- Connect flow up to the token request: authorization URL (state, S256 challenge, scopes, redirect URI), state
  mismatch rejected, state single-use.
- Hooks: queueing on create/update, ignoring unrelated field changes, reassignment, deletion, the past-window
  filter, backfill when a feature is switched on.
- Scheduled job → preparator → per-account job through `cron.php`; locking; per-feature error isolation.
- Sending: EspoCRM's send pipeline → managed account → SMTP handler → Graph transport.
- **Full sync against a mock Graph server** (two delta rounds, pagination): meetings (timed, all-day from a Pacific
  time-zone event, cancelled and series master skipped, Teams URL, participants linked by email, attendee response),
  remote update and deletion, echo suppression, push with `transactionId` and the body omitted when unchanged, contact
  folder creation, contact push and pull (account match, title, typed phones), remote contact deletion keeping the CRM
  record, and mail import through EspoCRM's importer with automatic parent linking.
- UI in headless Chrome: admin panel entry, setup page, configuration dialog, connected-accounts list, the user page
  and the menu entry, with no console errors.

**0.1.3 (recurring meetings):** the old 0.1.2 was installed and fed a recurring series exactly as a real tenant sends
it (occurrences with 7 fields, some before their master), reproducing the "(no subject)" Meetings; upgrading to 0.1.3
renamed them in place on the next run with no duplicates; renaming the series then updated every occurrence; switching
Calendar off and on kept the mappings.

**0.1.4 (code review fixes):** 29 integration scenarios on the EspoCRM instance (lease ownership and takeover,
revisions with edits during an in-flight push, paused and reconnect-needed saves, A → B → A reassignment, retry
budget, Mail policy for sending, forged vs genuine Message-ID, provisioning validation) and 11 mail scenarios against
the mock Graph (page size bounded by the budget, watermark persisted and used after a 410 cursor reset without
duplicates, token failure during a download not skipping messages). A full sync run confirmed the lease and that a
network failure during token refresh no longer forces a reconnect.

**EspoCRM 10.1.5:** PHP 8.4 was not available in the test environment, so 10.x was verified statically: every EspoCRM
class the module uses exists in 10.1.5, and every interface it implements has an identical signature.

**Not verified here:** calls to a real Microsoft 365 tenant (the test environment had no access to Microsoft's
endpoints). Before production, run through: connect, receive and send mail, create and move events on both sides,
add and edit contacts in the `EspoCRM` folder, and Microsoft sign-in with a non-admin user, on a staging instance
of the EspoCRM version you run.
