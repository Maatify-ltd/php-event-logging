<?php

declare(strict_types=1);

namespace Maatify\EventLogging\AuthoritativeAudit\Exception;

use Maatify\EventLogging\Exception\EventLoggingExceptionInterface;
use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;

/**
 * An authoritative audit event could not be written, read, copied to the log or moved to the archive.
 *
 * The recorder lets it reach the caller, so the audited change can be rolled back. Queries and the archiver let it reach
 * the caller too. The outbox worker throws it when a database or the pending table cannot be used, and counts the failure
 * of a single event instead. The worker and the archiver also throw it when they cannot use the connection, and the
 * archiver when it cannot use the archive table.
 */
final class AuthoritativeAuditStorageException extends SystemMaatifyException implements EventLoggingExceptionInterface
{
    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return ErrorCodeEnum::MAATIFY_ERROR;
    }
}
