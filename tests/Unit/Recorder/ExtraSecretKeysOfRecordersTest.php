<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Unit\Recorder;

use Closure;
use Maatify\EventLogging\Adapter\EventLoggingBindings;
use Maatify\EventLogging\AuditTrail\Factory\AuditTrailFactory;
use Maatify\EventLogging\AuthoritativeAudit\Exception\AuthoritativeAuditInvalidArgumentException;
use Maatify\EventLogging\AuthoritativeAudit\Factory\AuthoritativeAuditFactory;
use Maatify\EventLogging\AuthoritativeAudit\Repository\AuthoritativeAuditOutboxWriterInterface;
use Maatify\EventLogging\AuthoritativeAudit\Service\AuthoritativeAuditPolicyInterface;
use Maatify\EventLogging\AuthoritativeAudit\Service\AuthoritativeAuditRecorder;
use Maatify\EventLogging\BehaviorTrace\Factory\BehaviorTraceFactory;
use Maatify\EventLogging\Common\RequestContext;
use Maatify\EventLogging\DeliveryOperations\Factory\DeliveryOperationsFactory;
use Maatify\EventLogging\DiagnosticsTelemetry\Factory\DiagnosticsTelemetryFactory;
use Maatify\EventLogging\Exception\EventLoggingExceptionInterface;
use Maatify\EventLogging\Facade\EventLoggingProvider;
use Maatify\EventLogging\Factory\EventLoggingProviderFactory;
use Maatify\EventLogging\SecuritySignals\Factory\SecuritySignalsFactory;
use Maatify\EventLogging\Tests\Support\CyclicArrays;
use Maatify\EventLogging\Tests\Support\FakePdo;
use Maatify\EventLogging\Tests\Support\FakeStatement;
use Maatify\EventLogging\Tests\Support\FixedClock;
use Maatify\EventLogging\Tests\Support\SpyLogger;
use Maatify\SharedCommon\Contracts\ClockInterface;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/** The names of secrets that the host adds, in all six domains and at every place that accepts them. */
final class ExtraSecretKeysOfRecordersTest extends TestCase
{
    private const array METADATA = ['bank' => ['customerIban' => 'hidden-value'], 'api_token' => 'hidden-value', 'section' => 'billing'];
    private const array REDACTED = ['bank' => ['customerIban' => '[redacted]'], 'api_token' => '[redacted]', 'section' => 'billing'];

    /** @param Closure(PDO, SpyLogger, list<string>): EventLoggingProvider $create */
    #[DataProvider('entryPoints')]
    public function testEveryEntryPointUsesTheNamesInEveryDomain(Closure $create): void
    {
        $pdo = new FakePdo();
        $logger = new SpyLogger();
        $provider = $create($pdo, $logger, ['iban']);

        foreach ([$provider, $provider->withRequestContext(new RequestContext(requestId: 'request'))] as $logging) {
            foreach ([
                fn() => $logging->auditTrail()->record('event', 'admin', 1, 'customer', 2, metadata: self::METADATA),
                fn() => $logging->securitySignals()->record('event', 'INFO', 'admin', metadata: self::METADATA),
                fn() => $logging->behaviorTrace()->record('event', 'admin', metadata: self::METADATA),
                fn() => $logging->diagnosticsTelemetry()->record('event', 'INFO', 'admin', metadata: self::METADATA),
                fn() => $logging->deliveryOperations()->record('EMAIL', 'JOB', 'SENT', metadata: self::METADATA),
            ] as $record) {
                $pdo->lastStatement = null;
                $record();
                $this->assertContains(json_encode(self::REDACTED), $this->stored($pdo));
            }

            $pdo->lastStatement = null;
            try {
                $logging->authoritativeAudit()->record('event', 'HIGH', 'admin', 1, 'user', 2, ['bank' => ['customerIban' => 'hidden-value']], 'correlation');
                $this->fail('The payload was accepted.');
            } catch (AuthoritativeAuditInvalidArgumentException $exception) {
                $this->assertSame('The authoritative audit payload was rejected: the key "customerIban" looks like the name of a secret. Leave secrets out, and give other data another key.', $exception->getMessage());
            }
            $this->assertNull($pdo->lastStatement);
            $logging->authoritativeAudit()->record('event', 'HIGH', 'admin', 1, 'user', 2, ['iban_verified' => true], 'correlation');
            $this->assertNotNull($pdo->lastStatement);
        }
        $this->assertSame([], $logger->logs);
    }

