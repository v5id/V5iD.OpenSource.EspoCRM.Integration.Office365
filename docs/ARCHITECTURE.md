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

- Delta queries per folder (`inbox`, `sentitems`), with the first round filtered by `receivedDateTime ge <since>`.
- Each new message is checked against EspoCRM by `internetMessageId` first: mail sent from EspoCRM, or already imported
  by a colleague, is only shared with the user, without downloading it.
- New messages are fetched as MIME (`/messages/{id}/$value`) and imported through `Espo\Core\Mail\Importer`.
- Work per run is capped by **Max Messages per Run**; the next run continues from the saved `nextLink`.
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
