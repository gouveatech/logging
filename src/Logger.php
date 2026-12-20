<?php

declare(strict_types=1);

namespace GouveaTech\Logging;

use GouveaTech\Logging\Clock\ClockInterface;
use GouveaTech\Logging\Clock\SystemClock;
use GouveaTech\Logging\Contract\FailureReporterInterface;
use GouveaTech\Logging\Contract\HandlerInterface;
use GouveaTech\Logging\Contract\ProcessorInterface;
use GouveaTech\Logging\Correlation\CorrelationId;
use GouveaTech\Logging\Exception\LoggingException;
use GouveaTech\Logging\Failure\FailurePolicy;
use GouveaTech\Logging\Failure\HandlerFailure;
use GouveaTech\Logging\Failure\StderrFailureReporter;
use GouveaTech\Logging\Internal\FailureFactory;
use GouveaTech\Logging\Redaction\Redactor;
use InvalidArgumentException;
use Psr\Log\AbstractLogger;
use Stringable;
use Throwable;

/**
 * PSR-3 logger.
 *
 * Pipeline for an accepted record: validate level, skip when no handler wants it, interpolate, run processors,
 * apply the scope fields, redact, deliver to every interested handler. Redaction is the last step before
 * delivery, so processors' additions are covered and no handler ever sees unredacted data.
 *
 * The logger is immutable and holds no static state. with*() methods return a copy that shares the same
 * handlers, so build one logger per request, job or tenant from a long-lived base logger:
 *
 *     $requestLogger = $base->withCorrelationId($id)->withTenant('acme');
 *
 * Two requests (or Fibers, or workers) using different copies can never see each other's scope fields.
 */
final class Logger extends AbstractLogger
{
    /** @var list<HandlerInterface> */
    private array $handlers;
    /** @var list<ProcessorInterface> */
    private array $processors;
    private Redactor $redactor;
    private ClockInterface $clock;
    private FailureReporterInterface $reporter;

    /**
     * @param array<array-key, mixed> $handlers   {@see HandlerInterface} instances
     * @param array<array-key, mixed> $processors {@see ProcessorInterface} instances
     * @param array<array-key, mixed> $context    default context merged under each call's own context
     * @param array<string, mixed>    $scope      fields forced into "extra" that nothing downstream can override
     */
    public function __construct(
        private readonly string $channel,
        array $handlers = [],
        array $processors = [],
        ?Redactor $redactor = null,
        ?ClockInterface $clock = null,
        private readonly FailurePolicy $failurePolicy = FailurePolicy::Report,
        ?FailureReporterInterface $reporter = null,
        private readonly array $context = [],
        private readonly array $scope = [],
    ) {
        if (preg_match('/^[A-Za-z0-9_.\-]{1,64}$/D', $channel) !== 1) {
            throw new InvalidArgumentException('A channel name uses 1 to 64 letters, digits, dots, underscores or hyphens.');
        }
        $this->handlers = [];
        foreach ($handlers as $handler) {
            if (!$handler instanceof HandlerInterface) {
                throw new InvalidArgumentException('Every handler must implement HandlerInterface.');
            }
            $this->handlers[] = $handler;
        }
        $this->processors = [];
        foreach ($processors as $processor) {
            if (!$processor instanceof ProcessorInterface) {
                throw new InvalidArgumentException('Every processor must implement ProcessorInterface.');
            }
            $this->processors[] = $processor;
        }
        $this->redactor = $redactor ?? Redactor::default();
        $this->clock = $clock ?? new SystemClock();
        $this->reporter = $reporter ?? new StderrFailureReporter();
    }

    public function channel(): string
    {
        return $this->channel;
    }

    /**
     * @param mixed                   $level   one of the PSR-3 level strings
     * @param array<array-key, mixed> $context
     *
     * @throws \Psr\Log\InvalidArgumentException for an unknown level
     * @throws Exception\LoggingException         only with {@see FailurePolicy::Throw}
     */
    public function log($level, string|Stringable $message, array $context = []): void
    {
        $severity = Level::fromPsr($level);

        $failures = [];
        $active = [];
        foreach ($this->handlers as $handler) {
            try {
                if ($handler->isHandling($severity)) {
                    $active[] = $handler;
                }
            } catch (Throwable $error) {
                $failures[] = FailureFactory::from(get_debug_type($handler), $error);
            }
        }

        if ($active === [] && $failures === []) {
            return; // nothing wants this level: no clock read, no interpolation, no redaction
        }

        $record = $active === [] ? null : $this->prepare($severity, $message, $context, $failures);
        if ($record !== null) {
            foreach ($active as $handler) {
                try {
                    $handler->handle($record);
                } catch (Throwable $error) {
                    $failures[] = FailureFactory::from(get_debug_type($handler), $error);
                }
            }
        }

        if ($failures !== []) {
            $this->fail($failures);
        }
    }

    /**
     * Returns a copy whose calls start from these context values (a call's own context wins on conflicts).
     *
     * @param array<array-key, mixed> $context
     */
    public function with(array $context): self
    {
        return $this->copy(context: array_replace($this->context, $context));
    }

