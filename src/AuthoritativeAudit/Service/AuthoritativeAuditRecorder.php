<?php

declare(strict_types=1);

namespace Maatify\EventLogging\AuthoritativeAudit\Service;

use Maatify\EventLogging\AuthoritativeAudit\Command\RecordAuthoritativeAuditCommand;
use Maatify\EventLogging\AuthoritativeAudit\DTO\AuthoritativeAuditOutboxWriteDTO;
use Maatify\EventLogging\AuthoritativeAudit\Enum\AuthoritativeAuditActorTypeInterface;
use Maatify\EventLogging\AuthoritativeAudit\Enum\AuthoritativeAuditRiskLevelEnum;
use Maatify\EventLogging\AuthoritativeAudit\Exception\AuthoritativeAuditInvalidArgumentException;
use Maatify\EventLogging\AuthoritativeAudit\Exception\AuthoritativeAuditStorageException;
use Maatify\EventLogging\AuthoritativeAudit\Repository\AuthoritativeAuditOutboxWriterInterface;
use Maatify\EventLogging\Common\ExtraSecretKeys;
use Maatify\EventLogging\Common\TextLimiter;
use Maatify\SharedCommon\Contracts\ClockInterface;
use Ramsey\Uuid\Uuid;

/**
 * Records authoritative audit events and fails closed.
 *
 * Call it inside the database transaction of the audited change, on the same connection. The event is then stored
 * only if the change is, and a failure reaches the caller, who must roll back.
 */
class AuthoritativeAuditRecorder
{
    private const int MAX_ACTOR_TYPE_LENGTH = 32;

    private readonly AuthoritativeAuditPolicyInterface $policy;
    private readonly ExtraSecretKeys $extraSecretKeys;

    /**
     * @param AuthoritativeAuditPolicyInterface|null $policy Null uses the default policy.
     * @param list<string> $extraSecretKeys Names of secrets in addition to those that the package recognizes. A payload
     *     with a key that contains one of them is rejected, whatever the policy says.
     * @throws AuthoritativeAuditInvalidArgumentException When a name is no text or has no letter or digit.
     */
    public function __construct(
        private readonly AuthoritativeAuditOutboxWriterInterface $writer,
        private readonly ClockInterface $clock,
        ?AuthoritativeAuditPolicyInterface $policy = null,
        array $extraSecretKeys = [],
    ) {
        $this->policy = $policy ?? new AuthoritativeAuditDefaultPolicy();
        $this->extraSecretKeys = ExtraSecretKeys::from($extraSecretKeys)
            ?? throw new AuthoritativeAuditInvalidArgumentException(ExtraSecretKeys::RULE);
    }

    /**
     * Records one event from separate arguments. {@see RecordAuthoritativeAuditCommand} describes them.
     *
     * @param int|string|null $actorId ID of the actor. A float or a bool is not valid.
     * @param int|string|null $targetId ID of the target. A float or a bool is not valid.
     * @param array<mixed> $payload
     * @throws AuthoritativeAuditStorageException When the event cannot be stored.
     * @throws AuthoritativeAuditInvalidArgumentException When a value is not valid.
     */
    public function record(
        string $action,
        AuthoritativeAuditRiskLevelEnum|string $riskLevel,
        AuthoritativeAuditActorTypeInterface|string $actorType,
        int|string|float|bool|null $actorId,
        string $targetType,
        int|string|float|bool|null $targetId,
        array $payload,
        string $correlationId,
    ): void {
        $this->recordCommand(new RecordAuthoritativeAuditCommand(
            action: $action,
            riskLevel: $riskLevel,
            actorType: $actorType,
            actorId: $actorId,
            targetType: $targetType,
            targetId: $targetId,
            payload: $payload,
            correlationId: $correlationId,
        ));
    }

    /**
     * Assigns the event ID and time, and writes the event to the outbox.
     *
     * The payload is stored as given. An exception from a custom policy, writer or clock reaches the caller
     * unchanged. Long action, target type and correlation ID values are cut to their column size.
     *
     * @throws AuthoritativeAuditStorageException When the event cannot be stored.
     * @throws AuthoritativeAuditInvalidArgumentException When the policy rejects the payload, the payload has an extra
     *     secret key, the risk level is not supported, or the actor type is blank or longer than 32 characters.
     */
    public function recordCommand(RecordAuthoritativeAuditCommand $command): void
    {
        if (!$this->policy->validatePayload($command->payload)) {
            // Another policy, also one that extends the default, can have its own reason, which is not known here.
            $problem = $this->policy::class === AuthoritativeAuditDefaultPolicy::class ? PayloadRules::problem($command->payload) : null;

            throw new AuthoritativeAuditInvalidArgumentException('The policy rejected the authoritative audit payload' . ($problem === null ? '.' : ": {$problem}"));
        }

        $problem = $this->extraSecretKeys->isEmpty() ? null : PayloadRules::extraProblem($command->payload, $this->extraSecretKeys);
        if ($problem !== null) {
            throw new AuthoritativeAuditInvalidArgumentException("The authoritative audit payload was rejected: {$problem}");
        }

        $riskLevelStr = $this->riskLevel($command->riskLevel);
        $normalizedActorType = $this->actorType($command->actorType);

        $dto = new AuthoritativeAuditOutboxWriteDTO(
            eventId: Uuid::uuid4()->toString(),
            actorType: $normalizedActorType,
            actorId: $command->actorId,
            action: $this->truncateString($command->action, 128),
            targetType: $this->truncateString($command->targetType, 64),
            targetId: $command->targetId,
            riskLevel: $riskLevelStr,
            payload: $command->payload,
            correlationId: $this->truncateString($command->correlationId, 36),
            createdAt: $this->clock->now(),
        );

        $this->writer->write($dto);
    }

    /** @throws AuthoritativeAuditInvalidArgumentException When the value is not a supported risk level. */
    private function riskLevel(AuthoritativeAuditRiskLevelEnum|string $riskLevel): string
    {
        if (is_string($riskLevel)) {
            $riskLevel = AuthoritativeAuditRiskLevelEnum::tryFrom(strtoupper($riskLevel))
                ?? throw new AuthoritativeAuditInvalidArgumentException('Authoritative audit risk level must be LOW, MEDIUM, HIGH or CRITICAL.');
        }

        return $riskLevel->value;
    }

    /** @throws AuthoritativeAuditInvalidArgumentException When the normalized value is empty or exceeds its column. */
    private function actorType(AuthoritativeAuditActorTypeInterface|string $actorType): string
    {
        $normalized = $this->policy->normalizeActorType($actorType);
        if (trim($normalized) === '' || mb_strlen($normalized, 'UTF-8') > self::MAX_ACTOR_TYPE_LENGTH) {
            throw new AuthoritativeAuditInvalidArgumentException('Authoritative audit actor type must have 1 to 32 characters.');
        }

        return $normalized;
    }

    /**
     * Cuts by characters and repairs nothing. From the first byte that is not valid UTF-8, each byte counts as one
     * character. When such a byte remains after the cut, the database in strict SQL mode rejects the text.
     *
     * @param positive-int $limit
     */
    private function truncateString(string $value, int $limit): string
    {
        // This text has `?` in place of the first invalid byte, so both texts are the same only up to there.
        $repaired = TextLimiter::limit($value, $limit);
        $valid = strspn($value ^ $repaired, "\0");

        return substr($value, 0, $valid + $limit - mb_strlen(substr($repaired, 0, $valid), 'UTF-8'));
    }
}
