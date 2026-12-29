# Examples

Each file is a small script that you can run, and shows one task. The [Usage Guide](../docs/guides/USAGE_GUIDE.md#capabilities) lists them by what you want to do, and explains each task.

## Run them

Use an empty database, because the examples store their own events. Install the package with the first step of the [quick start](../docs/guides/USAGE_GUIDE.md#quick-start), and run these commands in its directory. The user must be allowed to create databases and tables. With MariaDB, use the command `mariadb` if `mysql` is missing or cannot connect:

```bash
mysql -h 127.0.0.1 -u your_user -p -e "CREATE DATABASE event_log_examples CHARACTER SET utf8mb4"
mysql -h 127.0.0.1 -u your_user -p event_log_examples < schema/basic-tables.sql
mysql -h 127.0.0.1 -u your_user -p event_log_examples < schema/schema.maa_event_logging_audit_trail_archive.sql
```

Tell the examples how to connect, and run one:

```bash
export DB_DSN="mysql:host=127.0.0.1;dbname=event_log_examples;charset=utf8mb4"
export DB_USER="your_user"
export DB_PASSWORD="your_password"

php examples/01-factory-provider.php
```

An example that fails ends with an error. Only example 13 reports a lost event on purpose.

## Where to start

1. **The whole picture:** [22](22-small-application.php) follows three requests of one small application.
2. **Record and read:** [01](01-factory-provider.php) creates the recorders, [04](04-audit-trail-record.php) records events, and [09](09-admin-read-audit-trail.php) reads them.
3. **Audit events:** [03](03-authoritative-audit-record.php) records one, [16](16-outbox-worker.php) makes it readable, and [10](10-admin-read-authoritative-audit.php) reads it. Run them in this order.
4. **To copy into your application:** [20](20-admin-endpoint.php) is an endpoint for administrators, [21](21-cron.php) runs the regular jobs, and [24](24-csv-export.php) writes a CSV file.

[`00-bootstrap.php`](00-bootstrap.php) has the connection, the clock and the logger of the examples. Your application uses its own.
