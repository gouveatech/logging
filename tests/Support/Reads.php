<?php

declare(strict_types=1);

namespace GouveaTech\Logging\Tests\Support;

/** Reads nested values from decoded or redacted data without trusting its static type. */
trait Reads
{
    /** Follows $path through nested arrays and fails the test when a step is missing. */
    protected function at(mixed $data, string|int ...$path): mixed
    {
        foreach ($path as $step) {
            self::assertIsArray($data, 'path step ' . $step);
            self::assertArrayHasKey($step, $data);
            $data = $data[$step];
        }

        return $data;
    }

    protected function atString(mixed $data, string|int ...$path): string
    {
        $value = $this->at($data, ...$path);
        self::assertIsString($value);

        return $value;
    }

    protected function atInt(mixed $data, string|int ...$path): int
    {
        $value = $this->at($data, ...$path);
        self::assertIsInt($value);

        return $value;
    }

    /** @return array<array-key, mixed> */
    protected function atArray(mixed $data, string|int ...$path): array
    {
        $value = $this->at($data, ...$path);
        self::assertIsArray($value);

        return $value;
    }

    /** @return array<array-key, mixed> */
    protected function decode(string $json): array
    {
        $value = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($value);

        return $value;
    }
}
