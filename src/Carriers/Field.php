<?php

namespace Fleetbase\Carriers;

/**
 * One field of the form an organization fills in to connect a carrier: a key, a secret, an account number, a
 * region, a switch. Fleetbase draws the form from these, keeps every value encrypted, and never sends a `secret`
 * back to the browser.
 *
 *     Field::text('account_number', 'Account number')->required()->help('Nine digits, on your invoice.'),
 *     Field::secret('api_secret', 'API secret')->required(),
 *     Field::select('region', 'Region', ['eu' => 'Europe', 'ap' => 'Asia Pacific'])->default('eu'),
 *     Field::toggle('insure', 'Insure every parcel'),
 */
final class Field
{
    public const TEXT   = 'text';
    public const SECRET = 'secret';
    public const SELECT = 'select';
    public const TOGGLE = 'toggle';
    public const NUMBER = 'number';

    public bool $isRequired     = false;
    public ?string $help        = null;
    public ?string $placeholder = null;
    public mixed $default       = null;

    /** @param array<string, string> $options value → label, for a select */
    private function __construct(public readonly string $key, public readonly string $label, public readonly string $type, public readonly array $options = [])
    {
    }

    public static function text(string $key, string $label): self
    {
        return new self($key, $label, self::TEXT);
    }

    /** Kept encrypted like the rest, and never shown again once it is saved. */
    public static function secret(string $key, string $label): self
    {
        return new self($key, $label, self::SECRET);
    }

    /** @param array<string, string> $options value → label */
    public static function select(string $key, string $label, array $options): self
    {
        return new self($key, $label, self::SELECT, $options);
    }

    public static function toggle(string $key, string $label): self
    {
        return new self($key, $label, self::TOGGLE);
    }

    public static function number(string $key, string $label): self
    {
        return new self($key, $label, self::NUMBER);
    }

    public function required(bool $isRequired = true): self
    {
        $this->isRequired = $isRequired;

        return $this;
    }

    public function help(string $help): self
    {
        $this->help = $help;

        return $this;
    }

    public function placeholder(string $placeholder): self
    {
        $this->placeholder = $placeholder;

        return $this;
    }

    public function default(mixed $value): self
    {
        $this->default = $value;

        return $this;
    }

    public function isSecret(): bool
    {
        return $this->type === self::SECRET;
    }

    public function toArray(): array
    {
        return ['key' => $this->key, 'label' => $this->label, 'type' => $this->type, 'required' => $this->isRequired, 'help' => $this->help, 'placeholder' => $this->placeholder, 'default' => $this->default, 'options' => collect($this->options)->map(fn ($label, $value) => ['value' => (string) $value, 'label' => (string) $label])->values()->all()];
    }
}
