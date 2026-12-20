<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Tests\Redaction;

use ArrayObject;
use DateTimeImmutable;
use GouveaTech\Logging\Redaction\Redactor;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use GouveaTech\Logging\Tests\Support\Reads;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Stringable;

enum Suit: string
{
    case Hearts = 'hearts';
}

enum Plain
{
    case One;
}

final class RedactorTest extends TestCase
{
    use Reads;

    /** @return iterable<string, array{string}> */
    public static function sensitiveKeys(): iterable
    {
        foreach ([
            'password', 'Password', 'PASSWORD', 'user_password', 'passwd', 'pwd', 'passphrase', 'secret', 'client_secret',
            'clientSecret', 'token', 'access_token', 'refresh-token', 'X-Auth-Token', 'api_key', 'apiKey', 'API-KEY',
            'x-api-key', 'private_key', 'authorization', 'Authorization', 'Proxy-Authorization', 'cookie', 'Set-Cookie',
            'credentials', 'db_credential', 'sessionid', 'PHPSESSID', 'csrf_token', 'XSRF-TOKEN', 'connection_string',
            'auth', 'pass', 'pin', 'otp', 'jwt', 'dsn', 'cvv',
        ] as $key) {
            yield $key => [$key];
        }
    }

    #[DataProvider('sensitiveKeys')]
    public function testSensitiveKeysAreRedactedWholeWhateverTheValueType(string $key): void
    {
        $redactor = Redactor::default();
        foreach (['hunter2', 12345, ['nested' => 'hunter2'], new ArrayObject(['p' => 'hunter2']), true, null] as $value) {
            $this->assertSame(['[REDACTED]' => '[REDACTED]'], $redactor->redactArray([$key => $value]));
        }
    }

    public function testSecretEmbeddedInAnUntrustedSensitiveKeyNameDoesNotReachOutput(): void
    {
        $secret = 'sensitive-key-canary-a8c1';
        $redactor = Redactor::default();
        $result = $redactor->redactArray(['api_key_' . $secret => 'value']);

        $this->assertStringNotContainsString($secret, (string) json_encode($result));
        $this->assertSame(['[REDACTED]' => '[REDACTED]'], $result);
        $this->assertStringNotContainsString($secret, serialize($redactor), 'the long-lived classification memo stores only a key fingerprint');
    }

    public function testInnocentKeysAreKept(): void
    {
        $data = ['user' => 'bob', 'author' => 'ann', 'count' => 3, 'keyboard' => 'us', 'passenger' => 'x', 'tokenizer' => 'y'];
        $result = Redactor::default()->redactArray($data);

        $this->assertSame('bob', $result['user']);
        $this->assertSame('ann', $result['author']);
        $this->assertSame('us', $result['keyboard']);
        $this->assertSame('x', $result['passenger']);
        // "tokenizer" contains "token": over-redaction is the deliberate, safe direction.
        $this->assertSame('[REDACTED]', $result['[REDACTED]']);
    }

    public function testNestedSensitiveKeysAreRedactedAtAnyDepth(): void
    {
        $result = Redactor::default()->redactArray([
            'request' => ['headers' => ['Authorization' => 'Bearer abc', 'Accept' => 'json'], 'body' => ['user' => ['password' => 'x']]],
        ]);

        $this->assertSame('[REDACTED]', $this->at($result, 'request', 'headers', '[REDACTED]'));
        $this->assertSame('json', $this->at($result, 'request', 'headers', 'Accept'));
        $this->assertSame('[REDACTED]', $this->at($result, 'request', 'body', 'user', '[REDACTED]'));
    }

    public function testAllowedKeysAndCustomKeys(): void
    {
        $redactor = Redactor::default()->withAllowedKeys('token_count')->withSensitiveKeys('national_id');
        $result = $redactor->redactArray(['token_count' => 5, 'nationalId' => '123', 'National-ID' => '456']);

        $this->assertSame(5, $result['token_count']);
        $this->assertSame('[REDACTED]', $result['[REDACTED]']);
    }

    public function testAnEmptySensitiveKeyIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Redactor::default()->withSensitiveKeys('---');
    }

    /** @return iterable<string, array{string, string}> */
    public static function secretsInText(): iterable
    {
        yield 'bearer' => ['call failed with Bearer abcdefghijklmnop123', 'abcdefghijklmnop123'];
        yield 'jwt' => ['got eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjM0NTYifQ.SflKxwRJSMeKKF2QT4fwpMeJf36POk6yJV_adQssw5c now', 'SflKxwRJSM'];
        yield 'url credentials' => ['connect mysql://admin:s3cr3tpw@db.internal:3306/app failed', 's3cr3tpw'];
        yield 'password pair' => ['login password=hunter2 rejected', 'hunter2'];
        yield 'json pair' => ['body {"password":"hunter2","user":"bob"}', 'hunter2'];
        yield 'single quoted pair' => ["body {'api_key': 'sk-AAAA1111'}", 'sk-AAAA1111'];
        yield 'colon pair' => ['token: abcDEF12345', 'abcDEF12345'];
        yield 'authorization header basic' => ["GET / HTTP/1.1\nAuthorization: Basic dXNlcjpwYXNz\nHost: x", 'dXNlcjpwYXNz'];
        yield 'cookie header' => ["Cookie: PHPSESSID=abc123; theme=dark\nAccept: */*", 'abc123'];
        yield 'set-cookie header' => ['Set-Cookie: sid=zzz999; HttpOnly', 'zzz999'];
        // Token-shaped fixtures are assembled at runtime so source scanners do not mistake them for real secrets.
        $github = 'gh' . 'p_' . str_repeat('abcdefghij', 3) . 'abcdef';
        $aws = 'AK' . 'IA' . 'ABCDEFGHIJKLMNOP';
        $stripe = 'sk' . '_live_' . str_repeat('abcdefgh', 3);
        yield 'github token' => ['using ' . $github . ' for push', substr($github, 0, 14)];
        yield 'aws key id' => ['key ' . $aws . ' leaked', $aws];
        yield 'stripe key' => [$stripe, substr($stripe, 0, 18)];
        yield 'private key block' => ["-----BEGIN RSA PRIVATE KEY-----\nMIIEowIBAAKCAQEA\nabc\n-----END RSA PRIVATE KEY-----", 'MIIEowIBAAKCAQEA'];
        yield 'unterminated private key block' => ["-----BEGIN PRIVATE KEY-----\nMIIEvQIBADANBg", 'MIIEvQIBADANBg'];
        yield 'secret in quoted value with spaces' => ['client_secret="a b c d e"', 'a b c d e'];
    }

    #[DataProvider('secretsInText')]
    public function testSecretsInFreeTextAreFoundByPattern(string $text, string $secret): void
    {
        $redactor = Redactor::default();

        $this->assertStringNotContainsString($secret, $redactor->redactMessage($text));
        $this->assertStringNotContainsString($secret, $redactor->redactText($text));
        $this->assertStringNotContainsString($secret, $this->atString($redactor->redactArray(['note' => $text]), 'note'));
    }

    public function testRedactionKeepsSurroundingTextAndNeverDoubleBrackets(): void
    {
        $result = Redactor::default()->redactMessage('before password=hunter2 after Authorization: Bearer abcdefghijkl end');

        $this->assertSame('before password=[REDACTED] after Authorization: [REDACTED]', $result);
    }

    public function testOrdinaryTextIsUntouched(): void
    {
        $text = 'Order 42 shipped at 10:30:15 to https://example.com/a?b=c with 3 items; basic usage of the token bucket.';

        $this->assertSame($text, Redactor::default()->redactMessage($text));
    }

    public function testCustomPatternAndInvalidPattern(): void
    {
        $redactor = Redactor::default()->withPattern('ticket', '/TKT-\d{6}/', 'TKT-[REDACTED]', ['tkt-']);

        $this->assertSame('see TKT-[REDACTED] now', $redactor->redactMessage('see TKT-123456 now'));
        $this->expectException(InvalidArgumentException::class);
        Redactor::default()->withPattern('bad', '/(unclosed/');
    }

    public function testPersonalDataPresetIsOptIn(): void
    {
        $text = 'cliente ana@example.com cpf 123.456.789-09 cnpj 11.222.333/0001-81 card 4111 1111 1111 1111 order 1234567890123';
        $default = Redactor::default()->redactMessage($text);
        $this->assertStringContainsString('ana@example.com', $default);

        $personal = Redactor::default()->withPersonalData();
        $result = $personal->redactMessage($text);
        $this->assertStringNotContainsString('ana@example.com', $result);
        $this->assertStringNotContainsString('123.456.789-09', $result);
        $this->assertStringNotContainsString('11.222.333/0001-81', $result);
        $this->assertStringNotContainsString('4111 1111 1111 1111', $result);
        $this->assertStringContainsString('order 1234567890123', $result, 'a number failing the Luhn check is not a card');
        $this->assertSame('[REDACTED]', $personal->redactArray(['email' => 'a@b.co'])['[REDACTED]']);
        $this->assertSame('[REDACTED]', $personal->redactArray(['name' => 'Ana'])['[REDACTED]']);
        $this->assertSame('Ana', Redactor::default()->redactArray(['name' => 'Ana'])['name']);
    }

    public function testDepthItemAndNodeLimits(): void
    {
        $deep = ['a' => ['b' => ['c' => ['d' => 'x']]]];
        $limited = Redactor::default()->withLimits(maxDepth: 2);
        $this->assertSame('[truncated: depth limit]', $this->at($limited->redactArray($deep), 'a', 'b'));

        $wide = range(1, 50);
        $result = Redactor::default()->withLimits(maxItems: 10)->redactArray($wide);
        $this->assertCount(11, $result);
        $this->assertSame('[40 more items truncated]', $result['...']);

        $result = Redactor::default()->withLimits(maxNodes: 5)->redactArray(range(1, 50));
        $this->assertSame('[truncated: node limit]', $result['...']);
    }

    public function testRecursiveReferenceStructuresTerminate(): void
    {
        $a = ['name' => 'loop'];
        $a['self'] = &$a;

        $result = Redactor::default()->redactArray($a);

        $this->assertSame(Redactor::REPLACEMENT, $result['name'], 'incompletely inspected cyclic data fails closed');
        $this->assertIsArray($result['self']);
        $this->assertLessThan(20000, strlen((string) json_encode($result)));
    }

    public function testLongStringsAreTruncatedOnACharacterBoundary(): void
    {
        $redactor = Redactor::default()->withLimits(maxStringBytes: 20);
        $result = $redactor->redactText(str_repeat('é', 50));

        $this->assertStringContainsString('...[truncated', $result);
        $this->assertSame(1, preg_match('//u', $result), 'still valid UTF-8');
        $this->assertLessThan(80, strlen($result));
    }

    public function testInvalidUtf8IsMadeValid(): void
    {
        $result = Redactor::default()->redactText("ok \xC3\x28 bad \xFF end");

        $this->assertSame(1, preg_match('//u', $result));
        $this->assertStringStartsWith('ok ', $result);
        $this->assertNotFalse(json_encode(['v' => $result]));
    }

    public function testOversizedPayloadsStayBounded(): void
    {
        $started = microtime(true);
        $result = Redactor::default()->redactArray([
            'blob' => str_repeat('A', 5_000_000),
            'list' => range(1, 200_000),
            'pairs' => str_repeat('k=v ', 200_000),
        ]);

        $this->assertLessThan(2.0, microtime(true) - $started);
        $this->assertLessThan(60_000, strlen((string) json_encode($result)));
    }

    /** @return iterable<string, array{string}> */
    public static function hostileStrings(): iterable
    {
        yield 'many equals' => [str_repeat('=', 8000)];
        yield 'quotes' => [str_repeat('"a', 4000)];
        yield 'spaces after key' => ['password' . str_repeat(' ', 8000) . 'x'];
        yield 'bearer almost' => ['Bearer ' . str_repeat('a', 5000) . '!'];
        yield 'url almost' => ['http://' . str_repeat('a:', 4000)];
        yield 'private key without end' => ['-----BEGIN PRIVATE KEY-----' . str_repeat('A', 8000)];
        yield 'unclosed json value' => ['{"k":"' . str_repeat('\\"', 4000)];
        yield 'header flood' => [str_repeat("authorization:\t", 600)];
    }

    #[DataProvider('hostileStrings')]
    public function testHostileStringsDoNotCauseCatastrophicBacktracking(string $input): void
    {
        $started = microtime(true);
        $result = Redactor::default()->withPersonalData()->redactMessage($input);

        $this->assertLessThan(0.5, microtime(true) - $started);
        $this->assertNotSame('', $result . 'x');
    }

    public function testPatternFailureFailsClosedInsteadOfLoggingUnscannedText(): void
    {
        $redactor = Redactor::default()->withPattern('slow', '/(a+)+$/', 'x');
        $previous = ini_set('pcre.backtrack_limit', '100');
        $jit = ini_set('pcre.jit', '0');
        try {
            $result = $redactor->redactText(str_repeat('a', 40) . '!');
        } finally {
            ini_set('pcre.backtrack_limit', (string) $previous);
            ini_set('pcre.jit', (string) $jit);
        }

        $this->assertSame('[UNREDACTABLE: pattern failure]', $result);
    }

    public function testObjectsAreNeverTraversed(): void
    {
        $secretHolder = new class () {
            public string $password = 'hunter2';
            private string $hidden = 'topsecret';

            public function peek(): string
            {
                return $this->hidden;
            }
        };
        $result = Redactor::default()->redactArray([
            'holder' => $secretHolder,
            'closure' => static fn (): string => 'x',
            'list' => new ArrayObject(['p' => 'hunter2']),
        ]);
        $encoded = (string) json_encode($result);

        $this->assertStringNotContainsString('hunter2', $encoded);
        $this->assertStringNotContainsString('topsecret', $encoded);
        $this->assertStringStartsWith('[object class@anonymous', $this->atString($result, 'holder'));
        $this->assertSame('[object Closure]', $result['closure']);
        $this->assertSame('[object ArrayObject]', $result['list']);
    }

    public function testStringableObjectsAreRenderedAndRedactedButFailuresAreContained(): void
    {
        $ok = new class () implements Stringable {
            public function __toString(): string
            {
                return 'value password=hunter2';
            }
        };
        $broken = new class () implements Stringable {
            public function __toString(): string
            {
                throw new RuntimeException('internal detail');
            }
        };
        $result = Redactor::default()->redactArray(['ok' => $ok, 'broken' => $broken]);

        $this->assertSame('value password=[REDACTED]', $result['ok']);
        $this->assertStringStartsWith('[unprintable ', $this->atString($result, 'broken'));
        $this->assertStringNotContainsString('internal detail', (string) json_encode($result));
    }

    public function testScalarLikeValues(): void
    {
        $when = new DateTimeImmutable('2026-03-04T05:06:07.123456+00:00');
        $stream = fopen('php://memory', 'r');
        $this->assertIsResource($stream);
        $result = Redactor::default()->redactArray([
            'when' => $when, 'suit' => Suit::Hearts, 'plain' => Plain::One, 'nan' => NAN, 'inf' => INF, 'ninf' => -INF,
            'float' => 1.5, 'stream' => $stream, 'null' => null, 'bool' => false,
        ]);
        fclose($stream);

        $this->assertSame('2026-03-04T05:06:07.123456+00:00', $result['when']);
        $this->assertSame('hearts', $result['suit']);
        $this->assertSame('One', $result['plain']);
        $this->assertSame('NAN', $result['nan']);
        $this->assertSame('INF', $result['inf']);
        $this->assertSame('-INF', $result['ninf']);
        $this->assertSame(1.5, $result['float']);
        $this->assertSame('[resource stream]', $result['stream']);
        $this->assertNotFalse(json_encode($result));
    }

    public function testExceptionsAreStructuredRedactedAndTraceFree(): void
    {
        $inner = new RuntimeException('db down token=abc123');
        $outer = new RuntimeException('failed for password=hunter2', 7, $inner);
        $result = Redactor::default()->redactArray(['exception' => $outer]);

        $this->assertSame(RuntimeException::class, $this->at($result, 'exception', 'class'));
        $this->assertSame('failed for password=[REDACTED]', $this->at($result, 'exception', 'message'));
        $this->assertSame(7, $this->at($result, 'exception', 'code'));
        $this->assertSame('db down token=[REDACTED]', $this->at($result, 'exception', 'previous', 'message'));
        $this->assertArrayNotHasKey('trace', $this->atArray($result, 'exception'));
    }

    public function testSensitiveContextValuesAreRemovedFromNestedExceptionAndMessageText(): void
    {
        $secret = 'literal-secret-from-context-74b2';
        $result = Redactor::default()->redactRecord(
            'connection failed with ' . $secret,
            [
                'request' => ['api_key' => $secret],
                'exception' => new RuntimeException('upstream rejected ' . $secret),
            ],
            ['credential' => ['backup' => $secret]],
        );
        $encoded = json_encode($result);

        $this->assertIsString($encoded);
        $this->assertStringNotContainsString($secret, $encoded);
        $this->assertIsArray($result['context']['request']);
        $this->assertIsArray($result['context']['exception']);
        $this->assertSame('[REDACTED]', $result['context']['request']['[REDACTED]']);
        $this->assertSame('upstream rejected [REDACTED]', $result['context']['exception']['message']);
        $this->assertSame('[REDACTED]', $result['extra']['[REDACTED]']);
    }

    public function testOpaqueSensitiveObjectsFailClosedWithoutInvokingStringable(): void
    {
        $secret = new class implements Stringable {
            public int $calls = 0;

            public function __toString(): string
            {
                ++$this->calls;

                return 'opaque-secret-value';
            }
        };
        $result = Redactor::default()->redactRecord('safe-looking message', ['api_key' => $secret], []);

        $this->assertSame(0, $secret->calls);
        $this->assertSame(Redactor::REPLACEMENT, $result['message']);
        $this->assertSame(Redactor::REPLACEMENT, $result['context']['[REDACTED]']);
    }

    public function testExceptionTracesAreOptInAndNeverContainArguments(): void
    {
        $thrower = static function (string $password): never {
            throw new RuntimeException('boom');
        };
        try {
            $thrower('hunter2-argument');
        } catch (RuntimeException $error) {
            $result = Redactor::default()->withExceptionTraces()->redactArray(['exception' => $error]);
        }

        $this->assertNotEmpty($this->at($result, 'exception', 'trace') ?? []);
        $this->assertStringNotContainsString('hunter2-argument', (string) json_encode($result));
    }

    public function testLongExceptionChainsAreCut(): void
    {
        $error = new RuntimeException('level 0');
        for ($i = 1; $i <= 12; ++$i) {
            $error = new RuntimeException('level ' . $i, 0, $error);
        }
        $result = Redactor::default()->redactArray(['exception' => $error]);

        $this->assertStringContainsString('previous chain limit', (string) json_encode($result));
    }

    public function testInterpolationNeverExpandsSensitiveObjectOrUnknownPlaceholders(): void
    {
        $redactor = Redactor::default();
        $context = ['user' => 'bob', 'password' => 'hunter2', 'obj' => new ArrayObject(), 'list' => [1], 'n' => 5, 'flag' => true, 'nil' => null];

        $this->assertSame(
            'bob [REDACTED] [object ArrayObject] [array] 5 true null {missing} {not valid}',
            $redactor->interpolate('{user} {password} {obj} {list} {n} {flag} {nil} {missing} {not valid}', $context),
        );
    }

    public function testInterpolatedValuesAreNotInterpolatedAgain(): void
    {
        $result = Redactor::default()->interpolate('{a} {b}', ['a' => '{b}', 'b' => 'real']);

        $this->assertSame('{b} real', $result);
    }

    public function testInterpolationLimitsEachSubstitution(): void
    {
        $result = Redactor::default()->interpolate('{a}', ['a' => str_repeat('x', 5000)]);

        $this->assertLessThan(1100, strlen($result));
    }

    public function testInvalidLimitsAreRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Redactor::default()->withLimits(maxDepth: 0);
    }
}
