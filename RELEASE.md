> v2.0.9 ~ "Installed package versions on the home response"

# v2.0.9 — Installed package versions on the home response

## Added

- **The API's home response (`GET /`) now lists the installed Fleetbase packages and their versions**, so an app can check that a server has what it needs before it goes live.
  - New `packages` field: each installed Composer package named `fleetbase/*` and its version, for example `{"fleetbase/core-api": "2.0.9", "fleetbase/fleetops-api": "0.7.5"}`.
  - Versions are read from Composer's installed packages. A leading `v` is removed (`v0.7.5` becomes `0.7.5`). A package without a version (one that is only replaced or provided by another) is left out, and so is the root project, whose version isn't a release.
  - AppHelm v0.4.42 reads this field to check an app's `fleetbase.requires.packages` minimums against a self-hosted server.
  - `message`, `version`, `fleetbase` and `ms` are unchanged. The route still needs no authentication.

## Upgrade Steps

- No migration and no configuration.
