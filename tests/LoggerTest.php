<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Tests;

use GouveaTech\Logging\Clock\FixedClock;
use GouveaTech\Logging\Contract\FormatterInterface;
use GouveaTech\Logging\Contract\ProcessorInterface;
use GouveaTech\Logging\Exception\LoggingException;
use GouveaTech\Logging\Exception\UnknownChannelException;
use GouveaTech\Logging\Failure\CollectingFailureReporter;
use GouveaTech\Logging\Failure\FailurePolicy;
use GouveaTech\Logging\Handler\FilterHandler;
use GouveaTech\Logging\Handler\InMemoryHandler;
use GouveaTech\Logging\Handler\StreamHandler;
use GouveaTech\Logging\Level;
use GouveaTech\Logging\LogManager;
use GouveaTech\Logging\Logger;
use GouveaTech\Logging\Processor\CallbackProcessor;
use GouveaTech\Logging\Processor\StaticFieldsProcessor;
use GouveaTech\Logging\LogRecord;
use GouveaTech\Logging\Tests\Support\CountingClock;
use GouveaTech\Logging\Tests\Support\SecretAddingProcessor;
use GouveaTech\Logging\Tests\Support\ThrowingHandler;
use GouveaTech\Logging\Tests\Support\ThrowingIsHandling;
use GouveaTech\Logging\Tests\Support\ThrowingProcessor;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use GouveaTech\Logging\Tests\Support\Reads;
use PHPUnit\Framework\TestCase;
use Psr\Log\InvalidArgumentException as PsrInvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\LogLevel;
use RuntimeException;
use Stringable;

final class LoggerTest extends TestCase
{
    use Reads;

    /** @param list<ProcessorInterface> $processors */
    private function logger(InMemoryHandler $memory, array $processors = []): Logger
    {
        return new Logger(
            'app',
            [$memory],
            $processors,
            clock: new FixedClock('2026-12-19T10:00:00.250000+00:00'),
            reporter: new CollectingFailureReporter(),
        );
    }

    public function testItIsAPsr3Logger(): void
    {
        $this->assertInstanceOf(LoggerInterface::class, $this->logger(new InMemoryHandler()));
        $this->assertInstanceOf(LoggerInterface::class, new LogManager(['app' => $this->logger(new InMemoryHandler())], 'app'));
    }

    /** @return iterable<string, array{string, Level}> */
    public static function levels(): iterable
    {
        yield 'emergency' => [LogLevel::EMERGENCY, Level::Emergency];
        yield 'alert' => [LogLevel::ALERT, Level::Alert];
        yield 'critical' => [LogLevel::CRITICAL, Level::Critical];
        yield 'error' => [LogLevel::ERROR, Level::Error];
        yield 'warning' => [LogLevel::WARNING, Level::Warning];
        yield 'notice' => [LogLevel::NOTICE, Level::Notice];
        yield 'info' => [LogLevel::INFO, Level::Info];
        yield 'debug' => [LogLevel::DEBUG, Level::Debug];
    }

