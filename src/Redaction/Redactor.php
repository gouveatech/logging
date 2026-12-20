<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Redaction;

use BackedEnum;
use DateTimeInterface;
use InvalidArgumentException;
use Stringable;
use Throwable;
use UnitEnum;

/**
 * Turns arbitrary PHP values into bounded, JSON-safe, secret-free data.
 *
 * Reliable guarantees:
 *  - Entries stored under sensitive keys (password, token, cookie, authorization, api key, ...) are replaced as a
 *    whole under a generic key, so neither their values nor attacker-controlled key names reach a handler.
 *  - Objects are never traversed. Only exceptions, dates, enums and Stringable objects are rendered.
 *  - Depth, item count, node count and string length are bounded, so hostile or recursive structures stay cheap.
 *  - Strings are valid UTF-8 afterwards.
 *
 * Best-effort only: secrets and personal data embedded in free text are found by pattern (bearer tokens, JWTs,
 * URL credentials, key=value pairs, well known token formats and the patterns you add). Free text cannot be
 * proven clean, so keep secrets out of log messages and put them in context under a sensitive key.
 *
 * Instances are immutable: every with*() method returns a modified copy.
 */
final class Redactor
{
    public const REPLACEMENT = '[REDACTED]';

    private const DIGITS = ['0', '1', '2', '3', '4', '5', '6', '7', '8', '9'];

    private const KV = "\0kv";
    private const CARD = "\0card";

    /** Substrings (after lower-casing and dropping separators) that mark a key as sensitive. */
    private const DEFAULT_SENSITIVE_FRAGMENTS = [
        'password', 'passwd', 'passphrase', 'pwd', 'secret', 'token', 'apikey', 'accesskey', 'privatekey',
        'secretkey', 'signingkey', 'encryptionkey', 'authorization', 'cookie', 'credential', 'sessionid',
        'phpsessid', 'csrf', 'xsrf', 'bearer', 'connectionstring', 'clientassertion',
    ];

    /** Keys that are sensitive only when they match exactly (after normalisation). */
    private const DEFAULT_SENSITIVE_EXACT = ['auth', 'pass', 'pin', 'otp', 'sid', 'jwt', 'dsn', 'cvv', 'cvc'];

    /** Keys commonly holding personal data, enabled by {@see self::withPersonalData()}. */
    private const PERSONAL_FRAGMENTS = [
        'cpf', 'cnpj', 'email', 'phone', 'telefone', 'celular', 'whatsapp', 'birthdate', 'dateofbirth', 'ssn',
        'passport', 'cardnumber', 'creditcard', 'iban', 'address', 'endereco',
    ];

    private const PERSONAL_EXACT = ['rg', 'dob', 'cep', 'zip', 'nome', 'name', 'fullname'];

    /** @var list<string> */
    private array $fragments;
    /** @var list<string> */
    private array $exact;
    /** @var list<string> */
    private array $allowed = [];
    private string $keyRegex;
    /** @var list<array{name: string, regex: string, replacement: string, hints: list<string>}> */
    private array $patterns;
    private int $maxDepth = 6;
    private int $maxItems = 100;
    private int $maxStringBytes = 8192;
    private int $maxMessageBytes = 16384;
    private int $maxNodes = 2000;
    private bool $includeTraces = false;
    /** Regex matching anything any pattern could act on; null when some pattern has no hints. */
    private ?string $gate = null;
    /**
     * Memo of key classification, reset whenever the key rules change.
     *
     * @var array<string, bool>
     */
    private array $keyCache = [];

    private function __construct()
    {
        $this->fragments = self::DEFAULT_SENSITIVE_FRAGMENTS;
        $this->exact = self::DEFAULT_SENSITIVE_EXACT;
        $this->keyRegex = self::buildKeyRegex($this->fragments);
        $this->patterns = self::defaultPatterns();
        $this->gate = self::buildGate($this->patterns);
    }

    /** The recommended defaults: secret keys and well known credential formats are always redacted. */
    public static function default(): self
    {
        return new self();
    }

