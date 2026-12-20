<?php

declare(strict_types=1);

namespace GouveaTech\Logging;

use GouveaTech\Logging\Exception\UnknownChannelException;
use InvalidArgumentException;
use Psr\Log\AbstractLogger;
use Stringable;

/**
 * An immutable set of named channels (for example "app", "security", "audit"), each a {@see Logger} with its own
 * handlers, level thresholds and formatters. As a PSR-3 logger itself it forwards to the default channel.
 */
final class LogManager extends AbstractLogger
{
    /** @var array<string, Logger> */
    private array $channels;

    /** @param array<array-key, mixed> $channels map of channel name to {@see Logger} */
    public function __construct(array $channels, private readonly string $defaultChannel)
    {
        $checked = [];
        foreach ($channels as $name => $logger) {
            if (!$logger instanceof Logger) {
                throw new InvalidArgumentException('Channels must be a map of channel name to Logger.');
            }
            $checked[(string) $name] = $logger;
        }
        if (!isset($checked[$defaultChannel])) {
            throw new UnknownChannelException('The default channel is not among the configured channels.');
        }
        $this->channels = $checked;
    }

    public function channel(?string $name = null): Logger
    {
        $name ??= $this->defaultChannel;

        return $this->channels[$name] ?? throw new UnknownChannelException('Unknown logging channel.');
    }

    public function has(string $name): bool
    {
        return isset($this->channels[$name]);
    }

    /** @return list<string> */
    public function channelNames(): array
    {
        return array_map('strval', array_keys($this->channels));
    }

    /** Returns a copy with one channel added or replaced. */
    public function withChannel(string $name, Logger $logger): self
    {
        return new self([...$this->channels, $name => $logger], $this->defaultChannel);
    }

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->channel()->log($level, $message, $context);
    }

    public function close(): void
    {
        foreach ($this->channels as $logger) {
            $logger->close();
        }
    }
}
