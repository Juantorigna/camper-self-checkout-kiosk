# Camper Area — Self-Checkout Kiosk

Web-based self-checkout for the camper area, displayed in portrait (~800 CSS px wide) in kiosk mode.
Target hardware: Raspberry Pi 4 + Waveshare 15.6" HDMI touchscreen (1920x1080, rotated to portrait,
Chromium zoom 1.35 → 800x1422 CSS px); setup in [`pi/README.md`](pi/README.md). The layouts were first
built for an 11" Android tablet (800x1280) and are not designed for landscape. A guest picks a language, confirms the vehicle is at the exit
barrier, enters licence plate + key number, checks the matched registration and
the bill, drops the yellow key into the key box, is told the barrier closes
automatically after 30 seconds, and the server then opens the barrier through
Shelly Cloud and moves the guest from the active table (`registrati`) to the
final (checked-out) table.

No payment is taken at the kiosk. A guest with an amount due sees the bill and an
"OK" button that returns to screen 1 (they settle at reception); only guests with
nothing due can continue.

**Status:** working system, verified end to end against a real database and a real barrier pulse (bill and audit log
checked). The kiosk is a Raspberry Pi with a read-only system, a local proxy that adds the device secret, a firewall and
key-only SSH. Open items are listed in [`pi/README.md`](pi/README.md) section 13 and in
[`safetyInstructions.md`](safetyInstructions.md).

## Guest flow

| # | Screen | Files | Status |
|---|--------|-------|--------|
| 1 | Language selection | `main/html/checkout.html`, `main/js/checkout.js`, `main/css/checkout.css` | done |
| 2 | "Is your vehicle at the barrier?" | `main/html/exit_bar.html`, `main/js/exit_bar.js`, `main/css/exit_bar.css` | done |
| 3 | Plate + key entry, lookup, confirm details | `main/html/match.html`, `main/js/match.js`, `main/css/match.css` → `app/api/lookup.php` | done |
| 3b | "Put your yellow key into the box" | `main/html/key_box.html`, `main/js/key_box.js`, `main/css/key_box.css`, `main/img/keyBox.jpg` | done |
| 3c | "The exit barrier closes after 30 seconds" | `main/html/bar_notice.html`, `main/js/bar_notice.js`, `main/css/bar_notice.css` | done |
| 4 | Checkout + open barrier, 30 s countdown | `main/html/gate.html`, `main/js/gate.js`, `main/css/gate.css` → `app/api/checkout.php`, `app/lib/shelly.php` | done (fake Shelly tested; live untested) |

Connection loss: every screen pings `app/api/health.php` every 3 s (each ping gives up after 3 s); after two failures in
a row (about 6 s) an opaque full-screen card tells the guest to go to the reception, and it disappears by itself when the
server answers again. A Wi-Fi drop is noticed at once through the browser's "offline" event. The "Proceed" button on the
30-second notice checks the connection first. On the plate screen a silent server gives up after 10 s with the same advice.
On the gate screen the monitor runs only while the checkout request is in flight (the card appears within seconds instead
of after the 20 s request limit); once the server has answered it stops, because the barrier is then open and the guest
needs no warning. Every return to screen 1 that the guest did not choose (end of the countdown, after a failure, after
inactivity) waits for the server instead of showing the browser's error page.
Limit: if the link drops after the checkout request was sent but before its answer arrives, the kiosk cannot know whether
the barrier opened; the gate shows the reception card either way, and the PHP error log has a `CRITICAL` line only when
Shelly succeeded and the database commit failed.

Inactivity on any screen (50 s warning, 60 s reset) returns to screen 1. Screen 1
wipes `sessionStorage` on load, so nothing from one guest reaches the next.

