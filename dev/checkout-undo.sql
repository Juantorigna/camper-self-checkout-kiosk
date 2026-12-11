-- Dev only: undo a test checkout. Moves guest R-0001 (plate AB123CD) from `usciti`
-- back into `registrati` so the flow can be tested again. Reverse of what
-- app/api/checkout.php does; tested on MariaDB 11.
--   Departure DateTime and Total Charge go back to NULL, Active to 'Y';
--   Amount / AmountAdvance are kept, so the guest still has nothing due.
--   `usciti` extra columns (Entry Timestamp, Payment Method) are dropped.
-- Run (PowerShell, repo folder):
--   Get-Content dev\checkout-undo.sql | docker compose -f dev/docker-compose.yml exec -T db mariadb -ukiosk -pkiosk selfcheckout_dev

START TRANSACTION;

INSERT INTO `registrati`
  (`Registration Code`,`Name`,`Nationality`,`Telefono`,`Mail`,`Quanti`,`Category`,
   `Caravan Confirmation`,`Lunghezza`,`Plate`,`Piazzola`,`Chiavetta`,`Corrente`,`Notes`,
   `Paid`,`Amount`,`PaidInAdvance`,`AmountAdvance`,`Has Car`,`Arrival DateTime`,
   `Departure DateTime`,`Total Charge`,`Timestamp`,`Data Consent`,`Mail Sent`,`Today Mail`,`Active`)
SELECT
   `Registration Code`,`Name`,`Nationality`,`Telefono`,`Mail`,`Quanti`,`Category`,
   `Caravan Confirmation`,`Lunghezza`,`Plate`,`Piazzola`,`Chiavetta`,`Corrente`,`Notes`,
   `Paid`,`Amount`,`PaidInAdvance`,`AmountAdvance`,`Has Car`,`Arrival DateTime`,
   NULL,NULL,`Timestamp`,`Data Consent`,`Mail Sent`,`Today Mail`,'Y'
  FROM `usciti`
 WHERE `Registration Code` = 'R-0001';

DELETE FROM `usciti` WHERE `Registration Code` = 'R-0001';

COMMIT;
