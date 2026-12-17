> v2.0.12 ~ "Realtime channels: chats for their participants, organization-wide tokens for staff only"

# v2.0.12 — Realtime channels: chats for their participants, organization-wide tokens for staff only

## Changed

- **No HTTP route mints a system socket token.** `POST v1/socket/system-token` is removed. No Fleetbase client called it.
- **Chat channels admit a console user only when that user takes part in the chat.** API keys still reach their own organization's chats.
- **Organization-wide socket tokens go to staff accounts only.** `int/v1/socket/token` and `v1/socket/token` give a driver, customer or contact account the narrow token an extension gives it (Fleet-Ops: `driver`, `customer`), or a 403 with `code: socket_principal_unavailable` and no token.
- **The realtime authentication guide** (`docs/realtime-channel-authentication.md`) lists what each credential gets, and says that switching on with no mode set runs `enforce`.

## Upgrade Steps

- No migration and no configuration.
- **With realtime authentication off (the default), nothing changes.** The token routes answer 404, and broadcasts go through the websocket publisher as before.
- **To switch realtime authentication on**, see `docs/realtime-channel-authentication.md`:
  1. Run the Fleetbase socket server image (`fleetbase/fleetbase-socket`) instead of the stock `socketcluster/socketcluster` image, reachable from the API on its internal listener (`SOCKETCLUSTER_PUBLISH_URL`, port 8001 by default).
  2. Set `SOCKETCLUSTER_AUTH_KEY` (at least 32 characters) on the API, queue, scheduler and socket server, and `SOCKETCLUSTER_AUTH_ENABLED=true` on the API, queue and scheduler.
  3. Run the socket server with `SOCKETCLUSTER_AUTH_MODE=log`, check its deny log, then switch to `enforce`.
- Goes with Fleet-Ops 0.7.9 (customers follow the driver of their active order) and Storefront 0.5.2 (a food-truck viewer token; customers no longer subscribe to `storefront.<id>`).
