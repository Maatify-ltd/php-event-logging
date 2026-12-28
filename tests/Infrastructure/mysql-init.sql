-- Lets the test user create the databases of parallel test processes, such as event_logging_test_1.
GRANT ALL ON `event\_logging\_test\_%`.* TO 'event_logging'@'%';
