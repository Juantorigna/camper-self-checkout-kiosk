# Safety instructions

Backlog of security work, tackled one item at a time. Each item: **why**, **what to do**, **done when**.
Status: `[ ]` open, `[x]` done. Recommended order is the numbering, except where "Depends on" says otherwise.

Principle: the tablet and the browser are untrusted. Anything the kiosk sends can be forged with a command-line request.
Browser checks exist for usability; server checks exist for security.

Reference: OWASP ASVS 4.0 (V2 authentication, V4 access control, V5 validation, V7 logging, V11 business logic, V14 configuration).

Status: items 1 to 7, 9 (log), 10, 11, 14 and 15 are done and verified on the real system; items 8, 12 and 13 still have
open parts (below). Authentication is mandatory at every endpoint; `KIOSK_AUTH_MODE=off` exists for development only and must
not be on the host.

---

## Status

| # | Item | Status |
|---|------|--------|
| 1 | Kiosk authentication | [x] server check (`auth.php`, all 3 endpoints) and the Pi's local proxy that adds the header (`pi/install-proxy.sh`), verified on the real Pi 2026-11-27 against the PC dev server; at go-live the host's `db.env` needs the same `KIOSK_SECRET_HASH` and `ALLOWED_ORIGINS=http://localhost` |
| 2 | Server-side rate limiting | [x] one shared token bucket (`ratelimit.php`); needs `dev/rate-limit.sql` once per database |
| 3 | Reject non-JSON, check Origin | [x] 415 / 413 / 403 in `http.php`; `ALLOWED_ORIGINS` to be set on the real server |
| 4 | One-time checkout token | [x] `lookup.php` issues it (only when nothing is due), `checkout.php` accepts ONLY the token and spends it in its transaction (`checkoutToken.php`); needs `dev/checkout-token.sql` once per database |
| 5 | Atomic checkout | [x] transaction + row locks + token claim + audit row done (6 parallel requests, 1 token: exactly one opens); verified on the real database 2026-12-01 |
| 6 | Shelly handled server-side only | [x] |
| 7 | Data minimisation | [x] `kioskView.php` allow-lists (9 registration fields, bill without `extra_hours`); the `SELECT` reads 12 columns instead of 17; `php dev/test-kioskview.php` compares the lists with what `match.js` reads. Owner kept Plate, Chiavetta and the full name (2026-11-26) |
| 8 | Least-privilege DB user | [~] a shared host may not allow separate privileges; compensating controls below |
| 9 | Audit log and alerts | [~] audit log DONE (`audit_log`, `app/lib/audit.php`, written by `lookup.php`, `checkout.php`, the key check and the Origin check; 90-day retention; no personal data); ALERTS deferred to v2 (decision 2026-11-26); needs `dev/audit-log.sql` once per database |
| 10 | Security headers at the server | [x] PROVEN ON THE HOST 2026-12-01: six headers on the pages, `lib/` and `config/` answer 404, directory listing 403, `Server` header removed, `/db.env` 404, `.webp` mapped; HSTS is 1 day: raise to 6 months after a week of clean HTTPS |
| 11 | Self-hosted fonts | [x] DM Sans + DM Serif Display (latin, latin-ext) in `main/fonts`, no Google host in the pages, CSP, `web.config` or the Pi allowlist |
| 12 | Android hardening | [~] now the Pi: allowlist, key-only SSH, firewall, read-only overlay, device secret DONE; physical enclosure over ports and SD card open (plastic case planned) |
| 13 | Barrier safety | [~] OPEN: switch off the controller's own Wi-Fi access point and set a device password; on-site acceptance and the reception override procedure still to do |
| 14 | Time zones | [x] |
| 15 | Refuse checkout while a balance is due | [x] checkout.php re-prices and answers 409; token part belongs to item 4 |

---

## 1. Kiosk authentication  [x]

**Why.** `lookup.php` (and the future gate endpoint) answers anyone on the internet. Plates are visible on vehicles and the
key has 1 000 values, so anyone can enumerate guests' data and, later, open the barrier.

**What.** Accept requests only from the tablet, using several independent factors (all must pass):
- **Device secret**: random 256-bit value stored in the Android app (Keystore / encrypted prefs), sent by the app as a header
  (`X-Kiosk-Key`) on every request. Never in JS, HTML or the repo. Compare server-side with `hash_equals()`; store only a hash server-side.