    /**
     * Adds sensitive keys. A key matches when its normalised form (lower case, letters and digits only) contains
     * the normalised fragment, so "api_key", "X-Api-Key" and "apiKey" all match "apikey".
     */
    public function withSensitiveKeys(string ...$keys): self
    {
        $copy = clone $this;
        foreach ($keys as $key) {
            $normalised = self::normaliseKey($key);
            if ($normalised === '') {
                throw new InvalidArgumentException('A sensitive key must contain at least one letter or digit.');
            }
            if (!in_array($normalised, $copy->fragments, true)) {
                $copy->fragments[] = $normalised;
            }
        }
        $copy->keyRegex = self::buildKeyRegex($copy->fragments);
        $copy->keyCache = [];

        return $copy;
    }

    /**
     * Keys that are never treated as sensitive by name, for example "token_count". An allowed key still has its
     * string values scanned by the value patterns.
     */
    public function withAllowedKeys(string ...$keys): self
    {
        $copy = clone $this;
        foreach ($keys as $key) {
            $normalised = self::normaliseKey($key);
            if ($normalised !== '' && !in_array($normalised, $copy->allowed, true)) {
                $copy->allowed[] = $normalised;
            }
        }
        $copy->keyCache = [];

        return $copy;
    }

    /**
     * Adds a value pattern applied to every string, after the built-in ones.
     *
     * @param string       $regex       a PCRE pattern including delimiters
     * @param string       $replacement replacement text, may use $1 style references
     * @param list<string> $hints       if given, the pattern only runs on strings containing one of these
     *                                  (compared case-insensitively); an optimisation, not a filter
     */
    public function withPattern(string $name, string $regex, string $replacement = self::REPLACEMENT, array $hints = []): self
    {
        if ($name === '' || @preg_match($regex, '') === false) {
            throw new InvalidArgumentException('A redaction pattern needs a name and a valid PCRE expression.');
        }
        $copy = clone $this;
        $copy->patterns[] = [
            'name' => $name,
            'regex' => $regex,
            'replacement' => $replacement,
            'hints' => array_map('strtolower', $hints),
        ];
        $copy->gate = self::buildGate($copy->patterns);

        return $copy;
    }

    /**
     * Opt-in personal data preset: common personal-data keys (cpf, cnpj, email, phone, address, ...) plus value
     * patterns for e-mail addresses, CPF, CNPJ and payment card numbers (Luhn checked). Names such as "name" are
     * matched exactly. It reduces exposure; it does not identify every piece of personal data in free text.
     */
    public function withPersonalData(): self
    {
        $copy = $this->withSensitiveKeys(...self::PERSONAL_FRAGMENTS);
        foreach (self::PERSONAL_EXACT as $exact) {
            if (!in_array($exact, $copy->exact, true)) {
                $copy->exact[] = $exact;
            }
        }
        $copy->keyCache = [];

        return $copy
            ->withPattern('email', '/[A-Za-z0-9._%+\-]{1,64}@[A-Za-z0-9.\-]{1,255}\.[A-Za-z]{2,24}/', self::REPLACEMENT, ['@'])
            ->withPattern('cnpj', '/(?<!\d)\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2}(?!\d)/', self::REPLACEMENT, self::DIGITS)
            ->withPattern('cpf', '/(?<!\d)\d{3}\.?\d{3}\.?\d{3}-?\d{2}(?!\d)/', self::REPLACEMENT, self::DIGITS)
            ->withPattern('card', '/(?<![\d-])(?:\d[ -]?){13,18}\d(?![\d-])/', self::CARD, self::DIGITS);
    }

