<?php

namespace Fleetbase\Exceptions;

/**
 * SafeRemoteFetch refused or could not complete a download of a user-supplied URL.
 *
 * The message says exactly why (blocked address, too many redirects, too large,
 * not an image, upstream HTTP status). `status()` carries the upstream HTTP status
 * when the refusal is an unsuccessful response, otherwise null.
 */
class RemoteFetchException extends \RuntimeException
{
    public function __construct(string $message, protected ?int $status = null)
    {
        parent::__construct($message);
    }

    public static function refused(string $message): static
    {
        return new static($message);
    }

    public static function httpStatus(int $status): static
    {
        return new static('The remote server answered with HTTP status ' . $status . '.', $status);
    }

    public function status(): ?int
    {
        return $this->status;
    }
}
