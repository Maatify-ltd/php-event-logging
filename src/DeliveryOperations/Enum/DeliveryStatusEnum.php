<?php

declare(strict_types=1);

namespace Maatify\EventLogging\DeliveryOperations\Enum;

/** Common delivery states. A command also accepts other text, and the package does not check the order of states. */
enum DeliveryStatusEnum: string
{
    /**
     * The work waits for its first attempt. `claimDue()` does not return it. To get the first attempt from there, record
     * `RETRYING` instead, with a `deliveryId`, the attempt number 0, and the time at which it is due as `scheduledAt`.
     */
    case QUEUED = 'QUEUED';
    /**
     * An attempt is running. The package records it when `claimDue()` returns a delivery. Without a later event, the
     * delivery is due again once the `scheduledAt` of this event has come.
     */
    case SENDING = 'SENDING';
    case SENT = 'SENT';
    case DELIVERED = 'DELIVERED';
    /** The delivery failed. `claimDue()` does not return it, and `failedPermanently()` does not list it. */
    case FAILED = 'FAILED';
    /**
     * The delivery waits for another attempt. `claimDue()` returns it once the `scheduledAt` of this event has come, if the
     * event has a `deliveryId` and an attempt is left.
     */
    case RETRYING = 'RETRYING';
    /** No attempt is left, or another one makes no sense. `failedPermanently()` lists the delivery. */
    case FAILED_PERMANENT = 'FAILED_PERMANENT';
}