    /** @param Closure(PDO, SpyLogger, list<string>): EventLoggingProvider $create */
    #[DataProvider('entryPoints')]
    public function testAnInvalidNameIsRejectedBeforeAnythingIsRecorded(Closure $create): void
    {
        $this->expectException(EventLoggingExceptionInterface::class);
        $this->expectExceptionMessage('Every extra secret key must be text with at least one letter or digit.');

        $create(new FakePdo(), new SpyLogger(), ['iban', '']);
    }

    /** @return iterable<string, array{Closure(PDO, SpyLogger, list<string>): EventLoggingProvider}> */
    public static function entryPoints(): iterable
    {
        yield 'provider factory' => [self::withProviderFactory(...)];
        yield 'domain factories' => [self::withDomainFactories(...)];
        yield 'container' => [self::withContainer(...)];
    }

    /** @param list<string> $names */
    private static function withProviderFactory(PDO $pdo, SpyLogger $logger, array $names): EventLoggingProvider
    {
        return EventLoggingProviderFactory::createDefault($pdo, new FixedClock(), $logger, $names);
    }

    /** @param list<string> $names */
    private static function withDomainFactories(PDO $pdo, SpyLogger $logger, array $names): EventLoggingProvider
    {
        return new EventLoggingProvider(
            AuthoritativeAuditFactory::create($pdo, new FixedClock(), null, $names),
            AuditTrailFactory::create($pdo, new FixedClock(), $logger, null, $names),
            SecuritySignalsFactory::create($pdo, new FixedClock(), $logger, null, $names),
            BehaviorTraceFactory::create($pdo, new FixedClock(), $logger, null, $names),
            DiagnosticsTelemetryFactory::create($pdo, new FixedClock(), $logger, null, $names),
            DeliveryOperationsFactory::create($pdo, new FixedClock(), $logger, null, $names),
        );
    }

    /** @param list<string> $names */
    private static function withContainer(PDO $pdo, SpyLogger $logger, array $names): EventLoggingProvider
    {
        $container = new class ($pdo, $logger) {
            public function __construct(private readonly PDO $pdo, private readonly SpyLogger $logger) {}

            public function get(string $id): object
            {
                return match ($id) {
                    PDO::class => $this->pdo,
                    ClockInterface::class => new FixedClock(),
                    default => $this->logger,
                };
            }
        };
        $provider = EventLoggingBindings::definitions($names)[EventLoggingProvider::class]($container);
        self::assertInstanceOf(EventLoggingProvider::class, $provider);

        return $provider;
    }

