> v2.1.1 ~ "Saving a user keeps their role"

---
## Fixed

- **Saving a user no longer removes their role.** The console sends a user's role with every save, their own profile page included. When the role had not changed, it was deleted and not assigned again, so the user lost the access it gave them. Since v2.0.10.
- When a new role cannot be assigned, the user keeps the one they have.

---
## Upgrading

- No migrations and no configuration changes.
- Users who lost their role since v2.0.10 do not get it back by upgrading. Look for users without a role in IAM and give it to them again.

---
## Need help?
- [GitHub Discussions](https://github.com/fleetbase/fleetbase/discussions)
- [Discord](https://discord.gg/HnTqQ6zAVn)
