<?php

declare(strict_types=1);

require __DIR__ . '/consumer.php';

/**
 * Runs every example as its own process against the installed package.
 *
 * Fail-open domains hide a storage failure from the exit code, so each example is also checked by the rows it
 * stores. An example that is missing from this list fails the run.
 */
$expected = [
    '01-factory-provider.php' => ['Recorded one event through the provider.', ['maa_event_logging_behavior_trace' => 1]],
    '02-manual-wiring.php' => ['Recorded one event without a factory.', ['maa_event_logging_behavior_trace' => 1]],
    '03-authoritative-audit-record.php' => ['Recorded the change of the role.', [
        'maa_event_logging_authoritative_audit_outbox' => 1,
        'maa_event_logging_authoritative_audit_pending' => 1,
    ]],
    '04-audit-trail-record.php' => ['Recorded audit trail events', ['maa_event_logging_audit_trail' => 2]],
    '05-security-signal-record.php' => ['Recorded security signal', ['maa_event_logging_security_signals' => 1]],
    '06-behavior-trace-record.php' => ['Recorded behavior trace', ['maa_event_logging_behavior_trace' => 1]],
    '07-diagnostics-telemetry-record.php' => ['Recorded diagnostics telemetry', ['maa_event_logging_diagnostics_telemetry' => 1]],
    '08-delivery-operation-record.php' => ['Recorded delivery operation', ['maa_event_logging_delivery_operations' => 1]],
    '09-admin-read-audit-trail.php' => ["Found 2 events (page 1 of 1, 2 of 2 events match).\n- customer.export at ", []],
    // The worker of example 16 has not copied the event of example 03 yet.
    '10-admin-read-authoritative-audit.php' => ["Found 0 events (page 1 of 0, 0 of 0 events match).\nRun example 03 to record an event, and then example 16 to copy it to the log.", []],
    '11-cursor-pagination.php' => [implode("\n", [
        // Example 04 stored customer.view and then customer.export. Each must arrive in its own batch, newest first.
        '- Batch 1, audit trail event: customer.export',
        '- Batch 2, audit trail event: customer.view',
        'Fetched 2 rows, newest first.',
        // Examples 01, 02 and 06 stored these.
        '- Behavior trace event: customer.create',
        '- Behavior trace event: customer.delete',
        '- Behavior trace event: customer.update',
        'Read 3 rows, oldest first.',
    ]), []],
    '12-custom-policy.php' => ['The signal of a customer was stored for the actor type USER.', ['maa_event_logging_security_signals' => 1]],
    '13-psr-fallback-logger.php' => ['The request continues, although the event was not stored.', []],
    '14-di-bindings.php' => ["Service\\BehaviorTraceRecorder\nResolved Maatify\\EventLogging\\AuditTrail\\Service\\AuditTrailReader", []],
    '15-request-context.php' => ['Recorded two events of one request', [
        'maa_event_logging_behavior_trace' => 1,
        'maa_event_logging_delivery_operations' => 1,
    ]],
    // Example 03 stored the event that this one copies.
    '16-outbox-worker.php' => ["Copied 1 events, 0 failed, 0 still wait.\n- role.assign (HIGH)", [
        'maa_event_logging_authoritative_audit_log' => 1,
        'maa_event_logging_authoritative_audit_pending' => -1,
    ]],
    // Example 04 stored both events.
    '17-audit-trail-report.php' => ["Counted 2 events of 1 actors.\n- customer.export: 1\n- customer.view: 1\nDays: 7\n", []],
    // The events of example 04 are new, so nothing is moved.
    '18-archive.php' => ["Moved 0 events to the archive.\nDeleted 0 archived events.\nFound 2 events in both tables.", []],
    // The new event, its claim and its failure. The events of examples 08 and 15 have no delivery ID.
    '19-delivery-retries.php' => ["Attempt 1 of order-1001-confirmation: RETRYING\n0 deliveries failed permanently.", ['maa_event_logging_delivery_operations' => 3]],
    // The two events of example 04.
    '20-admin-endpoint.php' => [implode("\n", [
        'All events: 200 eventKey="customer.export" eventKey="customer.view" page=1 perPage=20 filtered=2 totalPages=1 hasNext=false hasPrevious=false total=2 offset=+04:00 fields=eventId,occurredAt,eventKey,actorType,actorId,entityType,entityId',
        'First page of two: 200 eventKey="customer.export" page=1 perPage=1 filtered=2 totalPages=2 hasNext=true hasPrevious=false total=2 offset=+04:00 fields=eventId,occurredAt,eventKey,actorType,actorId,entityType,entityId',
        'Second page, oldest first: 200 eventKey="customer.export" page=2 perPage=1 filtered=2 totalPages=2 hasNext=false hasPrevious=true total=2 offset=+04:00 fields=eventId,occurredAt,eventKey,actorType,actorId,entityType,entityId',
        'One event key: 200 eventKey="customer.view" page=1 perPage=20 filtered=1 totalPages=1 hasNext=false hasPrevious=false total=2 offset=+04:00 fields=eventId,occurredAt,eventKey,actorType,actorId,entityType,entityId',
        'Another customer: 200 page=1 perPage=20 filtered=0 totalPages=0 hasNext=false hasPrevious=false total=2',
        'Another actor type: 200 page=1 perPage=20 filtered=0 totalPages=0 hasNext=false hasPrevious=false total=2',
        'Another subject type: 200 page=1 perPage=20 filtered=0 totalPages=0 hasNext=false hasPrevious=false total=2',
        'Another request: 200 page=1 perPage=20 filtered=0 totalPages=0 hasNext=false hasPrevious=false total=2',
        'Another correlation: 200 page=1 perPage=20 filtered=0 totalPages=0 hasNext=false hasPrevious=false total=2',
        'Before this week: 200 page=1 perPage=20 filtered=0 totalPages=0 hasNext=false hasPrevious=false total=2',
        'After today: 200 page=1 perPage=20 filtered=0 totalPages=0 hasNext=false hasPrevious=false total=2',
        'Only orders, asks for customers: 200 page=1 perPage=20 filtered=0 totalPages=0 hasNext=false hasPrevious=false',
        'No permission: 403 error="You may not read events."',
        'Unknown path: 404 error="There is nothing at this path."',
        'Unknown filter: 422 error="Use only these names: from, to, actorType, actorId, eventKey, entityType, entityId, subjectType, subjectId, requestId, correlationId, search, contains, page, perPage, direction."',
        'Actor ID without its type: 422 error="The filters are not valid."',
        'Subject ID without its type: 422 error="The filters are not valid."',
        'Page as an array: 422 error="page must be a single value."',
        'Impossible date: 422 error="from must be a date such as 2026-04-30."',
        'Date with a null byte: 422 error="from must be a date such as 2026-04-30."',
        'Report of 7 days: 200 actors=1 value="customer.export" value="customer.view" value="customer" offset=+04:00 days=7 eventsOfDays=2',
        'Report of 7 days, only orders: 200 actors=0 offset=+04:00 days=7 eventsOfDays=0',
        'Report of 7 days in Bogota: 200 actors=1 value="customer.export" value="customer.view" value="customer" offset=-05:00 days=7 eventsOfDays=2',
        'Report of 31 days: 200 actors=1 value="customer.export" value="customer.view" value="customer" offset=+04:00 days=31 eventsOfDays=2',
        'Report of 32 days: 422 error="A report needs from and to, and at most 31 days."',
        'Report without dates: 422 error="A report needs from and to, and at most 31 days."',
        'Report without a start: 422 error="A report needs from and to, and at most 31 days."',
        'Report without an end: 422 error="A report needs from and to, and at most 31 days."',
        'Last possible day: 200 eventKey="customer.export" eventKey="customer.view" page=1 perPage=20 filtered=2 totalPages=1 hasNext=false hasPrevious=false total=2 offset=+04:00 fields=eventId,occurredAt,eventKey,actorType,actorId,entityType,entityId',
        'Report of the last possible day: 200 actors=0 offset=+04:00 days=1 eventsOfDays=0',
        'Last possible day in Bogota: 422 error="The filters are not valid."',
        'Search in the metadata: 200 eventKey="customer.export" page=1 perPage=20 filtered=1 totalPages=1 hasNext=false hasPrevious=false total=2 offset=+04:00 fields=eventId,occurredAt,eventKey,actorType,actorId,entityType,entityId',
        'Part of the event key: 200 eventKey="customer.view" page=1 perPage=20 filtered=1 totalPages=1 hasNext=false hasPrevious=false total=2 offset=+04:00 fields=eventId,occurredAt,eventKey,actorType,actorId,entityType,entityId',
        'Search and a field that do not match together: 200 page=1 perPage=20 filtered=0 totalPages=0 hasNext=false hasPrevious=false total=2',
        'Search inside the last 7 days: 200 eventKey="customer.export" page=1 perPage=20 filtered=1 totalPages=1 hasNext=false hasPrevious=false total=2 offset=+04:00 fields=eventId,occurredAt,eventKey,actorType,actorId,entityType,entityId',
        'Report of 7 days with a search: 200 actors=1 value="customer.export" value="customer" offset=+04:00 days=7 eventsOfDays=1',
        'Only orders, searches: 200 page=1 perPage=20 filtered=0 totalPages=0 hasNext=false hasPrevious=false',
        'Blank search without permission: 200 eventKey="customer.export" eventKey="customer.view" page=1 perPage=20 filtered=2 totalPages=1 hasNext=false hasPrevious=false total=2 offset=+04:00 fields=eventId,occurredAt,eventKey,actorType,actorId,entityType,entityId',
        'Search without permission: 403 error="You may not search events."',
        'Report with a search without permission: 403 error="You may not search events."',
        'Part of a field without permission: 403 error="You may not search events."',
        'Unknown field to search: 422 error="The filters are not valid."',
        'Contains without a field: 422 error="contains must name a field, such as contains[eventKey]=view."',
        '2026-04-24 in Africa/Cairo: 2026-04-24T01:00:00.000000+03:00 to 2026-04-24T23:59:59.999999+03:00',
        '2026-10-29 in Africa/Cairo: 2026-10-29T00:00:00.000000+03:00 to 2026-10-29T23:59:59.999999+02:00',
        '2021-10-29 in Asia/Amman: 2021-10-29T00:00:00.000000+03:00 to 2021-10-29T23:59:59.999999+02:00',
        'Blank entity type: The entity type must not be blank.',
    ]), []],
    // Example 16 copied the only audit event. Without an argument, the script must not delete anything.
    '21-cron.php' => ['Copied 0 audit events, 0 failed, 0 still wait.', []],
    '22-small-application.php' => [implode("\n", [
        'Security: login.failed from 203.0.113.10 (WARNING)',
        'Access: ADMIN 12 did customer.view on customer 700',
        'Change: ADMIN 12 did role.assign on user 34 (HIGH)',
    ]), [
        'maa_event_logging_audit_trail' => 1,
        'maa_event_logging_authoritative_audit_log' => 1,
        'maa_event_logging_authoritative_audit_outbox' => 1,
        'maa_event_logging_security_signals' => 1,
    ]],
    // The rejected audit event stores nothing.
    '23-extra-secret-keys.php' => [implode("\n", [
        'Stored: {"country":"EG","customerIban":"[redacted]"}',
        'Rejected: The authoritative audit payload was rejected: the key "iban" looks like the name of a secret. Leave secrets out, and give other data another key.',
    ]), ['maa_event_logging_behavior_trace' => 1]],
    // The two events of example 04, and the event of the export itself.
    '24-csv-export.php' => ['The export is complete.', ['maa_event_logging_audit_trail' => 1]],
];

