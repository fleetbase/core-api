<?php

namespace Fleetbase\Carriers;

/**
 * The carriers that extensions brought. Fleetbase has none of its own. A module that ships or dispatches (Pallet,
 * Fleet-Ops, Storefront) asks the carriers registered here, through an organization's accounts ({@see Accounts}).
 *
 *     Carriers::register(new AcmePost());            // in an extension's service provider
 *     Carriers::register(AcmePost::class);           // or its class, made when it is first needed
 */
class Carriers
{
    /** @var array<string, CarrierDriver|class-string<CarrierDriver>> by key, or by class until it is made */
    protected static array $drivers = [];

    /** @var array<string, callable(string, string, Tracking): bool> by module */
    protected static array $listeners = [];

    /**
     * A module that books with carriers says here how an update reaches its record (a shipment, an order). The
     * callable gets the carrier's key, the organization and the update, and answers whether the booking was its own.
     *
     *     Carriers::listen('pallet', fn (string $carrier, string $companyUuid, Tracking $update) => …);
     */
    public static function listen(string $module, callable $listener): void
    {
        static::$listeners[$module] = $listener;
    }

    /** @return array<string, callable> */
    public static function listeners(): array
    {
        return static::$listeners;
    }

    /** Registering a key again replaces it, so a provider that boots twice registers once. */
    public static function register(CarrierDriver|string $driver): void
    {
        if (is_string($driver)) {
            if (!is_subclass_of($driver, CarrierDriver::class)) {
                throw new \InvalidArgumentException("{$driver} is not a carrier driver.");
            }
            static::$drivers["class:{$driver}"] = $driver;

            return;
        }
        static::$drivers[$driver->profile()->key] = $driver;
    }

    /** @return array<string, CarrierDriver> by key, in the order of their names */
    public static function all(): array
    {
        foreach (static::$drivers as $at => $driver) {
            if (is_string($driver)) {
                unset(static::$drivers[$at]);
                try {
                    $made                                   = app($driver);
                    static::$drivers[$made->profile()->key] = $made;
                } catch (\Throwable $failed) {
                    // one extension's broken driver does not take the others away
                    report($failed);
                }
            }
        }
        uasort(static::$drivers, fn (CarrierDriver $one, CarrierDriver $other) => strcasecmp($one->profile()->name, $other->profile()->name));

        return static::$drivers;
    }

    public static function get(?string $key): ?CarrierDriver
    {
        return $key === null ? null : (static::all()[$key] ?? null);
    }

    public static function has(?string $key): bool
    {
        return static::get($key) !== null;
    }

    public static function any(): bool
    {
        return static::all() !== [];
    }

    /** @return CarrierProfile[] */
    public static function profiles(): array
    {
        return array_values(array_map(fn (CarrierDriver $driver) => $driver->profile(), static::all()));
    }

    /** Takes carriers away, for tests. */
    public static function forget(?string $key = null): void
    {
        if ($key === null) {
            static::$drivers = [];
        } else {
            unset(static::$drivers[$key]);
        }
    }
}
