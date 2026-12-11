-- Checkout-token table (safetyInstructions item 4). Safe to run more than once.
--
-- Local dev (the schema.sql of a NEW docker volume already contains it):
--   Get-Content dev\checkout-token.sql | docker compose -f dev/docker-compose.yml exec -T db mariadb -ukiosk -pkiosk selfcheckout_dev
--
-- PRODUCTION (management-app database): run once as an administrator BEFORE
-- deploying the token code. The kiosk's DB user then needs SELECT, INSERT,
-- UPDATE, DELETE on `checkout_token` (safetyInstructions item 8).
--
-- One row = one token handed to the kiosk by lookup.php. The browser receives
-- the random token itself; only its SHA-256 hash is stored, so a copy of this
-- table (backup, SQL injection, curious admin) cannot be used to open the barrier.

CREATE TABLE IF NOT EXISTS `checkout_token` (
  `token_hash`      CHAR(64)      NOT NULL,   -- SHA-256 of the token, lowercase hex (64 chars)
  `registration_id` INT UNSIGNED  NOT NULL,   -- registrati.id_registrato this token is bound to
  `expires_at`      BIGINT        NOT NULL,   -- Unix seconds, DB clock; invalid after this moment
  `used_at`         BIGINT        DEFAULT NULL, -- Unix seconds when spent; NULL = still unused
  PRIMARY KEY (`token_hash`),
  KEY `idx_checkout_token_expires` (`expires_at`)   -- lets cleanup find old rows without a full scan
);
