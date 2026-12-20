<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Tests\Integration;

use Fiber;
use GouveaTech\Logging\Clock\FixedClock;
use GouveaTech\Logging\Correlation\CorrelationId;
use GouveaTech\Logging\Handler\FilterHandler;
use GouveaTech\Logging\Formatter\JsonFormatter;
use GouveaTech\Logging\Formatter\TextFormatter;
use GouveaTech\Logging\Handler\FileHandler;
use GouveaTech\Logging\Handler\InMemoryHandler;
use GouveaTech\Logging\Handler\LogDirectory;
use GouveaTech\Logging\Handler\StreamHandler;
use GouveaTech\Logging\Level;
use GouveaTech\Logging\LogRecord;
use GouveaTech\Logging\Logger;
use GouveaTech\Logging\Processor\CallbackProcessor;
use GouveaTech\Logging\Redaction\Redactor;
use GouveaTech\Logging\Tests\Support\Reads;
use GouveaTech\Logging\Tests\Support\SecretAddingProcessor;
use GouveaTech\Logging\Tests\Support\TempDirectory;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class IsolationAndSecurityTest extends TestCase
{
    use TempDirectory;
    use Reads;

    protected function tearDown(): void
    {
        $this->removeTemp();
    }

    public function testTwoTenantsSharingOneBaseLoggerNeverSeeEachOthersScope(): void
    {
        $memory = new InMemoryHandler();
        $base = new Logger('app', [$memory]);
        $acme = $base->withTenant('acme')->withCorrelationId('acme-request-0001');
        $globex = $base->withTenant('globex')->withCorrelationId('globex-request-0001');

        $acme->info('a1');
        $globex->info('g1');
        $acme->info('a2');
        $base->info('plain');

        $byMessage = [];
        foreach ($memory->records() as $record) {
            $byMessage[$record->message] = $record->extra;
        }
        $this->assertSame(['tenant_id' => 'acme', 'correlation_id' => 'acme-request-0001'], $byMessage['a1']);
        $this->assertSame(['tenant_id' => 'globex', 'correlation_id' => 'globex-request-0001'], $byMessage['g1']);
        $this->assertSame($byMessage['a1'], $byMessage['a2']);
        $this->assertSame([], $byMessage['plain']);
    }

    public function testFibersInterleavingTenantsKeepTheirOwnScope(): void
    {
        $memory = new InMemoryHandler();
        $base = new Logger('app', [$memory]);

        $work = static function (string $tenant, int $steps) use ($base): void {
            $logger = $base->withTenant($tenant);
            for ($i = 1; $i <= $steps; ++$i) {
                $logger->info("$tenant step $i");
                Fiber::suspend();
            }
        };
        $fibers = [new Fiber($work), new Fiber($work), new Fiber($work)];
        $tenants = ['t-one', 't-two', 't-three'];
        foreach ($fibers as $index => $fiber) {
            $fiber->start($tenants[$index], 4);
        }
        for ($round = 0; $round < 4; ++$round) {
            foreach ($fibers as $fiber) {
                if (!$fiber->isTerminated()) {
                    $fiber->resume();
                }
            }
        }

        $this->assertCount(12, $memory->records());
        foreach ($memory->records() as $record) {
            $this->assertStringStartsWith($this->atString($record->extra, 'tenant_id') . ' step', $record->message);
        }
    }

    public function testALongLivedWorkerLoopDoesNotAccumulateStateBetweenJobs(): void
    {
        $memory = new InMemoryHandler();
        $base = new Logger('worker', [$memory]);
        foreach (['job-a' => 'tenant-a', 'job-b' => 'tenant-b', 'job-c' => null] as $job => $tenant) {
            $logger = $base->with(['job' => $job]);
            if ($tenant !== null) {
                $logger = $logger->withTenant($tenant);
            }
            $logger->info('running');
        }

        [$a, $b, $c] = $memory->records();
        $this->assertSame(['job' => 'job-a'], $a->context);
        $this->assertSame(['tenant_id' => 'tenant-a'], $a->extra);
        $this->assertSame(['tenant_id' => 'tenant-b'], $b->extra);
        $this->assertSame(['job' => 'job-c'], $c->context);
        $this->assertSame([], $c->extra, 'the job without a tenant carries no tenant from earlier jobs');
    }

    public function testScopeFieldsCannotBeForgedThroughContextOrProcessors(): void
    {
        $memory = new InMemoryHandler();
        $logger = (new Logger('app', [$memory], [new SecretAddingProcessor()]))->withTenant('acme');

        $logger->info('x', ['tenant_id' => 'globex', 'extra' => ['tenant_id' => 'globex']]);

        $record = $memory->records()[0];
        $this->assertSame('acme', $record->extra['tenant_id'], 'the processor tried "spoofed"; the scope wins');
        $this->assertSame('globex', $record->context['tenant_id'], 'caller data stays in context and cannot reach extra');
    }

    public function testProcessorCannotReplaceLoggerIdentityOrTrustedScope(): void
    {
        $memory = new InMemoryHandler();
        $filtered = new FilterHandler($memory, Level::Error);
        $processor = new CallbackProcessor(static fn (LogRecord $record): LogRecord => new LogRecord(
            $record->datetime->modify('-1 day'),
            'spoofed-channel',
            Level::Debug,
            $record->message,
            $record->context,
            ['tenant_id' => 'globex', 'correlation_id' => 'spoofed-request'],
        ));
        $logger = (new Logger('audit', [$filtered], [$processor], clock: new FixedClock('2026-12-20T12:00:00+00:00')))
            ->withTenant('acme')
            ->withCorrelationId('request-0000001');

        $logger->error('audit event');

        $this->assertCount(1, $memory->records(), 'the processor cannot downgrade a selected error below the handler filter');
        $record = $memory->records()[0];
        $this->assertSame('audit', $record->channel);
        $this->assertSame(Level::Error, $record->level);
        $this->assertSame('2026-12-20T12:00:00.000000+00:00', $record->datetime->format('Y-m-d\TH:i:s.uP'));
        $this->assertSame('acme', $record->extra['tenant_id']);
        $this->assertSame('request-0000001', $record->extra['correlation_id']);
    }

    /** @return iterable<string, array{string}> */
    public static function badIdentifiers(): iterable
    {
        yield 'newline' => ["acme\nFORGED"];
        yield 'crlf' => ["acme\r\n"];
        yield 'space' => ['ac me'];
        yield 'quote' => ['ac"me'];
        yield 'empty' => [''];
        yield 'too long' => [str_repeat('a', 129)];
        yield 'json' => ['{"a":1}'];
        yield 'unicode' => ['acmé'];
    }

    #[DataProvider('badIdentifiers')]
    public function testTenantIdentifiersFromOutsideAreValidated(string $tenant): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new Logger('app'))->withTenant($tenant);
    }

    public function testCorrelationIdsAreValidatedAndUntrustedInputIsReplaced(): void
    {
        $generated = CorrelationId::generate();
        $this->assertSame(1, preg_match('/^[0-9a-f]{32}$/', $generated->value));
        $this->assertNotSame($generated->value, CorrelationId::generate()->value);
        $this->assertSame('req-12345678', CorrelationId::fromUntrusted('req-12345678')->value);

        foreach ([null, '', 'short', "id-12345678\nX-Injected: 1", str_repeat('a', 65), 'with space 1234', '<script>12345'] as $hostile) {
            $id = CorrelationId::fromUntrusted($hostile);
            $this->assertSame(1, preg_match('/^[0-9a-f]{32}$/', $id->value), 'replaced by a fresh identifier');
        }

        $this->expectException(InvalidArgumentException::class);
        CorrelationId::fromString("bad\nid-123456");
    }

    public function testNoSecretReachesAnyDestinationInAnyFormat(): void
    {
        $directory = $this->makeTemp();
        $stream = fopen('php://memory', 'r+b');
        $this->assertIsResource($stream);
        $memory = new InMemoryHandler();
        $logger = new Logger('app', [
            $memory,
            new FileHandler(LogDirectory::at($directory), 'text.log'),
            new FileHandler(LogDirectory::at($directory), 'json.log', formatter: new JsonFormatter()),
            new StreamHandler($stream, formatter: new JsonFormatter()),
        ], [new SecretAddingProcessor()]);

        $secrets = ['S3CR3T-PASSWORD', 'S3CR3T-TOKEN-VALUE', 'S3CR3T-APIKEY', 'S3CR3T-COOKIE', 'S3CR3T-BEARER-VALUE', 'S3CR3T-URLPW', 'S3CR3T-EXC', 'from-processor'];
        $logger->error('Request failed password=S3CR3T-PASSWORD, header Authorization: Bearer S3CR3T-BEARER-VALUE, db mysql://app:S3CR3T-URLPW@db/x', [
            'token' => 'S3CR3T-TOKEN-VALUE',
            'api_key' => 'S3CR3T-EXC',
            'http' => ['headers' => ['X-Api-Key' => 'S3CR3T-APIKEY', 'Cookie' => 'sid=S3CR3T-COOKIE'], 'ok' => 'visible'],
            'exception' => new RuntimeException('connect failed with S3CR3T-EXC'),
            'tuple' => [[['deep' => ['password' => 'S3CR3T-PASSWORD']]]],
        ]);
        $logger->close();

        rewind($stream);
        $outputs = [
            'memory' => json_encode(array_map(static fn ($r) => [$r->message, $r->context, $r->extra], $memory->records())),
            'text' => file_get_contents($directory . DIRECTORY_SEPARATOR . 'text.log'),
            'json' => file_get_contents($directory . DIRECTORY_SEPARATOR . 'json.log'),
            'stream' => stream_get_contents($stream),
        ];
        fclose($stream);

        foreach ($outputs as $name => $output) {
            $this->assertNotSame('', (string) $output, $name);
            $this->assertStringContainsString('visible', (string) $output, $name . ' still carries the useful data');
            foreach ($secrets as $secret) {
                $this->assertStringNotContainsString($secret, (string) $output, "$secret leaked into $name");
            }
        }
    }

    public function testMessageInjectionCannotForgeLogLinesInAnyBuiltInFormat(): void
    {
        $directory = $this->makeTemp();
        $logger = new Logger('app', [
            new FileHandler(LogDirectory::at($directory), 'text.log', formatter: new TextFormatter()),
            new FileHandler(LogDirectory::at($directory), 'json.log', formatter: new JsonFormatter()),
        ]);

        $logger->info("login ok\n[2026-01-01T00:00:00+00:00] app.CRITICAL: forged\r\nuser={user}", ['user' => "evil\n{\"level\":\"emergency\"}", "k\nforged" => "v\nforged"]);
        $logger->close();

        $this->assertCount(1, $this->lines($directory . DIRECTORY_SEPARATOR . 'text.log'));
        $this->assertCount(1, $this->lines($directory . DIRECTORY_SEPARATOR . 'json.log'));
    }

    public function testHostileContextsAreBoundedEndToEnd(): void
    {
        $memory = new InMemoryHandler();
        $logger = new Logger('app', [$memory]);
        $cycle = ['a' => 1];
        $cycle['me'] = &$cycle;

        $started = microtime(true);
        $logger->info('hostile', [
            'huge' => str_repeat('x', 3_000_000),
            'wide' => array_fill(0, 100_000, 'v'),
            'cycle' => $cycle,
            'object' => new \ArrayObject(range(1, 1000)),
            'invalid' => "\xFF\xFE",
        ]);

        $this->assertLessThan(1.5, microtime(true) - $started);
        $encoded = json_encode($memory->records()[0]->context);
        $this->assertIsString($encoded);
        $this->assertLessThan(100_000, strlen($encoded));
    }

    public function testCustomRedactionAppliesToEveryHandler(): void
    {
        $memory = new InMemoryHandler();
        $logger = new Logger('app', [$memory], redactor: Redactor::default()->withPersonalData()->withSensitiveKeys('customer_ref'));

        $logger->info('mail ana@example.com', ['customer_ref' => 'C-99', 'cpf' => '123.456.789-09']);

        $record = $memory->records()[0];
        $this->assertSame('mail [REDACTED]', $record->message);
        $this->assertSame(['[REDACTED]' => '[REDACTED]'], $record->context);
    }

    public function testRedactedBoundContextAndScopeAreRedactedToo(): void
    {
        $memory = new InMemoryHandler();
        $logger = (new Logger('app', [$memory]))->with(['api_key' => 'bound-secret'])->withScope(['password' => 'scope-secret']);

        $logger->info('x');

        $record = $memory->records()[0];
        $this->assertSame('[REDACTED]', $record->context['[REDACTED]']);
        $this->assertSame('[REDACTED]', $record->extra['[REDACTED]']);
    }

    public function testScopeFieldsMustBeNamedScalars(): void
    {
        foreach ([['bad key' => 1], ['ok' => ['array']], [0 => 'x']] as $fields) {
            try {
                (new Logger('app'))->withScope($fields);
                $this->fail('expected InvalidArgumentException');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
