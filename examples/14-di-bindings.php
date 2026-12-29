<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\Adapter\EventLoggingBindings;
use Maatify\EventLogging\AuditTrail\Service\AuditTrailReader;
use Maatify\EventLogging\AuthoritativeAudit\Service\AuthoritativeAuditRecorder;
use Maatify\EventLogging\BehaviorTrace\Service\BehaviorTraceRecorder;
use Maatify\SharedCommon\Contracts\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * 14 - Container
 *
 * Let a dependency injection container create the recorders, readers and jobs. The package needs no container and depends on
 * none. It gives one closure for each service, which works with any container that calls it with itself, such as PHP-DI.
 */

/** A minimal container, for illustration only. A real host uses its own, such as PHP-DI. */
final class ExampleContainer
{
    /** @var array<string, object> */
    private array $instances = [];

    /** @param array<string, callable(self): object> $definitions */
    public function __construct(private readonly array $definitions) {}

    public function get(string $id): object
    {
        return $this->instances[$id] ??= ($this->definitions[$id] ?? throw new LogicException("No definition for $id"))($this);
    }

    public function has(string $id): bool
    {
        return isset($this->definitions[$id]);
    }
}

// 1. Define the connection, the clock and the logger yourself, and add the definitions of the package.
$container = new ExampleContainer([
    PDO::class => static fn(): PDO => example_pdo(),
    ClockInterface::class => static fn(): ClockInterface => example_clock(),
    LoggerInterface::class => static fn(): LoggerInterface => example_logger(), // Optional, but without it you do not notice lost events
    ...EventLoggingBindings::definitions(),
]);

// 2. AuthoritativeAudit never uses the logger, because it throws.
echo 'Resolved ' . get_class($container->get(AuthoritativeAuditRecorder::class)) . "\n";

// 3. BehaviorTrace reports a lost event to the logger above.
echo 'Resolved ' . get_class($container->get(BehaviorTraceRecorder::class)) . "\n";

// 4. The readers and the provider that holds them are defined too.
echo 'Resolved ' . get_class($container->get(AuditTrailReader::class)) . "\n";
