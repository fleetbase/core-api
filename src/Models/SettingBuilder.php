<?php

namespace Fleetbase\Models;

use Fleetbase\Support\EnvironmentMapper;
use Illuminate\Database\Eloquent\Builder;

/**
 * Eloquent builder for settings that retires the cached settings config after bulk writes.
 *
 * Writes through a model fire `saved`/`deleted`, which Setting handles; writes
 * through the query (`Setting::where(...)->delete()`, `update()`, `upsert()`,
 * inserts) fire none, so they advance the settings version here instead.
 */
class SettingBuilder extends Builder
{
    /**
     * Query builder write methods Eloquent passes through without model events.
     *
     * @var string[]
     */
    protected const PASSTHRU_WRITES = ['insert', 'insertOrIgnore', 'insertGetId', 'insertUsing', 'insertOrIgnoreUsing'];

    public function update(array $values)
    {
        return $this->afterWrite(parent::update($values));
    }

    public function upsert(array $values, $uniqueBy, $update = null)
    {
        return $this->afterWrite(parent::upsert($values, $uniqueBy, $update));
    }

    public function delete()
    {
        return $this->afterWrite(parent::delete());
    }

    public function forceDelete()
    {
        return $this->afterWrite(parent::forceDelete());
    }

    public function increment($column, $amount = 1, array $extra = [])
    {
        return $this->afterWrite(parent::increment($column, $amount, $extra));
    }

    public function decrement($column, $amount = 1, array $extra = [])
    {
        return $this->afterWrite(parent::decrement($column, $amount, $extra));
    }

    public function __call($method, $parameters)
    {
        $result = parent::__call($method, $parameters);

        return in_array($method, static::PASSTHRU_WRITES, true) ? $this->afterWrite($result) : $result;
    }

    protected function afterWrite($result)
    {
        EnvironmentMapper::bumpSettingsVersion($this->getModel()->getConnectionName());

        return $result;
    }
}