    /**
     * @param int $maxDepth       nesting levels kept in arrays
     * @param int $maxItems       entries kept per array
     * @param int $maxStringBytes bytes kept per string value
     * @param int $maxNodes       total values kept per record
     */
    public function withLimits(int $maxDepth = 6, int $maxItems = 100, int $maxStringBytes = 8192, int $maxNodes = 2000, int $maxMessageBytes = 16384): self
    {
        if ($maxDepth < 1 || $maxItems < 1 || $maxStringBytes < 16 || $maxNodes < 1 || $maxMessageBytes < 16) {
            throw new InvalidArgumentException('Redaction limits must be positive, strings at least 16 bytes.');
        }
        $copy = clone $this;
        $copy->maxDepth = $maxDepth;
        $copy->maxItems = $maxItems;
        $copy->maxStringBytes = $maxStringBytes;
        $copy->maxNodes = $maxNodes;
        $copy->maxMessageBytes = $maxMessageBytes;

        return $copy;
    }

    /** Includes up to 20 stack frames (file, line, class and function; never arguments) for exceptions. */
    public function withExceptionTraces(bool $include = true): self
    {
        $copy = clone $this;
        $copy->includeTraces = $include;

        return $copy;
    }

    public function isSensitiveKey(string|int $key): bool
    {
        if (is_int($key)) {
            return false;
        }
        $cacheKey = hash('sha256', $key);
        if (isset($this->keyCache[$cacheKey])) {
            return $this->keyCache[$cacheKey];
        }
        $normalised = self::normaliseKey($key);
        $sensitive = $normalised !== '' && !in_array($normalised, $this->allowed, true)
            && (in_array($normalised, $this->exact, true) || preg_match($this->keyRegex, $normalised) === 1);
        if (count($this->keyCache) < 512 && strlen($key) <= 128) {
            $this->keyCache[$cacheKey] = $sensitive;
        }

        return $sensitive;
    }