Opening hours (Rome time, `main/js/utils.js` section "SERVICE HOURS", styles `main/css/service-hours.css`): self-checkout works
08:30 to 19:45 only. From 20:00 to 08:00 the screen is black; a touch shows, for 10 s, a card in all five languages saying
self-checkout is permitted during reception hours only (08:30 to 19:45). From 08:00 to 08:30 and from 19:45 to 20:00 the screen
is lit but the same card stays on it. The start times are inclusive, the end times exclusive (19:44:59 open, 19:45:00 closed).
The time is read with `Intl.DateTimeFormat` for `Europe/Rome`, once a second, from the current instant: the Pi's own time
zone is not used and the two daylight-saving changes need no special case. A guest page on screen when the kiosk closes is
replaced by screen 1 and `sessionStorage` is wiped, so no plate or bill stays under the black screen. `gate.html` opts out
(`data-service-hours="off"`): a guest already at the barrier is not interrupted at 19:45. The guard uses the Pi's clock
(NTP-synced; no battery clock), so a wrong Pi clock shows the card at the wrong hour until NTP corrects it, at once.
It is browser-side only: the PHP endpoints do not check the time. Test: `node dev/test-service-hours.js`.

## Repository layout

```
app/                     server side (PHP)
  api/lookup.php         POST {plate, key_number} → active registration + bill (cents) + checkout_token (only if nothing is due) or 404; only the fields the screen shows (`app/lib/kioskView.php`)
  api/checkout.php       POST {checkout_token} → move registrati → usciti + open barrier, one transaction
  api/health.php         POST → 200 {ok:true} if PHP and the database answer, else 503 (kiosk connection monitor)
  lib/pricing.php        compute_bill(); used by lookup.php and checkout.php
  lib/tariffs.php        price lists (current from 20 Nov 2026, legacy) + which one a registration gets
  config/legacy-registrations.php   `Registration Code`s that keep the legacy prices (shrinks over time)
  lib/registration.php   sanitising + the query that finds the guest (used by both endpoints)
  lib/backendGate.php    db.env loader + PDO connection
  lib/http.php           security headers, POST-only, JSON only, 1 KB cap, Origin allowlist (no CORS)
  lib/shelly.php         shelly_open_barrier(): live / fake / fake-fail
  cacert.pem             Mozilla CA bundle for outbound HTTPS (Shelly Cloud)
  web.config             IIS settings for the app folder
pi/                      Raspberry Pi kiosk: install scripts, Chromium launcher, nginx site (see pi/README.md)
main/                    kiosk front end (static, no build step)
  html/                  one page per screen
  js/utils.js            KioskUtils: locale whitelist/storage, i18n t(), inactivity timer, connection monitor, service hours (night screen)
  js/<screen>.js         page logic; each depends on utils.js loaded first
  css/<screen>.css       page styles (shared design tokens repeated per file)
  css/connection.css     the "connection problem" card; css/service-hours.css the night-time layer (both linked by every screen except the gate)
  lang/{it,en,fr,de,es}.json   UI strings, dot-notation keys (e.g. match.title)
  img/                   static images
```

## How the pieces talk to each other

```
checkout.html ──?lang=xx──▶ exit_bar.html ──▶ match.html ──POST JSON──▶ app/api/lookup.php ──PDO──▶ MySQL `registrati`
      ▲                                           │
      └──────── inactivity / "No" / no match ─────┘
                                                  └─ Confirm ─▶ key_box.html ─▶ bar_notice.html ─▶ gate.html ──POST JSON──▶ app/api/checkout.php ──▶ Shelly Cloud + MySQL `usciti`
```

- Locale travels as `?lang=` on the first hop and in `sessionStorage` after that;
  every read is checked against the whitelist in `utils.js`.
- `lookup.php` reads DB credentials from `db.env`, three directories above
  `app/api/`, i.e. outside the web root.
- Only a one-time `checkout_token` (issued by `lookup.php` when nothing is due) is handed to the
  next screen; `checkout.php` accepts nothing else, finds the guest from the token and re-prices.

## Configuration

`db.env` (outside the web root, never committed):

