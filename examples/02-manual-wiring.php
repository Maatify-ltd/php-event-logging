<?php

declare(strict_types=1);

require_once __DIR__ . '/00-bootstrap.php';

use Maatify\EventLogging\BehaviorTrace\Enum\BehaviorTraceActorTypeEnum;
use Maatify\EventLogging\BehaviorTrace\Repository\Mysql\BehaviorTraceWriterMysqlRepository;
use Maatify\EventLogging\BehaviorTrace\Service\BehaviorTraceRecorder;

/**
 * 02 - Manual Wiring
 *
 * Create the recorder of one domain without a factory. Most applications do not need this. The factory of the domain,
 * such as BehaviorTraceFactory::create(), does the same in one call.
 */

$logger = example_logger();
$recorder = new BehaviorTraceRecorder(
    writer: new BehaviorTraceWriterMysqlRepository(example_pdo()),
    clock: example_clock(),
    fallbackLogger: $logger,
);

$recorder->record(
    action: 'customer.delete',
    actorType: BehaviorTraceActorTypeEnum::ADMIN,
    actorId: 12,
    entityType: 'customer',
    entityId: 124,
);

example_require_no_reports($logger);
echo "Recorded one event without a factory.\n";