    #[DataProvider('levels')]
    public function testEveryPsrLevelMethodAndLogCallReachTheHandlerWithTheRightLevel(string $name, Level $level): void
    {
        $logger = $this->logger($memory = new InMemoryHandler());

        $logger->{$name}('via method');
        $logger->log($name, 'via log');

        $records = $memory->records();
        $this->assertCount(2, $records);
        $this->assertSame($level, $records[0]->level);
        $this->assertSame($level, $records[1]->level);
        $this->assertSame('via method', $records[0]->message);
        $this->assertSame('via log', $records[1]->message);
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidLevels(): iterable
    {
        yield 'unknown' => ['verbose'];
        yield 'uppercase' => ['ERROR'];
        yield 'empty' => [''];
        yield 'int' => [400];
        yield 'null' => [null];
        yield 'array' => [['error']];
        yield 'enum' => [Level::Error];
    }

    #[DataProvider('invalidLevels')]
    public function testAnUnknownLevelThrowsThePsrException(mixed $level): void
    {
        $logger = $this->logger($memory = new InMemoryHandler());

        $this->expectException(PsrInvalidArgumentException::class);
        try {
            $logger->log($level, 'x');
        } finally {
            $this->assertSame([], $memory->records());
        }
    }

    public function testAnUnknownLevelThrowsEvenWhenNoHandlerWouldAcceptIt(): void
    {
        $logger = new Logger('app');

        $this->expectException(PsrInvalidArgumentException::class);
        $logger->log('nonsense', 'x');
    }

    public function testMessagesMayBeStringable(): void
    {
        $logger = $this->logger($memory = new InMemoryHandler());
        $logger->info(new class () implements Stringable {
            public function __toString(): string
            {
                return 'from stringable {x}';
            }
        }, ['x' => 1]);

        $this->assertSame('from stringable 1', $memory->records()[0]->message);
    }

    public function testPlaceholdersAreInterpolatedAndContextIsKept(): void
    {
        $logger = $this->logger($memory = new InMemoryHandler());
        $logger->warning('User {user} paid {amount} ({ok})', ['user' => 'bob', 'amount' => 12.5, 'ok' => true, 'order' => 7]);

        $record = $memory->records()[0];
        $this->assertSame('User bob paid 12.5 (true)', $record->message);
        $this->assertSame(['user' => 'bob', 'amount' => 12.5, 'ok' => true, 'order' => 7], $record->context);
    }

    public function testTheExceptionKeyIsRenderedAsAStructure(): void
    {
        $logger = $this->logger($memory = new InMemoryHandler());
        $logger->error('failed', ['exception' => new RuntimeException('boom', 3)]);

        $exception = $memory->records()[0]->context['exception'] ?? null;
        $this->assertSame(RuntimeException::class, $this->at($exception, 'class'));
        $this->assertSame('boom', $this->at($exception, 'message'));
        $this->assertSame(3, $this->at($exception, 'code'));
    }

    public function testRecordsUseTheInjectedClock(): void
    {
        $logger = $this->logger($memory = new InMemoryHandler());
        $logger->info('tick');

        $this->assertSame('2026-12-19T10:00:00.250000+00:00', $memory->records()[0]->datetime->format('Y-m-d\TH:i:s.uP'));
        $this->assertSame('app', $memory->records()[0]->channel);
    }

    public function testRecordsThatNoHandlerWantsCostNothing(): void
    {
        $clock = new CountingClock();
        $processed = 0;
        $logger = new Logger(
            'app',
            [new InMemoryHandler(Level::Error)],
            [new CallbackProcessor(static function (LogRecord $record) use (&$processed): LogRecord {
                ++$processed;

                return $record;
            })],
            clock: $clock,
        );

        $logger->debug('ignored {x}', ['x' => str_repeat('a', 1_000_000)]);
        $logger->info('ignored');

        $this->assertSame(0, $clock->reads, 'no timestamp for a discarded record');
        $this->assertSame(0, $processed, 'no processor for a discarded record');

        $logger->error('kept');
        $this->assertSame(1, $clock->reads);
        $this->assertSame(1, $processed);
    }

    public function testMultipleHandlersEachApplyTheirOwnLevel(): void
    {
        $all = new InMemoryHandler();
        $errors = new InMemoryHandler(Level::Error);
        $logger = new Logger('app', [$all, $errors], clock: new FixedClock());

        $logger->info('i');
        $logger->critical('c');

        $this->assertCount(2, $all->records());
        $this->assertCount(1, $errors->records());
        $this->assertSame('c', $errors->records()[0]->message);
    }

    public function testChannelsAreIndependentAndSelectable(): void
    {
        $app = new InMemoryHandler();
        $audit = new InMemoryHandler();
        $manager = new LogManager([
            'app' => new Logger('app', [$app]),
            'audit' => new Logger('audit', [$audit]),
        ], 'app');

        $manager->info('default');
        $manager->channel('audit')->notice('who did what');

        $this->assertSame(['default'], array_map(static fn ($r) => $r->message, $app->records()));
        $this->assertSame(['who did what'], array_map(static fn ($r) => $r->message, $audit->records()));
        $this->assertSame('audit', $audit->records()[0]->channel);
        $this->assertTrue($manager->has('audit'));
        $this->assertSame(['app', 'audit'], $manager->channelNames());
    }

    public function testUnknownChannelsAreRejected(): void
    {
        $manager = new LogManager(['app' => new Logger('app')], 'app');

        $this->expectException(UnknownChannelException::class);
        $manager->channel('missing');
    }

    public function testTheDefaultChannelMustExist(): void
    {
        $this->expectException(UnknownChannelException::class);
        new LogManager(['app' => new Logger('app')], 'other');
    }

    public function testChannelNamesAreValidated(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Logger("bad\nchannel");
    }

    public function testBoundContextIsMergedUnderCallContext(): void
    {
        $logger = $this->logger($memory = new InMemoryHandler())->with(['service' => 'billing', 'region' => 'eu']);
        $logger->info('hi {service}', ['region' => 'us']);

        $record = $memory->records()[0];
        $this->assertSame('hi billing', $record->message);
        $this->assertSame(['service' => 'billing', 'region' => 'us'], $record->context);
    }

    public function testProcessorsEnrichExtraAndTheirOutputIsRedacted(): void
    {
        $logger = $this->logger($memory = new InMemoryHandler(), [new StaticFieldsProcessor(['service' => 'api']), new SecretAddingProcessor()]);
        $logger->info('x');

        $extra = $memory->records()[0]->extra;
        $this->assertSame('api', $extra['service']);
        $this->assertSame('[REDACTED]', $extra['[REDACTED]']);
        $this->assertSame('token=[REDACTED]', $extra['note']);
    }

    public function testAFailingProcessorIsReportedAndTheRecordStillArrives(): void
    {
        $reporter = new CollectingFailureReporter();
        $memory = new InMemoryHandler();
        $logger = new Logger('app', [$memory], [new ThrowingProcessor()], reporter: $reporter);

        $logger->info('still delivered');

        $this->assertSame('still delivered', $memory->records()[0]->message);
        $this->assertCount(1, $reporter->failures());
        $this->assertSame('details omitted for confidentiality', $reporter->failures()[0]->reason);
    }

    public function testAFailingHandlerNeverStopsTheOtherHandlers(): void
    {
        $reporter = new CollectingFailureReporter();
        $good = new InMemoryHandler();
        $bad = new ThrowingHandler();
        $logger = new Logger('app', [$bad, $good], reporter: $reporter);

        $logger->error('delivered anyway');

        $this->assertSame(1, $bad->attempts);
        $this->assertCount(1, $good->records());
        $this->assertCount(1, $reporter->failures());
        $this->assertSame('details omitted for confidentiality', $reporter->failures()[0]->reason);
        $this->assertStringContainsString(ThrowingHandler::class, $reporter->failures()[0]->component);
    }

    public function testFailurePolicyThrowIsExplicitAndStillDeliversToEveryHandler(): void
    {
        $good = new InMemoryHandler();
        $logger = new Logger('app', [new ThrowingHandler(), $good], failurePolicy: FailurePolicy::Throw);

        try {
            $logger->error('x');
            $this->fail('expected a LoggingException');
        } catch (LoggingException $exception) {
            $this->assertCount(1, $exception->failures);
            $this->assertStringContainsString('details omitted for confidentiality', $exception->getMessage());
        }
        $this->assertCount(1, $good->records(), 'the healthy handler still received the record');
    }

    public function testFailureMessagesNeverCarryRecordData(): void
    {
        $reporter = new CollectingFailureReporter();
        $logger = new Logger('app', [new ThrowingHandler("write failed for password=hunter2\nforged")], reporter: $reporter);

        $logger->error('record body', ['secret' => 'record-secret']);

        $reason = $reporter->failures()[0]->reason;
        $this->assertStringNotContainsString('hunter2', $reason);
        $this->assertStringNotContainsString("\n", $reason);
        $this->assertStringNotContainsString('record-secret', $reason);
        $this->assertSame('details omitted for confidentiality', $reason);
    }

    public function testProcessorAndFormatterFailureMessagesCannotReachReportsOrThrowPolicy(): void
    {
        $secret = 'failure-canary-processor-4c2a';
        $reporter = new CollectingFailureReporter();
        $memory = new InMemoryHandler();
        $processor = new CallbackProcessor(static function (LogRecord $record) use ($secret): LogRecord {
            throw new RuntimeException($secret);
        });
        $logger = new Logger('app', [$memory], [$processor], reporter: $reporter);
        $logger->error('request failed', ['api_key' => $secret]);

        $failure = $reporter->failures()[0];
        $this->assertStringNotContainsString($secret, $failure->describe());
        $this->assertSame('details omitted for confidentiality', $failure->reason);

        $stream = fopen('php://memory', 'w+');
        $this->assertIsResource($stream);
        $formatter = new class ($secret) implements FormatterInterface {
            public function __construct(private readonly string $secret)
            {
            }

            public function format(LogRecord $record): string
            {
                throw new RuntimeException($this->secret);
            }
        };
        $throwing = new Logger(
            'app',
            [new StreamHandler($stream, formatter: $formatter)],
            failurePolicy: FailurePolicy::Throw,
        );
        try {
            $throwing->error('formatted failure');
            $this->fail('expected a LoggingException');
        } catch (LoggingException $exception) {
            $this->assertStringNotContainsString($secret, $exception->getMessage());
            $this->assertSame('details omitted for confidentiality', $exception->failures[0]->reason);
        } finally {
            fclose($stream);
        }
    }

    public function testAHandlerWhoseLevelCheckFailsIsReported(): void
    {
        $reporter = new CollectingFailureReporter();
        $good = new InMemoryHandler();
        $logger = new Logger('app', [new ThrowingIsHandling(), $good], reporter: $reporter);

        $logger->info('x');

        $this->assertCount(1, $good->records());
        $this->assertCount(1, $reporter->failures());
    }

    public function testAThrowingStringableMessageIsAReportedFailureNotACrash(): void
    {
        $reporter = new CollectingFailureReporter();
        $memory = new InMemoryHandler();
        $logger = new Logger('app', [$memory], reporter: $reporter);

        $logger->info(new class () implements Stringable {
            public function __toString(): string
            {
                throw new RuntimeException('no string for you');
            }
        });

        $this->assertSame([], $memory->records());
        $this->assertCount(1, $reporter->failures());
    }

    public function testAThrowingReporterCannotBreakTheApplication(): void
    {
        $reporter = new class () implements \GouveaTech\Logging\Contract\FailureReporterInterface {
            public function report(array $failures): void
            {
                throw new RuntimeException('reporter down');
            }
        };
        $logger = new Logger('app', [new ThrowingHandler()], reporter: $reporter);

        $logger->error('x');
        $this->addToAssertionCount(1);
    }

    public function testCloseClosesEveryHandlerAndReportsFailures(): void
    {
        $reporter = new CollectingFailureReporter();
        $logger = new Logger('app', [new ThrowingHandler()], reporter: $reporter);

        $logger->close();

        $this->assertSame('details omitted for confidentiality', $reporter->failures()[0]->reason);
    }

    public function testFilterHandlerBandsAndPredicate(): void
    {
        $inner = new InMemoryHandler();
        $band = new FilterHandler($inner, Level::Warning, Level::Error, static fn (LogRecord $r): bool => !str_contains($r->message, 'skip'));
        $logger = new Logger('app', [$band]);

        $logger->info('too low');
        $logger->warning('in band');
        $logger->error('in band too');
        $logger->critical('too high');
        $logger->error('skip me');

        $this->assertSame(['in band', 'in band too'], array_map(static fn ($r) => $r->message, $inner->records()));
    }

    public function testInvalidFilterBandIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new FilterHandler(new InMemoryHandler(), Level::Error, Level::Debug);
    }

