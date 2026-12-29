<?php

namespace Maatify\EventLogging\Tests\Support;

/**
 * Calls the package like a host without `strict_types`, so PHP converts the arguments when a declared type allows it.
 *
 * This file must therefore not declare `strict_types`.
 */
final class WeakCaller
{
    /**
     * @param class-string $class
     * @param array<string, mixed> $arguments
     */
    public static function create(string $class, array $arguments): object
    {
        return new $class(...$arguments);
    }

    /** @param array<string, mixed> $arguments */
    public static function call(callable $callable, array $arguments): mixed
    {
        return $callable(...$arguments);
    }
}
