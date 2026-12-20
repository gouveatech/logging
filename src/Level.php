<?php

declare(strict_types=1);

namespace GouveaTech\Logging;

use Psr\Log\InvalidArgumentException;
use Psr\Log\LogLevel;

/** The eight RFC 5424 / PSR-3 severities, ordered from least to most severe. */
enum Level: int
{
    case Debug = 100;
    case Info = 200;
    case Notice = 250;
    case Warning = 300;
    case Error = 400;
    case Critical = 500;
    case Alert = 550;
    case Emergency = 600;

    /**
     * Resolves a PSR-3 level name. Only the exact lower-case PSR-3 constants are valid, as PSR-3 requires an
     * InvalidArgumentException for any undefined level.
     */
    public static function fromPsr(mixed $level): self
    {
        if (!is_string($level)) {
            throw new InvalidArgumentException('Log level must be one of the PSR-3 level strings.');
        }

        return match ($level) {
            LogLevel::DEBUG => self::Debug,
            LogLevel::INFO => self::Info,
            LogLevel::NOTICE => self::Notice,
            LogLevel::WARNING => self::Warning,
            LogLevel::ERROR => self::Error,
            LogLevel::CRITICAL => self::Critical,
            LogLevel::ALERT => self::Alert,
            LogLevel::EMERGENCY => self::Emergency,
            default => throw new InvalidArgumentException('Unknown log level.'),
        };
    }

    /** The PSR-3 level name, for example "warning". */
    public function psr(): string
    {
        return match ($this) {
            self::Debug => LogLevel::DEBUG,
            self::Info => LogLevel::INFO,
            self::Notice => LogLevel::NOTICE,
            self::Warning => LogLevel::WARNING,
            self::Error => LogLevel::ERROR,
            self::Critical => LogLevel::CRITICAL,
            self::Alert => LogLevel::ALERT,
            self::Emergency => LogLevel::EMERGENCY,
        };
    }

    public function isAtLeast(self $minimum): bool
    {
        return $this->value >= $minimum->value;
    }
}
