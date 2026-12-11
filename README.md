# Microsoft 365 Integration for EspoCRM

Open-source (AGPL-3.0) EspoCRM extension by V5iD, Inc. that connects EspoCRM to Microsoft 365. Each user signs in with
their own Microsoft account (delegated OAuth); nothing reads mailboxes tenant-wide.

| Feature | What it does |
|---|---|
| **Mail** | Imports the user's Inbox and Sent Items into EspoCRM through EspoCRM's own importer, so threading, parent linking and duplicate detection work as usual. Email sent from EspoCRM goes out **through Microsoft Graph**, so no SMTP AUTH is needed (many tenants disable it). |
| **Calendar** | Two-way sync between EspoCRM Meetings/Calls and the user's Outlook calendar. A meeting several connected users attend becomes one EspoCRM record. |
| **Contacts** | Two-way sync between the contacts assigned to the user and a dedicated Outlook contact folder (`EspoCRM` by default). |
| **Microsoft sign-in** | Fills EspoCRM's built-in OIDC settings for Entra ID, and adds a tenant check that EspoCRM's OIDC login does not do by itself (see [Security](#security)). |

**Requirements:** EspoCRM 9.3 or later (10.x included), PHP 8.3+ with the `intl` and `mbstring` extensions, a
configured cron, a Microsoft 365 tenant where you can create an app registration and grant admin consent.
EspoCRM itself requires `mbstring` but not `intl`; the integration uses `intl` to convert between Windows and IANA
time zone names (install `php-intl`). Without it, calendar sync falls back to IANA names, and the setup page shows
a warning.

## Install

1. Download `office365-integration-<version>.zip` from the
   [latest release](https://github.com/v5id/V5iD.OpenSource.EspoCRM.Integration.Office365/releases/latest)
   (under **Assets**; do not use GitHub's "Source code" archives, they are not installable). To build it yourself,
   run `php build.php`, which creates `build/office365-integration-<version>.zip`.
2. In EspoCRM go to **Administration > Extensions**, upload the zip and click **Install**.
3. Create the Entra ID app registration: see [docs/ENTRA_SETUP.md](docs/ENTRA_SETUP.md). The redirect URIs to register
   are shown on the setup page.
4. In **Administration > Microsoft 365 Setup**, click **Configure Microsoft 365** and enter the tenant (GUID or domain),
   the application (client) ID and the client secret. To also set up Microsoft sign-in, tick
   **Also configure Microsoft sign-in (OIDC)**.
5. Users open **Microsoft 365** from the user menu (top-right), click **Connect Microsoft 365**, then choose what to sync.

Installing creates a scheduled job, **Microsoft 365 Sync**, that runs every 5 minutes. You can change the interval
under **Administration > Scheduled Jobs**.

## How it works

The extension builds on EspoCRM's own building blocks wherever it can:

- **Tokens.** The client ID and secret live in a built-in **OAuth Provider** record. Each user's tokens live in a
  built-in **OAuth Account** record, encrypted at rest and refreshed by EspoCRM's `TokensProvider`. The extension adds
  its own connect flow because the built-in one is admin-only and sends neither `state` nor PKCE.
- **Sending mail.** The extension maintains one personal **Email Account** per connected user, with IMAP off and an
  SMTP handler. EspoCRM's normal send pipeline picks that account for the user's Microsoft 365 address, and the handler
  swaps the SMTP transport for one that posts the MIME message to Graph.
- **Calendar and contacts.** Saving a record in EspoCRM only queues the change (through a hook). The scheduled job
  makes the Graph calls, so EspoCRM never waits on Microsoft 365, and an outage there never blocks saving a record.
  Changes from Microsoft 365 arrive through Graph delta queries.

Details, sync rules and conflict handling: [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md).

## Sync rules at a glance

- **Mail:** imports from Inbox, its subfolders and Sent Items, and keeps each email where the user has it in Outlook:
  Inbox subfolders become EspoCRM folders of the same name (shown as a collapsible tree, like Outlook's), mail deleted or marked as junk goes to the user's Trash,
  and mail moved to any other folder goes to their Archive. Only the user's own view changes (the email record is kept
  for other users and linked records), and an email the user moves in EspoCRM stays where they put it. Administrators
  can switch this off (**Mirror Outlook Folders**). An open Email page follows Outlook within seconds: it checks the mailbox every 15 seconds and syncs when Outlook changed. Read / unread is kept the same both ways (**Sync Read / Unread**). The first run imports the last 7 days, or
  mail since the date the user picks.
- **Calendar:** records assigned to the user go to Outlook **without attendees**, so Exchange sends no duplicate
  invitations (EspoCRM handles invitations). Outlook events arrive as Meetings, linked to the Contacts, Leads and Users
  found by attendee email address. Recurring series arrive as individual occurrences. An Outlook deletion removes the
  EspoCRM record only if the record came from Outlook and no other user syncs it.
- **Contacts:** only the dedicated folder syncs. To add an Outlook contact to EspoCRM, move it into that folder.
  Deleting a contact in Outlook never deletes the CRM contact. Email addresses and phone numbers coming from Outlook are
  added to the CRM contact and never removed.
- **Conflicts:** if a record changed on both sides between two runs, the EspoCRM version wins.

## Security

- **Per-user delegated access** with the least set of Graph permissions that covers the features: `User.Read`,
  `Mail.ReadWrite`, `Mail.Send`, `Calendars.ReadWrite`, `Contacts.ReadWrite`, `offline_access`, plus the OpenID scopes.
- **Connect flow:** authorization code with PKCE (S256) and a single-use `state`, valid for 10 minutes and bound to the
  user. Only a hash of the state is stored, and the verifier is stored encrypted.
- **Tokens:** stored encrypted in EspoCRM's OAuth Account records and never sent to the browser.
- **Tenant restriction for sign-in.** EspoCRM's OIDC login checks the token signature and audience, but only checks
  that an issuer is *present*. Entra ID signs tokens for every tenant with the same keys, so with a multi-tenant app
  registration a user from any tenant could sign in. This extension refuses `common`, `organizations` and `consumers`
  as the tenant, and rejects any sign-in whose `tid` or `iss` claim is not your tenant. You can switch the check off
  under **Restrict Microsoft Sign-in to the Tenant**, but keep it on.
- **Mail import:** a Message-ID (chosen by the sender) never grants access to an existing EspoCRM email; it is reused
  only if the user can already see it or the mailbox copy matches it (sender, subject, sent time).
- **Graph client:** the client follows `nextLink` and `deltaLink` URLs only when they are on the Graph host, so a
  tampered value cannot send a token elsewhere.
- **Access control:** regular users only reach their own connection, through the extension's API. The **Connected
  Accounts** list is read-only and for administrators only. Sync mappings are not exposed through the API at all.

## Known limitations

- **Message size:** sending goes through Graph's MIME endpoint, and Graph limits request size to about 4 MB, so
  messages larger than about 3 MB (attachments included) are refused with a clear error. Large-attachment upload
  sessions are planned.
- **Location:** event location is not synced, because EspoCRM Meetings have no location field.
- **Global cloud only:** Graph calls go to `graph.microsoft.com`. National clouds are not supported yet.
- **Tested versions:** see [docs/TESTING.md](docs/TESTING.md) for what was verified and how. Test against your own
  tenant in a staging instance before rolling out.

## Development

```bash
composer install && vendor/bin/phpunit              # unit tests
ESPOCRM_DIR=/path/to/espocrm phpunit                # or run with an EspoCRM install's vendor (Guzzle, Symfony Mime)
php build.php                                       # build the extension package
```

### Releasing

Push a version tag; the [Release workflow](.github/workflows/release.yml) does the rest:

```bash
git tag v1.0.0 && git push origin v1.0.0
```

It runs the unit tests on PHP 8.3 and 8.4 against the tagged commit, builds the package with the tag's version, and
creates the GitHub release `v1.0.0` with `office365-integration-1.0.0.zip` and its `.sha256` checksum attached. The
release notes are the `## 1.0.0` section of `CHANGELOG.md` (GitHub's generated notes if there is none). Tags with a
suffix, such as `v1.0.0-beta.1`, become pre-releases. If the tests fail, no release is created; to retry, run the
workflow from the Actions tab and enter the tag.

Before tagging, bump `version` in `src/manifest.json` and add the `CHANGELOG.md` entry, so local builds match. The
workflow warns, but does not fail, if the manifest version differs from the tag.

Every push to `main` and every pull request runs the same tests and builds a test package, downloadable from the
workflow run's **Artifacts** for 14 days.

Source layout: `src/manifest.json`, `src/files/` (copied over the EspoCRM root on install) and `src/scripts/` (install
hooks). The PHP module is in `src/files/custom/Espo/Modules/Office365Integration`, the client code in
`src/files/client/custom/modules/office365-integration`.

## License

Copyright (C) 2026 V5iD, Inc.

GNU Affero General Public License v3.0 or later. See [LICENSE](LICENSE). EspoCRM is a trademark of EspoCRM, Inc.;
Microsoft 365, Outlook and Entra ID are trademarks of Microsoft Corporation. This project is not affiliated with
either.