- **Network**: DECIDED, no dependency on the camp's public IP (shared by every device at the camp and changeable by the provider). HTTPS plus the device secret is the main protection; an IP allowlist (IIS *IP Address and Domain Restrictions*) is optional, only with a static IP. See `pi/README.md` section 12.
- **Device identity** (weak, defence-in-depth only): device ID / app signature sent by the app and checked server-side. Tablet
  "specs" (model, screen size, user agent) are trivially forged - log them, do not rely on them.
- **Rotation/revocation**: secret can be changed in `db.env`/DB without redeploying the front end; lost tablet = rotate.
- Same check goes in a shared `app/lib/auth.php` used by every endpoint.

**Done when.** A `curl` without the header/from another IP gets 401/403 and no data; the tablet still works; failed attempts are logged (item 9).

**Pi kiosk (decided 2026-11-24).** Server on the internet: HTTPS + device secret. The Pi sends the secret through a local nginx
that adds `X-Kiosk-Key` (Chromium cannot add headers). See `pi/README.md` section 12.

**Note.** Injecting a header requires the Android shell (item 12) to add it (e.g. WebView `shouldInterceptRequest`, or a native proxy).
Until then, use IP allowlisting alone. The local dev flow skips auth.

## 2. Server-side rate limiting  [x]

**Why.** A session counter is bypassed by dropping the cookie; 1 000 keys can be brute-forced in seconds.

**What (as built, 2026-11-24).** Table `rate_limit(bucket, tokens, updated_at)` with ONE shared token bucket (`app/lib/ratelimit.php`): capacity 10, +1 token per 2 minutes (sized for 30 checkouts/hour with 1 in 3 making a mistake). One token is taken per lookup/checkout attempt BEFORE the lookup (atomic single UPDATE); a guess that finds a guest returns its token, a wrong guess keeps it. Per-plate and per-IP buckets were rejected: one guest at a time, one public IP that can change, and a shared bucket caps guesses over all plates. A success never refills the bucket (otherwise someone with their own valid plate + key could reset it). Empty bucket: 429 + `Retry-After`. Fails closed (500) if the table is missing. Known cost: while the bucket is empty even a correct guest is refused; item 4 (one-time token) will let checkout skip the guess limit.

**Done when.** 6th wrong key for a plate returns 429 regardless of cookies/IP change (per-plate bucket), tested with `dev/test-api.sh` loop.

## 3. Reject non-JSON requests, check Origin  [x]

**Why.** `json_decode` ignores `Content-Type`; a cross-site `text/plain` form POST avoids the CORS preflight, so a state-changing endpoint
(the gate) could be triggered from another site.

**What.** On every endpoint: require `Content-Type: application/json` (415 otherwise); if `Origin` is present it must equal the allowed origin;
require the custom header from item 1 (a custom header forces a preflight from browsers). Cap body size (e.g. 1 KB).

**Done when.** `curl -H 'Content-Type: text/plain'` gets 415; a cross-origin form post fails.

