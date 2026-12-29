<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Unit\AuthoritativeAudit\Service;

use Maatify\EventLogging\AuthoritativeAudit\Exception\AuthoritativeAuditInvalidArgumentException;
use Maatify\EventLogging\AuthoritativeAudit\Command\RecordAuthoritativeAuditCommand;
use Maatify\EventLogging\AuthoritativeAudit\Repository\AuthoritativeAuditOutboxWriterInterface;
use Maatify\EventLogging\AuthoritativeAudit\DTO\AuthoritativeAuditOutboxWriteDTO;
use Maatify\EventLogging\AuthoritativeAudit\Enum\AuthoritativeAuditRiskLevelEnum;
use Maatify\EventLogging\AuthoritativeAudit\Exception\AuthoritativeAuditStorageException;
use Maatify\EventLogging\AuthoritativeAudit\Service\AuthoritativeAuditDefaultPolicy;
use Maatify\EventLogging\AuthoritativeAudit\Service\AuthoritativeAuditPolicyInterface;
use Maatify\EventLogging\AuthoritativeAudit\Service\AuthoritativeAuditRecorder;
use Maatify\EventLogging\Tests\Support\CyclicArrays;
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

    /** @param array<mixed>|null $payload Null is an array that contains itself, which PHPUnit cannot show. */
    #[DataProvider('rejectedPayloads')]
    public function testARejectedPayloadNamesItsReason(?array $payload, string $reason): void
    {
        $payload ??= CyclicArrays::tree();
        $writer = $this->createMock(AuthoritativeAuditOutboxWriterInterface::class);
        $writer->expects($this->never())->method('write');

        try {
            (new AuthoritativeAuditRecorder($writer, new FixedClock()))->record('action', 'HIGH', 'admin', 1, 'user', 2, $payload, 'correlation');
            $this->fail('The payload was accepted.');
        } catch (AuthoritativeAuditInvalidArgumentException $exception) {
            $this->assertSame("The policy rejected the authoritative audit payload: {$reason}", $exception->getMessage());
        }
    }

    /** @return iterable<string, array{array<mixed>|null, string}> */
    public static function rejectedPayloads(): iterable
    {
        $secret = ' looks like the name of a secret. Leave secrets out, and give other data another key.';
        yield 'a flag' => [['role' => 'editor', 'password_changed' => true], 'the key "password_changed"' . $secret];
        yield 'nested, after an accepted array' => [['a' => ['b' => 1], 'c' => [['otp' => 'hidden-value']]], 'the key "otp"' . $secret];
        yield 'every plain character' => [['Az09_.-token' => 'hidden-value'], 'the key "Az09_.-token"' . $secret];
        yield 'longest name' => [[str_repeat('a', 59) . 'token' => 1], 'the key "' . str_repeat('a', 59) . 'token"' . $secret];
        yield 'too long for a name' => [[str_repeat('a', 60) . 'token' => 1], 'one of its keys' . $secret];
        yield 'data in the key' => [['token of person@example.com' => 1], 'one of its keys' . $secret];
        yield 'data before a plain name' => [["person@example.com\ntoken" => 1], 'one of its keys' . $secret];
        yield 'new line at the end' => [["token\n" => 1], 'one of its keys' . $secret];
        yield 'too deep' => [null, 'it has more than 31 nested levels or contains itself.'];
    }

    public function testAnotherPolicyGivesNoReason(): void
    {
        $extended = new class extends AuthoritativeAuditDefaultPolicy {
            public function validatePayload(array $payload): bool
            {
                return false;
            }
        };
        $own = $this->createStub(AuthoritativeAuditPolicyInterface::class);
        $own->method('validatePayload')->willReturn(false);

        foreach ([$extended, $own] as $policy) {
            $recorder = new AuthoritativeAuditRecorder($this->createStub(AuthoritativeAuditOutboxWriterInterface::class), new FixedClock(), $policy);
            try {
                $recorder->record('action', 'HIGH', 'admin', 1, 'user', 2, ['password' => 'hidden-value'], 'correlation');
                $this->fail('The payload was accepted.');
            } catch (AuthoritativeAuditInvalidArgumentException $exception) {
                $this->assertSame('The policy rejected the authoritative audit payload.', $exception->getMessage());
            }
        }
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