```
DB_HOST=...  DB_PORT=...  DB_NAME=...  DB_USER=...  DB_PASS=...
SHELLY_MODE=fake|fake-fail|live        (no default; required)
SHELLY_SERVER=shelly-XX-eu.shelly.cloud   (live only; must end in .shelly.cloud)
SHELLY_AUTH_KEY=...                       (live only; Shelly Cloud > Casa > Chiave Cloud)
SHELLY_DEVICE_ID=...  SHELLY_CHANNEL=0  SHELLY_PULSE_SECONDS=1
```

The DB user needs SELECT, INSERT and DELETE on `registrati` / `usciti`.
Also in `db.env` (see `dev/db.env.example` for comments on every key): `KIOSK_SECRET_HASH` (SHA-256 of the Pi's device
secret), `ALLOWED_ORIGINS` (the proxy's origin, `http://localhost`), `AUDIT_PEPPER`, and `KIOSK_AUTH_MODE=off` for development only
(never on the host).

### What `checkout.php` does

One database transaction: spend the checkout token (locks its row; unknown, used or expired = 403) → lock the guest's row → recompute the bill (refuse if anything is due) →
insert into `usciti` (departure = now, `Total Charge` = server-computed total, `Payment Method` = NULL,
everything else copied, including `Amount`) → delete from `registrati` → call Shelly → commit. If Shelly
fails, everything is rolled back. If Shelly succeeds but the commit fails, the barrier is open and the row
stays in `registrati`; the PHP error log gets a line starting `CRITICAL` and reception must move the row.
`gate.js` shows the countdown only after the server confirms, and a red "go to the reception" card otherwise.

## Running locally

See `dev/README.md` (PHP built-in server + MariaDB with seed data, VS Code tasks, API smoke test).
Every endpoint requires the device secret (`X-Kiosk-Key`, `app/lib/auth.php`); in development set `KIOSK_AUTH_MODE=off` in `db.env`.

## Work plan

0. **Front end screens 1 to 3c** — language, exit-bar check, plate + key lookup with itemised
   bill, key-box reminder, 30-second barrier notice, five languages. *(done)*
1. **Hygiene** — payment code removed, `.gitignore`, `.gitattributes` (LF), README. *(done)*
2. **Backend foundation** — extract env loading, PDO factory and JSON responses from
   `lookup.php` into `app/lib/`; define the final-table schema, an audit-log table,
   a rate-limit table and a checkout-token table.
3. **Harden lookup** — kiosk authentication, rate limiting, `Content-Type` check,
   return only displayed fields, issue a single-use checkout token.
4. **Checkout + gate API** (`checkout.php`) — validate token, lock the row, call Shelly
   Cloud, move the row to the final table in one transaction, write the audit log.
5. **Gate screen** (`gate.html/js/css`) — opening / countdown / failure states,
   strings in all five languages, auto-return to screen 1. *(done; `checkout.php` partly covers step 4:
   no token, authentication or audit log yet)*
6. **Kiosk shell** — Raspberry Pi 4 + Waveshare 15.6": Chromium in kiosk mode on labwc,
   portrait rotation with touch mapping, URL allowlist policy, auto-login and auto-restart,
   optional local nginx + PHP on 127.0.0.1 (`pi/`). *(done and running on the physical Pi, see `pi/README.md`)*
   Replaces the Android shell of the original plan.
7. **Tests** — PHPUnit for validation and the checkout transaction; Playwright E2E
   with a stubbed API; Shelly mocked; on-site acceptance test at the barrier.
8. **Deploy + operations** — IIS headers and access rules, HTTPS, backups,
   monitoring/alerts, reception runbook for manual barrier override.

## Known issues

- Plate max length is 10 in the browser and 20 on the server.
- `exit_bar.html` and `match.html` say "step x of 9" in their `aria` text but draw 5 dots
  (`key_box.html` and `bar_notice.html` use 5).
- "The barrier closes after 30 seconds" is text only (the countdown starts when the server confirms the opening); the real closing time is set by the
  barrier controller / Shelly and must be made to match.

## Security backlog

Tracked item by item, with steps and acceptance criteria, in [`safetyInstructions.md`](safetyInstructions.md).
