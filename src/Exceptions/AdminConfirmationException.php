<?php

namespace Fleetbase\Exceptions;

/**
 * A system admin re-confirm (AdminConfirmation) that cannot go ahead. The code is the HTTP
 * status to answer with; `reason` is a short machine-readable key.
 */
class AdminConfirmationException extends \RuntimeException
{
    public function __construct(string $message, int $status = 422, public readonly string $reason = 'invalid')
    {
        parent::__construct($message, $status);
    }

    public function status(): int
    {
        return $this->getCode() ?: 422;
    }
}
