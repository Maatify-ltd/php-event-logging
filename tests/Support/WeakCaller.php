<?php

// This file must not declare strict_types. Its calls are those of a host that does not declare it either, so PHP
// converts their arguments when a declared type allows it.

namespace Maatify\EventLogging\Tests\Support;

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