    /**
     * Redacts and bounds a context or extra array.
     *
     * @param array<array-key, mixed> $data
     * @return array<array-key, mixed>
     */
    public function redactArray(#[\SensitiveParameter] array $data): array
    {
        $nodes = 0;
        [$secrets, $tainted] = $this->sensitiveLiterals($data);
        $result = $this->array($data, 1, $nodes, $secrets, $tainted);

        return $result;
    }

    /**
     * Redacts one complete logger record. Literal values under sensitive keys are scrubbed from every text field,
     * including exception details and the message, before any part can reach a handler.
     *
     * @param array<array-key, mixed> $context
     * @param array<array-key, mixed> $extra
     * @return array{message: string, context: array<array-key, mixed>, extra: array<array-key, mixed>}
     *
     * @internal
     */
    public function redactRecord(
        #[\SensitiveParameter] string $message,
        #[\SensitiveParameter] array $context,
        #[\SensitiveParameter] array $extra,
    ): array {
        [$secrets, $tainted] = $this->sensitiveLiterals(['context' => $context, 'extra' => $extra]);
        $nodes = 0;

        return [
            'message' => $this->redactTextWithLiterals($message, $this->maxMessageBytes, $secrets, $tainted),
            'context' => $this->array($context, 1, $nodes, $secrets, $tainted),
            'extra' => $this->array($extra, 1, $nodes, $secrets, $tainted),
        ];
    }

    /** Redacts and bounds any value. */
    public function redactValue(#[\SensitiveParameter] mixed $value): mixed
    {
        $nodes = 0;
        [$secrets, $tainted] = $this->sensitiveLiterals(is_array($value) ? $value : []);

        return $this->value($value, 1, $nodes, $secrets, $tainted);
    }

    /** Cleans (UTF-8, length) and pattern-redacts a message. */
    public function redactMessage(#[\SensitiveParameter] string $message): string
    {
        return $this->redactTextWithLiterals($message, $this->maxMessageBytes, [], false);
    }

    /** Cleans (UTF-8, length) and pattern-redacts one string value. */
    public function redactText(#[\SensitiveParameter] string $text): string
    {
        return $this->applyPatterns($this->limitString($text, $this->maxStringBytes));
    }

    /**
     * Substitutes PSR-3 {placeholders} using the raw context. Values of sensitive keys are never substituted;
     * objects, arrays and unknown placeholders never expand. The result still needs {@see self::redactMessage()}.
     *
     * @param array<array-key, mixed> $context
     */
    public function interpolate(#[\SensitiveParameter] string $message, #[\SensitiveParameter] array $context): string
    {
        if ($context === [] || !str_contains($message, '{')) {
            return $message;
        }

        $result = preg_replace_callback(
            '/\{([A-Za-z0-9_.]{1,128})\}/',
            function (array $match) use ($context): string {
                $key = $match[1];
                if (!array_key_exists($key, $context)) {
                    return $match[0];
                }
                if ($this->isSensitiveKey($key)) {
                    return self::REPLACEMENT;
                }

                return $this->limitString($this->scalarText($context[$key]), 1024);
            },
            $message,
        );

        return $result ?? $message;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string>           $secrets
     * @return array<array-key, mixed>
     */
    private function array(array $data, int $depth, int &$nodes, array $secrets, bool $tainted): array
    {
        $result = [];
        $kept = 0;
        foreach ($data as $key => $value) {
            if ($kept >= $this->maxItems) {
                $result['...'] = sprintf('[%d more items truncated]', count($data) - $kept);
                break;
            }
            ++$kept;
            if (++$nodes > $this->maxNodes) {
                $result['...'] = '[truncated: node limit]';
                break;
            }
            $safeKey = is_int($key) ? $key : $this->limitString($key, 256);
            if ($this->isSensitiveKey($key)) {
                $result[self::REPLACEMENT] = self::REPLACEMENT;
                continue;
            }
            $result[$safeKey] = $this->value($value, $depth + 1, $nodes, $secrets, $tainted);
        }

        return $result;
    }

    /** @param list<string> $secrets */
    private function value(mixed $value, int $depth, int &$nodes, array $secrets, bool $tainted): mixed
    {
        if ($value === null || is_bool($value) || is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return is_finite($value) ? $value : (is_nan($value) ? 'NAN' : ($value > 0 ? 'INF' : '-INF'));
        }
        if (is_string($value)) {
            return $this->redactTextWithLiterals($value, $this->maxStringBytes, $secrets, $tainted);
        }
        if (is_array($value)) {
            if ($depth > $this->maxDepth) {
                return '[truncated: depth limit]';
            }

            return $this->array($value, $depth, $nodes, $secrets, $tainted);
        }
        if (is_object($value)) {
            return $this->object($value, $depth, $secrets, $tainted);
        }

        return '[' . $this->resourceType($value) . ']';
    }

    /** @param list<string> $secrets */
    private function object(object $value, int $depth, array $secrets, bool $tainted): mixed
    {
        if ($value instanceof Throwable) {
            return $this->throwable($value, 1, $secrets, $tainted);
        }
        if ($value instanceof DateTimeInterface) {
            return $this->redactTextWithLiterals($value->format('Y-m-d\TH:i:s.uP'), $this->maxStringBytes, $secrets, $tainted);
        }
        if ($value instanceof BackedEnum) {
            return is_int($value->value) ? $value->value : $this->redactTextWithLiterals($value->value, $this->maxStringBytes, $secrets, $tainted);
        }
        if ($value instanceof UnitEnum) {
            return $value->name;
        }
        if ($value instanceof Stringable) {
            return $this->redactTextWithLiterals($this->stringableText($value), $this->maxStringBytes, $secrets, $tainted);
        }

        return '[object ' . get_debug_type($value) . ']';
    }

    /**
     * @param list<string> $secrets
     * @return array<string, mixed>
     */
    private function throwable(Throwable $exception, int $level, array $secrets, bool $tainted): array
    {
        $data = [
            'class' => get_debug_type($exception),
            'message' => $this->redactTextWithLiterals($exception->getMessage(), $this->maxStringBytes, $secrets, $tainted),
            'code' => is_int($exception->getCode()) ? $exception->getCode() : $this->redactTextWithLiterals((string) $exception->getCode(), $this->maxStringBytes, $secrets, $tainted),
            'file' => $this->redactTextWithLiterals($exception->getFile(), 512, $secrets, $tainted),
            'line' => $exception->getLine(),
        ];

        if ($this->includeTraces) {
            $frames = [];
            foreach (array_slice($exception->getTrace(), 0, 20) as $frame) {
                $frames[] = $this->redactTextWithLiterals(sprintf(
                    '%s:%s %s%s%s',
                    $frame['file'] ?? '[internal]',
                    isset($frame['line']) ? (string) $frame['line'] : '?',
                    $frame['class'] ?? '',
                    $frame['type'] ?? '',
                    $frame['function'],
                ), 512, $secrets, $tainted);
            }
            $data['trace'] = $frames;
        }

        $previous = $exception->getPrevious();
        if ($previous !== null) {
            $data['previous'] = $level >= 5 ? '[truncated: previous chain limit]' : $this->throwable($previous, $level + 1, $secrets, $tainted);
        }

        return $data;
    }

    /**
     * @param array<array-key, mixed> $data
     * @return array{list<string>, bool} sensitive string values and whether the bounded scan was incomplete
     */
    private function sensitiveLiterals(array $data): array
    {
        $values = [];
        $seen = [];
        $bytes = 0;
        $nodes = 0;
        $tainted = false;
        $this->collectSensitiveLiterals($data, 1, $nodes, $values, $seen, $bytes, $tainted, false);
        $secrets = $values;
        usort($secrets, static fn (string $left, string $right): int => strlen($right) <=> strlen($left));

        return [$secrets, $tainted];
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<string>            $values
     * @param array<string, true>     $seen
     */
    private function collectSensitiveLiterals(
        array $data,
        int $depth,
        int &$nodes,
        array &$values,
        array &$seen,
        int &$bytes,
        bool &$tainted,
        bool $insideSensitiveValue,
    ): void {
        if ($depth > $this->maxDepth) {
            $tainted = true;

            return;
        }

        foreach ($data as $key => $value) {
            if (++$nodes > $this->maxNodes) {
                $tainted = true;

                return;
            }
            $sensitive = $insideSensitiveValue || $this->isSensitiveKey($key);
            if (is_array($value)) {
                $this->collectSensitiveLiterals($value, $depth + 1, $nodes, $values, $seen, $bytes, $tainted, $sensitive);

                continue;
            }
            if (!$sensitive) {
                continue;
            }
            if (is_string($value)) {
                $literal = $value;
            } elseif (is_int($value)) {
                $literal = (string) $value;
            } elseif (is_float($value) && is_finite($value)) {
                $literal = (string) $value;
            } elseif ($value === null || is_bool($value)) {
                continue;
            } else {
                // Do not invoke methods or inspect object/resource contents to discover a secret.
                $tainted = true;

                continue;
            }

            if ($literal === '') {
                continue;
            }
            if (strlen($literal) > $this->maxStringBytes || $bytes + strlen($literal) > $this->maxMessageBytes) {
                $tainted = true;

                continue;
            }
            $fingerprint = hash('sha256', $literal);
            if (!isset($seen[$fingerprint])) {
                $seen[$fingerprint] = true;
                $values[] = $literal;
                $bytes += strlen($literal);
            }
        }
    }

    /** @param list<string> $secrets */
    private function redactTextWithLiterals(string $text, int $limit, array $secrets, bool $tainted): string
    {
        if ($tainted) {
            return self::REPLACEMENT;
        }
        $text = $this->applyPatterns($this->limitString($text, $limit));
        if ($secrets === []) {
            return $text;
        }

        // Protect markers inserted by the pattern pass from subsequent literal replacements.
        $parts = explode(self::REPLACEMENT, $text);
        foreach ($parts as &$part) {
            $part = strtr($part, array_fill_keys($secrets, self::REPLACEMENT));
        }
        unset($part);

        return implode(self::REPLACEMENT, $parts);
    }

    private function scalarText(mixed $value): string
    {
        return match (true) {
            $value === null => 'null',
            is_bool($value) => $value ? 'true' : 'false',
            is_int($value) => (string) $value,
            is_float($value) => is_finite($value) ? (string) $value : (is_nan($value) ? 'NAN' : ($value > 0 ? 'INF' : '-INF')),
            is_string($value) => $value,
            is_array($value) => '[array]',
            $value instanceof Throwable => '[object ' . get_debug_type($value) . ']',
            $value instanceof DateTimeInterface => $value->format('Y-m-d\TH:i:s.uP'),
            $value instanceof BackedEnum => (string) $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof Stringable => $this->stringableText($value),
            is_object($value) => '[object ' . get_debug_type($value) . ']',
            default => '[' . $this->resourceType($value) . ']',
        };
    }

    private function stringableText(Stringable $value): string
    {
        try {
            return (string) $value;
        } catch (Throwable) {
            return '[unprintable ' . get_debug_type($value) . ']';
        }
    }

    private function resourceType(mixed $value): string
    {
        return is_resource($value) ? 'resource ' . get_resource_type($value) : 'unsupported ' . get_debug_type($value);
    }

    private function limitString(string $text, int $limit): string
    {
        if (strlen($text) > $limit) {
            $omitted = strlen($text) - $limit;
            $text = (function_exists('mb_strcut') ? mb_strcut($text, 0, $limit, 'UTF-8') : substr($text, 0, $limit))
                . sprintf('...[truncated %d bytes]', $omitted);
        }

        return self::validUtf8($text);
    }

    private static function validUtf8(string $text): string
    {
        if (preg_match('//u', $text) === 1) {
            return $text;
        }
        if (function_exists('mb_scrub')) {
            return mb_scrub($text, 'UTF-8');
        }

        return preg_replace('/[\x80-\xFF]+/', '?', $text) ?? '[unprintable]';
    }

    private function applyPatterns(string $text): string
    {
        if ($text === '' || ($this->gate !== null && preg_match($this->gate, $text) !== 1)) {
            return $text;
        }

        $lower = null;
        foreach ($this->patterns as $pattern) {
            if ($pattern['hints'] !== []) {
                $lower ??= strtolower($text);
                $found = false;
                foreach ($pattern['hints'] as $hint) {
                    if (str_contains($lower, $hint)) {
                        $found = true;
                        break;
                    }
                }
                if (!$found) {
                    continue;
                }
            }

            $replacement = $pattern['replacement'];
            $result = match ($replacement) {
                self::KV => preg_replace_callback($pattern['regex'], $this->redactKeyValue(...), $text),
                self::CARD => preg_replace_callback($pattern['regex'], $this->redactCard(...), $text),
                default => preg_replace($pattern['regex'], $replacement, $text),
            };
            if ($result === null) {
                // A pattern failed (backtrack or JIT limit): never log text we could not scan.
                return '[UNREDACTABLE: pattern failure]';
            }
            if ($result !== $text) {
                $text = $result;
                $lower = null;
            }
        }

        return $text;
    }

    /** @param array<int|string, string> $match */
    private function redactKeyValue(array $match): string
    {
        $value = $match[4];
        if (!$this->isSensitiveKey($match[2]) || str_starts_with($value, '[REDACTED')) {
            return $match[0];
        }
        $quote = $value !== '' && ($value[0] === '"' || $value[0] === "'") ? $value[0] : '';

        return $match[1] . $match[2] . $match[1] . $match[3] . $quote . self::REPLACEMENT . $quote;
    }

    /** @param array<int|string, string> $match */
    private function redactCard(array $match): string
    {
        $digits = preg_replace('/\D/', '', $match[0]) ?? '';
        $length = strlen($digits);
        if ($length < 13 || $length > 19) {
            return $match[0];
        }
        $sum = 0;
        for ($i = 0; $i < $length; ++$i) {
            $digit = (int) $digits[$length - 1 - $i];
            if ($i % 2 === 1) {
                $digit *= 2;
                if ($digit > 9) {
                    $digit -= 9;
                }
            }
            $sum += $digit;
        }

        return $sum % 10 === 0 ? self::REPLACEMENT : $match[0];
    }

    private static function normaliseKey(string $key): string
    {
        return preg_replace('/[^a-z0-9]+/', '', strtolower($key)) ?? '';
    }

    /** @param list<string> $fragments */
    private static function buildKeyRegex(array $fragments): string
    {
        return '/' . implode('|', array_map(static fn (string $fragment): string => preg_quote($fragment, '/'), $fragments)) . '/';
    }

    /** @param list<array{name: string, regex: string, replacement: string, hints: list<string>}> $patterns */
    private static function buildGate(array $patterns): ?string
    {
        $hints = [];
        foreach ($patterns as $pattern) {
            if ($pattern['hints'] === []) {
                return null;
            }
            foreach ($pattern['hints'] as $hint) {
                $hints[$hint] = preg_quote($hint, '/');
            }
        }

        return '/' . implode('|', $hints) . '/i';
    }

    /** @return list<array{name: string, regex: string, replacement: string, hints: list<string>}> */
    private static function defaultPatterns(): array
    {
        return [
            [
                'name' => 'private_key',
                'regex' => '/-----BEGIN [A-Z ]{0,40}PRIVATE KEY-----.{0,16384}?(?:-----END [A-Z ]{0,40}PRIVATE KEY-----|\z)/s',
                'replacement' => '[REDACTED PRIVATE KEY]',
                'hints' => ['private key'],
            ],
            [
                'name' => 'header_line',
                'regex' => '/\b((?:proxy-)?authorization|(?:set-)?cookie|x-api-key)([ \t]*:[ \t]*)[^\r\n]{1,4096}/i',
                'replacement' => '$1$2' . self::REPLACEMENT,
                'hints' => ['authorization', 'cookie', 'x-api-key'],
            ],
            [
                'name' => 'bearer',
                'regex' => '/\b(Bearer|Basic|Digest|Negotiate)([ \t]+)[A-Za-z0-9._~+\/=-]{8,2048}/',
                'replacement' => '$1$2' . self::REPLACEMENT,
                'hints' => ['bearer', 'basic ', 'digest ', 'negotiate '],
            ],
            [
                'name' => 'jwt',
                'regex' => '/\beyJ[A-Za-z0-9_-]{4,4096}\.[A-Za-z0-9_-]{4,4096}(?:\.[A-Za-z0-9_-]{0,4096})?/',
                'replacement' => self::REPLACEMENT,
                'hints' => ['eyj'],
            ],
            [
                'name' => 'url_credentials',
                'regex' => '/(\b[a-z][a-z0-9+.\-]{0,15}:\/\/)[^\s\/@:]{0,256}:[^\s\/@]{1,512}@/i',
                'replacement' => '$1' . self::REPLACEMENT . '@',
                'hints' => ['://'],
            ],
            [
                'name' => 'known_tokens',
                'regex' => '/\b(?:gh[pousr]_[A-Za-z0-9]{30,255}|github_pat_[A-Za-z0-9_]{30,255}|sk_(?:live|test)_[A-Za-z0-9]{16,255}|AKIA[0-9A-Z]{16}|xox[abprs]-[A-Za-z0-9-]{10,255}|AIza[0-9A-Za-z_-]{35})\b/',
                'replacement' => self::REPLACEMENT,
                'hints' => ['ghp_', 'gho_', 'ghu_', 'ghs_', 'ghr_', 'github_pat_', 'sk_live_', 'sk_test_', 'akia', 'xox', 'aiza'],
            ],
            [
                'name' => 'key_value',
                'regex' => '/(?<![A-Za-z0-9_.\-])(["\']?)([A-Za-z0-9_.\-]{1,64})\1([ \t]*[:=][ \t]*)("(?:[^"\\\\]|\\\\.){0,1024}"|\'[^\']{0,1024}\'|[^\s,;&"\'}\]]{1,1024})/',
                'replacement' => self::KV,
                'hints' => ['=', ':'],
            ],
        ];
    }
}
