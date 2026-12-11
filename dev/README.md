# Local development

Needs PHP 8.1+ with `pdo_mysql`, and MariaDB/MySQL (Docker or native).

## 1. Database
Docker:
```
docker compose -f dev/docker-compose.yml up -d
```
Native: create the schema with `mysql -u root -p < dev/schema.sql`
and a user: `CREATE USER 'kiosk'@'localhost' IDENTIFIED BY 'kiosk'; GRANT SELECT, INSERT, DELETE ON selfcheckout_dev.* TO 'kiosk'@'localhost';`

## 2. Credentials
Copy `dev/db.env.example` to a folder OUTSIDE the repo and outside OneDrive, e.g. `C:\kiosk-secrets\db.env`, and edit it there.
Why: `php -S -t .` serves every file in the repo folder, so `dev/db.env` would be downloadable from the LAN, and OneDrive would upload the Shelly key.
Before starting the server, in the same PowerShell window: `$env:DB_ENV_PATH = "C:\kiosk-secrets\db.env"`.

**Kiosk authentication (since 2026-11-24).** Every endpoint now requires the `X-Kiosk-Key` header (`app/lib/auth.php`). Your existing `db.env` has no `KIOSK_SECRET_HASH`, so the server refuses everything until you add ONE of these lines to it: `KIOSK_AUTH_MODE=off` (development: the check is skipped for requests from this PC or a private network, needed for a browser or the Pi until it sends the header), or a real `KIOSK_SECRET_HASH=...` produced by `php dev/make-kiosk-secret.php`.

