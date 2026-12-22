<?php

namespace Fleetbase\Carriers;

/**
 * Who a carrier is and what it can do: everything Fleetbase shows and decides before the carrier is ever called.
 *
 * `kind` tells the two sorts of carrier apart:
 * - `parcel`: a network that takes parcels with weights and sizes, and gives back a label and a tracking number each.
 * - `courier`: somebody who sends a driver from a pickup point to a drop-off, with a vehicle; there is no label, the
 *   booking has a driver, a live status and a time of arrival instead.
 */
final class CarrierProfile
{
    public const PARCEL  = 'parcel';
    public const COURIER = 'courier';

    /**
     * @param string                                                $key          lower case, its own for good: `acme-post`. Accounts and shipments keep it.
     * @param string                                                $name         as people know the carrier
     * @param string                                                $kind         `parcel` or `courier`
     * @param string[]                                              $capabilities of {@see Capability}
     * @param Field[]                                               $fields       the connection form
     * @param array<int, array{code: string, name: string}>         $services     what the carrier sells, for an account's default service and for return labels; a courier lists its vehicles
     * @param string[]                                              $countries    ISO 3166-1 alpha-2 codes it collects in; empty: anywhere
     * @param string[]                                              $requires     of {@see Requirement}
     * @param string[]                                              $labelFormats `pdf`, `zpl`, `png`: the first is the default
     * @param array<int, string|array{code: string, name?: string}> $labelSizes   as the carrier names them (`4x6`, `A4`), or with a name to show (`['code' => 'ECOM26_84_001', 'name' => '100 × 150 mm']`): the first is the default
     * @param bool                                                  $hasSandbox   the carrier has a test system, so an account can be in test mode
     * @param ?string                                               $logo         an address or a data URI of a square image
     * @param ?string                                               $description  one plain sentence
     * @param ?string                                               $help         where the keys are found, shown under the form
     * @param ?string                                               $helpUrl      the carrier's own page about its keys
     * @param int                                                   $timeout      seconds Fleetbase lets one call take before it gives up on this carrier
     */
    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly string $kind = self::PARCEL,
        public readonly array $capabilities = [Capability::BOOK],
        public readonly array $fields = [],
        public readonly array $services = [],
        public readonly array $countries = [],
        public readonly array $requires = [],
        public readonly array $labelFormats = [],
        public readonly array $labelSizes = [],
        public readonly bool $hasSandbox = false,
        public readonly ?string $logo = null,
        public readonly ?string $description = null,
        public readonly ?string $help = null,
        public readonly ?string $helpUrl = null,
        public readonly int $timeout = 15,
    ) {
        if (!preg_match('/^[a-z0-9][a-z0-9-]{1,48}$/', $key)) {
            throw new \InvalidArgumentException("A carrier's key is lower case letters, digits and dashes: \"{$key}\" is not.");
        }
        if (!in_array($kind, [self::PARCEL, self::COURIER], true)) {
            throw new \InvalidArgumentException("A carrier is a parcel carrier or a courier: \"{$kind}\" is neither.");
        }
    }

    public function can(string $capability): bool
    {
        return in_array($capability, $this->capabilities, true);
    }

    public function isCourier(): bool
    {
        return $this->kind === self::COURIER;
    }

    public function serves(?string $country): bool
    {
        return !$this->countries || !$country || in_array(strtoupper($country), array_map('strtoupper', $this->countries), true);
    }

    public function field(string $key): ?Field
    {
        return collect($this->fields)->first(fn (Field $field) => $field->key === $key);
    }

    /**
     * The label sizes with a code and a name each, however the driver listed them.
     *
     * @return array<int, array{code: string, name: string}>
     */
    public function sizes(): array
    {
        return array_values(array_filter(array_map(fn ($size) => is_array($size) ? (isset($size['code']) ? ['code' => (string) $size['code'], 'name' => (string) ($size['name'] ?? $size['code'])] : null) : ['code' => (string) $size, 'name' => (string) $size], $this->labelSizes)));
    }

    /** @return string[] */
    public function sizeCodes(): array
    {
        return array_column($this->sizes(), 'code');
    }

    public function serviceName(?string $code): ?string
    {
        return $code === null ? null : (collect($this->services)->firstWhere('code', $code)['name'] ?? null);
    }

    /** What the browser gets: no closure, no secret. */
    public function toArray(): array
    {
        return [
            'key'    => $this->key, 'name' => $this->name, 'kind' => $this->kind, 'logo' => $this->logo, 'description' => $this->description, 'help' => $this->help, 'help_url' => $this->helpUrl, 'countries' => array_values($this->countries), 'capabilities' => array_values($this->capabilities), 'requires' => array_values($this->requires),
            'fields' => array_map(fn (Field $field) => $field->toArray(), $this->fields), 'services' => array_values($this->services), 'label_formats' => array_values($this->labelFormats), 'label_sizes' => $this->sizes(), 'has_sandbox' => $this->hasSandbox,
        ];
    }
}
