/**
 * Checks for the "SERVICE HOURS" rule in main/js/utils.js (KioskUtils.serviceStateAt).
 * No browser, no server: utils.js is loaded into Node with a few fake browser objects.
 *
 * Run (repo folder):   node dev/test-service-hours.js        (exit code 0 = all pass)
 * Prove the result does not depend on the computer's own time zone, run it again with another one:
 *   PowerShell:  $env:TZ = "Asia/Tokyo"; node dev/test-service-hours.js
 *   bash:        TZ=Asia/Tokyo node dev/test-service-hours.js
 *
 * Three kinds of checks:
 *   1. Named instants on a winter day, a summer day and the two DST-change days. Each one is written
 *      as UTC (the "Z" at the end), because that is the unambiguous way to name an instant, and the
 *      expected state is what a person standing in Rome would read on the wall clock.
 *   2. Every minute of 2026 and 2027, compared with a SECOND, independent calculation of Rome time
 *      that uses the European rule directly (summer time = from 01:00 UTC on the last Sunday of
 *      March to 01:00 UTC on the last Sunday of October) and never calls Intl.
 *      If the real rule and this one ever disagree, one of them is wrong, and the test says when.
 *   3. The card text names the same hours as the constants.
 */
'use strict';

const fs   = require('fs');
const path = require('path');
const vm   = require('vm');

/* ── Load utils.js with fake browser objects ─────────────────────────────────────────────────────
   utils.js is a browser file: at load it touches `window` and `document`. The body attribute
   data-service-hours="off" makes it skip building the overlay, so only the rule is exercised. */
const fakeBody = { getAttribute: (name) => (name === 'data-service-hours' ? 'off' : null) };
const sandbox = {
  console,
  Intl,                       /* Node's own Intl, the same engine family as Chromium's */
  Object, Math, Date, JSON, parseInt, String, Number, Array, Error,
  setTimeout, clearTimeout, setInterval, clearInterval,
  document: { body: fakeBody, readyState: 'loading', addEventListener() {} },
  window: { location: { pathname: '/main/html/checkout.html' }, addEventListener() {} },
};
sandbox.window.window = sandbox.window;
vm.createContext(sandbox);
const source = fs.readFileSync(path.join(__dirname, '..', 'main', 'js', 'utils.js'), 'utf8');
/* `var KioskUtils = ...` at the top level of a script becomes a property of the sandbox. */
vm.runInContext(source, sandbox, { filename: 'utils.js' });
const stateAt = sandbox.KioskUtils.serviceStateAt;

