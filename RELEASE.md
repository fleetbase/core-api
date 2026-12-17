> v2.0.13 ~ "Extension public APIs scope their own lists"

# v2.0.13 — Extension public APIs scope their own lists

## Fixed

- **A Storefront network shows its member stores from other organizations again.** Since 2.0.9 a list on an extension's public API (`storefront/v1/...`) was always limited to the session's organization. A network that includes stores from other organizations lost those stores' products, store categories, food trucks and reviews in its app.
  - `Http::isExtensionPublicRequest()` recognises an extension's public API: a `v1` route under an extension prefix, not an internal (`int`) one.
  - On those routes a model's filter now scopes the list with its `queryForPublic()`, as on core's own `v1/` routes. Without that method the organization clause still applies, so nothing widens unless the extension's filter says so.
  - Filters that already define `queryForPublic()` (core's own filters, Ledger's) apply the same organization limit there that core applied before.

## Upgrade Steps

- No migration and no configuration.
- **Extensions:** a filter's `queryForPublic()` now also runs on the extension's own public routes (`{prefix}/v1/...`). Make sure it scopes the list to the tenant or storefront. Storefront 0.5.2 needs this release.
