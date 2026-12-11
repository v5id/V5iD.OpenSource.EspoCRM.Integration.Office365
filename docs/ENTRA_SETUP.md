# Microsoft Entra ID app registration

One app registration serves both the per-user connection (mail, calendar, contacts) and, optionally, Microsoft
sign-in. You need a role that can register apps and grant admin consent, such as Application Administrator or
Global Administrator.

## 1. Register the application

1. In the Microsoft Entra admin center, open **App registrations** and choose **New registration**.
2. **Name:** for example `EspoCRM`.
3. **Supported account types:** **Accounts in this organizational directory only (single tenant)**.
   The extension refuses multi-tenant aliases (`common`, `organizations`, `consumers`), and Microsoft sign-in is only
   safe with a single-tenant registration. See [Security](../README.md#security).
4. **Redirect URI:** choose the **Web** platform and enter the first URI shown under **Administration > Microsoft 365
   Setup** in EspoCRM:
   - `https://<your EspoCRM>/oauth/callback`: used when users connect their mailbox.
5. Click **Register**. Copy the **Application (client) ID** and the **Directory (tenant) ID** from the overview page.

If you also want Microsoft sign-in, open **Authentication**, and under **Web > Redirect URIs** add the second URI from
the setup page:

- `https://<your EspoCRM>/oauth-callback.php`: used by EspoCRM's OIDC login.

Both URIs are built from EspoCRM's **Site URL** (Administration > Settings), so check that it matches the address
users actually use, including `https`.

## 2. Create a client secret

**Certificates & secrets > Client secrets > New client secret.** Copy the secret **value** (not the ID). Choose an
expiry and put a reminder in your calendar: when the secret expires, connections stop until you enter a new one under
**Configure Microsoft 365**. Leaving the secret field empty there keeps the current one.

## 3. Add API permissions

**API permissions > Add a permission > Microsoft Graph > Delegated permissions.** Add:

| Permission | Used for |
|---|---|
| `openid`, `profile`, `email` | Sign-in and identifying the user |
| `offline_access` | Refresh tokens, so sync runs without the user present |
| `User.Read` | Reading the connected user's profile (ID and mailbox address) |
| `Mail.ReadWrite` | Importing mail; sending with Bcc (the message is created as a draft first) |
| `Mail.Send` | Sending email from EspoCRM |
| `Calendars.ReadWrite` | Calendar sync |
| `Contacts.ReadWrite` | Contact sync |

Then click **Grant admin consent for \<your tenant\>**, so users are not asked to consent one by one.

All permissions are **delegated**: the app can only reach the mailbox of a user who signed in and connected. If you
switch a feature off for everyone under **Features Users May Enable**, you can remove the matching permission. Users
then need to reconnect.

## 4. Configure EspoCRM

In **Administration > Microsoft 365 Setup**, click **Configure Microsoft 365** and enter:

- **Directory (tenant) ID or domain:** the GUID, or a verified domain such as `contoso.onmicrosoft.com`. A domain is
  resolved and stored as the tenant GUID.
- **Application (client) ID** and **Client secret.**
- Optionally, tick **Also configure Microsoft sign-in (OIDC)**, and **Create EspoCRM users on first sign-in** if new
  users should be created automatically.

Saving creates (or updates) a built-in OAuth provider record named **Microsoft 365**. If sign-in was ticked, it also
fills EspoCRM's OIDC settings with your tenant's endpoints.

## 5. Turn on Microsoft sign-in (optional)

The extension **does not** switch the authentication method for you, so you cannot lock yourself out by accident:

1. Open **Administration > Authentication**, set **Method** to **OIDC** and check the pre-filled values.
2. Keep **Fallback login** enabled. **Allow OIDC login for admin users** is off by default, so administrators keep
   their EspoCRM password.
3. Sign in as a test (non-admin) user in a private window before telling everyone.

Users are matched by the `preferred_username` claim (usually the UPN, for example `jane@contoso.com`) against
EspoCRM usernames. To map Entra groups to EspoCRM teams, add a **groups** claim under **Token configuration** in the
app registration and fill in EspoCRM's OIDC team mapping.

## Troubleshooting

| Symptom | Check |
|---|---|
| `AADSTS50011` (redirect URI mismatch) | The URI in Entra must match the one on the setup page exactly, including `https` and any path. Fix the Site URL if it is wrong. |
| `AADSTS65001` (consent required) | Grant admin consent (step 3). |
| `AADSTS7000215` (invalid client secret) | The secret value was mistyped, or the secret expired. Enter a new one. |
| User shows **Error – reconnect required** | The refresh token was revoked or expired (password reset, the user's sessions were revoked, or 90 days without use). The user clicks **Reconnect**. |
| Sending fails with "too large" | Graph limits a request to about 4 MB, so messages over about 3 MB including attachments cannot be sent this way. |
| Nothing syncs | Check that cron runs (Administration > Scheduled Jobs > **Microsoft 365 Sync** > Log) and look in `data/logs`. |
