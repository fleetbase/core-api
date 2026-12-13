> v2.0.9 ~ "Installed package versions on the home response, on request, and the real running version"

# v2.0.9 — Installed package versions on the home response, on request, and the real running version

## Added

- **The API's home response (`GET /`) lists the installed Fleetbase packages and their versions when asked with `?packages=1`**, so an app can check that a server has what it needs before it goes live.
  - `GET /?packages=1` adds a `packages` field: each installed Composer package named `fleetbase/*` and its version, for example `{"fleetbase/core-api": "2.0.9", "fleetbase/fleetops-api": "0.7.5"}`. `true`, `on` and `yes` work as well as `1`.
  - Without the parameter, `GET /` answers exactly as before and doesn't look up packages.
  - Versions are read from Composer's installed packages. A leading `v` is removed (`v0.7.5` becomes `0.7.5`). A package without a version (one that is only replaced or provided by another) is left out, and so is the root project, whose version isn't a release.
  - AppHelm v0.4.42 reads this field to check an app's `fleetbase.requires.packages` minimums against a self-hosted server.
  - The route still needs no authentication.

## Fixed

- **The home response's `fleetbase` field reports the version that is actually running.** It used to be `FLEETBASE_VERSION`, or `0.7.1` when that wasn't set, so a source install without the variable claimed 0.7.1 whatever it ran.
  - It's now `FLEETBASE_VERSION` when the build stamped one, else the `version` in the console's `package.json` (`FLEETBASE_VERSION_FILE`, by default `../console/package.json`), and only when neither is known the old `0.7.1` default. This is the same lookup the update check already uses.
  - The version read from the file is cached, so `GET /` doesn't read the file on each request. The cache key includes the file's modified time and size, so an upgrade that rewrites the file shows the new version straight away. If the cache can't be reached, the file is read directly.
  - AppHelm v0.4.42 compares this field with an app's minimum Fleetbase version before sending an update to store review. With 0.7.1 reported, updates were held back for servers that were new enough.

## Upgrade Steps

- No migration and no configuration.
