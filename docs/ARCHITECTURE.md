# Architecture

## Components

```mermaid
flowchart LR
    subgraph EspoCRM
        UI[Microsoft 365 page<br/>Admin setup page]
        API[Office365/* API actions]
        Hooks[Hooks: Meeting, Call, Contact]
        Links[(Office365SyncLink)]
        Acc[(Office365Account)]
        OA[(OAuthProvider / OAuthAccount<br/>built-in, encrypted tokens)]
        Job[Scheduled job<br/>Microsoft 365 Sync]
        Sync[SyncService<br/>Mail · Calendar · Contacts]
        Send[Espo send pipeline<br/>+ SmtpHandler → GraphTransport]
        OIDC[Espo OIDC login<br/>+ TenantRestrictedUserProvider]
    end
    Graph[(Microsoft Graph)]
    Entra[(Entra ID)]

    UI --> API --> Acc
    API -- connect: code + state + PKCE --> Entra
    API --> OA
    Hooks --> Links
    Job --> Sync --> Links
    Sync --> OA
    Sync <--> Graph
    Send --> Graph
    OIDC --> Entra
```

| Piece | Class / metadata |
|---|---|
| Per-user connection | `Entities\Office365Account` (one per user, unique on `userId`): status, mailbox, feature flags, delta state, sync lock |
| Record ↔ item mapping | `Entities\Office365SyncLink`: account, resource, EspoCRM record, Graph ID and `changeKey`, origin, pending action |
| Tokens | Built-in `OAuthAccount`, refreshed by `Espo\Tools\OAuth\TokensProvider` (row lock while refreshing) |
| Connect flow | `OAuth\ConnectService`: `state` stored as a SHA-256 hash, PKCE verifier encrypted, single use, 10-minute TTL |
| Graph client | `Graph\GraphClient`: retries 429/502/503/504 honouring `Retry-After`; follows absolute links only on the Graph origin |
| Change capture | `Sync\ChangeTracker` (called by hooks) only writes links with `pendingAction`, never calls Graph |
| Sync run | `Sync\SyncService`: per-account lock, features isolated, auth failure → status **Error** |
| Jobs | `Jobs\SyncAccountsPreparator` queues one `Jobs\SyncAccount` per connected account; "Sync now" queues one directly |
| Sending | `Mail\SmtpHandler` (set as the managed EmailAccount's `smtpHandler`) → `Mail\GraphTransportPreparator` → `Mail\GraphTransport` |
| Sign-in | `Binding` binds `Sso\TenantRestrictedUserProvider` for `Espo\Core\Authentication\Oidc\Login` |

## Concurrency and retries

- **Lease:** a run takes the account's lease (expiry + random ownership token) atomically, renews it while working
  and releases it only with its own token. A run that finds its lease taken over stops without writing further.
- **Revisions:** every tracked change increments the link's `localRevision`. A push records its result, but clears
  the pending work only if the revision is still the one it read; otherwise the newer change is sent next run.
  A remote delete removes the link only under the same condition (the record may have been restored or reassigned
  back meanwhile; it is then recreated).
- **Ownership:** change tracking resolves the owner's connection whatever its state, so a paused feature or a
  needed reconnect is never mistaken for a reassignment. Edits are queued and sent when syncing resumes.
- **Retries:** 429 and 503 (not processed) are retried for any request, honouring `Retry-After`. Lost connections
  and 502/504 are retried only for idempotent requests: GET/PUT/PATCH/DELETE, and event creation (which carries a
  `transactionId`). Sending mail and creating contacts are not repeated.
- **Retry budget:** a failing change is retried up to 5 times; the count resets on success and on every new change.
- **Tokens:** a refresh rejected by Microsoft (`invalid_grant`, …) marks the account **Error – reconnect required**.
  Network errors and `server_error` / `temporarily_unavailable` are transient: the run records them and the next run
  retries.

## Loop prevention and conflicts

- Records written by the sync are saved with the option `office365Sync`; the hooks ignore those saves.
- After each push the returned `changeKey` is stored. When the same `changeKey` comes back in a delta, it is
  ignored as an echo.
- Each run pushes first, then pulls. A remote change to a record with a pending local change is skipped, so **EspoCRM
  wins**.
- Event bodies: EspoCRM stores plain text. A hash of the description at the last sync is kept, and PATCH requests
  include the body only when the description really changed, so rich Outlook bodies (for example Teams join details)
  are not overwritten by a rename.

## Calendar rules

| Situation | Result |
|---|---|
| Meeting/Call assigned to a connected user is saved (and its end is within the past-days window) | Queued and pushed to that user's default calendar **without attendees** |
| Reassigned to another user | The previous user's copy is deleted; the new user's copy is created |
| Deleted in EspoCRM | The Outlook copies EspoCRM can edit are deleted |
| New Outlook event | Becomes a Meeting assigned to the user. If a Meeting with the same `iCalUId` exists (another connected attendee), the user is added to it instead |
| Outlook event changed | The changes are applied to the record. The user's response (accepted / tentative / declined) becomes their attendee status |
| Outlook event deleted | The record is deleted if it came from Outlook and no other user syncs it. Otherwise the user is removed from the attendees. Records created in EspoCRM are never deleted from the Outlook side |
| User is an attendee, not the organizer | Their copy is never written to; EspoCRM changes go only to the organizer's copy |

Recurring meetings: the delta sends the series once as a `seriesMaster` (full properties) and each occurrence with
only `id`, `seriesMasterId`, `type`, `start` and `end`. Occurrences are completed from their master (fetched by ID
when it is not on the same page) and get the ID `<master iCalUId>_<occurrence start>`, identical for every attendee.
A changed master (series renamed in Outlook) updates all linked occurrences; the master itself is not a meeting.
Only properties that Graph actually sent are written, so a partial event never blanks a field.

Window: `calendarView/delta` from *now − past days* to *now + future days*. When half of the future window has been
used up, a new full round starts so new dates come into range. Existing links prevent duplicates.

All-day events: EspoCRM's `dateEndDate` is inclusive, Graph's `end` is exclusive, and the mapper converts between the
two. All-day events pushed to Outlook are anchored to the user's EspoCRM time zone, converted to the Windows time-zone
name that Graph documents.

## Mail rules

- Delta queries per folder (`inbox`, its subfolders, `sentitems`), with the first round filtered by `receivedDateTime ge <since>`.
- Each new message is checked against EspoCRM by `internetMessageId` first. Message-ID is chosen by the sender, so it
  is never enough to grant access: an existing email is reused only if the user can already see it, or if the mailbox
  copy matches it (sender address, subject, sent time within 10 minutes). A mismatch is skipped and logged.
- Per folder the state keeps the cursor, the initial cut-off and a watermark (newest received time of a completed
  page). If Graph invalidates the cursor, a new round starts 24 hours before the watermark, so mail received during
  a long pause is not lost; duplicates are recognized by Message-ID.
- New messages are fetched as MIME (`/messages/{id}/$value`) and imported through `Espo\Core\Mail\Importer`.
- Work per run (every message examined, not only imports) is capped by **Max Messages per Run**, and pages are
  requested no larger than the remaining budget; the next run continues from the saved `nextLink`.
- Folders and placement (`Mail\MailFolders`, `Mail\FolderMap`, `Mail\MailPlacement`; setting **Mirror Outlook
  Folders**, on by default). Every email is kept where the user has it in Outlook, in the user's own view only
  (`email_user`: `folderId`, `inArchive`, `inTrash`, the same changes as EspoCRM's Move to Folder / Archive / Trash):

  | In Outlook | In EspoCRM |
  |---|---|
  | Inbox | Inbox |
  | An Inbox subfolder (any depth) | The user's email folder of the same name ("Clients / Acme" for a nested one) |
  | Deleted Items, Junk Email, or gone from the mailbox | Trash |
  | Any other folder (Archive, folders outside the Inbox) | Archive |
  | Sent Items, Drafts, Outbox | Unchanged |

  - Each run lists the Inbox subfolders (up to 200, 5 levels, with their item counts) and creates, renames or (once
    empty) removes the matching EspoCRM folders; mapping in sync state `mail.folders`. Each subfolder has its own delta
    cursor (`mail.folder.<Graph ID>`), so mail filed there by Outlook rules is imported too. A subfolder is read only
    when its counts changed since its last complete round, or every 30 minutes. The mail part of a run stops after 30
    seconds (EspoCRM marks jobs that wait over a minute as failed); cursors are saved after every page.
  - The Email list's folder panel shows the user's folders as a collapsible tree
    (`client/.../views/email-folder/list-side.js`, via `clientDefs/Email.json` → `views/email/list.js`): "A / B" is shown
    under "A". Expanded folders are kept in the browser's localStorage. The panel is limited to the window's height and
    scrolls on its own (`initStickableFolders()` is replaced; EspoCRM's version scrolled it together with the page).
  - Each imported or recognized message gets an `Office365SyncLink` (`resource` = `mail`, target = the Email, `remoteId`
    = the Graph ID of the user's copy, `mailPlacement` = where the sync last put the email).
  - Deleted Items and Junk Email have delta cursors of their own (same cut-off). A message seen there, a linked message
    reported `@removed` from a synchronized folder, and (once per account, resumable, `mail.reconcile`) every email in
    the user's mailbox since the cut-off that has no link yet are looked up with
    `GET /me/messages?$filter=internetMessageId eq '…'`; the best copy decides (Inbox, then a subfolder, then Sent
    Items = no change, then another folder = Archive, then Deleted Items / Junk = Trash).
  - EspoCRM wins (`FolderMap::decide()`): an email is moved only from where the sync last put it. The first time it is
    seen it is moved only if it is in the EspoCRM Inbox; an email filed, archived or trashed in EspoCRM is recorded as
    `espo` and never moved. Group-folder emails are never touched and nothing is deleted.
  - A message leaving any watched or synchronized folder except Sent Items (`@removed`) is looked up, so a message
    restored from Deleted Items / Junk Email into a folder that is not synchronized (e.g. Archive) is placed too. Read
    state from Deleted Items / Junk Email is applied from the copy the link tracks.
  - The read-state push and the one-time sort stop between items at the run's deadline and renew the lease per item.
- Read / unread (`Mail\MailPlacement`, setting **Sync Read / Unread**, on by default): the mail link's `mailRead`
  ('1' / '0') is the state both sides last agreed on. A delta reports `isRead` with every message (also when only the
  read state changed); it is written to `email_user.isRead` only if it differs from `mailRead` (Outlook changed it), so a
  message re-sent unchanged never overwrites a change made in EspoCRM. Each run then finds links whose
  `email_user.isRead` differs from `mailRead` (EspoCRM changed it) and sends `PATCH /me/messages/{id}` with `isRead`,
  up to 50 per run. Cursor format 3 (`isRead` selected) rebuilt the older cursors once.
- Page refresh: a mail run that changed the user's mailbox in EspoCRM (imports, moves, read state, folders; counted by
  `MailSync`, `MailPlacement`, `MailFolders`) increases `Office365Account.mailRevision` with one `UPDATE`, also when
  the run fails part-way. `GET Office365/mailRevision` returns it with a signature of the user's email folders (never an
  error; null without a connection). The Email list (`client/.../views/email/list.js`) polls it every 20 seconds while
  the tab is visible and reloads the list, or rebuilds the folder panel, when they change; not while emails are
  selected or a dialog is open.
- Quick check (1.1.9): the page polls `GET Office365/mailRevision?check=1` every 15 seconds. The endpoint claims the
  account's check slot (`mailCheckedAt`, one conditional `UPDATE`, 15 seconds) and calls
  `SyncService::quickMailSync()`: under the account lock, `MailSync::hasChanges()` reads one item from the Inbox and
  Deleted Items delta links (reusable, so nothing is consumed); if there are changes, `MailSync::pull()` runs with a
  10-second limit. Nothing else (calendar, contacts, lastSyncAt) is touched; failures are logged and left to cron.
- The page's first request only reads the baseline (no check). The response's `changedAgo` (seconds since
  `mailChangedAt`, server clock) is compared with the page's own age (browser clock); a change that may have come after
  the page started loading causes one reload. A revision is recorded only after its reload succeeded.
- Sending: one `POST /me/sendMail` with base64 MIME. With Bcc recipients: create a draft from the MIME, `PATCH`
  `bccRecipients`, then `POST …/send` (Symfony strips the Bcc header from the MIME). If that fails, the draft is
  deleted.

## Contacts rules

- Only contacts **assigned to** the user, and only the dedicated Outlook folder (created if missing; if it is deleted
  in Outlook, it is recreated and everything is pushed again).
- A new Outlook contact is matched to an existing CRM contact by email address; otherwise a contact is created and
  assigned to the user. The company name is matched to an existing Account by exact name.
- Outlook → CRM: names, job title and address are overwritten when the Outlook value is not empty; email addresses and
  phone numbers are only added.
- CRM → Outlook: full set, within Outlook's limits (3 email addresses, 2 business and 2 home phones, 1 mobile phone).
- Outlook deletion removes only the mapping.

## Lifecycle

- **Install / upgrade** (`scripts/AfterInstall.php`): creates the scheduled job, writes default settings, and
  re-enables the managed sending accounts (an upgrade runs the previous version's uninstall script first).
- **Uninstall** (`scripts/BeforeUninstall.php`): removes the scheduled job and switches off the managed email accounts,
  whose handler class is being removed. Connections, tokens and mappings are kept, so a reinstall resumes.
- **Feature switched off** (Calendar / Contacts): sync pauses; mappings are kept, so switching back on resumes
  without duplicates.
- **Disconnect**: tokens are cleared and the managed email account is switched off. Mappings are kept; connecting a
  *different* Microsoft account clears them.

## Compatibility notes

- Uses only EspoCRM classes that exist with the same signatures in 9.3 and 10.1. All 61 imported classes and every
  implemented interface were checked against both source trees.
- Email addresses and phone numbers are read through the public value objects
  (`Person::getEmailAddressGroup()` / `getPhoneNumberGroup()`) and found with an ORM join on the `emailAddresses`
  relation, not through the repositories marked internal.
- `GenericProviderFactory` and `TokenSetter` in `Espo\Tools\OAuth` are internal, so `ConnectService` builds its own
  League OAuth provider and stores tokens in the same encrypted format.
- Client code is plain AMD (`define(...)`) with native classes, so no build step is needed.
