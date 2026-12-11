# Changelog

## 1.1.14 – 2026-12-11

- The installable package includes LICENSE (the GNU AGPL v3) and NOTICE (copyright V5iD, Inc. and the licence
  grant) at its root, so the licence travels with every copy. EspoCRM's installer copies only files/ into
  EspoCRM, so the two files change nothing in an installation. The package check accepts them at the root, requires
  them, and checks that LICENSE is the AGPL and NOTICE has a copyright line, so no release can be published without
  them.

## 1.1.13 – 2026-12-11

Fix from the review of PR #4.

- The catch-up refresh after the page's first answer (1.1.10) did not wait while emails were selected or a dialog was
  open, unlike every other refresh, so the list could reload under the user. It now waits too: the baseline stays
  unrecorded, the next poll asks again, and the list reloads once the user is done. (While it waits, polls only read
  the revision; checks of the mailbox resume after the refresh.)

## 1.1.12 – 2026-12-11

- The copyright holder is named in full, "V5iD, Inc.", in every file's notice, in NOTICE and in the README, and as
  the author in the extension manifest (shown in EspoCRM's list of extensions). No change to how the extension works.

## 1.1.11 – 2026-12-11

Copyright and licence notices; no change to how the extension works.

- Every source file carries the same notice: "Copyright (C) 2026 V5iD" and the AGPL v3-or-later grant, pointing to
  LICENSE. Added to the build script, the package check, the test bootstrap, the unit tests and both GitHub workflows,
  which had none; the JavaScript files' short form was replaced by the full notice the PHP files use.
- New NOTICE file with the copyright, the licence grant, the warranty disclaimer and the trademark note; the README's
  License section names the copyright holder.
- LICENSE stays the unmodified GNU AGPL v3 text, as the licence requires.
- New .gitattributes keeps text files with LF line endings on every platform, so an editor on Windows cannot turn a
  file into an all-lines-changed diff.

## 1.1.10 – 2026-12-11

Fixes from the review of PR #4.

- An Email page could stay stale after it opened. Its first poll ran a check, which could sync, and the page took the
  answer as its baseline without reloading, although its list may have been read before that sync (or before a
  scheduled run that finished while it loaded). The first request now only reads the baseline (no check), and the
  server also says how long ago the mail last changed (`changedAgo`; new column `mailChangedAt`, set with the
  revision). If that change may have come after the page started loading, the list and folders are reloaded once.
  Each side measures its own duration (the server the change's age, the browser the page's age), so differences
  between the two clocks do not matter.
- A reload that failed (e.g. a network error) consumed the change: the new revision was recorded before the list was
  fetched and the failure was swallowed, so later polls saw nothing to do. The revision is now recorded only after the
  list reloaded; a failed reload is retried quietly at the next poll.

## 1.1.9 – 2026-12-11

- An open Email page follows Outlook within about 15–30 seconds instead of waiting for the 5-minute sync. Every 15
  seconds, while the tab is visible, the page asks the server to check the mailbox: two small Graph requests read one
  item from the saved Inbox and Deleted Items delta links (which are not used up). If Outlook has changes, the mail
  sync runs right away for that user, for at most 10 seconds, under the same lock as the scheduled run; the page then
  reloads. Calendar and contacts stay on the scheduled run. At most one check per user runs every 15 seconds,
  however many pages are open (new column `mailCheckedAt`, claimed with one statement). A failed check is left to the
  scheduled run and never shown as an error.
- In 1.1.8 the page reloaded only after a scheduled run (every 5 minutes) had changed something, so watching the page
  for a few minutes often showed nothing. Each check is now logged in the browser console (verbose level) as
  `[Microsoft 365] mail check: …`, and the response says what the check did (`unchanged`, `synced`, `locked`,
  `throttled`, `off`, `error`).

## 1.1.8 – 2026-12-11

- The Email page refreshes itself when the Microsoft 365 sync changes the user's mail: mail imported, moved, deleted,
  junked, archived, or read / unread in Outlook shows up without reloading the page, usually within 20 seconds of the
  sync run. EspoCRM's list only reloaded when the user navigated. The page asks the new `GET Office365/mailRevision`
  every 20 seconds while the tab is visible (two small queries) and reloads the list in place (same folder, filter,
  and as many emails as were shown) and the unread counts when a sync run changed something; the folder panel is
  rebuilt when folders were created, renamed or removed. A refresh waits while emails are selected or a dialog is open.
- Each sync run that changes a user's mail in EspoCRM increases a counter on their connection (new column
  `mailRevision`, written on its own like `backfillState`).

