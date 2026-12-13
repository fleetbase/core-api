> v2.0.8 ~ "The first account, made during the install"

# v2.0.8 — The first account, made during the install

## Added

- **`fleetbase:create-admin` creates the first organization and its administrator from the command line**, so an installer can do it before the console is opened and the sign-up page is never left open to whoever finds a new server first.
  - `php artisan fleetbase:create-admin --name="Ada Lovelace" --email=ada@example.com --organization="Parcel Co" --password-stdin` reads the password from standard input, so it never appears in the process list.
  - The password follows the onboarding form's rules: at least 8 characters, upper and lower case letters, a number and a symbol.
  - `--notify` emails the administrator. With a password, the email is a sign-in link. Without one, it's a link to set a password, valid for 24 hours. A password is never sent by email. Without `--notify` a password is required.
  - The account is created as onboarding creates it: an organization marked as onboarded, an administrator who owns it with the Administrator role, and a verified email. `--timezone` sets the user's timezone.
  - Exit codes: `0` created, or the same administrator already exists, so a rerun is safe. `1` the input isn't valid or the email couldn't be sent, and nothing was created. `2` Fleetbase already has an organization, and nothing was created.

## Changed

- **Onboarding and `fleetbase:create-admin` share one way of creating the first account** (`FirstAccountService`). What onboarding creates is unchanged.

## Upgrade Steps

- No migration. The onboarding form still works as before when no account was made during the install.
