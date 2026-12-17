-- Docker phase D2: a second schema for the Pest `requires-docker` group, so tests never touch the
-- stack's `aforo` database. Runs once, after the entrypoint created MYSQL_USER.
CREATE DATABASE IF NOT EXISTS aforo_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
GRANT ALL PRIVILEGES ON aforo_test.* TO 'aforo'@'%';
