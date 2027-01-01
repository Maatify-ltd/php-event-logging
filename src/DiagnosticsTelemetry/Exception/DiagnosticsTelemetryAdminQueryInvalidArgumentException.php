<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DiagnosticsTelemetry\Exception;

use Maatify\EventLogging\Exception\EventLoggingExceptionInterface;
use Maatify\Exceptions\Exception\Validation\InvalidArgumentMaatifyException;

/** Rejects an invalid filter of an admin page of diagnostics telemetry events, and an invalid argument of a report. */
final class DiagnosticsTelemetryAdminQueryInvalidArgumentException extends InvalidArgumentMaatifyException implements EventLoggingExceptionInterface
{
    /** An ID has a value that no event can have. */
    public static function invalidId(string $field): self
    {
        return new self("Invalid DiagnosticsTelemetry Admin Query ID: {$field}");
    }

    /** The text of a filter or sort field has more characters than allowed. */
    public static function invalidLength(string $field): self
    {
        return new self("Invalid DiagnosticsTelemetry Admin Query length: {$field}");
    }

    /** The text of a filter or sort field is not valid UTF-8. */
    public static function invalidEncoding(string $field): self
    {
        return new self("Invalid DiagnosticsTelemetry Admin Query UTF-8 encoding: {$field}");
    }

    /** The start of the range is later than its end. */
    public static function invalidDateRange(): self
    {
        return new self("Invalid DiagnosticsTelemetry Admin Query date range: after must be before or equal to before");
    }

    /** The year of the date in UTC is below 0 or above 9999. */
    public static function dateOutOfRange(string $field): self
    {
        return new self('Invalid DiagnosticsTelemetry Admin Query date outside the years 0 to 9999 in UTC: ' . $field);
    }

    /** A report was asked for without `after` or `before`. */
    public static function missingDateRange(): self
    {
        return new self('Invalid DiagnosticsTelemetry Admin Query date range: a report needs after and before');
    }

    /** The length of the lists of a report is out of range. */
    public static function invalidTop(int $max): self
    {
        return new self('Invalid DiagnosticsTelemetry Admin Query top: it must be from 1 to ' . $max);
    }

    /** The range of a trend needs more periods than allowed. */
    public static function tooManyPeriods(int $max): self
    {
        return new self('Invalid DiagnosticsTelemetry Admin Query date range: a trend can have at most ' . $max . ' periods');
    }

    /** `contains` names a field that cannot be searched, or has a value that is not text. */
    public static function invalidContainsFilter(): self
    {
        return new self('Invalid DiagnosticsTelemetry Admin Query contains filter');
    }
}