    /** @param class-string $factory */
    #[DataProvider('factories')]
    public function testEachDomainThrowsItsOwnException(string $factory, string $exception): void
    {
        $arguments = ['pdo' => new FakePdo(), 'clock' => new FixedClock(), 'extraSecretKeys' => ['iban' => true]];
        $this->assertTrue(is_a($exception, EventLoggingExceptionInterface::class, true));

        try {
            (new ReflectionMethod($factory, 'create'))->invokeArgs(null, $arguments);
            $this->fail('The names were accepted.');
        } catch (EventLoggingExceptionInterface $caught) {
            $this->assertSame($exception, $caught::class);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function factories(): iterable
    {
        foreach (['AuthoritativeAudit', 'AuditTrail', 'SecuritySignals', 'BehaviorTrace', 'DiagnosticsTelemetry', 'DeliveryOperations'] as $domain) {
            $namespace = "Maatify\\EventLogging\\{$domain}";
            yield $domain => ["{$namespace}\\Factory\\{$domain}Factory", "{$namespace}\\Exception\\{$domain}InvalidArgumentException"];
        }
    }

    public function testTheReferrerPathIsRedacted(): void
    {
        $pdo = new FakePdo();
        $recorder = AuditTrailFactory::create($pdo, new FixedClock(), extraSecretKeys: ['iban']);

        $recorder->record('event', 'admin', 1, 'customer', 2, referrerPath: '/iban/hidden-value/token/hidden-value');
        $this->assertContains('/iban/[redacted]/token/[redacted]', $this->stored($pdo));

        // A marker that is itself redacted still hides the next segment, in both orders.
        foreach (['/iban/token/hidden-value' => '/iban/[redacted]/[redacted]', '/token/iban/hidden-value' => '/token/[redacted]/[redacted]'] as $given => $stored) {
            $recorder->record('event', 'admin', 1, 'customer', 2, referrerPath: $given);
            $this->assertContains($stored, $this->stored($pdo));
        }

        $recorder->withRequestContext(new RequestContext(referrerPath: '/ibans/hidden-value'))->record('event', 'admin', 1, 'customer', 2);
        $this->assertContains('/ibans/[redacted]', $this->stored($pdo));
    }

    public function testAPolicyOfTheHostDoesNotSwitchTheNamesOff(): void
    {
        $policy = $this->createStub(AuthoritativeAuditPolicyInterface::class);
        $policy->method('normalizeActorType')->willReturn('ADMIN');
        $policy->method('validatePayload')->willReturn(true);
        $writer = $this->createMock(AuthoritativeAuditOutboxWriterInterface::class);
        $writer->expects($this->once())->method('write');

        $payloads = [
            [['iban' => 'hidden-value'], 'the key "iban" looks like the name of a secret. Leave secrets out, and give other data another key.'],
            // This would never end without a limit, because the policy accepts it.
            [CyclicArrays::tree(), 'it has more than 31 nested levels or contains itself.'],
        ];
        $recorder = new AuthoritativeAuditRecorder($writer, new FixedClock(), $policy, ['iban']);
        foreach ($payloads as [$payload, $reason]) {
            try {
                $recorder->record('event', 'HIGH', 'admin', 1, 'user', 2, $payload, 'correlation');
                $this->fail('The payload was accepted.');
            } catch (AuthoritativeAuditInvalidArgumentException $exception) {
                $this->assertSame("The authoritative audit payload was rejected: {$reason}", $exception->getMessage());
            }
        }

        // Without extra names, only the policy decides.
        (new AuthoritativeAuditRecorder($writer, new FixedClock(), $policy))->record('event', 'HIGH', 'admin', 1, 'user', 2, CyclicArrays::tree(), 'correlation');
    }

    public function testThePolicyDecidesFirst(): void
    {
        $this->expectException(AuthoritativeAuditInvalidArgumentException::class);
        $this->expectExceptionMessage('The policy rejected the authoritative audit payload: the key "password" looks');

        AuthoritativeAuditFactory::create(new FakePdo(), new FixedClock(), extraSecretKeys: ['iban'])
            ->record('event', 'HIGH', 'admin', 1, 'user', 2, ['iban' => 'hidden-value', 'password' => 'hidden-value'], 'correlation');
    }

    public function testExtraNamesLimitThePayloadTo31Levels(): void
    {
        $policy = $this->createStub(AuthoritativeAuditPolicyInterface::class);
        $policy->method('normalizeActorType')->willReturn('ADMIN');
        $policy->method('validatePayload')->willReturn(true);
        $writer = $this->createMock(AuthoritativeAuditOutboxWriterInterface::class);
        $writer->expects($this->once())->method('write');
        $recorder = new AuthoritativeAuditRecorder($writer, new FixedClock(), $policy, ['iban']);

        $payload = ['n' => 1];
        for ($level = 1; $level < 31; $level++) {
            $payload = ['n' => $payload];
        }
        $recorder->record('event', 'HIGH', 'admin', 1, 'user', 2, $payload, 'correlation');

        $this->expectException(AuthoritativeAuditInvalidArgumentException::class);
        $recorder->record('event', 'HIGH', 'admin', 1, 'user', 2, ['n' => $payload], 'correlation');
    }

    public function testMetadataThatContainsItselfIsStillReplaced(): void
    {
        $pdo = new FakePdo();
        $logger = new SpyLogger();

        AuditTrailFactory::create($pdo, new FixedClock(), $logger, extraSecretKeys: ['iban'])->record('event', 'admin', 1, 'customer', 2, metadata: CyclicArrays::tree());

        $this->assertSame(['warning'], array_column($logger->logs, 'level'));
        $this->assertContains('{"error":"Metadata dropped due to encoding error"}', $this->stored($pdo));
    }

    /** @return list<mixed> The values of the last statement. */
    private function stored(FakePdo $pdo): array
    {
        $statement = $pdo->lastStatement;
        $this->assertInstanceOf(FakeStatement::class, $statement);

        return [...array_values($statement->executedParams), ...array_values($statement->boundValues)];
    }
}
