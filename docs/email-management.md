# Email Management

Email Management adds a Mailcow-backed mailbox directory, search and status filters, mailbox creation, profile and storage editing, status changes, and optional password resets to College 360. It does not read email contents or create a second mailbox database.

## Enable an institutional client

The module is disabled by default. Each institution has its own deployment and database, so enabling one client does not enable another.

1. Deploy the code and run `php artisan migrate --force` through the normal release process. The additive migration creates the mailbox-action audit table and registers the delegatable `email.manage mailboxes` permission. Existing students, accounts, and mailboxes are unchanged.
2. In Mailcow, create a dedicated read-write API key and restrict its IP allowlist to the College 360 server's outbound address. Keep TLS verification enabled and use the HTTPS mail-server hostname. Mailcow API keys have broad powers; the application separately restricts all mailbox operations to the domains assigned below.
3. As a platform **System** user, open **Email Management > Client Setup**. Enter the Mailcow server URL, API key, and explicitly allowed existing domains. Set default and maximum per-mailbox storage, then enable this client.
4. Save and use **Test Connection**. This only reads domains and mailbox metadata; it does not create a mailbox or prove write-key privileges.
5. Client **Administrator** and **Super Admin** users can now manage the allowed mailboxes. Other roles can be granted `email.manage mailboxes` through existing permission management. Only System users can change the client entitlement, server address, API key, or allowed domains.

For deployments managed entirely through environment configuration, the fallback settings are `EMAIL_MANAGEMENT_ENABLED`, `MAILCOW_URL`, `MAILCOW_API_KEY`, and comma-separated `MAILCOW_MANAGED_DOMAINS`. Saved client settings override these values and are encrypted in `system_settings`. The API key is never rendered back into the setup form; leaving that field blank preserves it. An unreadable saved connection disables the module until repaired.

## Mailbox behavior

- Only configured domains are selectable. Domain restrictions are enforced server-side before provider requests and again when filtering provider responses. This matters because Mailcow's domain-filtered listing can return all accessible mailboxes for an unknown domain.
- New addresses use a local username plus one managed domain. Existing addresses cannot be renamed through this module.
- Display names, mailbox storage allowance, and account status can be edited. Login-disabled accounts continue to receive mail. Inactive accounts are unavailable.
- Quotas are sent to Mailcow in MiB; response storage values are converted from bytes. New or increased allocations must fit the configured client maximum and Mailcow capacity. Existing unlimited or larger allocations can be retained during profile-only changes; new unlimited allocations are not offered.
- Mailbox creation requires a confirmed strong password. On edit, blank password fields preserve the password. A confirmed new password explicitly resets it. No passwords are stored locally or included in old-input session data or action history.
- There are no mailbox deletion, alias, forwarding, sender-access, protocol, or server-administration operations in this module.
- Mailcow remains authoritative for password policies, address uniqueness, domain capacity, and account state. The interface treats HTTP 200 error bodies as failures and never echoes raw provider errors.

## Reliability and audit

All mutations are rate limited and write a local action record before contacting Mailcow. The audit contains the acting user, mailbox, submitted field names, and outcome—not passwords, API keys, or full request/response bodies. A timeout, invalid confirmation, or partial success is marked unconfirmed. Writes are never automatically retried: refresh the mailbox list or profile before retrying to avoid repeating a change that may already have succeeded. Pending audit entries can also indicate a request interrupted before its result was recorded.

Disabling the module blocks direct mailbox routes and removes mailbox navigation. It does not disable or delete mailboxes on the mail server. System users can still access Client Setup to repair or re-enable a connection.

## Verification

`vendor/bin/phpunit tests/Feature/EmailManagementTest.php` uses an isolated SQLite database and mocked HTTP responses. It covers domain isolation, opt-in access, permissions, encrypted credentials, mailbox creation and editing, quota constraints, server rejection, timeout ambiguity, UI rendering, and keeping existing passwords when editing profiles. It never provisions production mailboxes.

API reference: https://docs.mailcow.email/manual-guides/mailcow-UI/u_e-mailcow_ui-api/
Provider schemas: https://github.com/mailcow/mailcow-dockerized/blob/master/data/web/api/openapi.yaml
