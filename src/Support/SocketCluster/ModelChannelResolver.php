<?php

namespace Fleetbase\Support\SocketCluster;

use Fleetbase\Contracts\SocketChannelResolver;

/**
 * Authorizes channels named after a model's uuid or public_id.
 *
 * Created by SocketChannelRegistry::registerModel(); see there for the rules.
 */
class ModelChannelResolver implements SocketChannelResolver
{
    /**
     * @var callable|null
     */
    protected $narrow;

    /**
     * With $narrowUsers, a user principal needs both the company match and $narrow's consent,
     * as for channels that belong to the people taking part rather than to the whole company.
     */
    public function __construct(protected string $modelClass, ?callable $narrow = null, protected bool $narrowUsers = false)
    {
        $this->narrow = $narrow;
    }

    public function authorize(SocketPrincipal $principal, string $id, string $channel): bool
    {
        $narrowed = $principal->kind === 'driver' || $principal->kind === 'customer';

        if (!$principal->isCompanyScoped() && !$narrowed) {
            return false;
        }

        $model = static::find($this->modelClass, $id, $principal);

        if ($model === null) {
            return false;
        }

        if ($principal->isCompanyScoped()) {
            if ($principal->cid === null || $model->company_uuid !== $principal->cid) {
                return false;
            }

            return $principal->kind !== 'user' || !$this->narrowUsers || $this->narrowed($principal, $model);
        }

        return $this->narrowed($principal, $model);
    }

    /**
     * Whether $narrow lets the principal follow the model; without $narrow, never.
     */
    protected function narrowed(SocketPrincipal $principal, object $model): bool
    {
        return $this->narrow !== null && (bool) call_user_func($this->narrow, $principal, $model);
    }

    /**
     * Find a model by uuid or public_id in the principal's environment (sandbox for test).
     *
     * Relations a model always eager loads are skipped: authorization only reads its own columns.
     */
    public static function find(string $modelClass, string $id, SocketPrincipal $principal): ?object
    {
        return $modelClass::on(static::connection($principal))
            ->setEagerLoads([])
            ->where(function ($query) use ($id) {
                $query->where('uuid', $id)->orWhere('public_id', $id);
            })
            ->first();
    }

    /**
     * The database connection for the principal's environment; null means the default one.
     */
    public static function connection(SocketPrincipal $principal): ?string
    {
        return $principal->env === 'test' ? 'sandbox' : null;
    }
}