**Rate limiter (since 2026-11-24).** `lookup.php` and `checkout.php` use the table `rate_limit` (`app/lib/ratelimit.php`): one shared bucket of 10 tokens, +1 token every 2 minutes, one token spent per WRONG plate + key guess (a correct guess gives it back). An empty bucket answers 429 with a `Retry-After` header. A NEW docker volume gets the table from `schema.sql`. An EXISTING dev database needs it once (the requests answer 500 until then):
`Get-Content dev\rate-limit.sql | docker compose -f dev/docker-compose.yml exec -T db mariadb -ukiosk -pkiosk selfcheckout_dev`
To refill the bucket by hand while testing: `'UPDATE rate_limit SET tokens = 10, updated_at = UNIX_TIMESTAMP(NOW(3));' | docker compose -f dev/docker-compose.yml exec -T db mariadb -ukiosk -pkiosk selfcheckout_dev`. Tests: `php dev/test-ratelimit.php` (rewrites the bucket row; dev DB only).
**Checkout token (since 2026-11-25).** `lookup.php` returns `checkout_token` (64 hex characters) only when nothing is due, otherwise `null`; the table is `checkout_token`. A NEW docker volume gets it from `schema.sql`. An EXISTING dev database needs it once (`lookup.php` answers 500 for guests with nothing due until then):
`Get-Content dev\checkout-token.sql | docker compose -f dev/docker-compose.yml exec -T db mariadb -ukiosk -pkiosk selfcheckout_dev`
Old rows are deleted by `lookup.php` itself (expired over 1 h ago; a guest's earlier unused token). Tests: `php dev/test-checkout-token.php` (empties the table; dev DB only). `checkout.php` takes ONLY `{"checkout_token": "<64 hex>"}` (since 2026-11-25): unknown, used or expired token = 403 `invalid_token`, balance due = 409 (the token stays unused), success = the token is spent in the same transaction. It has no rate limit any more (nothing to guess); `lookup.php` keeps the plate + key limit.
**Audit log (since 2026-11-26, step 1).** Table `audit_log`, library `app/lib/audit.php`: one row per security event, no names or plates (a plate is only an HMAC hash, key `AUDIT_PEPPER` in `db.env`, falling back to `KIOSK_SECRET_HASH`; with neither the hash stays NULL). Refusal events are merged to one row per minute per IP (`n` = repeats); rows older than 90 days are deleted when a `checkout_ok` is written. A NEW docker volume gets the table from `schema.sql`. An EXISTING dev database needs it once:
`Get-Content dev\audit-log.sql | docker compose -f dev/docker-compose.yml exec -T db mariadb -ukiosk -pkiosk selfcheckout_dev`
Tests: `php dev/test-audit.php` (empties the table; dev DB only). `lookup.php`, `checkout.php`, the kiosk-key check and the Origin check write to it (events: `lookup_ok`, `lookup_miss`, `rate_limited`, `auth_failed`, `origin_refused`, `checkout_ok`, `checkout_refused`, `checkout_error`, `barrier_failed`, `barrier_open_commit_failed`). `checkout_ok` is written AFTER the commit on purpose. `health.php` successes are not logged (every 3 s). Reading it (times are Unix seconds, DB clock):
```
'SELECT FROM_UNIXTIME(ts) AS at, event, ip, registration_id AS reg, result, detail, n FROM audit_log ORDER BY id DESC LIMIT 30;' | docker compose -f dev/docker-compose.yml exec -T db mariadb -ukiosk -pkiosk selfcheckout_dev
```
The event that needs a human: `SELECT FROM_UNIXTIME(ts), registration_id FROM audit_log WHERE event = ''barrier_open_commit_failed'';` (barrier open, row still in `registrati`).
**Security headers and hidden paths (since 2026-11-26, item 10).** Three `web.config` files: `main/web.config` (headers for the pages: nosniff, DENY, no-referrer, Permissions-Policy, HSTS, CSP with `frame-ancestors 'none'`), `web.config` at the repo root (hides `.git`, `dev`, `pi`; denies `.md .sql .sh .pem`; directory browsing off; removes the `Server` header) and `app/web.config` (hides `lib`, `config`, `vendor`; only `app/api/` is reachable). The PHP dev server ignores them, so start it with the router, which reads the same files and applies them:
`php -S 0.0.0.0:8000 -t "$PWD" "$PWD\dev\router.php"` in PowerShell, from the repo folder, with `$env:DB_ENV_PATH` set in the SAME window (the VS Code task does the same with the workspace path). Use the ABSOLUTE router path: with the relative `dev/router.php` the Windows PHP 8.5 server sometimes answered a page with `Failed opening required 'dev/router.php'` (seen on the Pi's screen, 2026-11-26), because it was no longer standing in the repo folder. Checks: `php dev/test-headers.php` (static) and the header/hidden-path section of `bash dev/test-api.sh`. The router is an approximation of IIS: the real proof is on the host, `curl -I https://kiosk.example.com/SelfCheckout/main/html/checkout.html` and a request for `/SelfCheckout/dev/schema.sql` (404). If a web.config makes the host answer 500.19, the host locks that section: delete the file and ask the host to unlock it.
PHP on Windows also needs `extension=curl`, `extension=openssl` and `extension_dir = "ext"` enabled in `php.ini` for the Shelly call (`php --ini` shows the file; restart the server after editing).

## 3. Run
VS Code: Terminal > Run Task > "Kiosk: start server", then open
http://localhost:8000/main/html/checkout.html
(or F5 > "Kiosk: PHP server + Chrome").

Schema = real management-app tables `registrati` + `usciti`. `dev/checkout-move-example.sql` shows the move (reset with a fresh `schema.sql` load).
Test data (schema.sql): plate `AB123CD` key `17` matches; `ZZ999ZZ` key `99` is
inactive (no match); anything else is no match.
Opening-hours rule (black screen 20:00-08:00 Rome time, daylight saving): `node dev/test-service-hours.js` (needs only Node; no server, no database). To see the night screens while developing during the day, temporarily move the four `*_MIN` constants in the "SERVICE HOURS" section of `main/js/utils.js` (e.g. `OPEN_TO_MIN` to the current time) and reload; put them back afterwards.
API check: `bash dev/test-api.sh` (read-only; includes the checkout cases that must NOT change data).

### Testing checkout.php (changes the data)
`SHELLY_MODE=fake` in `dev/db.env` → the barrier is only logged in the PHP window ("FAKE mode: barrier opened").
`SHELLY_MODE=fake-fail` → the gate shows the red failure card and nothing moves.
A real checkout moves the guest out of `registrati`, so reset the seed data before repeating:
```
docker compose -f dev/docker-compose.yml down -v
docker compose -f dev/docker-compose.yml up -d
```
Then (the token table is in `schema.sql`, so the fresh volume has it) give guest 1 a paid amount at least equal to the bill (otherwise the server answers 409 and the kiosk never reaches the gate):
```
docker compose -f dev/docker-compose.yml exec db mariadb -ukiosk -pkiosk selfcheckout_dev -e 'UPDATE registrati SET Amount = 1000 WHERE Plate = ''AB123CD'''
```
To undo a test checkout without a full reset (moves guest R-0001 back from `usciti` to `registrati`):
```
Get-Content dev\checkout-undo.sql | docker compose -f dev/docker-compose.yml exec -T db mariadb -ukiosk -pkiosk selfcheckout_dev
```
Result check:
```
docker compose -f dev/docker-compose.yml exec db mariadb -ukiosk -pkiosk selfcheckout_dev -e 'SELECT Plate, `Total Charge`, `Departure DateTime` FROM usciti; SELECT COUNT(*) FROM registrati'
```
The gate page only works when reached through the normal flow: it reads the checkout token that `match.js`
leaves in `sessionStorage` and removes it at once, so opening `gate.html` directly (or reloading it) goes home.
Pricing check (no DB needed): `php dev/test-pricing.php`. Tariff constants live in `app/lib/pricing.php`.

## 4. Tablet-sized view
Chrome DevTools > device toolbar (Ctrl+Shift+M) > Responsive > portrait 800x1280
(11" Android tablet). Also check 834x1194 (iPad Pro 11"), the shorter case,
and 800x1422 (Raspberry Pi + Waveshare 15.6" in portrait at zoom 1.35, see `pi/README.md`).
Test from a real tablet on the same Wi-Fi: run the server on `0.0.0.0:8000`
(the task does) and open `http://<pc-lan-ip>:8000/...`.