**As built (2026-11-24).** No CORS headers are sent at all (the old grant for the main website was removed; same-origin only). `api_bootstrap()` (`app/lib/http.php`) answers 415 unless `Content-Type` is `application/json` (parameters like `charset` allowed) and 413 if the body exceeds 1 KB (declared length, and also while reading, for chunked uploads). `require_allowed_origin()` answers 403 when an `Origin` header is present and not in `ALLOWED_ORIGINS` (db.env, comma-separated; empty = off, for development). A request without an `Origin` header (curl, server-side) passes this check; the device secret stops those. The custom header `X-Kiosk-Key` already forces a CORS preflight, so cross-site form posts could not carry the secret in any case. **When the Pi uses its local nginx, `ALLOWED_ORIGINS` must list the origin the BROWSER reports (the proxy's, e.g. `http://localhost`), not the server's domain.**

## 4. One-time checkout token  [x]  (depends on 1)

**Why.** Otherwise the gate endpoint would re-trust client-sent plate/key, and a token replay could open the barrier repeatedly.

**What.** `lookup.php` creates `checkout_token(token_hash, registration_id, expires_at, used_at)`: 32 random bytes (`random_bytes`), store SHA-256,
TTL ~3 min, bound to one registration. Return the token; `match.js` hands it (not plate/key) to `gate.html` via `sessionStorage`.
Endpoint marks it used inside the checkout transaction (item 5).

**Done when.** Reusing, expired, or another registration's token is rejected.

## 5. Atomic checkout  [x]  (depends on 4)

**Why.** Prevents double checkout, concurrent taps, and half-moved rows.

**What.** One transaction: `SELECT … FOR UPDATE` row where `Active='Y'` → verify token → call Shelly (item 6) → `INSERT` into final table with
`Departure DateTime = NOW()` → `UPDATE`/`DELETE` in `registrati` → mark token used → audit row → `COMMIT`. Any failure → `ROLLBACK`, guest sees
"contact reception". Decide and document: what if Shelly succeeds but COMMIT fails (barrier open, row still active)? Recommended: acceptable and
logged, reception reconciles from the audit log.

**Done when.** Two simultaneous requests for one registration yield one success; killing the DB mid-way leaves no partial state.

## 6. Shelly handled server-side only  [x]

**Why.** The Shelly auth key controls a physical barrier.

**What.** Credentials only in `db.env` (`SHELLY_SERVER`, `SHELLY_AUTH_KEY`, `SHELLY_DEVICE_ID`, `SHELLY_CHANNEL`). cURL with
`CURLOPT_SSL_VERIFYPEER=true`, `CURLOPT_CAINFO=app/cacert.pem`, connect timeout ~3 s, total ~8 s, no redirects. Use a relay **pulse**
(`toggle_after`/auto-off) so the contact never stays latched. Respect Shelly Cloud rate limits (no retries in a loop). Never return Shelly responses to the tablet.
Refresh `cacert.pem` every few months.

**Done when.** Key appears nowhere in the repo/front end; a Shelly outage produces a clean failure and a rollback.

## 7. Data minimisation  [x]

**Why.** GDPR art. 5(1)(c): return only what the screen shows.

**What.** Remove from the `lookup.php` response everything `match.js` does not display (Nationality, Quanti, Caravan Confirmation, Plate echo, …);
remove from the `SELECT` everything not needed (`id_registrato`, `Registration Code`, `Lunghezza`, …) except what the server needs internally.
Keep the server-side id out of the browser.

**Done when.** Response contains only displayed fields; `grep` of `match.js` rows equals the JSON keys.

## 8. Least-privilege DB user  [~]

**What.** Kiosk user: `SELECT, UPDATE` (or `DELETE`) on `registrati`; `INSERT` on final + audit tables; `INSERT/UPDATE/DELETE` on rate-limit/token tables; nothing else, host-restricted.
Separate admin user for migrations. (Dev uses `SELECT` only on the dev schema.)

**Done when.** `SHOW GRANTS` shows no `ALL`, no `DROP`, no other schemas.

**Host limit.** A shared hosting panel may not let the owner create roles / users with chosen privileges, so the kiosk may have to use a user with full rights on its database. What least privilege protects against is a code or SQL-injection flaw running destructive statements. State of the code (checked 2026-11-24): `app/` uses only `SELECT`, `INSERT`, `UPDATE`, `DELETE` on `registrati`, `usciti`, `rate_limit`; no `DROP`, `TRUNCATE`, `ALTER`, `CREATE`, `GRANT`; every query is a prepared statement (real, `EMULATE_PREPARES=0`), no SQL is built by string concatenation. **Compensating controls when the DB user cannot be restricted:** (1) automatic, TESTED backups of the management-app database (restore once to prove it works); (2) audit log (item 9) so abuse is noticed; (3) use a user dedicated to the kiosk if the host allows more than one per database, never the management-app application's own user; (4) allow remote DB connections only if needed, and from the hosting only; (5) keep `db.env` protected (root `web.config`); (6) a strong unique DB password; (7) re-grep `app/` for `DROP|TRUNCATE|ALTER|GRANT` before each release. **Check in phpMyAdmin (if the host offers it):** the user's *Privileges* tab may allow per-privilege selection even when the main panel does not.

## 9. Audit log and alerts  [~]  (log done 2026-11-26; alerts planned for v2)

**What.** `audit_log(ts, event, ip, registration_id, plate_hash, result, detail)`: failed lookups, rate-limit hits, auth failures, checkouts, gate
openings/failures. No full personal data. Retention limit (e.g. 90 days). Alert (email/Telegram) on bursts of failures or any gate failure.

**Done when.** Each event above produces one row; a test burst triggers an alert.

## 10. Security headers at the server  [x]  (proven on the host 2026-12-01)

**What.** In IIS `web.config`: `httpErrors errorMode="DetailedLocalOnly"` (a remote visitor currently sees the physical path and log folder on error pages), HSTS, real `Content-Security-Policy` header (adds `frame-ancestors 'none'`), `X-Content-Type-Options`,
`Referrer-Policy`; deny `.git`, `*.env`, `dev/`, `*.md`; directory browsing off; remove `Server`. Serve only `main/` and `app/api/` publicly;
keep `db.env` outside the web root. Force HTTPS.

**Done when.** securityheaders.com / `curl -I` show the headers; `/.git/config`, `/dev/schema.sql` return 404/403.

## 11. Self-hosted fonts  [x]

**Why.** Google Fonts leaks the device IP to Google (LG München I, 3 O 17493/20) and breaks offline.

**What.** Download DM Sans + DM Serif Display (woff2) into `main/fonts/`, add `@font-face` to each CSS, drop the Google `<link>`s, tighten CSP to
`font-src 'self'; style-src 'self'`.

**Done when.** No request leaves the origin (DevTools Network).

## 12. Android hardening  [~]  (now the Pi, see the status table)

**Hardware changed:** the kiosk is now a Raspberry Pi 4 running Chromium (`pi/`). Equivalents already in place:
`--kiosk` full screen with no exit by touch, `URLBlocklist`/`URLAllowlist` policy (only the kiosk origin), DevTools,
downloads, printing and password manager disabled, fresh profile in RAM at every start, auto-login and auto-restart.
Done on the Pi: SSH key-only login (2026-11-26), firewall and the device-secret proxy (2026-11-27). Still open on the Pi: read-only overlay file system, physical enclosure over ports and SD card; (old list, item 1 now done:)
device secret for item 1 (with `pi/install-server.sh` the API listens on 127.0.0.1 only).
The Android text below is kept for reference.

**What.** Device-owner mode + lock-task (kiosk) so users cannot leave the app; WebView restricted to the kiosk origin (block other navigation);
`setAllowFileAccess(false)`, remote debugging off in release, no external intents; clear cache/cookies on reset; auto-restart and boot-launch;
disable USB debugging, status bar, screenshots; physical enclosure over ports/buttons. Store the item 1 secret in Keystore.

**Done when.** Home/recents/notifications are unreachable; navigating to another URL is blocked; a reboot returns to screen 1.

## 13. Barrier safety  [~]

**What.** Shelly only pulses the controller's "open" input. Closing, obstacle detection and photocells remain with the barrier controller
(EN 12453 / EN 12445). Keep the "vehicle at the barrier?" confirmation before opening. Provide a manual override for reception and a
documented procedure for a stuck barrier. Have the installer confirm the pulse length and auto-close behaviour.

**Hardening the controller itself.** A Shelly device can run its own Wi-Fi access point (named after the device). By default it
needs no password, so anyone in range could join it and call the device's local interface, bypassing the whole kiosk. **To do
(Shelly app): switch the device's own access point off once it is on the site Wi-Fi, and set an authentication password for the
device.** Re-scan from the Pi (`nmcli device wifi list`) afterwards: the `Shelly...` network must be gone.

**Done when.** Barrier cannot be commanded to close or held open by software; the installer signs off.

## 14. Time zones  [x]

**Why.** `YYYY-MM-DD HH:MM:SS` from MySQL is parsed in the tablet's local time by `new Date()`.

**What.** Return ISO 8601 with offset (`2026-09-27T13:46:29+02:00`) from PHP using `Europe/Rome`, or pin the tablet to `Europe/Rome`.

**Done when.** Arrival time on screen matches the DB value with the tablet set to any time zone.

## 15. Refuse checkout while a balance is due  [x]  (depends on 5)

**Why.** `match.js` fades and blocks "Confirm" when `bill.due_cents > 0`, but that is only usability: anyone can call the
checkout endpoint directly (or navigate to `gate.html`) without the button.

**What.** `checkout.php` must recompute the bill itself with `compute_bill()` (`app/lib/pricing.php`) inside the checkout
transaction, using its own "now", and refuse (409, nothing moved, barrier not opened) when `due_cents > 0` or `complete` is false.
Never trust an amount, a "paid" flag or a due value sent by the browser. The same rule applies to the checkout token of item 4:
do not issue a usable token from `lookup.php` while a balance is due.

**Done when.** A direct `curl` to the checkout endpoint for a registration with a balance gets 409 and leaves the row in `registrati`.

---

## Known issues found during local testing (not security, fix when convenient)

- ~~**Plates stored with spaces/dashes never match.**~~ FIXED (`find_active_registration()` normalises the stored plate). Original note: `lookup.php` strips input to `A-Z0-9` but compares against `UPPER(Plate)` as stored
  (dev row `M AB 1234` with key `42` returns 404). Fix: compare `REPLACE(REPLACE(UPPER(Plate),' ',''),'-','')`, or store a normalised
  plate column with an index (also fixes the index-unfriendly `UPPER()`).
- Plate max length is 10 in the browser, 20 on the server.
- Progress dots say "step x of 9" but 5 dots are drawn.
- `formatDate()` in `match.js` is unused.
