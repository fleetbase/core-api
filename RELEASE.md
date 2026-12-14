> v2.0.9 ~ "List endpoints scoped to the organization, controller hooks that change their input, and installed package versions on request"

# v2.0.9 — List endpoints scoped to the organization, controller hooks that change their input, and installed package versions on request

## Security

- **List endpoints return only the caller's organization's records** ([GHSA-75qm-9x4x-rcg8](https://github.com/fleetbase/core-api/security/advisories/GHSA-75qm-9x4x-rcg8), high).
  - A resource controller's list endpoint now adds the caller's `company_uuid` clause whenever the model has a `company_uuid` column. Before, it relied on the model's filter class, so a model without one listed every organization's records.
  - The exception is a model whose filter class defines the tenant method for the route (`queryForInternal` on internal routes, `queryForPublic` on `v1` routes). That method decides the scope, as before.
  - Template lists still include system and public templates. Dashboard widgets, which have no company column, are scoped by their dashboard's organization.
- **Controller hooks change the input that is saved.** An `onBefore*` hook that takes `&$input` now gets it by reference, so its changes reach the saved record. Hooks used to work on a copy. This was the root cause of fleetops [GHSA-mjqr-96pf-rrqc](https://github.com/fleetbase/fleetops/security/advisories/GHSA-mjqr-96pf-rrqc).

## Added

- **The API's home response (`GET /`) lists the installed Fleetbase packages and their versions when asked with `?packages=1`**, so an app can check that a server has what it needs before it goes live.
  - `GET /?packages=1` adds a `packages` field: each installed Composer package named `fleetbase/*` and its version, for example `{"fleetbase/core-api": "2.0.9", "fleetbase/fleetops-api": "0.7.5"}`. `true`, `on` and `yes` work as well as `1`.
  - Without the parameter, `GET /` answers exactly as before and doesn't look up packages.
  - Versions are read from Composer's installed packages. A leading `v` is removed (`v0.7.5` becomes `0.7.5`). A package without a version (one that is only replaced or provided by another) is left out, and so is the root project, whose version isn't a release.
  - AppHelm v0.4.42 reads this field to check an app's `fleetbase.requires.packages` minimums against a self-hosted server.
  - The route still needs no authentication.

- **Signed URLs for files on Azure Blob storage.** A file on the `azure` disk gets a temporary signed URL, as files on S3 and Google Cloud Storage do. core-api now requires `azure-oss/storage-blob-laravel` for the Azure Blob filesystem driver.
- **SMS providers from extensions.**
  - `SmsService::registerProvider($key, $name, $send, $available = null)` adds a provider that routing rules, the default provider and an explicit `$provider` can name.
  - The provider is listed by `getAvailableProviders()`, so the console shows it.
  - Built-in keys can't be registered.
  - `forgetProvider()`, `hasProvider()` and `builtInProviders()` go with it.
- **The custom HTTP SMS provider reads its response paths from config.** `message_id_path`, `status_path` and `error_path` in `config/sms.php` (`CUSTOM_HTTP_SMS_MESSAGE_ID_PATH`, `CUSTOM_HTTP_SMS_STATUS_PATH`, `CUSTOM_HTTP_SMS_ERROR_PATH`). Their defaults are the paths it already used.
- **Notifications of other extensions.** `GET /int/v1/notifications/registry?package=<name>` returns that package's notifications, and `?package=*` returns all of them. Without the parameter it returns core's, as before.

## Fixed

- **The home response's `fleetbase` field reports the version that is actually running.** It used to be `FLEETBASE_VERSION`, or `0.7.1` when that wasn't set, so a source install without the variable claimed 0.7.1 whatever it ran.
  - It's now `FLEETBASE_VERSION` when the build stamped one, else the `version` in the console's `package.json` (`FLEETBASE_VERSION_FILE`, by default `../console/package.json`), and only when neither is known the old `0.7.1` default. This is the same lookup the update check already uses.
  - The version read from the file is cached, so `GET /` doesn't read the file on each request. The cache key includes the file's modified time and size, so an upgrade that rewrites the file shows the new version straight away. If the cache can't be reached, the file is read directly.
  - AppHelm v0.4.42 compares this field with an app's minimum Fleetbase version before sending an update to store review. With 0.7.1 reported, updates were held back for servers that were new enough.

- **Expansions in a folder with mixed namespaces.** `registerExpansionsFrom` resolves the namespace for each file instead of reusing the first file's. Passing an array of folders also forwards an explicit `$namespace`.
- **A hook's `JsonResponse` is returned as is.** When an `onBefore*` or `onAfter*` hook of `createRecord` or `updateRecord` returns a `JsonResponse`, the controller returns it instead of wrapping it in the resource. Throwing `FleetbaseRequestValidationException` still works.
- **`SmsService` comes from the container.** `VerificationCode`, the SMS settings test send and provider list, and `SmsService::sendSms()` resolve it from the container, so an application binding reaches them.
- **Installs no longer need `colinodell/json5`.** core-api requires `fleetbase/countries` `^0.9.1`, which reads its bundled data with `json_decode`. Composer refuses every json5 release since an advisory was published on 12 December, so installs with countries 0.9.0 failed.

## Upgrade Steps

- No migration. Composer installs one new package, `azure-oss/storage-blob-laravel`.
- **Extensions with resource controllers:**
  - List endpoints are now limited to the caller's organization for models with a `company_uuid` column.
  - A filter class that should list records outside the organization must define `queryForInternal` (or `queryForPublic`) and set the scope there.
- **Controller hooks:**
  - Changes an `onBefore*` hook makes to `&$input` are now saved.
  - Check any hook that edits `$input` only for its own use.
- **Optional:** the three `CUSTOM_HTTP_SMS_*_PATH` settings, for a gateway whose response uses other paths.
