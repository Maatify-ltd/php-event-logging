<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Unit\AuthoritativeAudit\Service;

use Maatify\EventLogging\AuthoritativeAudit\Exception\AuthoritativeAuditInvalidArgumentException;
use Maatify\EventLogging\AuthoritativeAudit\Command\RecordAuthoritativeAuditCommand;
use Maatify\EventLogging\AuthoritativeAudit\Repository\AuthoritativeAuditOutboxWriterInterface;
use Maatify\EventLogging\AuthoritativeAudit\DTO\AuthoritativeAuditOutboxWriteDTO;
use Maatify\EventLogging\AuthoritativeAudit\Enum\AuthoritativeAuditRiskLevelEnum;
use Maatify\EventLogging\AuthoritativeAudit\Exception\AuthoritativeAuditStorageException;
use Maatify\EventLogging\AuthoritativeAudit\Service\AuthoritativeAuditPolicyInterface;
use Maatify\EventLogging\AuthoritativeAudit\Service\AuthoritativeAuditRecorder;
use Maatify\EventLogging\Tests\Support\FixedClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AuthoritativeAuditRecorderTest extends TestCase
{
    public function testRecordCommandSuccessfulPath(): void
    {
        $clock = new FixedClock();
        $writer = $this->createMock(AuthoritativeAuditOutboxWriterInterface::class);

        $writer->expects($this->once())
            ->method('write')
            ->with($this->callback(function (AuthoritativeAuditOutboxWriteDTO $dto) use ($clock) {
                return $dto->action === 'test-action'
                    && $dto->targetType === 'user'
                    && $dto->targetId === '123'
                    && $dto->riskLevel === 'HIGH'
                    && $dto->actorType === 'SYSTEM'
                    && $dto->actorId === '456'
                    && $dto->payload === ['key' => 'value']
                    && $dto->correlationId === 'corr-123'
                    && $dto->createdAt === $clock->now();
            }));

        $recorder = new AuthoritativeAuditRecorder($writer, $clock);

        $command = new RecordAuthoritativeAuditCommand(
            action: 'test-action',
            riskLevel: AuthoritativeAuditRiskLevelEnum::HIGH,
            actorType: 'system',
            actorId: 456,
            targetType: 'user',
            targetId: 123,
            payload: ['key' => 'value'],
            correlationId: 'corr-123',
        );

        $recorder->recordCommand($command);
    }

    public function testRecordSuccessfulPath(): void
    {
        $clock = new FixedClock();
        $writer = $this->createMock(AuthoritativeAuditOutboxWriterInterface::class);

        $writer->expects($this->once())
            ->method('write')
            ->with($this->callback(function (AuthoritativeAuditOutboxWriteDTO $dto) {
                return $dto->action === 'test-action'
                    && $dto->targetType === 'user'
                    && $dto->targetId === '123'
                    && $dto->riskLevel === 'HIGH'
                    && $dto->actorType === 'SYSTEM'
                    && $dto->actorId === '456'
                    && $dto->payload === ['key' => 'value']
                    && $dto->correlationId === 'corr-123';
            }));

        $recorder = new AuthoritativeAuditRecorder($writer, $clock);

        $recorder->record(
            action: 'test-action',
            riskLevel: AuthoritativeAuditRiskLevelEnum::HIGH,
            actorType: 'system',
            actorId: 456,
            targetType: 'user',
            targetId: 123,
            payload: ['key' => 'value'],
            correlationId: 'corr-123',
        );
    }

    public function testInvalidPayloadThrowsException(): void
    {
        $clock = new FixedClock();
        $writer = $this->createMock(AuthoritativeAuditOutboxWriterInterface::class);

        $recorder = new AuthoritativeAuditRecorder($writer, $clock);

        $this->expectException(AuthoritativeAuditInvalidArgumentException::class);

        $recorder->record(
            action: 'test-action',
            riskLevel: AuthoritativeAuditRiskLevelEnum::HIGH,
            actorType: 'system',
            actorId: 456,
            targetType: 'user',
            targetId: 123,
            payload: ['password' => 'secret'], // Contains a secret, policy should reject
            correlationId: 'corr-123',
        );
    }

    public function testStorageFailureThrowsStorageException(): void
    {
        $clock = new FixedClock();
        $writer = $this->createMock(AuthoritativeAuditOutboxWriterInterface::class);

        $writer->method('write')->willThrowException(new AuthoritativeAuditStorageException('Storage failed'));

        $recorder = new AuthoritativeAuditRecorder($writer, $clock);

        $this->expectException(AuthoritativeAuditStorageException::class);

        $recorder->record(
            action: 'test-action',
            riskLevel: AuthoritativeAuditRiskLevelEnum::HIGH,
            actorType: 'system',
            actorId: 456,
            targetType: 'user',
            targetId: 123,
            payload: ['key' => 'value'],
            correlationId: 'corr-123',
        );
    }

    public function testTextIsCutByCharactersWhateverTheHostDefaultEncodingIs(): void
    {
        $writer = $this->createMock(AuthoritativeAuditOutboxWriterInterface::class);
        $writer->expects($this->once())->method('write')->with($this->callback(
            static fn(AuthoritativeAuditOutboxWriteDTO $dto): bool => $dto->action === str_repeat('ع', 128)
                && $dto->targetType === str_repeat('ع', 64)
                && $dto->correlationId === str_repeat('ع', 36),
        ));
        $text = str_repeat('ع', 200);
        $encoding = mb_internal_encoding();
        mb_internal_encoding('ISO-8859-1');

        try {
            (new AuthoritativeAuditRecorder($writer, new FixedClock()))->record($text, 'HIGH', 'ADMIN', 1, $text, 1, [], $text);
        } finally {
            mb_internal_encoding($encoding);
        }
    }

    #[DataProvider('invalidTexts')]
    public function testInvalidUtf8IsCutOffOrKeptButNeverRepaired(string $action, string $expected, int|string $setting): void
    {
        $writer = $this->createMock(AuthoritativeAuditOutboxWriterInterface::class);
        $writer->expects($this->once())->method('write')->with($this->callback(
            static fn(AuthoritativeAuditOutboxWriteDTO $dto): bool => $dto->action === $expected,
        ));
        $previous = mb_substitute_character();
        mb_substitute_character($setting);

        try {
            (new AuthoritativeAuditRecorder($writer, new FixedClock()))->record($action, 'HIGH', 'ADMIN', 1, 'user', 1, [], 'correlation');
        } finally {
            mb_substitute_character($previous);
        }
    }

    /** @return iterable<string, array{string, string, int|string}> */
    public static function invalidTexts(): iterable
    {
        foreach (['PHP default' => 0x3F, 'host removes invalid characters' => 'none'] as $name => $setting) {
            yield "short, $name" => ["a\xFF", "a\xFF", $setting];
            yield "past the limit, $name" => [str_repeat('a', 128) . "\xFF", str_repeat('a', 128), $setting];
            yield "before the limit, $name" => ["\xFF" . str_repeat('a', 200), "\xFF" . str_repeat('a', 127), $setting];
            yield "at the limit, $name" => [str_repeat('é', 127) . "\xE2\x82" . 'aa', str_repeat('é', 127) . "\xE2", $setting];
        }
    }

    public function testTheActorTypeOfAHostPolicyIsMeasuredInCharacters(): void
    {
        $policy = $this->createStub(AuthoritativeAuditPolicyInterface::class);
        $policy->method('normalizeActorType')->willReturnArgument(0);
        $policy->method('validatePayload')->willReturn(true);
        $writer = $this->createMock(AuthoritativeAuditOutboxWriterInterface::class);
        $writer->expects($this->once())->method('write')->with($this->callback(
            static fn(AuthoritativeAuditOutboxWriteDTO $dto): bool => $dto->actorType === str_repeat('é', 32),
        ));
        $recorder = new AuthoritativeAuditRecorder($writer, new FixedClock(), $policy);

        $recorder->record('action', 'HIGH', str_repeat('é', 32), null, 'user', null, [], 'correlation');

        $this->expectException(AuthoritativeAuditInvalidArgumentException::class);
        $this->expectExceptionMessage('Authoritative audit actor type must have 1 to 32 characters.');
        $recorder->record('action', 'HIGH', str_repeat('é', 33), null, 'user', null, [], 'correlation');
    }
}
