<?php

namespace Fleetbase\Carriers;

use Fleetbase\Models\CarrierAccount;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * An organization's accounts with the carriers that extensions brought: connecting one, testing it, and handing it
 * to a driver. What the connection form holds is kept encrypted and is never sent back: a secret is answered
 * with whether there is one, and a field left empty when an account is changed keeps what it had.
 *
 * An account is connected once and serves every module that books with carriers. A module keeps what is its own
 * about an account (whether it uses it, its default, where it may be used) under its key in `modules`.
 *
 * Nothing here asks who may do it: the module whose screen connects an account checks its own permission first.
 */
class Accounts
{
    protected static ?bool $ready = null;

    /** Whether the tables are there. Until the migration has run there are no accounts, and nothing else changes. */
    public static function ready(): bool
    {
        if (static::$ready === null) {
            try {
                static::$ready = Schema::hasTable('carrier_accounts');
            } catch (\Throwable) {
                return false;
            }
        }

        return static::$ready;
    }

    public static function flush(): void
    {
        static::$ready = null;
    }

    /* ── Reading ──────────────────────────────────────────────────────── */

    /** @return Collection<int, CarrierAccount> */
    public static function all(): Collection
    {
        return self::ready() ? CarrierAccount::where('company_uuid', session('company'))->orderBy('name')->orderBy('id')->get() : collect();
    }

    public static function find(string $id): CarrierAccount
    {
        return CarrierAccount::where('company_uuid', session('company'))->where(fn ($where) => $where->where('uuid', $id)->orWhere('public_id', $id))->firstOrFail();
    }

    /** The carriers that are installed and the organization's accounts with them, as a settings page shows them. */
    public static function page(): array
    {
        $accounts = self::all();
        $company  = (string) session('company');

        return [
            'carriers' => collect(Carriers::all())->map(fn (CarrierDriver $driver) => $driver->profile()->toArray() + [
                'accounts' => $accounts->where('carrier', $driver->profile()->key)->count(),
                'shared'   => collect(rescue(fn () => $driver->sharedCredentials($company), [], true))->map(fn ($shared) => ['id' => $shared->id, 'label' => $shared->label, 'is_sandbox' => $shared->isSandbox])->values()->all(),
            ])->values()->all(),
            'accounts' => $accounts->map(fn (CarrierAccount $account) => self::shape($account))->values()->all(),
            'is_ready' => self::ready(),
        ];
    }

    /** An account as the browser may have it: no secret, only whether one is kept. */
    public static function shape(CarrierAccount $account): array
    {
        $driver  = Carriers::get($account->carrier);
        $profile = $driver?->profile();
        $kept    = $account->secrets();
        $values  = [];
        $secrets = [];
        foreach ($profile?->fields ?? [] as $field) {
            if ($field->isSecret()) {
                $secrets[$field->key] = isset($kept[$field->key]) && $kept[$field->key] !== '';
            } else {
                $values[$field->key] = $kept[$field->key] ?? $field->default;
            }
        }

        return [
            'id'         => $account->public_id, 'uuid' => $account->uuid, 'carrier' => $account->carrier, 'carrier_name' => $profile?->name ?? data_get($account->meta, 'carrier_name') ?? $account->carrier, 'kind' => $profile?->kind ?? data_get($account->meta, 'kind'), 'logo' => $profile?->logo, 'name' => $account->name,
            'is_enabled' => (bool) $account->is_enabled, 'is_sandbox' => (bool) $account->is_sandbox, 'status' => $account->status ?: 'untested', 'status_message' => $account->status_message, 'note' => data_get($account->meta, 'note'), 'tested_at' => $account->tested_at?->toIso8601String(),
            'modules'    => (object) (array) $account->modules, 'options' => (object) (array) $account->options, 'values' => (object) $values, 'secrets' => (object) $secrets, 'credentials_source' => $account->credentials_source,
            // the extension that brought the carrier is not installed any more: the account is kept, and nothing can use it
            'is_missing' => $driver === null, 'webhook_url' => $profile?->can(Capability::WEBHOOKS) ? self::webhookUrl($account) : null,
        ];
    }

    /** Where this account's carrier may call Fleetbase. The account is in the address, so the driver knows whose signature to check. */
    public static function webhookUrl(CarrierAccount $account): string
    {
        return url(trim(trim((string) config('fleetbase.api.routing.prefix', ''), '/') . "/carriers/{$account->carrier}/webhook/{$account->public_id}", '/'));
    }

    /* ── For a driver ─────────────────────────────────────────────────── */

    public static function driver(CarrierAccount $account): CarrierDriver
    {
        return Carriers::get($account->carrier) ?? throw new \RuntimeException(($account->name ?: 'This account') . ' is for a carrier whose extension is not installed any more.');
    }

