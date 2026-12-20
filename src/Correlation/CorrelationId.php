<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Correlation;

use InvalidArgumentException;

/**
 * An identifier tying together every record of one request, job or message.
 *
 * Identifiers received from outside (an `X-Request-Id` header, a queue message) are untrusted: only 8 to 64
 * letters, digits, dots, underscores, hyphens or colons are accepted, which excludes whitespace, quotes and any
 * control character. {@see self::fromUntrusted()} replaces anything else with a fresh random identifier.
 */
final class CorrelationId
{
    private function __construct(public readonly string $value)
    {
    }

    public static function generate(): self
    {
        return new self(bin2hex(random_bytes(16)));
    }

    /** @throws InvalidArgumentException when the value does not have the accepted shape */
    public static function fromString(string $value): self
    {
        if (preg_match('/^[A-Za-z0-9._:\-]{8,64}$/D', $value) !== 1) {
            throw new InvalidArgumentException('A correlation id uses 8 to 64 letters, digits, dots, underscores, colons or hyphens.');
        }

        return new self($value);
    }

    /** Accepts a client supplied value only if it has the accepted shape; otherwise generates a new identifier. */
    public static function fromUntrusted(?string $value): self
    {
        if ($value !== null && preg_match('/^[A-Za-z0-9._:\-]{8,64}$/D', $value) === 1) {
            return new self($value);
        }

        return self::generate();
    }
}