    /** Returns a copy writing to another channel name with the same handlers. */
    public function withChannel(string $channel): self
    {
        return $this->copy(channel: $channel);
    }

    /**
     * Returns a copy that stamps `tenant_id` into the record's extra. The value is operator-supplied, validated
     * (1 to 128 letters, digits, dots, underscores, colons or hyphens) and cannot be overridden by call context
     * or processors, so one tenant's records can never claim another tenant's identifier.
     */
    public function withTenant(string $tenantId): self
    {
        if (preg_match('/^[A-Za-z0-9._:\-]{1,128}$/D', $tenantId) !== 1) {
            throw new InvalidArgumentException('Tenant identifier uses 1 to 128 letters, digits, dots, underscores, colons or hyphens.');
        }

        return $this->withScope(['tenant_id' => $tenantId]);
    }

    /** Returns a copy that stamps `correlation_id` into the record's extra. */
    public function withCorrelationId(CorrelationId|string $id): self
    {
        $id = $id instanceof CorrelationId ? $id : CorrelationId::fromString($id);

        return $this->withScope(['correlation_id' => $id->value]);
    }

    /**
     * Returns a copy with fields forced into "extra". Values must be scalar or null and keys simple names.
     *
     * @param array<array-key, mixed> $fields
     */
    public function withScope(array $fields): self
    {
        $checked = [];
        foreach ($fields as $key => $value) {
            if (!is_string($key) || preg_match('/^[A-Za-z0-9_.\-]{1,64}$/D', $key) !== 1) {
                throw new InvalidArgumentException('Scope field names use 1 to 64 letters, digits, dots, underscores or hyphens.');
            }
            if ($value !== null && !is_scalar($value)) {
                throw new InvalidArgumentException('Scope field values must be scalars or null.');
            }
            $checked[$key] = $value;
        }

        return $this->copy(scope: array_replace($this->scope, $checked));
    }

    /** Returns a copy with an additional handler. */
    public function withHandler(HandlerInterface $handler): self
    {
        return $this->copy(handlers: [...$this->handlers, $handler]);
    }

    /** Returns a copy with an additional processor, run after the existing ones. */
    public function withProcessor(ProcessorInterface $processor): self
    {
        return $this->copy(processors: [...$this->processors, $processor]);
    }

    /** Closes every handler. Call it when a long-running worker shuts down. */
    public function close(): void
    {
        $failures = [];
        foreach ($this->handlers as $handler) {
            try {
                $handler->close();
            } catch (Throwable $error) {
                $failures[] = FailureFactory::from(get_debug_type($handler), $error);
            }
        }
        if ($failures !== []) {
            $this->fail($failures);
        }
    }

    /**
     * @param array<array-key, mixed> $context
     * @param list<HandlerFailure>    $failures
     */
    private function prepare(Level $level, string|Stringable $message, array $context, array &$failures): ?LogRecord
    {
        try {
            $context = array_replace($this->context, $context);
            $text = $this->redactor->interpolate((string) $message, $context);
            $identity = new LogRecord($this->clock->now(), $this->channel, $level, $text, $context);
            $record = $identity;
        } catch (Throwable $error) {
            $failures[] = FailureFactory::from('logger', $error);

            return null;
        }

        foreach ($this->processors as $processor) {
            try {
                $record = $processor->process($record);
            } catch (Throwable $error) {
                $failures[] = FailureFactory::from(get_debug_type($processor), $error);
            }
        }

        try {
            $redacted = $this->redactor->redactRecord(
                $record->message,
                $record->context,
                array_replace($record->extra, $this->scope),
            );

            return new LogRecord(
                $identity->datetime,
                $identity->channel,
                $identity->level,
                $redacted['message'],
                $redacted['context'],
                $redacted['extra'],
            );
        } catch (Throwable $error) {
            // Fail closed: a record that could not be redacted is not delivered anywhere.
            $failures[] = FailureFactory::from('redactor', $error);

            return null;
        }
    }

    /** @param list<HandlerFailure> $failures */
    private function fail(array $failures): void
    {
        if ($this->failurePolicy === FailurePolicy::Throw) {
            throw new LoggingException($failures);
        }
        try {
            $this->reporter->report($failures);
        } catch (Throwable) {
            // The reporter is the last resort; there is nowhere left to report its own failure.
        }
    }

    /**
     * @param list<HandlerInterface>|null   $handlers
     * @param list<ProcessorInterface>|null $processors
     * @param array<array-key, mixed>|null  $context
     * @param array<string, mixed>|null     $scope
     */
    private function copy(
        ?string $channel = null,
        ?array $handlers = null,
        ?array $processors = null,
        ?array $context = null,
        ?array $scope = null,
    ): self {
        return new self(
            $channel ?? $this->channel,
            $handlers ?? $this->handlers,
            $processors ?? $this->processors,
            $this->redactor,
            $this->clock,
            $this->failurePolicy,
            $this->reporter,
            $context ?? $this->context,
            $scope ?? $this->scope,
        );
    }
}
