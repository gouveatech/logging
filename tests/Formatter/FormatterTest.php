<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Tests\Formatter;

use DateTimeImmutable;
use GouveaTech\Logging\Formatter\JsonFormatter;
use GouveaTech\Logging\Formatter\TextFormatter;
use GouveaTech\Logging\Level;
use GouveaTech\Logging\LogRecord;
use PHPUnit\Framework\Attributes\DataProvider;
use GouveaTech\Logging\Tests\Support\Reads;
use PHPUnit\Framework\TestCase;

final class FormatterTest extends TestCase
{
    use Reads;

    /**
     * @param array<array-key, mixed> $context
     * @param array<array-key, mixed> $extra
     */
    private function record(string $message, array $context = [], array $extra = [], string $channel = 'app'): LogRecord
    {
        return new LogRecord(new DateTimeImmutable('2026-12-19T10:20:30.123456+00:00'), $channel, Level::Warning, $message, $context, $extra);
    }

    public function testTextFormatShape(): void
    {
        $line = (new TextFormatter())->format($this->record('disk almost full', ['free' => 3], ['tenant_id' => 'acme']));

        $this->assertSame(
            "[2026-12-19T10:20:30.123456+00:00] app.WARNING: disk almost full {\"free\":3} {\"tenant_id\":\"acme\"}\n",
            $line,
        );
    }

    public function testTextFormatOmitsEmptyContextAndExtra(): void
    {
        $this->assertSame(
            "[2026-12-19T10:20:30.123456+00:00] app.WARNING: plain\n",
            (new TextFormatter())->format($this->record('plain')),
        );
    }

    /** @return iterable<string, array{string, string}> */
    public static function injections(): iterable
    {
        yield 'lf' => ["a\nFORGED", 'a\\nFORGED'];
        yield 'crlf' => ["a\r\nFORGED", 'a\\r\\nFORGED'];
        yield 'cr only' => ["a\rb", 'a\\rb'];
        yield 'tab' => ["a\tb", 'a\\tb'];
        yield 'nul' => ["a\0b", 'a\\x00b'];
        yield 'ansi escape' => ["a\x1B[31mred", 'a\\x1B[31mred'];
        yield 'c1 next line' => ["a\u{0085}b", 'a\\u{85}b'];
        yield 'line separator' => ["a\u{2028}b", 'a\\u{2028}b'];
        yield 'paragraph separator' => ["a\u{2029}b", 'a\\u{2029}b'];
        yield 'bidi override' => ["a\u{202E}b", 'a\\u{202E}b'];
        yield 'bidi isolate' => ["a\u{2066}b", 'a\\u{2066}b'];
        yield 'delete' => ["a\x7Fb", 'a\\x7Fb'];
    }

    #[DataProvider('injections')]
    public function testTextFormatNeutralisesLogInjection(string $message, string $expected): void
    {
        $line = (new TextFormatter())->format($this->record($message));

        $this->assertStringContainsString(': ' . $expected . "\n", $line);
        $this->assertSame(1, substr_count($line, "\n"));
        $this->assertSame(0, substr_count($line, "\r"));
    }

    public function testTextFormatKeepsOrdinaryUnicode(): void
    {
        $line = (new TextFormatter())->format($this->record('olá, 世界 — ✓'));

        $this->assertStringContainsString('olá, 世界 — ✓', $line);
    }

    public function testTextFormatEscapesTheChannelToo(): void
    {
        $line = (new TextFormatter())->format($this->record('x', channel: "a\nb"));

        $this->assertSame(1, substr_count($line, "\n"));
    }

    public function testContextWithControlCharactersStaysOnOneLine(): void
    {
        $line = (new TextFormatter())->format($this->record('x', ['v' => "a\nb\r\n\u{2028}"]));

        $this->assertSame(1, substr_count($line, "\n"));
    }

    public function testJsonFormatIsOneValidObjectPerLine(): void
    {
        $line = (new JsonFormatter())->format($this->record("multi\nline \"quoted\" /slash é", ['n' => 1, 'list' => [1, 2]], ['tenant_id' => 'acme']));

        $this->assertSame(1, substr_count($line, "\n"));
        $this->assertStringEndsWith("\n", $line);
        $decoded = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame('2026-12-19T10:20:30.123456+00:00', $this->at($decoded, 'timestamp'));
        $this->assertSame('app', $this->at($decoded, 'channel'));
        $this->assertSame('warning', $this->at($decoded, 'level'));
        $this->assertSame(300, $this->at($decoded, 'level_value'));
        $this->assertSame("multi\nline \"quoted\" /slash é", $this->at($decoded, 'message'));
        $this->assertSame(['n' => 1, 'list' => [1, 2]], $this->at($decoded, 'context'));
        $this->assertSame(['tenant_id' => 'acme'], $this->at($decoded, 'extra'));
    }

    public function testJsonEmptyContextIsAnObjectNotAnArray(): void
    {
        $line = (new JsonFormatter())->format($this->record('x'));

        $this->assertStringContainsString('"context":{}', $line);
        $this->assertStringContainsString('"extra":{}', $line);
    }

    public function testJsonSurvivesInvalidUtf8AndLineSeparators(): void
    {
        $line = (new JsonFormatter())->format($this->record("bad \xFF byte \u{2028} sep"));

        $this->assertSame(1, substr_count($line, "\n"));
        $this->assertIsArray(json_decode($line, true));
    }

    public function testJsonAndTextEscapeBidiControlsInMessageAndStructuredFields(): void
    {
        $bidi = "\u{202E}\u{2066}\u{2069}\u{2028}";
        $record = $this->record('before' . $bidi . 'after', ['header' => 'value' . $bidi], ['note' => 'extra' . $bidi]);

        $json = (new JsonFormatter())->format($record);
        $text = (new TextFormatter())->format($record);
        foreach (["\u{202E}", "\u{2066}", "\u{2069}", "\u{2028}"] as $control) {
            $this->assertStringNotContainsString($control, $json);
            $this->assertStringNotContainsString($control, $text);
        }
        $this->assertStringContainsString('\\u202e', strtolower($json));
        $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame($record->message, $this->at($decoded, 'message'));
        $this->assertSame($record->context, $this->at($decoded, 'context'));
        $this->assertSame($record->extra, $this->at($decoded, 'extra'));
    }

    public function testJsonNeverLosesTheRecordWhenEncodingFails(): void
    {
        $deep = ['v' => 'x'];
        for ($i = 0; $i < 600; ++$i) {
            $deep = ['n' => $deep];
        }
        $line = (new JsonFormatter())->format($this->record('deep', $deep));

        $decoded = json_decode($line, true);
        $this->assertIsArray($decoded);
        $this->assertSame('deep', $decoded['message']);
        $this->assertSame('context or extra could not be encoded', $decoded['log_error']);
        $this->assertSame(1, substr_count($line, "\n"));
    }
}