/** The script of the quick start in the Usage Guide, as a reader copies it, with the connection of this run. */
function harnessQuickStart(): string
{
    $guide = (string) file_get_contents(__DIR__ . '/vendor/maatify/php-event-logging/docs/guides/USAGE_GUIDE.md');
    harnessExpect(1, preg_match('/^## Quick start\n.*?^```php\n(<\?php\n.*?)^```$/ms', $guide, $match), 'script of the quick start');
    $connection = "'mysql:host=127.0.0.1;dbname=event_log;charset=utf8mb4', 'your_user', 'your_password'";
    harnessExpect(1, substr_count($match[1] ?? '', $connection), 'connection of the quick start');
    $values = array_map(static fn(string $name): string => var_export(harnessEnvironment("EVENT_LOGGING_TEST_MYSQL_{$name}"), true), ['DSN', 'USER', 'PASSWORD']);

    return str_replace($connection, implode(', ', $values), $match[1] ?? '');
}

/**
 * @param array<string, int> $before
 * @return array<string, int> The change of every table that has another number of rows than before.
 */
function harnessAddedRows(PDO $pdo, array $before): array
{
    $added = [];
    foreach (harnessRowCounts($pdo) as $table => $count) {
        if ($count !== $before[$table]) {
            $added[$table] = $count - $before[$table];
        }
    }

    return $added;
}

