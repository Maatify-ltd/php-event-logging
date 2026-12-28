-- The test user can create the databases of parallel test processes, such as event_logging_test_1, and accounts with only
-- some privileges on the tables of its databases.
GRANT ALL ON `event\_logging\_test`.* TO 'event_logging'@'%' WITH GRANT OPTION;
GRANT ALL ON `event\_logging\_test\_%`.* TO 'event_logging'@'%' WITH GRANT OPTION;
GRANT CREATE USER ON *.* TO 'event_logging'@'%';

-- It can also change binlog_format for its own session. MySQL runs only the first of these lines, and MariaDB only the second.
/*!80000 GRANT SESSION_VARIABLES_ADMIN ON *.* TO 'event_logging'@'%' */;
/*M! GRANT BINLOG ADMIN ON *.* TO 'event_logging'@'%' */;
