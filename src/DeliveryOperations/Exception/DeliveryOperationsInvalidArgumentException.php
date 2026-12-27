<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DeliveryOperations\Exception;

use Maatify\EventLogging\Common\HostId;
use Maatify\EventLogging\Exception\EventLoggingExceptionInterface;
use Maatify\Exceptions\Exception\Validation\InvalidArgumentMaatifyException;

/**
 * Rejects an invalid delivery operations command value, primitive query, age of old events or retry setting.
 */
final class DeliveryOperationsInvalidArgumentException extends InvalidArgumentMaatifyException implements EventLoggingExceptionInterface
{
    /** Only one of the two cursor values was given. */
    public static function incompleteCursor(): self
    {
        return new self('Both cursorOccurredAt and cursorId are required to continue a page.');
    }
    /** A filter has an ID that no event can have. */
    public static function invalidId(string $field): self
    {
        return new self($field . ' ' . HostId::RULE);
    }
    /** The year of the date in UTC is below 0 or above 9999. */
    public static function dateOutOfRange(string $field): self
    {
        return new self('Date is outside the years 0 to 9999 in UTC: ' . $field);
    }
    /** The age of the events to move or delete is out of range. */
    public static function invalidAge(int $max): self
    {
        return new self('olderThanDays must be from 1 to ' . $max);
    }
    /** A wait before an attempt is out of range, or not longer than the wait before it. */
    public static function invalidWaits(int $max): self
    {
        return new self('Each wait must be a number of seconds from 1 to ' . $max . ' and longer than the one before.');
    }
    /** A claim cannot last this long. */
    public static function invalidClaim(int $max): self
    {
        return new self('claimSeconds must be from 1 to ' . $max);
    }
    /** An attempt that failed has a number from 1. */
    public static function invalidAttempt(): self
    {
        return new self('The number of a failed attempt must be 1 or greater.');
    }
}
