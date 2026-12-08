> v2.0.7 ~ "An APNs dependency chain Composer accepts again"

# v2.0.7 — An APNs dependency chain Composer accepts again

## Added

- **An administrator is told when a newer Fleetbase release exists.** Once a day `updates:check` reads the public release manifest at `https://api.fleetbase.io/__/releases/manifest` and compares it with the running version. It only informs: nothing is blocked, and nothing about the install is sent.
  - `GET /int/v1/updates/status` returns the status to a system administrator, and `POST /int/v1/updates/check` reads the manifest again now.
  - The status carries a `level`: `info` for a newer release, `warning` when the running version is older than the oldest supported one, and `critical` when it is missing a security fix. A manifest that cannot be read leaves it at `none`.
  - The running version is `FLEETBASE_VERSION` when the build stamped one, else the console's `package.json` version on a source install. When neither is known no notice is raised.
  - `UPDATE_CHECK_ENABLED=false` turns the check off, and `UPDATE_MANIFEST_URL` points it at a mirror.

## Fixed

- **A project that requires core-api and has no lock file resolves again, on PHP 8.4.** core-api required `laravel-notification-channels/apn ^5.5`, which needs `edamov/pushok ^0.18`, which needs `web-token/jwt-library ^3.0`. Since 2026-12-04 every 3.x release of jwt-library has security advisories and no patched release (the fixes are in 4.2.10 and 4.3.1), so Composer refused to resolve. core-api now accepts `laravel-notification-channels/apn ^5.5|^6.2`. With 6.2 or later Composer picks `edamov/pushok 0.19` and a patched `web-token/jwt-library 4`.
  - **`laravel-notification-channels/apn` 6 needs PHP 8.4.** On PHP 8.2 and 8.3 Composer can only choose 5.5, and a fresh resolve is still refused. A project on those versions that has a lock file keeps installing from it, as before.
- **Apple pushes work with both majors of the channel package.** `PushNotification::createApnMessage()` builds the message through `ApnMessage::create()`, which is the same in 5 and 6; 6 removed `action()` and changed `custom()`. The payload sent to Apple is unchanged.
- **`fleetbase:user-delete` resolves the rows that reference the rows it deletes.** The plan only knew the direct references to `users`, so `--execute` failed and rolled back on a user with chat history, and database cascades off a deleted driver or dashboard happened without appearing in the dry run. The plan now follows every removed row to the foreign keys that point at it, to any depth.
  - A nullable reference with no delete rule is cleared and its row kept. A chat receipt is deleted with its participant. An `ON DELETE CASCADE` is left to the database and listed in the plan with its row count. A required reference with no delete rule is reported as a blocker in the dry run, only when rows hold it.
  - Order entities assigned to a deleted driver are unassigned, as orders already are, instead of being deleted with the driver.

## Changed

- **A message that names no client is sent through the install's own APNs client** (`PushNotification::getApnClient()`), not the channel package's. The package's client factory is gone in 6, and the install's client reads the key saved in the notification settings. Every message core builds already names its client, so this only affects an `ApnMessage` an extension builds itself without `via()`.
- **core-api's CI runs on PHP 8.4**, the version on which the dependencies resolve without a lock file.

## Upgrade Steps

- No migration.
- An extension that builds an `ApnMessage` itself has to follow the package's 6.0 changes once it resolves to 6: `action()`, `setCustom()` and `PUSH_TYPE_BACKGROUND` are gone, `custom()` takes the whole array, `pushType()` takes an `ApnMessagePushType`, and `setLocKey()`, `setLocArgs()`, `setCustomAlert()` and `setUrlArgs()` lost their `set` prefix. Notifications that use `PushNotification::createApnMessage()` need no change.
- A CI job that resolves without a lock file has to run PHP 8.4.
