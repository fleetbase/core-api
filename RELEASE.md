> v2.0.10 ~ "Security fixes: account takeover, privilege escalation, credential leaks and tenant isolation"

# v2.0.10 — Security fixes: account takeover, privilege escalation, credential leaks and tenant isolation

This release fixes eight published security advisories. Every install should upgrade.

## Security

- **Report computed columns can no longer run SQL, and password reset codes are stored hashed** ([GHSA-4wcv-x6v4-82mx](https://github.com/fleetbase/core-api/security/advisories/GHSA-4wcv-x6v4-82mx), critical).
  - A computed column's expression allows only expression characters and complete string literals. String text is read the way MySQL reads it, and backslashes and comments are refused.
  - Password reset codes are stored as an HMAC and compared in constant time. A reset link locks after three wrong codes.
- **Verification codes have an attempt limit and accept only text** ([GHSA-4h72-539q-rpmv](https://github.com/fleetbase/core-api/security/advisories/GHSA-4h72-539q-rpmv), critical).
  - Onboarding and account email verification, email-change confirmation, contact verification and password reset all count wrong codes under a row lock, and lock a code after 5 wrong tries (3 for password reset). A code, link or session that isn't a string is refused.
  - Onboarding verify-email refuses accounts that are already verified and uses the code up. It issues a console token only to accounts that may hold a console session.
  - `auth/create-verification-session` no longer returns the account's id. It gives the same answer for every address, so it can't be used to find out which addresses have accounts.
  - The rate limiter gives a credential its own bucket only on routes that authenticate it, and only when it belongs to a real consumer. Everything else is limited by user, then by IP, so changing the Authorization header no longer resets the limit.
  - `LoginRequest` requires a string identity, and a failed validation now stops the request.
- **Only permissions and policies you hold can be granted** ([GHSA-55hm-r9g9-p6g4](https://github.com/fleetbase/core-api/security/advisories/GHSA-55hm-r9g9-p6g4), high).
  - Administrators can grant anything. Anyone else can grant a permission or policy only if they hold it, or every permission in the policy. Wildcards count.
  - This applies to users, roles and policies, on create, update and managed-account promotion.
- **A personal sign-in token reaches the organization's public API only for drivers and administrators** ([GHSA-j54q-gfqp-r62g](https://github.com/fleetbase/core-api/security/advisories/GHSA-j54q-gfqp-r62g), high).
  - The `/v1` API doesn't apply the console's IAM permissions. A console member with a limited role, or a customer, could use their own sign-in token there with the organization key's full reach.
  - Now only drivers (scoped by Fleet-Ops), system administrators and members with the Administrator role keep that reach.
  - Anyone else can use their own token only on the routes that act as them: their organization, their own files and comments, their chats and their realtime token.
- **Roles and invites give only what the inviter holds** ([GHSA-2rqv-8q6c-j7fx](https://github.com/fleetbase/core-api/security/advisories/GHSA-2rqv-8q6c-j7fx), medium).
  - Inviting a user and re-sending an invite need the same permission as creating a user.
  - A non-administrator can give a role only if they hold every permission in it. Keeping a user's current role isn't a grant.
  - Promoting a driver or customer account through an invite checks permissions and policies the same way.
- **API keys and other credentials stay out of request and webhook logs** ([GHSA-26ph-57xf-2rm2](https://github.com/fleetbase/core-api/security/advisories/GHSA-26ph-57xf-2rm2), medium).
  - `_key` is hidden from every model's JSON. It stays on the record, so rolling a key still carries over.
  - Request logs are redacted when written and again when read, so logs stored before this release are covered too:
    - credential headers keep only their scheme (`Bearer [redacted]`);
    - `password`, `secret`, `token` and `api_key` fields are replaced.
  - A log's credential name shows only the key's last four characters.
- **Sandbox events no longer reach live webhooks** ([GHSA-fj29-h88j-q63f](https://github.com/fleetbase/core-api/security/advisories/GHSA-fj29-h88j-q63f), medium).
  - A sandbox event's api event, model and webhook endpoints are now read from the sandbox database.
  - Sandbox events go only to `test` endpoints, and live events only to `live` endpoints.
  - A failure while logging a delivered webhook is logged and no longer sends the webhook again.
- **A file's storage location is set only by the server** ([GHSA-h773-vhxh-5hhr](https://github.com/fleetbase/core-api/security/advisories/GHSA-h773-vhxh-5hhr), medium).
  - The generic file create and update can't set `disk`, `path`, `bucket`, `etag` or `file_size`.
  - The public download ignores a `disk` in the request.
  - Files under the top-level `backups/` folder are never downloaded or given a URL.
  - Upload folders must be relative, without `.` or `..` parts, and outside `backups/`. Base64 file names must be plain names. A base64 upload never replaces an existing object.

## Upgrade Steps

- No migration and no configuration.
- **Roles:** a member who isn't an administrator can now give only roles whose permissions they all hold. The error names the permission they're missing.
- **Personal tokens on `/v1`:** an integration that calls `/v1` with a console member's or customer's own sign-in token, rather than an API key, now gets 403 unless that person is a driver or an administrator. Use an API key (console → Developers → API Keys).
- **Sandbox webhooks:** test-mode webhook endpoints must exist in the sandbox database, which is where the console creates them in sandbox mode.
- **Verification sessions:** `auth/create-verification-session` answers 200 for unknown addresses, and its `session` value is no longer the user's id. The console already handles both.
- **Extensions:** code that builds file records from client input should set `disk`, `path` and `bucket` itself, as Fleet-Ops and Storefront do.
