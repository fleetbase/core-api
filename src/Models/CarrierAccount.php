<?php

namespace Fleetbase\Models;

use Fleetbase\Casts\Json;
use Fleetbase\Traits\HasPublicId;
use Fleetbase\Traits\HasUuid;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Crypt;

/**
 * An organization's connection to a carrier that an extension brought. It is connected once and used by every
 * module that books with carriers. The values of its connection form are kept encrypted in `credentials` and leave
 * the server to nobody: see Fleetbase\Carriers\Accounts.
 *
 * `status`: untested, connected or failed, with what the carrier said in `status_message`.
 * `credentials_source`: the id of credentials kept elsewhere that it uses in place of its own.
 * `modules`: what each module keeps about the account, by module key: `{"pallet": {"is_on": true, "is_default": true}}`.
 * A module that is not named uses the account, with nothing of its own.
 *
 * @property ?string                     $uuid
 * @property ?string                     $public_id
 * @property ?string                     $company_uuid
 * @property ?string                     $carrier
 * @property ?string                     $name
 * @property ?string                     $credentials
 * @property ?string                     $credentials_source
 * @property ?array                      $options
 * @property ?array                      $modules
 * @property bool                        $is_sandbox
 * @property bool                        $is_enabled
 * @property ?string                     $status
 * @property ?string                     $status_message
 * @property ?\Illuminate\Support\Carbon $tested_at
 * @property ?array                      $meta
 */
class CarrierAccount extends Model
{
    use HasUuid;
    use HasPublicId;
    use SoftDeletes;

    protected $table = 'carrier_accounts';

    protected $publicIdType = 'carrier_account';

    protected $fillable = ['company_uuid', 'carrier', 'name', 'credentials', 'credentials_source', 'options', 'modules', 'is_sandbox', 'is_enabled', 'status', 'status_message', 'tested_at', 'created_by_uuid', 'meta'];

    protected $hidden = ['credentials'];

    protected $casts = ['options' => Json::class, 'modules' => Json::class, 'meta' => Json::class, 'is_sandbox' => 'boolean', 'is_enabled' => 'boolean', 'tested_at' => 'datetime'];

    /** The connection form's values. Unreadable (another app key) is the same as none: the account then asks for them again. */
    public function secrets(): array
    {
        if (!$this->credentials) {
            return [];
        }
        try {
            $values = json_decode(Crypt::decryptString($this->credentials), true);
        } catch (\Throwable) {
            return [];
        }

        return is_array($values) ? $values : [];
    }

    public function keep(array $values): static
    {
        $this->credentials = Crypt::encryptString(json_encode($values));

        return $this;
    }

    /** What a module keeps about this account. */
    public function settings(string $module): array
    {
        return (array) data_get($this->modules, $module, []);
    }

    public function setting(string $module, string $key, mixed $default = null): mixed
    {
        return data_get($this->settings($module), $key, $default);
    }

    /** Merges into what a module keeps; a null value takes the key away. */
    public function configure(string $module, array $settings): static
    {
        $all           = (array) $this->modules;
        $all[$module]  = array_filter(array_merge($this->settings($module), $settings), fn ($value) => $value !== null);
        $this->modules = $all;

        return $this;
    }

    /** Whether a module uses the account: it does unless it was switched off for it. */
    public function isOnFor(string $module): bool
    {
        return (bool) $this->is_enabled && $this->setting($module, 'is_on', true) !== false;
    }
}