    public function testInMemoryHandlerIsBounded(): void
    {
        $memory = new InMemoryHandler(Level::Debug, 3);
        $logger = new Logger('app', [$memory]);
        foreach (range(1, 5) as $i) {
            $logger->info('m' . $i);
        }

        $this->assertSame(['m3', 'm4', 'm5'], array_map(static fn ($r) => $r->message, $memory->records()));
        $this->assertSame(2, $memory->dropped());
        $this->assertTrue($memory->hasRecord(Level::Info, 'm5'));
        $this->assertFalse($memory->hasRecord(Level::Error));
        $memory->clear();
        $this->assertSame([], $memory->records());
    }

    public function testHandlersAndProcessorsAreTypeChecked(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Logger('app', ['not a handler']);
    }

    public function testLoggerCopiesDoNotChangeTheOriginal(): void
    {
        $base = $this->logger($memory = new InMemoryHandler());
        $child = $base->with(['a' => 1])->withChannel('child')->withTenant('acme')->withHandler(new InMemoryHandler());

        $base->info('base');
        $child->info('child');

        $this->assertSame('app', $base->channel());
        $this->assertSame('child', $child->channel());
        $this->assertSame([], $memory->records()[0]->context);
        $this->assertSame([], $memory->records()[0]->extra);
        $this->assertSame(['tenant_id' => 'acme'], $memory->records()[1]->extra);
    }
}
