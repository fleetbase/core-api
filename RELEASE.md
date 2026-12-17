> v2.0.11 ~ "Sign-in works again"

# v2.0.11 — Sign-in works again

v2.0.10 made the login request require a password every time. The console's last sign-in step sends the verified token instead of a password, so it was refused with "A password is required." and nobody could sign in. Every install on v2.0.10 should upgrade.

## Fixes

- **Sign-in finishes again.** `LoginRequest` requires a password only when no `authToken` is sent. Both must be text.
- **A refused token doesn't skip the password check.** A token the controller refuses (unknown, or not this identity's) falls through to password sign-in, which refuses an absent or empty password with the same generic "These credentials do not match our records." error.
