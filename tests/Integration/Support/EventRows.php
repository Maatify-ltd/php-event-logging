<?php

declare(strict_types=1);

namespace Maatify\EventLogging\Tests\Integration\Support;

use PDO;

/** Creates the tables of one domain, with its archive, and inserts rows that name only the columns that a test needs. */
trait EventRows
{
    /** Schema name and table name of each domain. */
    private const array DOMAINS = [
        'AuthoritativeAudit' => ['authoritative_audit', 'authoritative_audit_log'],
        'AuditTrail' => ['audit_trail', 'audit_trail'],
        'SecuritySignals' => ['security_signals', 'security_signals'],
        'BehaviorTrace' => ['behavior_trace', 'behavior_trace'],
        'DiagnosticsTelemetry' => ['diagnostics_telemetry', 'diagnostics_telemetry'],
        'DeliveryOperations' => ['delivery_operations', 'delivery_operations'],
    ];

    private ?PDO $pdo = null;

    protected function tearDown(): void
    {
        if ($this->pdo !== null) {
            MysqlTestDatabase::dropTables($this->pdo);
        }
        $this->pdo = null;
        parent::tearDown();
    }

    private function connection(): PDO
    {
        $this->assertNotNull($this->pdo);

        return $this->pdo;
    }

    private function start(string $domain): void
    {
        [$schema, $table] = self::DOMAINS[$domain];
        $setup = MysqlTestDatabase::connect();
        foreach (["schema.maa_event_logging_$schema.sql", "schema.maa_event_logging_{$table}_archive.sql"] as $file) {
            $setup->exec((string) file_get_contents(dirname(__DIR__, 3) . "/schema/$file"));
            // The several statements of a schema file leave results open on their connection.
            $setup = MysqlTestDatabase::connect();
        }
        $this->pdo = $setup;
    }

    /** @param array<string, int|string|null> $values */
    private function insert(string $domain, bool $archive, array $values): void
    {
        $table = 'maa_event_logging_' . self::DOMAINS[$domain][1] . ($archive ? '_archive' : '');
        $columns = $this->connection()->query("SHOW COLUMNS FROM $table");
        $this->assertNotFalse($columns);
        $row = [];
        foreach ($columns->fetchAll(PDO::FETCH_ASSOC) as $column) {
            $this->assertIsArray($column);
            ['Field' => $name, 'Type' => $type, 'Null' => $null] = $column;
            $this->assertIsString($name);
            $this->assertIsString($type);
            if ($null === 'NO') {
                $row[$name] = match (true) {
                    str_contains($type, 'int') => 1,
                    str_starts_with($type, 'datetime') => '2024-01-01 12:00:00.000000',
                    $name === 'metadata', $name === 'changes' => '{}',
                    default => 'same',
                };
            }
        }
        // A free text column that every domain has, under one of two names.
        if (array_key_exists('user_agent_or_type', $values)) {
            $values[$domain === 'DeliveryOperations' ? 'operation_type' : 'actor_type'] = $values['user_agent_or_type'];
            unset($values['user_agent_or_type']);
        }
        $row = $values + $row;

        $names = array_keys($row);
        $this->connection()->prepare(sprintf('INSERT INTO %s (%s) VALUES (:%s)', $table, implode(', ', $names), implode(', :', $names)))
            ->execute($row);
    }

    private static function column(string $field): string
    {
        return strtolower((string) preg_replace('/[A-Z]/', '_$0', $field));
    }
}
