<?php

declare(strict_types=1);

namespace Maatify\EventLogging\AuthoritativeAudit\Service;

use Maatify\EventLogging\AuthoritativeAudit\Enum\AuthoritativeAuditActorTypeInterface;

/** Default rules for authoritative audit events. */
class AuthoritativeAuditDefaultPolicy implements AuthoritativeAuditPolicyInterface
{
    /**
     * Uppercases the value. Hosts may use actor types beyond the package's own.
     */
    public function normalizeActorType(AuthoritativeAuditActorTypeInterface|string $actorType): string
    {
        if ($actorType instanceof AuthoritativeAuditActorTypeInterface) {
            $value = $actorType->value();
        } else {
            $value = $actorType;
        }

        return strtoupper($value);
    }

    /**
     * Rejects a payload with `password`, `secret` or `token` in an array key, or with a key that names a one-time code or
     * a session secret, such as `otp` or `session_id`, unless its value is a boolean or null. Keys of nested arrays count
     * too. Also rejects a payload whose arrays have more than 31 nested levels, as an array that contains itself always
     * has.
     *
     * It does not inspect values or the properties of objects, so the host must not pass secrets there.
     *
     * @param array<mixed> $payload
     */
    public function validatePayload(array $payload): bool
    {
        return PayloadRules::problem($payload) === null;
    }
}
