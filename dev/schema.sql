-- Local development schema, taken from the management app's schema.
-- Only the tables the kiosk touches: registrati (source) and usciti (destination).
-- prenotazioni, stanziali and rimessaggi are not used by the kiosk and are omitted.
CREATE DATABASE IF NOT EXISTS selfcheckout_dev CHARACTER SET utf8mb4;
USE selfcheckout_dev;

DROP TABLE IF EXISTS `rate_limit`;
DROP TABLE IF EXISTS `usciti`;
DROP TABLE IF EXISTS `registrati`;

CREATE TABLE `registrati` (
  `id_registrato`        INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  `Registration Code`    VARCHAR(50)      NOT NULL,
  `Name`                 VARCHAR(255)     NOT NULL,
  `Nationality`          VARCHAR(100)     DEFAULT NULL,
  `Telefono`             VARCHAR(50)      DEFAULT NULL,
  `Mail`                 VARCHAR(255)     DEFAULT NULL,
  `Quanti`               INT UNSIGNED     DEFAULT NULL,
  `Category`             VARCHAR(50)      DEFAULT NULL,
  `Caravan Confirmation` VARCHAR(50)      DEFAULT NULL,
  `Lunghezza`            FLOAT            DEFAULT NULL,
  `Plate`                VARCHAR(50)      DEFAULT NULL,
  `Piazzola`             TINYINT UNSIGNED DEFAULT NULL,
  `Chiavetta`            VARCHAR(3)       DEFAULT NULL,
  `Corrente`             VARCHAR(50)      DEFAULT NULL,
  `Notes`                TEXT             DEFAULT NULL,
  `Paid`                 VARCHAR(50)      DEFAULT NULL,
  `Amount`               DECIMAL(10,2)    DEFAULT NULL,
  `PaidInAdvance`        VARCHAR(50)      DEFAULT NULL,
  `AmountAdvance`        DECIMAL(10,2)    DEFAULT NULL,
  `Has Car`              VARCHAR(10)      DEFAULT NULL,
  `Arrival DateTime`     DATETIME         DEFAULT NULL,
  `Departure DateTime`   DATETIME         DEFAULT NULL,
  `Total Charge`         DECIMAL(10,2)    DEFAULT NULL,
  `Timestamp`            DATE             DEFAULT NULL,
  `Data Consent`         VARCHAR(10)      DEFAULT NULL,
  `Mail Sent`            VARCHAR(10)      DEFAULT NULL,
  `Today Mail`           VARCHAR(10)      DEFAULT NULL,
  `Active`               CHAR(1)          NOT NULL DEFAULT 'Y',
  PRIMARY KEY (`id_registrato`),
  UNIQUE KEY `uq_registration_code` (`Registration Code`)
);

CREATE TABLE `usciti` (
  `id_registrato`        INT UNSIGNED     NOT NULL AUTO_INCREMENT,
  `Registration Code`    VARCHAR(50)      NOT NULL,
  `Name`                 VARCHAR(255)     NOT NULL,
  `Nationality`          VARCHAR(100)     DEFAULT NULL,
  `Telefono`             VARCHAR(50)      DEFAULT NULL,
  `Mail`                 VARCHAR(255)     DEFAULT NULL,
  `Quanti`               INT UNSIGNED     DEFAULT NULL,
  `Category`             VARCHAR(50)      DEFAULT NULL,
  `Caravan Confirmation` VARCHAR(50)      DEFAULT NULL,
  `Lunghezza`            FLOAT            DEFAULT NULL,
  `Plate`                VARCHAR(50)      DEFAULT NULL,
  `Piazzola`             TINYINT UNSIGNED DEFAULT NULL,
  `Chiavetta`            VARCHAR(3)       DEFAULT NULL,
  `Corrente`             VARCHAR(50)      DEFAULT NULL,
  `Notes`                TEXT             DEFAULT NULL,
  `Paid`                 VARCHAR(50)      DEFAULT NULL,
  `Amount`               DECIMAL(10,2)    DEFAULT NULL,
  `PaidInAdvance`        VARCHAR(50)      DEFAULT NULL,
  `AmountAdvance`        DECIMAL(10,2)    DEFAULT NULL,
  `Has Car`              VARCHAR(10)      DEFAULT NULL,
  `Arrival DateTime`     DATETIME         DEFAULT NULL,
  `Departure DateTime`   DATETIME         DEFAULT NULL,
  `Total Charge`         DECIMAL(10,2)    DEFAULT NULL,
  `Timestamp`            DATE             DEFAULT NULL,
  `Data Consent`         VARCHAR(10)      DEFAULT NULL,
  `Mail Sent`            VARCHAR(10)      DEFAULT NULL,
  `Today Mail`           VARCHAR(10)      DEFAULT NULL,
  `Active`               CHAR(1)          NOT NULL DEFAULT 'Y',
  `Entry Timestamp`      DATETIME         DEFAULT NULL,
  `Payment Method`       VARCHAR(50)      DEFAULT NULL,
  PRIMARY KEY (`id_registrato`)
);

-- ── Seed data ────────────────────────────────────────────────
INSERT INTO `registrati`
  (`Registration Code`,`Name`,`Nationality`,`Quanti`,`Category`,`Caravan Confirmation`,`Lunghezza`,
   `Plate`,`Piazzola`,`Chiavetta`,`Corrente`,`Has Car`,`Arrival DateTime`,`Timestamp`,`Data Consent`,`Active`)
VALUES
  ('R-0001','Mario Rossi','IT',2,'Camper','Y',6.5,'AB123CD',12,'17','7','Y',NOW() - INTERVAL 2 DAY,CURDATE(),'Y','Y'),
  ('R-0002','Anna Müller','DE',3,'Camper','Y',7.0,'M AB 1234',5,'42','10','N',NOW() - INTERVAL 1 DAY,CURDATE(),'Y','Y'),
  ('R-0003','Old Guest','FR',2,'Camper','Y',6.0,'ZZ999ZZ',3,'99','4','N',NOW() - INTERVAL 9 DAY,CURDATE(),'Y','N');

-- ── Rate limiter (app/lib/ratelimit.php); same content as dev/rate-limit.sql ──
CREATE TABLE IF NOT EXISTS `rate_limit` (
  `bucket`     VARCHAR(32)   NOT NULL,   -- which bucket; today only 'kiosk_guess'
  `tokens`     DECIMAL(8,3)  NOT NULL,   -- tokens left at `updated_at` (fractions allowed)
  `updated_at` DECIMAL(16,3) NOT NULL,   -- Unix time with milliseconds, DB clock
  PRIMARY KEY (`bucket`)
);

INSERT IGNORE INTO `rate_limit` (`bucket`, `tokens`, `updated_at`)
VALUES ('kiosk_guess', 10, UNIX_TIMESTAMP(NOW(3)));

-- ── Checkout token (item 4); same content as dev/checkout-token.sql ──
CREATE TABLE IF NOT EXISTS `checkout_token` (
  `token_hash`      CHAR(64)      NOT NULL,   -- SHA-256 of the token, lowercase hex (64 chars)
  `registration_id` INT UNSIGNED  NOT NULL,   -- registrati.id_registrato this token is bound to
  `expires_at`      BIGINT        NOT NULL,   -- Unix seconds, DB clock; invalid after this moment
  `used_at`         BIGINT        DEFAULT NULL, -- Unix seconds when spent; NULL = still unused
  PRIMARY KEY (`token_hash`),
  KEY `idx_checkout_token_expires` (`expires_at`)   -- lets cleanup find old rows without a full scan
);

-- ── Audit log (item 9); same content as dev/audit-log.sql ──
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
