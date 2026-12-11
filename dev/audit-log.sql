-- Audit-log table (app/lib/audit.php, safetyInstructions item 9). Safe to run more than once.
--
-- Local dev (the schema.sql of a NEW docker volume already contains it):
--   Get-Content dev\audit-log.sql | docker compose -f dev/docker-compose.yml exec -T db mariadb -ukiosk -pkiosk selfcheckout_dev
--
-- PRODUCTION (management-app database): run once as an administrator BEFORE deploying
-- the audit code. The kiosk's DB user then needs SELECT, INSERT, UPDATE, DELETE
-- on `audit_log` (safetyInstructions item 8).
--
-- One row = one security-relevant event. NO names, plates, keys or other personal
-- data: a guest is identified only by the internal id, a plate only by a keyed hash.
-- Refusal events (wrong guess, rate limit, bad key...) are MERGED into one row per
-- minute per IP, `n` counts the repeats, so an outsider cannot fill the table.

CREATE TABLE IF NOT EXISTS `audit_log` (
  `id`              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ts`              BIGINT          NOT NULL,        -- Unix seconds, DB clock (first occurrence for merged rows)
  `event`           VARCHAR(40)     NOT NULL,        -- lookup_ok, lookup_miss, rate_limited, auth_failed, ...
  `ip`              VARCHAR(45)     NOT NULL,        -- REMOTE_ADDR (up to 45 chars for IPv6)
  `registration_id` INT UNSIGNED    DEFAULT NULL,    -- registrati.id_registrato when a guest was involved
  `plate_hash`      CHAR(64)        DEFAULT NULL,    -- HMAC-SHA256 of the plate; NULL when no secret is set
  `result`          VARCHAR(10)     NOT NULL,        -- ok | refused | error
  `detail`          VARCHAR(120)    DEFAULT NULL,    -- short machine text, never personal data
  `n`               INT UNSIGNED    NOT NULL DEFAULT 1, -- how many times this event happened in the merged minute
  PRIMARY KEY (`id`),
  KEY `idx_audit_ts` (`ts`),                         -- retention cleanup and "what happened between X and Y"
  KEY `idx_audit_event_ip_ts` (`event`, `ip`, `ts`)  -- the merge lookup
);
