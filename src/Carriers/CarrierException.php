<?php

namespace Fleetbase\Carriers;

/**
 * A carrier said no, or could not be reached. The message is shown to the person as it is, beside the carrier's
 * name: write it for them ("The postcode 0000 does not exist in Norway."), with what the carrier said and nothing
 * of how it was asked. `context` is for the log only.
 *
 * Anything else a driver throws is reported and shown as "{carrier} could not be reached."
 */
class CarrierException extends \RuntimeException
{
    /** The carrier understood and refused: a bad address, no service there, a booking that cannot be cancelled any more. */
    public const REFUSED = 'refused';
    /** The keys are wrong, or ran out. The account is marked as failing. */
    public const CREDENTIALS = 'credentials';
    /** Down, slow, or over its limit. Trying again later may work. */
    public const UNAVAILABLE = 'unavailable';
    /** The carrier does not do this at all. */
    public const UNSUPPORTED = 'unsupported';
    /** A webhook that is not from the carrier. */
    public const SIGNATURE = 'signature';

    /** Only from `connected()`: the account works, and there is something its owner should know. */
    public const NOTICE = 'notice';

    /** @param array<string, mixed> $context */
    public function __construct(string $message, public readonly string $kind = self::REFUSED, public readonly array $context = [], ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }

    public static function refused(string $message, array $context = []): static
    {
        return new static($message, self::REFUSED, $context);
    }

    public static function credentials(string $message = 'The carrier did not accept these keys.', array $context = []): static
    {
        return new static($message, self::CREDENTIALS, $context);
    }

    public static function unavailable(string $message = 'The carrier did not answer. Try again in a moment.', array $context = [], ?\Throwable $previous = null): static
    {
        return new static($message, self::UNAVAILABLE, $context, $previous);
    }

    public static function unsupported(string $what): static
    {
        return new static("This carrier does not {$what}.", self::UNSUPPORTED);
    }

    public static function signature(string $message = 'The signature does not match.'): static
    {
        return new static($message, self::SIGNATURE);
    }

    public static function notice(string $message): static
    {
        return new static($message, self::NOTICE);
    }

    public function isRetriable(): bool
    {
        return $this->kind === self::UNAVAILABLE;
    }
}
