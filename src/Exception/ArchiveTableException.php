<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Exception;

use Maatify\Exceptions\Contracts\ErrorCodeInterface;
use Maatify\Exceptions\Enum\ErrorCodeEnum;
use Maatify\Exceptions\Exception\System\SystemMaatifyException;

/**
 * An archive table is missing, or could not keep every value of the event table.
 *
 * Repositories translate it to their domain storage exception and keep it as the previous throwable.
 *
 * @internal
 */
final class ArchiveTableException extends SystemMaatifyException implements EventLoggingExceptionInterface
{
    public static function differentColumns(string $archive, string $events): self
    {
        return new self("The columns of $archive must exist and be the same as those of $events.");
    }

    protected function defaultErrorCode(): ErrorCodeInterface
    {
        return ErrorCodeEnum::MAATIFY_ERROR;
    }
}
