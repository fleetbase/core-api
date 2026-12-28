> v2.1.2 ~ "Installs again, and email previews for system admins"

---
## Fixed

- **`composer install` works again.** Composer refuses every `phrity/websocket` 1.7 release because of a security advisory ([GHSA-g3p9-pm9f-r69x](https://github.com/sirn-se/websocket-php/security/advisories/GHSA-g3p9-pm9f-r69x)), which blocked core-api and every package that requires it. core-api now uses 3.8.3. The advisory is about the library's server; core-api only uses its client.
- `xmail.com` is no longer treated as a disposable email domain.
- The logo in the shared email layout is no longer stretched.

---
## New

- **Email previews, for system admins.** Two endpoints list every email that core and the installed extensions send, and render one through its real template with sample data. Nothing is sent or saved. The screen for it comes with the console release. Extensions register their emails with `MailPreviews::register()`.
- **Clearer account emails.** Verification, invitation, first administrator and sign-in details share one layout and greeting, and the verification email says how long its code works.

---
## Upgrading

- No migrations and no configuration changes.
- **Extensions that use `phrity/websocket` directly:** `WebSocket\ConnectionException` and `WebSocket\TimeoutException` no longer exist. Code that creates them must change; a `catch` for them never matches.
- Errors from the socket library have new wording, for example `Invalid status code 403.`

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
