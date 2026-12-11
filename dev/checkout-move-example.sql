-- Reference for what app/api/checkout.php does: move one guest from
-- `registrati` to `usciti` atomically. Run against selfcheckout_dev.
-- Columns are listed explicitly because usciti has two extra columns and
-- its own AUTO_INCREMENT id (rows come from several source tables).
--
-- `Entry Timestamp` = the moment of the move (same value as `Departure DateTime`):
-- the management app shows it in its "Uscita" column.
--
-- checkout.php differs from this manual example in these values:
--   * `Departure DateTime` and `Entry Timestamp` = the server's "now" in Europe/Rome
--     (a parameter), not NOW()
--   * `Total Charge`       = the bill total computed by compute_bill()
--   * `Active`             = copied unchanged ('Y'); `Payment Method` = NULL

START TRANSACTION;

SELECT * FROM `registrati`
 WHERE `id_registrato` = 1 AND `Active` = 'Y'
 FOR UPDATE;                                   -- lock; abort if no row

INSERT INTO `usciti`
  (`Registration Code`,`Name`,`Nationality`,`Telefono`,`Mail`,`Quanti`,`Category`,
   `Caravan Confirmation`,`Lunghezza`,`Plate`,`Piazzola`,`Chiavetta`,`Corrente`,`Notes`,
   `Paid`,`Amount`,`PaidInAdvance`,`AmountAdvance`,`Has Car`,`Arrival DateTime`,
   `Departure DateTime`,`Total Charge`,`Timestamp`,`Data Consent`,`Mail Sent`,`Today Mail`,
   `Active`,`Entry Timestamp`,`Payment Method`)
SELECT
   `Registration Code`,`Name`,`Nationality`,`Telefono`,`Mail`,`Quanti`,`Category`,
   `Caravan Confirmation`,`Lunghezza`,`Plate`,`Piazzola`,`Chiavetta`,`Corrente`,`Notes`,
   `Paid`,`Amount`,`PaidInAdvance`,`AmountAdvance`,`Has Car`,`Arrival DateTime`,
   NOW(),`Total Charge`,`Timestamp`,`Data Consent`,`Mail Sent`,`Today Mail`,
   `Active`,NOW(),NULL
  FROM `registrati`
 WHERE `id_registrato` = 1;

DELETE FROM `registrati` WHERE `id_registrato` = 1;

COMMIT;   -- ROLLBACK instead if the Shelly call fails
