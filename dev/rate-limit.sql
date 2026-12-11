-- Rate-limit table (app/lib/ratelimit.php). Safe to run more than once.
--
-- Local dev (the schema.sql of a NEW docker volume already contains it):
--   Get-Content dev\rate-limit.sql | docker compose -f dev/docker-compose.yml exec -T db mariadb -ukiosk -pkiosk selfcheckout_dev
--
-- PRODUCTION (management-app database): run this once as an administrator before
-- deploying the rate limiter. Until the table exists, lookup.php and checkout.php
-- answer 500 (the limiter fails closed). The kiosk's DB user then needs
-- SELECT, INSERT, UPDATE on `rate_limit` (safetyInstructions item 8).

CREATE TABLE IF NOT EXISTS `rate_limit` (
  `bucket`     VARCHAR(32)   NOT NULL,   -- which bucket; today only 'kiosk_guess'
  `tokens`     DECIMAL(8,3)  NOT NULL,   -- tokens left at `updated_at` (fractions allowed)
  `updated_at` DECIMAL(16,3) NOT NULL,   -- Unix time with milliseconds, DB clock
  PRIMARY KEY (`bucket`)
);

INSERT IGNORE INTO `rate_limit` (`bucket`, `tokens`, `updated_at`)
VALUES ('kiosk_guess', 10, UNIX_TIMESTAMP(NOW(3)));
