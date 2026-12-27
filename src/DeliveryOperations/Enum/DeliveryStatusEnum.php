<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DeliveryOperations\Enum;

/** Common delivery states. A command also accepts other text, and the package does not check the order of states. */
enum DeliveryStatusEnum: string
{
    case QUEUED = 'QUEUED';
    /** An attempt is running. The package records it when `claimDue()` returns a delivery. */
    case SENDING = 'SENDING';
    case SENT = 'SENT';
    case DELIVERED = 'DELIVERED';
    case FAILED = 'FAILED';
    case RETRYING = 'RETRYING';
    case FAILED_PERMANENT = 'FAILED_PERMANENT';
}