let failures = 0;
function check(label, actual, expected) {
  const ok = actual === expected;
  if (!ok) { failures++; }
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${label}${ok ? '' : `  (expected ${expected}, got ${actual})`}`);
}

/* ── 1. Named instants ───────────────────────────────────────────────────────────────────────────
   [UTC instant, expected state, what it is in Rome] */
const named = [
  /* Winter, 2026-01-15: Rome = UTC+1 */
  ['2026-01-15T06:59:00Z', 'dark',   'winter 07:59'],
  ['2026-01-15T07:00:00Z', 'closed', 'winter 08:00'],
  ['2026-01-15T07:29:59Z', 'closed', 'winter 08:29:59'],
  ['2026-01-15T07:30:00Z', 'open',   'winter 08:30'],
  ['2026-01-15T18:44:59Z', 'open',   'winter 19:44:59'],
  ['2026-01-15T18:45:00Z', 'closed', 'winter 19:45'],
  ['2026-01-15T18:59:59Z', 'closed', 'winter 19:59:59'],
  ['2026-01-15T19:00:00Z', 'dark',   'winter 20:00'],
  ['2026-01-15T23:00:00Z', 'dark',   'winter midnight (00:00)'],

  /* Summer, 2026-07-15: Rome = UTC+2, so every instant is one hour EARLIER in UTC */
  ['2026-07-15T05:59:00Z', 'dark',   'summer 07:59'],
  ['2026-07-15T06:00:00Z', 'closed', 'summer 08:00'],
  ['2026-07-15T06:30:00Z', 'open',   'summer 08:30'],
  ['2026-07-15T17:44:59Z', 'open',   'summer 19:44:59'],
  ['2026-07-15T17:45:00Z', 'closed', 'summer 19:45'],
  ['2026-07-15T18:00:00Z', 'dark',   'summer 20:00'],

  /* The clocks go FORWARD on Sunday 2026-03-29 (02:00 -> 03:00): Saturday is still winter... */
  ['2026-03-28T18:44:59Z', 'open',   'Sat 28 Mar (winter) 19:44:59'],
  ['2026-03-28T18:45:00Z', 'closed', 'Sat 28 Mar (winter) 19:45'],
  ['2026-03-28T19:00:00Z', 'dark',   'Sat 28 Mar (winter) 20:00'],
  /* ...the change itself happens inside the black period, at 01:00 UTC... */
  ['2026-03-29T00:59:59Z', 'dark',   'Sun 29 Mar 01:59:59 (just before the jump)'],
  ['2026-03-29T01:00:00Z', 'dark',   'Sun 29 Mar 03:00 (just after the jump)'],
  /* ...and the same wall-clock times are one hour earlier in UTC from Sunday on. */
  ['2026-03-29T05:59:59Z', 'dark',   'Sun 29 Mar (summer) 07:59:59'],
  ['2026-03-29T06:00:00Z', 'closed', 'Sun 29 Mar (summer) 08:00'],
  ['2026-03-29T06:30:00Z', 'open',   'Sun 29 Mar (summer) 08:30'],
  ['2026-03-29T17:44:59Z', 'open',   'Sun 29 Mar (summer) 19:44:59'],
  ['2026-03-29T17:45:00Z', 'closed', 'Sun 29 Mar (summer) 19:45'],
  ['2026-03-29T18:00:00Z', 'dark',   'Sun 29 Mar (summer) 20:00'],

  /* The clocks go BACK on Sunday 2026-10-25 (03:00 -> 02:00): Saturday is still summer... */
  ['2026-10-24T17:44:59Z', 'open',   'Sat 24 Oct (summer) 19:44:59'],
  ['2026-10-24T17:45:00Z', 'closed', 'Sat 24 Oct (summer) 19:45'],
  ['2026-10-24T18:00:00Z', 'dark',   'Sat 24 Oct (summer) 20:00'],
  /* ...the 02:00-03:00 hour happens twice, both times inside the black period... */
  ['2026-10-25T00:30:00Z', 'dark',   'Sun 25 Oct 02:30 (first time)'],
  ['2026-10-25T01:30:00Z', 'dark',   'Sun 25 Oct 02:30 (second time)'],
  /* ...and from Sunday on the same wall-clock times are one hour LATER in UTC. */
  ['2026-10-25T06:59:59Z', 'dark',   'Sun 25 Oct (winter) 07:59:59'],
  ['2026-10-25T07:00:00Z', 'closed', 'Sun 25 Oct (winter) 08:00'],
  ['2026-10-25T07:30:00Z', 'open',   'Sun 25 Oct (winter) 08:30'],
  ['2026-10-25T18:44:59Z', 'open',   'Sun 25 Oct (winter) 19:44:59'],
  ['2026-10-25T18:45:00Z', 'closed', 'Sun 25 Oct (winter) 19:45'],
  ['2026-10-25T19:00:00Z', 'dark',   'Sun 25 Oct (winter) 20:00'],
];
for (const [utc, expected, label] of named) {
  check(`${label}  [${utc}]`, stateAt(new Date(utc)), expected);
}

/* ── 2. Every minute of 2026 and 2027 against an independent calculation ─────────────────────────
   Europe's rule: the clocks move at 01:00 UTC on the last Sunday of March (summer starts) and of
   October (summer ends). Rome is UTC+2 in between and UTC+1 otherwise. */
function lastSundayUtc(year, monthIndex /* 0 = January */) {
  const lastDay = new Date(Date.UTC(year, monthIndex + 1, 0));       /* day 0 of next month = last day of this one */
  return Date.UTC(year, monthIndex, lastDay.getUTCDate() - lastDay.getUTCDay(), 1, 0, 0);
}
function expectedState(utcMs) {
  const year = new Date(utcMs).getUTCFullYear();
  const summer = utcMs >= lastSundayUtc(year, 2) && utcMs < lastSundayUtc(year, 9);
  const offsetMin = (summer ? 2 : 1) * 60;
  const utcMin = Math.floor(utcMs / 60000);
  const m = (((utcMin + offsetMin) % 1440) + 1440) % 1440;           /* minutes after midnight in Rome */
  if (m >= 20 * 60 || m < 8 * 60) { return 'dark'; }
  if (m >= 8 * 60 + 30 && m < 19 * 60 + 45) { return 'open'; }
  return 'closed';
}
const from = Date.UTC(2026, 0, 1), to = Date.UTC(2028, 0, 1);
let minutes = 0, mismatches = 0, firstBad = null;
for (let t = from; t < to; t += 60000) {
  minutes++;
  if (stateAt(new Date(t)) !== expectedState(t)) {
    mismatches++;
    if (firstBad === null) { firstBad = new Date(t).toISOString(); }
  }
}
check(`every minute of 2026-2027 (${minutes} minutes) matches the EU summer-time rule` +
      (firstBad ? `; first mismatch ${firstBad}` : ''), mismatches, 0);

/* ── 3. The card text uses the same hours as the constants ─────────────────────────────────────── */
const hasPlaceholders = /\{from\}.*\{to\}|\{to\}.*\{from\}/;
const texts = /var SERVICE_TEXT = Object\.freeze\(\{([\s\S]*?)\n  \}\);/.exec(source);
check('SERVICE_TEXT found in utils.js', texts !== null, true);
if (texts) {
  for (const code of ['it', 'en', 'fr', 'de', 'es']) {
    const line = new RegExp(`${code}: Object\\.freeze\\(\\[[\\s\\S]*?\\]\\)`).exec(texts[1]);
    check(`card text for "${code}" has both {from} and {to}`, !!line && hasPlaceholders.test(line[0]), true);
  }
}
check('constants: open 08:30 to 19:45, dark 20:00 to 08:00',
      /DARK_FROM_MIN\s*=\s*20 \* 60;/.test(source) && /DARK_TO_MIN\s*=\s*8 \* 60;/.test(source) &&
      /OPEN_FROM_MIN\s*=\s*8 \* 60 \+ 30;/.test(source) && /OPEN_TO_MIN\s*=\s*19 \* 60 \+ 45;/.test(source), true);

console.log(failures === 0 ? '\nAll checks passed.' : `\n${failures} check(s) FAILED.`);
process.exit(failures === 0 ? 0 : 1);