    /** The account as a driver gets it, with its keys in the clear. They never leave this request. */
    public static function context(CarrierAccount $account, ?CarrierProfile $profile = null): Account
    {
        $profile ??= self::driver($account)->profile();
        $values    = $account->secrets();
        $isSandbox = (bool) $account->is_sandbox;
        if ($account->credentials_source) {
            $shared = collect(self::driver($account)->sharedCredentials((string) $account->company_uuid))->firstWhere('id', $account->credentials_source);
            if (!$shared) {
                throw CarrierException::credentials("{$account->name} uses credentials that are kept elsewhere, and they are gone. Connect it again in the carrier settings.");
            }
            $values    = $shared->credentials + $values;
            $isSandbox = $shared->isSandbox;
        }
        foreach ($profile->fields as $field) {
            $values[$field->key] ??= $field->default;
        }

        return new Account($account->public_id, $account->carrier, (string) $account->company_uuid, (string) $account->name, $values, $isSandbox, (array) $account->options, $profile->can(Capability::WEBHOOKS) ? self::webhookUrl($account) : null, max(1, $profile->timeout));
    }

    /**
     * For a carrier's extension that takes the carrier's calls at an address of its own: the account of that id as
     * a driver gets it, with its keys, to check a signature with. Null when there is none, when it is turned off,
     * or when its keys cannot be read. The id is the one in `Account::$id` and in the account's webhook address.
     */
    public static function account(string $carrier, string $publicId): ?Account
    {
        $account = self::ready() && Carriers::get($carrier) ? CarrierAccount::where('carrier', $carrier)->where('public_id', $publicId)->first() : null;

        return $account && $account->is_enabled ? rescue(fn () => self::context($account), null, false) : null;
    }

    /**
     * The accounts a module may book with: turned on, switched on for the module, their carrier installed.
     *
     * @return Collection<int, CarrierAccount>
     */
    public static function usable(string $module, ?string $capability = null): Collection
    {
        return self::all()->filter(function (CarrierAccount $account) use ($module, $capability) {
            $profile = Carriers::get($account->carrier)?->profile();

            return $account->isOnFor($module) && $profile && (!$capability || $profile->can($capability));
        })->values();
    }

    /* ── Writing ──────────────────────────────────────────────────────── */

    /**
     * @param array{carrier?: string, name?: ?string, values?: array, credentials_source?: ?string, is_sandbox?: bool, is_enabled?: bool, options?: array, modules?: array<string, array>} $data
     *                                                                                                                                                                                           `values`: the connection form by field key. An empty secret keeps the one there is. `modules`: what a module keeps about the account, merged into what is there.
     */
    public static function save(array $data, ?string $id = null): CarrierAccount
    {
        if (!self::ready()) {
            throw new \RuntimeException('The carrier tables are not there yet. An administrator has to run the migrations first.');
        }
        $account = $id ? self::find($id) : new CarrierAccount(['company_uuid' => session('company'), 'carrier' => (string) ($data['carrier'] ?? ''), 'is_enabled' => true, 'status' => 'untested', 'created_by_uuid' => session('user')]);
        $driver  = Carriers::get($account->carrier) ?? throw new \RuntimeException($id ? 'The extension that brought this carrier is not installed any more. The account can only be removed.' : 'Choose a carrier that is installed.');
        $profile = $driver->profile();
        $name    = trim((string) ($data['name'] ?? $account->name ?? ''));
        if ($name === '') {
            $taken = self::all()->where('carrier', $profile->key)->count();
            $name  = $taken ? "{$profile->name} " . ($taken + 1) : $profile->name;
        }
        if (mb_strlen($name) > 80) {
            throw new \RuntimeException('Keep the account’s name under 80 characters.');
        }
        if (self::all()->contains(fn ($other) => $other->uuid !== $account->uuid && mb_strtolower((string) $other->name) === mb_strtolower($name))) {
            throw new \RuntimeException("There is an account called {$name} already. Give this one another name.");
        }
        $source = array_key_exists('credentials_source', $data) ? (trim((string) $data['credentials_source']) ?: null) : $account->credentials_source;
        if ($source && !collect($driver->sharedCredentials((string) session('company')))->contains('id', $source)) {
            throw new \RuntimeException('Those credentials are not there any more. Choose others, or type them in.');
        }
        $account->fill(['name' => $name, 'credentials_source' => $source]);
        $account->keep(self::values($profile, (array) ($data['values'] ?? []), $account->secrets(), (bool) $source));
        array_key_exists('is_enabled', $data) && $account->is_enabled = (bool) $data['is_enabled'];
        if (array_key_exists('is_sandbox', $data)) {
            $account->is_sandbox = $profile->hasSandbox && (bool) $data['is_sandbox'];
        }
        foreach ((array) ($data['modules'] ?? []) as $module => $settings) {
            is_string($module) && is_array($settings) && $account->configure($module, $settings);
        }
        if (array_key_exists('options', $data)) {
            $account->options = self::options($profile, (array) $data['options']);
        }
        $account->meta = array_merge((array) $account->meta, ['carrier_name' => $profile->name, 'kind' => $profile->kind]);
        $account->save();
        if ($account->is_enabled) {
            self::test($account) && self::tell($account, $driver, $profile);
        } else {
            rescue(fn () => $driver->disconnected(self::context($account, $profile)), null, false);
        }

        return $account->refresh();
    }