## 1.1.7 – 2026-12-10

Fix from the review of 1.1.6 (PR #3).

- An email already filed in EspoCRM (by the user or an EspoCRM email filter), archived or in Trash when the sync first
  saw it was left in place that time, but its folder was recorded as the sync's own placement, so the next report from
  Outlook (e.g. a read-state change) moved it. Such an email is now recorded as EspoCRM's (`mailPlacement` = `espo`)
  and is never moved by the sync. Mail imported into the Inbox still follows Outlook on every report.
- Mail links written by 1.1.2–1.1.6 for emails filed in EspoCRM before their first sync cannot be told apart from the
  sync's own placements and are not changed.

## 1.1.6 – 2026-12-10

Fixes from the review of PR #3.

- Mail moved out of Deleted Items or Junk Email into a folder that is not synchronized (e.g. Archive) left its email in
  EspoCRM Trash. A message leaving Deleted Items or Junk Email is now looked up in the whole mailbox like one leaving
  any synchronized folder (Graph reports a move as a removal from the source folder), so it goes to Archive, its
  folder or the Inbox.
- Read / unread changed in Outlook on a message in Deleted Items or Junk Email now reaches EspoCRM too.
- The first time the sync sees an email (e.g. right after upgrading), it moves it only if it is in the EspoCRM Inbox.
  An email already filed in EspoCRM, by the user or by an EspoCRM email filter, archived or in Trash, stays where it
  is. Before, it could be moved to the matching Outlook folder or to Trash.
- Sending read / unread changes to Outlook and the one-time sort of older mail stop between messages when the run's
  30 seconds are up, and renew the run's lock before each request. Before, a batch of up to 50 or 100 Graph requests
  could run past the limit. The sort's position is saved after every email.

## 1.1.5 – 2026-12-10

- Email folder panel: the panel scrolls on its own, with its own scroll bar, when the folders do not fit in the window
  (e.g. with every folder expanded). EspoCRM moved the panel together with the page, so a folder list longer than the
  email list could not be scrolled to the end. The panel is still pinned while the email list scrolls; on phones it
  stays above the list as before.

## 1.1.4 – 2026-12-10

- Mail: read / unread is kept the same in EspoCRM and Outlook, both ways. Reading (or marking unread) an email in
  Outlook does the same in EspoCRM, where unread emails are shown in bold and counted on their folder; reading one in
  EspoCRM marks it read in Outlook. Only the side that changed since the last sync is copied, so a change is never
  overwritten by the other side's old value. Marking an email read also marks its "email received" notification read,
  as EspoCRM's own Mark as Read does.
- After upgrading, every synchronized folder is read once more from the import cut-off to pick up the read state of
  mail already imported (message metadata only; nothing is downloaded again). This runs over the next few sync runs.
- New setting **Mail: Sync Read / Unread** (Administration > Microsoft 365), on by default. New link column `mailRead`.

## 1.1.3 – 2026-12-10

- Email folder panel: the user's folders are shown as a tree that collapses and expands like Outlook's. A folder named
  "Parent / Child" (how mirrored Outlook subfolders are named) is shown under "Parent" with the label "Child". Folders
  are collapsed by default, the folder being viewed is always visible, what a user expands is remembered in their
  browser, and a collapsed folder shows the unread count of everything inside it. A long folder list no longer runs
  past the bottom of the page. EspoCRM's Email list view is extended for this (`clientDefs/Email.json`); selecting
  folders, unread counts and dragging emails onto folders are EspoCRM's own.
- Mail runs are shorter. With many Inbox subfolders a run took over a minute; EspoCRM runs jobs one after another and
  marks a job that waits more than a minute as failed, so other jobs (also EspoCRM's own) failed. Now a subfolder is
  read only when its item counts changed (they come with the folder list) or every 30 minutes, and the mail part of a
  run stops after 30 seconds; the next run continues.
- Up to 200 Inbox subfolders are mirrored (was 90). On install, EspoCRM's `emailFolderMaxCount` (how many folders the
  panel lists, default 100) is set to 250 unless the administrator has set it.

## 1.1.2 – 2026-12-10

Mail now follows Outlook: emails deleted, junked, moved or filed in Outlook stayed in the EspoCRM Inbox.

- Inbox subfolders are synchronized: each becomes an EspoCRM email folder of the same name (a nested folder is named by
  its path, e.g. "Clients / Acme"), and mail in it, including mail filed there by Outlook rules, is imported into it.
  Folders renamed in Outlook are renamed; folders removed in Outlook are removed once empty.
- Every email is kept where the user has it in Outlook: Inbox → Inbox, an Inbox subfolder → its folder, Deleted Items
  or Junk Email → Trash, any other folder (e.g. Archive) → Archive. A message moved back in Outlook moves back.
- Only the user's own view changes, exactly as EspoCRM's Move to Folder / Archive / Trash: the email record stays for
  other users and for the accounts, contacts and cases it is linked to, and nothing is deleted. An email the user moves
  in EspoCRM stays where they put it, and the sync never takes an email out of the user's Trash unless it put it there.
- Mail imported by earlier versions is sorted once after upgrading (up to 100 emails per run), and Deleted Items and
  Junk Email are walked from the import cut-off, so mail already deleted or junked is handled too. Mail permanently
  deleted before the upgrade cannot be traced and stays.
- New setting **Mail: Mirror Outlook Folders** (Administration > Microsoft 365), on by default. It replaces 1.1.0's
  **Move Deleted Emails to Trash** (its value is kept). Off: Inbox and Sent Items are imported as before and nothing
  is moved.
- Mail links record where the sync put the email (new column `mailPlacement`, replacing 1.1.0's `mailTrashed`; emails
  1.1.0 trashed are carried over on upgrade).

## 1.1.0 – 2026-12-10

Mail: emails deleted in Outlook stayed in EspoCRM.

- An email deleted in Outlook is now moved to the user's Trash in EspoCRM, like the user's own Move to Trash: the
  record stays for other users and for the accounts, contacts and cases it is linked to, and it can be retrieved from
  Trash. Moving the message back out of Deleted Items in Outlook takes it out of Trash again (only if the sync put it
  there). Before, deletions were ignored, and refreshing or re-running the sync did not help.
- Covered: deleting to Deleted Items (watched with a delta of its own; this also catches mail deleted before upgrading,
  while it is still in Deleted Items) and permanent deletion (Shift+Delete) of mail imported from this version on.
  Moving a message to another folder, e.g. Archive, is recognized and leaves the email alone. Group-folder emails are
  never touched.
- New setting **Mail: Move Deleted Emails to Trash** (Administration > Microsoft 365), on by default.
- Each imported message is now tracked with a sync link (`resource` = `mail`); new columns are added on upgrade. No new
  Microsoft Graph permission is needed (`Mail.ReadWrite`).

## 0.1.20 – 2026-12-10

Fix from the post-0.1.19 review of PR #1.

- Calendar and Contacts: switching the feature on (or connecting) now queues all of the user's existing records.
  Before, only the first 5,000 contacts and the first 2,000 calls and 2,000 meetings were queued, and the rest were
  never synced unless edited. The pass is resumable: up to 500 records are queued at once, then each sync run
  queues the next 500, in ID order, until every record has been seen. Records already linked are skipped. A link
  removed on purpose after the pass (e.g. the contact was deleted in Outlook) is not brought back.
- The pass's cursor is stored in a new column, `backfillState`, written on its own. That way a sync run that saves its
  copy of the account at the same time cannot erase it. The column is added when the extension is upgraded.

## 0.1.19 – 2026-12-10

Fixes from the post-0.1.18 review of PR #1.

Security
- Mail: a user's own copy is linked to a stored email only if it already shows every Bcc recipient the stored email
  holds. A delivered copy does not list the sender's Bcc recipients, so linking a To/Cc recipient to the sender's
  record (e.g. an email sent from EspoCRM) would have shown them through EspoCRM's Bcc field. A sender's copy may
  still be linked to a recipient-side record.
- Mail: the content check compares the stored plain-text body as stored. EspoCRM derives plain text from the HTML
  when none was stored, so a genuine copy of an HTML-only email never matched (this failed safe, but stopped
  legitimate sharing).

User page
- Disconnect is offered for every stored connection, including one in Error after Microsoft rejected its token, and
  also while the integration is not configured. Previously it was shown only for Connected.

Contacts
- When the administrator changes the contact folder name, each user's managed Outlook folder is renamed on the next
  sync, once. If Outlook refuses the rename (e.g. a folder with that name exists), the folder keeps its name and keeps
  being synced. The user's page now shows the name of the folder that is actually synced, including after a user
  renames it in Outlook.

## 0.1.18 – 2026-12-10

Fix from the post-0.1.17 review of PR #1.

- A CRM edit can no longer be lost to a push that runs between queueing and the record write. Since 0.1.17 a save of
  an existing record queues its push before the record is written, and EspoCRM does not wrap a save in a transaction,
  so a push in that gap sent the old values and cleared the queue; the new values were then never sent. The save now
  queues again after the write: the push either completes before that, and the edit is queued again, or finds a
  newer revision and leaves the work queued. The early queueing stays, because it serializes local saves with
  incoming writes. This applies to meetings, calls and contacts, including the new owner's copy on reassignment.

## 0.1.17 – 2026-12-10

Fixes from the post-0.1.16 review of PR #1.

- Incoming writes from Outlook are serialized with local saves, so a CRM edit always wins. The write runs in a
  transaction that locks the record's sync links. It is skipped if any of them has work queued, or if this link's
  revision changed, and it re-reads the record under the lock. Local saves of existing records now queue their push
  in `beforeSave`, before the record is written, so a save made during an incoming write waits for it and writes its
  own changes on top. This covers calendar updates, recurring-series updates, contact updates, and the writes into
  existing records matched by iCalUId or email address. Previously a CRM edit saved after the sync's check was
  overwritten by the older Outlook data, and then pushed with it.
- Mail: the delta is no longer filtered by date. A filtered messages delta returns at most 5,000 messages, so a large
  history import could stop short and still store a complete cursor. The import cut-off is now applied locally. Older
  messages cost only their metadata and are capped at 2,000 per run, separately from the import budget. Cursors from
  earlier versions are rebuilt once from the original cut-off; already imported messages are recognized by
  Message-ID. After a cursor reset, the restart point advances only from a completed round, because pages arrive in
  no particular order.

## 0.1.16 – 2026-12-10

Fixes from the post-0.1.15 review of PR #1.

- Import: a new Outlook event or contact is imported only if the user may create meetings or contacts in EspoCRM
  (scope-level create permission). Otherwise it is skipped, including when an existing match was rejected.
- Calendar: when an all-day Outlook event updates a Call (Calls have no all-day mode), the start and end are written
  only if the user may edit them, the same as every other field.
- Connecting: storing a new sign-in state with its generation bump, and consuming the state with capture of the
  resulting generation, each happen in one transaction under the account row lock. A disconnect or newer sign-in
  between those steps could otherwise give a cancelled callback a current generation. The state's expiry and verifier
  are read under the same lock.
- Development: `composer.json` requires `zbateson/mail-mime-parser` (^3.0, the parser EspoCRM bundles) for the
  standalone test setup.

## 0.1.15 – 2026-12-10

Fixes from the post-0.1.14 review of PR #1.

Security
- Mail: the content check before sharing an existing email now compares the full HTML with all markup and attributes
  (link targets, image sources), the plain-text part, the To and Cc recipients and every attachment. Only inline-image
  `cid:` references, which EspoCRM rewrites, are compared by the referenced image's SHA-256. Comparing visible text
  alone let a forged copy with a predictable link label match an email whose link held a secret.
- Export: before sending a contact or meeting to a user's mailbox, their current read permission is checked. If they
  may no longer read it, nothing is sent and the mapping is retired. Fields they may not read (field-level
  permissions) are left out of what is sent. Fields they may not edit are not written from their mailbox. A new
  contact's company is matched only to an account the user may read.
- Calendar: changes to a recurring series check read and edit permission for each occurrence, as single events do.
- Calendar: an Outlook deletion deletes the CRM meeting only if the user may delete it; otherwise only the mapping
  and their attendance are removed.
- Connecting: a sign-in that is still in flight can no longer undo a disconnect or override a newer sign-in. The
  sign-in state is consumed atomically, each attempt runs under an authorization generation (new `authGeneration`
  field), and the final transaction locks the account row and stores nothing if the generation changed. Disconnect
  takes the same lock and clears the tokens of the account as it is at that moment.

## 0.1.14 – 2026-12-10

Fixes from the eleventh code review of PR #1.

Security
- Mail: an existing CRM email with the same Message-ID is shared with a user only if they may already read it
  (EspoCRM permissions), or if the message in their mailbox has the same content: body text and every attachment
  (SHA-256) identical to what EspoCRM stores. Matching headers (sender, subject, date) are only a pre-check; they
  are sender-controlled and no longer enough on their own.
- Contacts: an Outlook contact is matched by email address only to a CRM contact the user may edit; otherwise it
  becomes a new contact of their own. Outlook changes are written only into contacts the user may edit; a linked
  contact they may no longer edit is unlinked and left unchanged.
- Calendar: an Outlook event is matched by iCalUId only to a meeting the user may read (an iCalUId can be chosen,
  e.g. by importing an .ics file); otherwise it becomes a new meeting of their own. Outlook data is written into a
  meeting only if the user may edit it. Previously such an event could overwrite another user's private meeting and
  add the user as an attendee.
- Permission checks load the link-multiple IDs EspoCRM's access checkers use (attendees, teams).

Calendar
- A "deleted" entry in the calendar delta is confirmed with an event lookup. An event that only left the synced
  date range (e.g. moved beyond it) is applied as an update; only a missing event deletes its CRM meeting.

## 0.1.13 – 2026-12-10

Fix from the tenth code review of PR #1.

- PHP extensions declared: `composer.json` requires `ext-intl` and `ext-mbstring`, and the README lists them.
  EspoCRM itself requires `mbstring` but not `intl`. The integration uses `intl` to convert between Windows and
  IANA time zone names.
- Without `intl`, events created or updated in EspoCRM are now sent to Outlook with the user's IANA time zone name
  (Graph's calendar API also accepts these) instead of UTC, which put all-day events on the wrong day for users far
  from UTC. The setup page warns when `intl` is missing. Incoming events are requested in UTC, so they do not depend
  on it.

## 0.1.12 – 2026-12-10

Fix from the ninth code review of PR #1.

- A failed push is counted only if no newer EspoCRM change was queued while it ran. A failure of an older push no
  longer shows as the newer change's error or uses up its 5 attempts.

## 0.1.11 – 2026-12-10

Fixes from the eighth code review of PR #1.

- One Microsoft 365 mailbox can be connected to only one EspoCRM user, now enforced by the database: a new
  `activeMsUserId` column (unique index) holds the Microsoft user ID while the connection is not Disconnected. Two
  users finishing the connection at the same moment no longer both succeed; the second gets the "already connected"
  conflict and nothing of its attempt is kept. On upgrade, if an earlier version let two users connect the same
  mailbox, the later connection is disconnected with a message to connect their own mailbox (logged).
- Disconnecting cancels a sign-in still in progress, so its callback can no longer reconnect the account.
- Calendar: when a recurring series changes in Outlook, the lease is renewed for every occurrence updated, not only
  once for the series.

## 0.1.10 – 2026-12-10

Fixes from the seventh code review of PR #1.

- An Outlook item matched to an existing link from the Outlook side (an event recreated with the same iCalUId, or a
  contact matched by email address) no longer clears an EspoCRM edit or delete queued on that link. The new remote ID
  is attached and the queued work is applied to that item by the next push. This happened, for example, when an item
  was deleted in Outlook while a CRM edit was queued and then came back. The same applies when a link created during
  a pull turns out to have been created first by another request.

## 0.1.9 – 2026-12-10

Fix from the sixth code review of PR #1.

- Contacts are read, updated and deleted through the integration's own folder
  (`/me/contactFolders/{folderId}/contacts/{id}`), the path Microsoft documents for contacts outside the default
  folder, instead of `/me/contacts/{id}`. If that shorter path did not find a contact in the folder, a delete would
  have dropped the CRM link and left the Outlook contact behind.

## 0.1.8 – 2026-12-10

Fixes from the fifth code review of PR #1.

Security
- Portal users could use the Microsoft 365 API actions through a portal's API (`api/v1/portal-access/{portalId}/…`):
  read the connection settings and start a connection. The page was hidden only in the client. All user actions
  (account, settings, authorize, connect, disconnect, sync) now allow internal users only (regular users and
  administrators) on the server; portal, API and system users get 403. The connect service checks the same, and the
  scheduled sync skips connections of users who are not internal (e.g. made by a portal user on an earlier version,
  or a user later changed to a portal user).

Not changed
- `openid` is not added to the default OIDC scopes: EspoCRM always adds it itself when it builds the authorization
  request (`Espo\Tools\Oidc\Service::getAuthorizationData`), and its own defaults also leave it out.

## 0.1.7 – 2026-12-10

Fixes from the fourth code review of PR #1.

- Sync runs renew their lease for every item while processing a page (calendar events, contacts, mail messages),
  not only before each page request. A run that loses its lease stops before writing that item or advancing the
  cursor. (Renewals are still throttled to one database update per minute.)
- Connecting: storing the tokens, resetting mappings for a different mailbox and switching the account now happen in
  one database transaction. If any step fails, nothing of the attempt is kept and the previous connection is
  unchanged. A failure to set up the managed sending account no longer fails a completed connection; it is logged
  and retried by the next sync run.
- Mail import: a database error while importing a message (lost connection, deadlock) now stops the run before the
  page is marked done, so the message is retried; only a message that cannot be imported is skipped.

## 0.1.6 – 2026-12-10

Fixes from the third code review of PR #1.

- Reconnecting no longer risks the current connection: the new access token is checked (profile readable, mailbox
  not connected to another user) before anything is stored. A failed reconnect leaves the existing tokens untouched.
- Sync links are unique per account and record (unique index). A link created at the same moment by another request
  (two saves at once, or a backfill racing a save) is reused with the work queued on it, so no duplicate Outlook item
  is created. The upgrade removes duplicates left by earlier versions before adding the index.
- SSO issuer check compares the raw issuer exactly: a trailing or doubled slash, a missing v1 trailing slash, an
  empty query or fragment, and different letter case are rejected.

## 0.1.5 – 2026-12-10

Fixes from the second code review of PR #1.

Security
- Matching a mailbox message to an existing EspoCRM email (when the Message-ID is the same) now compares the sender
  address exactly, not as a substring (`ann@` no longer matches `joann@`), and compares the subject as EspoCRM stores
  it (up to 255 characters, not the first 250).
- SSO tenant check: the token issuer must be exactly `https://login.microsoftonline.com/{tenant}/v2.0` or
  `https://sts.windows.net/{tenant}/`; any other host or shape is rejected.
- Connecting a Microsoft account that is already connected to another EspoCRM user no longer leaves its tokens stored
  in a newly created token record. Any failure after the tokens are received now discards exactly the tokens it
  stored, and no longer clears the user's previous connection.
- The Microsoft 365 Connections list (`Office365Account`) is explicitly administrator-only (`checkAccess`, as EspoCRM's
  own AuthToken controller does, and `acl: false`). Regular users were already denied by EspoCRM's ACL defaults.

Sync correctness
- An Outlook deletion that arrives while an EspoCRM edit is queued no longer drops the mapping or deletes the CRM
  record: the EspoCRM change wins and the item is recreated (calendar and contacts).
- Creates are safe to retry. Each create carries a key, saved before the request, in an extended property (and as the
  event transactionId). After a lost response the retry finds and updates the item instead of creating a duplicate;
  if the item shows up in a delta first, it is linked instead of being imported as a new Outlook item; and if the
  CRM record is deleted meanwhile, the orphan is removed.
- Sending with Bcc: the draft is deleted after any failure, including an empty or malformed Graph response and a lost
  response to the draft request (found by its Message-ID).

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