/** @return array{int, string} The exit status and everything the example printed. */
function harnessRunExample(string $file, string ...$arguments): array
{
    $lines = [];
    $command = [PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', '-d', 'error_log=', __DIR__ . "/examples/{$file}", ...$arguments];
    exec(implode(' ', array_map(escapeshellarg(...), $command)) . ' 2>&1', $lines, $status);

    return [$status, implode("\n", $lines)];
}

/**
 * @param array<string, string> $environment
 * @return array{int, string} The exit status and the error output, when PHP itself reports nothing.
 */
function harnessRunCronJob(string $job, array $environment): array
{
    $process = proc_open(
        [PHP_BINARY, '-d', 'display_errors=0', '-d', 'log_errors=0', __DIR__ . '/examples/21-cron.php', $job],
        [1 => ['file', '/dev/null', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        [...getenv(), ...$environment],
    );
    if ($process === false) {
        throw new RuntimeException('Cannot start the cron job.');
    }
    $output = (string) stream_get_contents($pipes[2]);

    return [proc_close($process), $output];
}

/**
 * Answers requests with the copied parts of examples 20 and 24 on a web server, where PHP has no STDERR.
 *
 * @param list<string> $paths
 * @return list<array{string, string, string}> The status line, the body and all headers of each answer.
 */
function harnessWebAnswers(array $paths): array
{
    $start = "<?php\n\ndeclare(strict_types=1);\n\nrequire_once __DIR__ . '/../vendor/autoload.php';\n";
    $copy = static function (string $file) use ($start): string {
        $code = explode("\n// Sample ", (string) file_get_contents(__DIR__ . "/examples/{$file}"));
        harnessExpect(2, count($code), "parts of {$file}");

        return str_replace("<?php\n\ndeclare(strict_types=1);\n\nrequire_once __DIR__ . '/00-bootstrap.php';\n", $start, $code[0]);
    };
    // The lines of the comment that say how to answer a request.
    $usage = static function (string $code): string {
        harnessExpect(true, preg_match_all('/^ \*     (.*)$/m', $code, $lines) > 0, 'lines that show the use');

        return implode("\n", $lines[1]);
    };
    $connect = "\n\$pdo = new PDO((string) getenv('DB_DSN'), (string) getenv('DB_USER'), (string) getenv('DB_PASSWORD'));\n";
    $endpoint = $copy('20-admin-endpoint.php');
    file_put_contents(__DIR__ . '/examples/web-endpoint.php', $endpoint . $connect . $usage($endpoint));
    // This copy is in a namespace, with the imports that the comment names.
    $export = str_replace("\n\nrequire_once", "\n\nnamespace App\\Admin;\n\nuse InvalidArgumentException;\nuse PDO;\n\nrequire_once", $copy('24-csv-export.php'));
    $provider = "\$provider = EventLoggingProviderFactory::createDefault(\$pdo, new \\Maatify\\SharedCommon\\Infrastructure\\SystemClock(new \\DateTimeZone('UTC')));\n\$adminId = 12;\n\$customerId = \$_GET['customer'];\n";
    file_put_contents(__DIR__ . '/examples/web-export.php', $export . $connect . $provider . $usage($export));

    $log = __DIR__ . '/web.log';
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-S', '127.0.0.1:0', '-t', __DIR__ . '/examples'], [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes);
    if ($process === false) {
        throw new RuntimeException('Cannot start the web server.');
    }

    try {
        $port = null;
        for ($wait = 0; $wait < 100 && $port === null; $wait++) {
            usleep(50_000);
            $port = preg_match('~\(http://127\.0\.0\.1:(\d+)\) started~', (string) file_get_contents($log), $match) === 1 ? $match[1] : null;
        }
        harnessExpect(true, $port !== null, 'start of the web server');
        $context = stream_context_create(['http' => ['ignore_errors' => true]]);
        $answers = [];
        foreach ($paths as $path) {
            $body = (string) file_get_contents("http://127.0.0.1:{$port}/{$path}", false, $context);
            $headers = http_get_last_response_headers() ?? [];
            $answers[] = [$headers[0] ?? '', $body, implode("\n", $headers)];
        }

        return $answers;
    } finally {
        proc_terminate($process);
        proc_close($process);
    }
}

$files = array_map(basename(...), glob(__DIR__ . '/examples/*.php') ?: []);
harnessExpect(['00-bootstrap.php', ...array_keys($expected)], $files, 'example files');

$pdo = harnessPdo();
harnessInstallBasicTablesAndArchives($pdo);

try {
    foreach (['DB_DSN' => 'DSN', 'DB_USER' => 'USER', 'DB_PASSWORD' => 'PASSWORD'] as $name => $suffix) {
        putenv($name . '=' . harnessEnvironment("EVENT_LOGGING_TEST_MYSQL_{$suffix}"));
    }

    harnessExpect([0, "Found 0 events (page 1 of 0, 0 of 0 events match).\nRun example 04 to record some.\nThe search for \"export\" in customer events of the last 7 days finds 0 events."], harnessRunExample('09-admin-read-audit-trail.php'), 'example 09 without events');

    foreach ($expected as $file => [$text, $newRows]) {
        $before = harnessRowCounts($pdo);
        [$status, $output] = harnessRunExample($file);

        harnessExpect(0, $status, "exit status of {$file} ({$output})");
        harnessExpect(true, str_contains($output, $text), "output of {$file} ({$output})");
        harnessExpect($file === '13-psr-fallback-logger.php', str_contains($output, 'FALLBACK LOGGER'), "fallback use in {$file} ({$output})");
        harnessExpect(false, preg_match('/\b(Warning|Notice|Deprecated|Fatal error)\b: /', $output) === 1, "PHP diagnostics in {$file} ({$output})");

        harnessExpect($newRows, harnessAddedRows($pdo, $before), "rows stored by {$file}");
    }

    // The search of example 09 finds only the export of example 04.
    [, $output] = harnessRunExample('09-admin-read-audit-trail.php');
    harnessExpect(true, str_contains($output, 'The search for "export" in customer events of the last 7 days finds 1 events.'), "search of example 09 ({$output})");

    [, $output] = harnessRunExample('24-csv-export.php');
    harnessExpect(1, preg_match('/\Atime,event,"actor type",actor\n(?:\S+,customer_events\.export,ADMIN,12\n){2}\S+,customer\.export,USER,42\n\S+,customer\.view,USER,42\nThe export is complete\.\z/', $output), "rows of the CSV export ({$output})");

    // Run again at once, example 19 has nothing to send. Later it makes the next attempt, with the details of the first one.
    $before = harnessRowCounts($pdo);
    [$status, $output] = harnessRunExample('19-delivery-retries.php');
    harnessExpect(['maa_event_logging_delivery_operations' => 1], harnessAddedRows($pdo, $before), 'rows of the second run of example 19');
    harnessExpect([0, "No delivery is due now. The waits between the attempts are 1, 5, 15 and 60 minutes.\n0 deliveries failed permanently."], [$status, $output], 'second run of example 19');
    $pdo->exec("UPDATE maa_event_logging_delivery_operations SET scheduled_at = '2020-01-01' WHERE attempt_no = 1 AND status = 'RETRYING'");
    [$status, $output] = harnessRunExample('19-delivery-retries.php');
    harnessExpect([0, "Attempt 2 of order-1001-confirmation: RETRYING\n0 deliveries failed permanently."], [$status, $output], 'later run of example 19');
    $details = $pdo->query("SELECT DISTINCT correlation_id, JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.template')) FROM maa_event_logging_delivery_operations WHERE delivery_id = 'order-1001-confirmation'");
    harnessExpect([['checkout-1001', 'order_confirmation']], $details === false ? [] : $details->fetchAll(PDO::FETCH_NUM), 'details of every attempt of example 19');

    [[$status, $body], [$exportStatus, $export, $headers], $blank, $long] = harnessWebAnswers(['web-endpoint.php?perPage=1', 'web-export.php?customer=123', 'web-export.php?customer=%20', 'web-export.php?customer=' . str_repeat('1', 200)]);
    harnessExpect([true, true], [str_ends_with($status, ' 200 OK'), str_starts_with($body, '{"items":[{"eventId":')], "web answer of example 20 ({$status} {$body})");
    harnessExpect([true, 1], [str_ends_with($exportStatus, ' 200 OK'), preg_match('/\Atime,event,"actor type",actor\n(?:\S+,\S+,(?:ADMIN,12|USER,42)\n){5}\z/', $export)], "web download of example 24 ({$exportStatus} {$export})");
    harnessExpect(true, str_contains($headers, 'Content-Disposition: attachment'), "headers of the download of example 24 ({$headers})");
    foreach (['blank' => $blank, 'too long' => $long] as $case => [$status, $body, $headers]) {
        harnessExpect([true, 'Choose a customer.', false], [str_contains($status, ' 422 '), $body, str_contains($headers, 'attachment')], "web answer of example 24 for a {$case} customer ID ({$headers} {$body})");
    }

    // The script of the quick start stores one event and shows all events of its customer, which has no others.
    file_put_contents(__DIR__ . '/examples/quick-start.php', str_replace('/vendor/', '/../vendor/', harnessQuickStart()));
    foreach ([1, 2] as $events) {
        $before = harnessRowCounts($pdo);
        [$status, $output] = harnessRunExample('quick-start.php');
        harnessExpect(0, $status, "exit status of the quick start ({$output})");
        harnessExpect(1, preg_match("/\A(\d{4}-\d\d-\d\d \d\d:\d\d UTC: ADMIN 123 viewed customer 456\n){{$events}}\z/", "{$output}\n"), "output of the quick start ({$output})");
        harnessExpect(['maa_event_logging_audit_trail' => 1], harnessAddedRows($pdo, $before), 'rows of the quick start');
    }

    // The job `audit` copies a new event, and reports one that waits too long or is set aside.
    $pending = 'UPDATE maa_event_logging_authoritative_audit_pending SET ';
    foreach ([
        [null, 0, 'Copied 1 audit events, 0 failed, 0 still wait.'],
        ["{$pending} created_at = UTC_TIMESTAMP(6) - INTERVAL 270 SECOND, next_attempt_at = '2100-01-01'", 0, 'Copied 0 audit events, 0 failed, 1 still wait.'],
        ["{$pending} created_at = UTC_TIMESTAMP(6) - INTERVAL 301 SECOND, next_attempt_at = '2100-01-01'", 1, 'Authoritative audit events are not being copied, 0 of them are set aside.'],
        ["{$pending} set_aside_at = '2020-01-01'", 1, 'Authoritative audit events are not being copied, 3 of them are set aside.'],
    ] as [$change, $expectedStatus, $text]) {
        harnessExpect(0, harnessRunExample('03-authoritative-audit-record.php')[0], 'exit status of example 03');
        if ($change !== null) {
            $pdo->exec($change);
        }
        [$status, $output] = harnessRunExample('21-cron.php', 'audit');
        harnessExpect($expectedStatus, $status, "exit status of the job audit ({$output})");
        harnessExpect(true, str_contains($output, $text), "output of the job audit ({$output})");
    }

    // The job `old-events` keeps every event one hour before the end of its period, and deletes it one hour after that.
    // No other call of the script deletes anything.
    $periods = ['audit_trail' => 90, 'behavior_trace' => 180, 'delivery_operations' => 180, 'diagnostics_telemetry' => 30, 'security_signals' => 180];
    foreach ([[-1, 'old-events'], [1, 'audit'], [1, 'delete'], [1, 'old-events']] as [$hours, $job]) {
        foreach ($periods as $table => $period) {
            $pdo->exec("UPDATE maa_event_logging_{$table} SET occurred_at = UTC_TIMESTAMP(6) - INTERVAL {$period} DAY - INTERVAL {$hours} HOUR");
        }
        if ($hours === -1) {
            // This old event waits for others of its delivery, so it stays, and the script must still end.
            $pdo->exec("UPDATE maa_event_logging_delivery_operations SET occurred_at = '2020-01-01', status = 'SENT' WHERE delivery_id IS NOT NULL ORDER BY id DESC LIMIT 1");
        } elseif ($job === 'old-events') {
            // More events than one run of the archiver deletes.
            $columns = 'actor_type, event_key, entity_type, metadata, occurred_at';
            $pdo->exec("INSERT INTO maa_event_logging_audit_trail (event_id, {$columns}) SELECT UUID(), {$columns} FROM maa_event_logging_audit_trail CROSS JOIN (SELECT 1 FROM information_schema.columns LIMIT 200) a CROSS JOIN (SELECT 1 FROM information_schema.columns LIMIT 60) b");
            harnessExpect(true, harnessRowCounts($pdo)['maa_event_logging_audit_trail'] > 10000, 'more than 10,000 events');
        }
        $before = harnessRowCounts($pdo);
        [$status, $output] = harnessRunExample('21-cron.php', $job);
        harnessExpect(['old-events' => 0, 'audit' => 1, 'delete' => 2][$job], $status, "exit status of the job {$job} ({$output})");

        $deleted = [];
        if ($hours === 1 && $job === 'old-events') {
            foreach (array_keys($periods) as $table) {
                $deleted["maa_event_logging_{$table}"] = -$before["maa_event_logging_{$table}"];
                harnessExpect(true, $before["maa_event_logging_{$table}"] > 0, "events of {$table} to delete");
            }
        }
        harnessExpect($deleted, harnessAddedRows($pdo, $before), "rows after the job {$job} ({$output})");
    }

    // With a working connection but no tables, every example that stores or reads must fail and must not claim success.
    harnessDropSchema($pdo);
    $needTables = array_diff(array_keys($expected), ['13-psr-fallback-logger.php', '14-di-bindings.php']);
    foreach ($needTables as $file) {
        [$status, $output] = harnessRunExample($file);
        harnessExpect(false, $status === 0, "success status of {$file} without tables ({$output})");
        harnessExpect(false, str_contains($output, $expected[$file][0]), "success message of {$file} without tables ({$output})");
    }
    // The endpoint must hide the reason of the failure, and name only the class of the exception in its log.
    [, $output] = harnessRunExample('20-admin-endpoint.php');
    harnessExpect(true, str_contains($output, "Reading events failed: Maatify\\EventLogging\\AuditTrail\\Exception\\AuditTrailStorageException\nAll events: 500 error=\"The events cannot be read now.\"\n"), "answer of the endpoint without tables ({$output})");
    harnessExpect(false, preg_match('/SQLSTATE|maa_event_logging/', $output) === 1, "database details in the endpoint without tables ({$output})");
    harnessExpect(0, harnessRunExample('13-psr-fallback-logger.php')[0], 'exit status of the intended fail-open example');

    [[$status, $body], [, $export, $headers]] = harnessWebAnswers(['web-endpoint.php', 'web-export.php?customer=123']);
    harnessExpect([true, false], [str_contains($export, 'AuditTrailStorageException'), str_contains($headers, 'attachment')], "web answer of example 24 without tables ({$headers} {$export})");
    harnessExpect([true, '{"error":"The events cannot be read now."}'], [str_ends_with($status, ' 500 Internal Server Error'), $body], "web answer of example 20 without tables ({$status})");

    // One domain that fails does not stop the others, and no detail of the database is shown.
    [$status, $output] = harnessRunExample('21-cron.php', 'old-events');
    harnessExpect(1, $status, "exit status of the job old-events without tables ({$output})");
    harnessExpect(5, preg_match_all('/^Deleting old \w+ events failed: Maatify\S+StorageException, code 42S02$/m', $output), "failures of the job old-events without tables ({$output})");
    harnessExpect(false, preg_match('/SQLSTATE|maa_event_logging/', $output) === 1, "database details in the job old-events ({$output})");
    // Cron sends only the error output, so a problem must be there with every configuration of PHP.
    foreach (['audit' => 1, 'old-events' => 5] as $job => $problems) {
        foreach ([[], ['DB_DSN' => 'mysql:host=127.0.0.1;port=1']] as $environment) {
            [$status, $output] = harnessRunCronJob($job, $environment);
            harnessExpect(1, $status, "exit status of the job {$job} that cannot work ({$output})");
            $expectedOutput = $environment === [] ? "/\\A(?:.* failed: Maatify\\S+StorageException, code 42S02\n){{$problems}}\\z/" : "/\\AThe job {$job} failed: PDOException, code 2002\n\\z/";
            harnessExpect(1, preg_match($expectedOutput, $output), "error output of the job {$job} that cannot work ({$output})");
        }
    }
    // The lines for the crontab report even an error that the script cannot catch, such as its missing 00-bootstrap.php.
    $guide = (string) file_get_contents(__DIR__ . '/vendor/maatify/php-event-logging/docs/guides/USAGE_GUIDE.md');
    $script = (string) file_get_contents(__DIR__ . '/examples/21-cron.php');
    harnessExpect(2, preg_match_all('~^(?:[\d*]+ ){5}(/usr/bin/php .* /path/to/21-cron\.php [\w-]+) > /dev/null$~m', $guide, $lines), 'lines for the crontab in the guide');
    file_put_contents(__DIR__ . '/21-cron.php', $script);
    foreach ($lines[1] as $index => $line) {
        harnessExpect(true, str_contains($script, " *     {$lines[0][$index]}\n"), 'the same line for the crontab in example 21');
        $command = strtr($line, ['/usr/bin/php' => escapeshellarg(PHP_BINARY) . ' -n', '/path/to' => escapeshellarg(__DIR__)]);
        $report = [];
        exec("{$command} 2>&1 > /dev/null", $report, $status);
        harnessExpect(255, $status, "exit status of {$line}");
        harnessExpect(true, str_contains(implode("\n", $report), '00-bootstrap.php'), "error output of {$line}");
    }
    [$status, $output] = harnessRunExample('quick-start.php');
    harnessExpect(false, $status === 0, 'success status of the quick start without tables');
    harnessExpect(true, preg_match('/^error: /m', $output) === 1, "report of the lost event in the quick start ({$output})");

    echo 'All ' . count($expected) . " examples ran successfully, and " . count($needTables) . " of them failed as expected without tables.\n";
} finally {
    harnessDropSchema($pdo);
}
