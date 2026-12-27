<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DeliveryOperations\Exception;

use Maatify\EventLogging\Exception\EventLoggingExceptionInterface;
use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;

/**
 * A delivery operation could not be written, read, claimed, moved or deleted.
 *
 * The recorder catches it. Queries, retries and the archiver let it reach the caller. Retries and the archiver also
 * throw it when they cannot use the connection, and the archiver when it cannot use the archive table.
 */
final class DeliveryOperationsStorageException extends SystemMaatifyException implements EventLoggingExceptionInterface
{
    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return ErrorCodeEnum::MAATIFY_ERROR;
    }
}
