<?php

declare(strict_types=1);

namespace Astronode\ApiClient\Tests;

/** A tiny assertion harness: named tests, failures collected, a summary line. */
final class Harness
{
    private int $passed = 0;
    /** @var list<string> */
    private array $failures = [];

    public function test(string $name, callable $fn): void
    {
        try {
            $fn();
            $this->passed++;
            echo "  ok    {$name}\n";
        } catch (\Throwable $e) {
            $this->failures[] = $name;
            echo "  FAIL  {$name}\n        " . get_class($e) . ': ' . $e->getMessage() . "\n";
        }
    }

    public static function eq(mixed $expected, mixed $actual, string $what = ''): void
    {
        if ($expected !== $actual) {
            throw new \RuntimeException(($what ? $what . ': ' : '') . 'expected ' . var_export($expected, true) . ', got ' . var_export($actual, true));
        }
    }

    public static function true(bool $cond, string $what): void
    {
        if (!$cond) {
            throw new \RuntimeException('expected true: ' . $what);
        }
    }

    /** @template T of \Throwable @param class-string<T> $class @return T */
    public static function throws(string $class, callable $fn): \Throwable
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            if ($e instanceof $class) {
                return $e;
            }
            throw new \RuntimeException("expected {$class}, got " . get_class($e) . ': ' . $e->getMessage());
        }
        throw new \RuntimeException("expected {$class}, nothing thrown");
    }

    public function summary(): bool
    {
        $total = $this->passed + count($this->failures);
        echo "\n{$this->passed}/{$total} passed" . ($this->failures ? ' - failed: ' . implode(', ', $this->failures) : '') . "\n";
        return !$this->failures;
    }
}
