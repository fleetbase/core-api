<?php

namespace Fleetbase\Carriers;

/** What a carrier thinks of an address. */
final class AddressCheck
{
    /**
     * @param string[] $messages   what is wrong with it, or what was changed
     * @param ?Address $suggestion the address as the carrier would write it
     */
    public function __construct(public readonly bool $isValid, public readonly array $messages = [], public readonly ?Address $suggestion = null)
    {
    }
}