    /**
     * Tells the carrier about an account that works. "Connected, but" (a notice) is kept as a note beside the
     * account; anything else the driver throws marks the account as failing.
     */
    private static function tell(CarrierAccount $account, CarrierDriver $driver, CarrierProfile $profile): void
    {
        $note = null;
        try {
            $driver->connected(self::context($account, $profile));
        } catch (CarrierException $said) {
            if ($said->kind !== CarrierException::NOTICE) {
                self::mark($account, 'failed', $said->getMessage());

                return;
            }
            $note = mb_substr($said->getMessage(), 0, 500);
        } catch (\Throwable $failed) {
            report($failed);
            self::mark($account, 'failed', "{$profile->name} could not be told about this account.");

            return;
        }
        $account->forceFill(['meta' => array_filter(['note' => $note] + array_diff_key((array) $account->meta, ['note' => 1]), fn ($value) => $value !== null)])->save();
    }

    /** The connection form as it is kept: only the profile's fields, a select only with one of its choices. */
    private static function values(CarrierProfile $profile, array $typed, array $kept, bool $isShared): array
    {
        $values = [];
        foreach ($profile->fields as $field) {
            $has   = array_key_exists($field->key, $typed);
            $value = $has ? $typed[$field->key] : ($kept[$field->key] ?? $field->default);
            $value = match ($field->type) {
                Field::TOGGLE => (bool) $value,
                Field::NUMBER => is_numeric($value) ? $value + 0 : null,
                default       => is_scalar($value) ? trim((string) $value) : '',
            };
            // an empty secret was not typed again: the one that is kept stays
            if ($field->isSecret() && $value === '') {
                $value = (string) ($kept[$field->key] ?? '');
            }
            if ($field->type === Field::SELECT && $value !== '' && !array_key_exists($value, $field->options)) {
                throw new \RuntimeException("Choose {$field->label} from the list.");
            }
            if ($field->isRequired && !$isShared && ($value === '' || $value === null)) {
                throw new \RuntimeException("{$field->label} is needed to connect {$profile->name}.");
            }
            if (is_string($value) && mb_strlen($value) > 4000) {
                throw new \RuntimeException("{$field->label} is too long.");
            }
            $values[$field->key] = $value;
        }

        return $values;
    }

    private static function options(CarrierProfile $profile, array $typed): array
    {
        $one = fn (string $key, array $allowed) => in_array($typed[$key] ?? null, $allowed, true) ? $typed[$key] : null;

        return array_filter(['default_service' => $one('default_service', array_column($profile->services, 'code')), 'label_format' => $one('label_format', $profile->labelFormats), 'label_size' => $one('label_size', $profile->sizeCodes())]);
    }

    /** Asks the carrier whether the keys work, and keeps the answer on the account. */
    public static function test(CarrierAccount $account): bool
    {
        $driver = self::driver($account);
        try {
            $line = $driver->test(self::context($account));
            self::mark($account, 'connected', $line);

            return true;
        } catch (CarrierException $refused) {
            self::mark($account, 'failed', $refused->getMessage());
        } catch (\Throwable $failed) {
            report($failed);
            self::mark($account, 'failed', "{$driver->profile()->name} could not be reached.");
        }

        return false;
    }

    public static function mark(CarrierAccount $account, string $status, ?string $message = null): void
    {
        $account->forceFill(['status' => $status, 'status_message' => $message ? mb_substr($message, 0, 500) : null, 'tested_at' => now()])->save();
    }

    /** What it booked keeps its carrier, tracking and labels; it cannot be asked about or cancelled any more. */
    public static function remove(string $id): void
    {
        $account = self::find($id);
        if ($driver = Carriers::get($account->carrier)) {
            rescue(fn () => $driver->disconnected(self::context($account)), null, false);
        }
        // the keys go at once; the row stays for the shipments that name it
        $account->forceFill(['credentials' => null, 'is_enabled' => false])->save();
        $account->delete();
    }
}
