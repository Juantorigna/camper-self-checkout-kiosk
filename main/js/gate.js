/**
 * gate.js — Gate screen: check the guest out, open the barrier, count down 30 s.
 *
 * Sequence
 *   1. Load the locale and translate the page.
 *   2. Take the one-time checkout token that match.js left in sessionStorage. If
 *      it is missing, nobody should be here → go home.
 *   3. POST it to app/api/checkout.php. The SERVER re-checks the bill, moves
 *      the guest from `registrati` to `usciti` and asks Shelly to open the
 *      barrier. The browser only displays the outcome.
 *   4a. Success → run a 30 s countdown (number once per second, ring arc on
 *       every animation frame), then clearLocale() + checkout.html.
 *   4b. Failure → show the red "go to the reception" card for 15 s, then home.
 *
 * There are no buttons and no inactivity timer: both waiting states end
 * (30 s / 15 s) before the 60 s inactivity limit.
 *
 * Depends on: utils.js (defines KioskUtils — must load first)
 */

'use strict';

(function () {

  /* ── Settings ───────────────────────────────────────────────────────── */
  var DURATION_S      = 30;                          /* countdown length (s)            */
  var ERROR_SHOW_MS   = 15000;                       /* how long the failure card stays */
  var REQUEST_LIMIT_MS = 20000;                      /* give up waiting for the server  */
  var HOME_URL        = 'checkout.html';             /* Screen 1 — language selection   */
  var API_CHECKOUT_URL = '../../app/api/checkout.php';
  var HANDOFF_KEY     = 'kiosk_checkout';            /* written by match.js             */

  /* ── DOM references — resolved once inside boot() ───────────────────── */
  var dom = {
    arc    : null,   /* <circle id="ring-arc">        */
    number : null,   /* <span id="countdown-number">  */
    unit   : null,   /* <span id="countdown-unit">    */
    timer  : null,   /* <div id="countdown">          */
    status : null,   /* <p id="gate-status">          */
    error  : null,   /* <section id="gate-error">     */
  };

  /* ── State ──────────────────────────────────────────────────────────── */
  var circumference = 0;     /* length of the ring in SVG units (2·π·r)     */
  var unitForms     = ['seconds', 'seconds'];  /* [singular, plural]        */
  var shownSeconds  = -1;    /* last value written to the DOM (avoids rewrites) */
  var startTime     = 0;     /* performance.now() at the first frame        */

  /* ══════════════════════════════════════════════════════════════════════
     i18n
     ══════════════════════════════════════════════════════════════════════ */

  function applyTranslations() {
    var nodes = document.querySelectorAll('[data-i18n]');
    for (var i = 0; i < nodes.length; i++) {
      var el  = nodes[i];
      var key = el.getAttribute('data-i18n');
      var val = KioskUtils.t(key);
      if (val && val !== key) {
        el.textContent = val;
      }
    }
  }

  /**
   * The lang file stores the unit as "singular|plural" (same convention as
   * match.unitDay). Split once, pick the right form on every update.
   * The unit node has no data-i18n attribute for that reason: applyTranslations()
   * would write the raw "singular|plural" string into it.
   */
  function loadUnitForms() {
    var raw = KioskUtils.t('gate.seconds');
    if (raw && raw !== 'gate.seconds') {
      var parts = raw.split('|');
      unitForms = [parts[0], parts[1] || parts[0]];
    }
  }

  /* ══════════════════════════════════════════════════════════════════════
     RENDERING
     ══════════════════════════════════════════════════════════════════════ */

  /**
   * Writes the number and unit word. Called only when the whole-second value
   * changes, so the DOM is touched once per second, not 60 times per second.
   */
  function renderSeconds(seconds) {
    var word = unitForms[seconds === 1 ? 0 : 1];
    dom.number.textContent = String(seconds);
    dom.unit.textContent   = word;
    dom.timer.setAttribute('aria-label', seconds + ' ' + word);
  }

  /**
   * Draws the arc for a given fraction of time left (1 = full, 0 = empty).
   *
   * stroke-dasharray "C C" = one dash as long as the whole circle, then a gap
   * as long as the whole circle. stroke-dashoffset slides that pattern along
   * the path (the path starts at 12 o'clock and runs clockwise):
   *   · positive offset slides it backwards → the dash loses its START,
   *     and the arc retracts from its END (left side first);
   *   · negative offset slides it forwards → the dash's START moves clockwise
   *     away from 12 o'clock while its end stays pinned at 12 o'clock, so
   *     the right side vanishes first.
   * We use the negative form: 0 shows the full ring, −C shows nothing.
   *     offset = −C × (1 − fractionLeft)
   */
  function renderArc(fractionLeft) {
    dom.arc.style.strokeDashoffset = String(-circumference * (1 - fractionLeft));
  }

  /* ══════════════════════════════════════════════════════════════════════
     NAVIGATION
     ══════════════════════════════════════════════════════════════════════ */

  function goHome() {
    KioskUtils.clearLocale();
    /* replace() swaps this page out of the browser history, so the Back
       gesture or button cannot return to the finished screen. */
    window.location.replace(HOME_URL);
  }

  /* ══════════════════════════════════════════════════════════════════════
     SERVER CALL
     ══════════════════════════════════════════════════════════════════════ */

  /**
   * Reads the hand-off left by match.js and REMOVES it straight away.
   * Removing it first means a page reload (or a second visit) can never send
   * a second checkout request: with no data there is nothing to submit.
   *
   * @returns {{checkout_token:string}|null}
   */
  function takeHandoff() {
    var raw = null;
    try {
      raw = sessionStorage.getItem(HANDOFF_KEY);
      sessionStorage.removeItem(HANDOFF_KEY);
    } catch (_) { /* storage blocked */ }

    if (!raw) { return null; }

    try {
      var data = JSON.parse(raw);
      /* Same shape check as the server: 64 lowercase hex characters. */
      if (data && typeof data.checkout_token === 'string' && /^[0-9a-f]{64}$/.test(data.checkout_token)) {
        return { checkout_token: data.checkout_token };
      }
    } catch (_) { /* corrupted value */ }
    return null;
  }

  /**
   * Sends the checkout request. Resolves true only if the server answered
   * HTTP 200 with {"ok": true}; every other outcome (error code, network
   * failure, timeout, bad JSON) resolves false. Never throws.
   *
   * AbortController cancels the request after REQUEST_LIMIT_MS so the guest is
   * never left staring at "Opening…" forever.
   *
   * @param   {{checkout_token:string}} payload
   * @returns {Promise<boolean>}
   */
  async function requestCheckout(payload) {
    var controller = new AbortController();
    var abortTimer = setTimeout(function () { controller.abort(); }, REQUEST_LIMIT_MS);

    try {
      var response = await fetch(API_CHECKOUT_URL, {
        method      : 'POST',
        credentials : 'same-origin',
        headers     : {
          'Content-Type' : 'application/json',
          'Accept'       : 'application/json',
        },
        body   : JSON.stringify(payload),
        signal : controller.signal,
      });

      var body = await response.json();
      return response.ok && body && body.ok === true;

    } catch (err) {
      console.error('[gate] Checkout request failed:', err);
      return false;

    } finally {
      clearTimeout(abortTimer);
    }
  }

  /* ══════════════════════════════════════════════════════════════════════
     OUTCOMES
     ══════════════════════════════════════════════════════════════════════ */

  /** Barrier is open: hide the status line and start the countdown. */
  function showCountdown() {
    KioskUtils.stopConnectionMonitor();   /* the answer is in: the card is no longer needed */
    dom.status.classList.add('is-hidden');
    window.requestAnimationFrame(tick);
  }

  /** Barrier did not open: swap the ring for the failure card, then go home. */
  function showFailure() {
    KioskUtils.stopConnectionMonitor();   /* this failure card is the message now */
    dom.timer.hidden  = true;
    dom.status.hidden = true;
    dom.error.hidden  = false;
    /* whenOnline: if the server is still down, the "connection problem" card
       waits for it instead of the browser's error page. */
    setTimeout(function () { KioskUtils.whenOnline(goHome); }, ERROR_SHOW_MS);
  }

  /* ══════════════════════════════════════════════════════════════════════
     COUNTDOWN LOOP
     ══════════════════════════════════════════════════════════════════════ */

  /**
   * Runs before every screen repaint (≈60×/s) via requestAnimationFrame.
   * Time is measured with the clock (now − startTime), never by counting
   * frames, so the countdown stays accurate even if a frame is delayed.
   */
  function tick(now) {
    if (startTime === 0) { startTime = now; }

    var elapsed   = (now - startTime) / 1000;
    var remaining = Math.max(0, DURATION_S - elapsed);

    /* ceil: 29.2 s left shows "30"; the display reaches 0 only when time is up */
    var seconds = Math.ceil(remaining);
    if (seconds !== shownSeconds) {
      shownSeconds = seconds;
      renderSeconds(seconds);
    }

    if (remaining <= 0) {
      /* A zero-length dash with round caps would still paint a dot — hide it. */
      dom.arc.style.visibility = 'hidden';
      KioskUtils.whenOnline(goHome);
      return;
    }

    renderArc(remaining / DURATION_S);
    window.requestAnimationFrame(tick);
  }

  /* ══════════════════════════════════════════════════════════════════════
     BOOT
     ══════════════════════════════════════════════════════════════════════ */
  async function boot() {
    dom.arc    = document.getElementById('ring-arc');
    dom.number = document.getElementById('countdown-number');
    dom.unit   = document.getElementById('countdown-unit');
    dom.timer  = document.getElementById('countdown');
    dom.status = document.getElementById('gate-status');
    dom.error  = document.getElementById('gate-error');

    if (!dom.arc || !dom.number || !dom.unit || !dom.timer || !dom.status || !dom.error) {
      console.error('[gate] Required elements missing from DOM.');
      return;
    }

    /* No hand-off = the guest did not come through the normal flow. */
    var payload = takeHandoff();
    if (payload === null) {
      goHome();
      return;
    }

    /* Locale chosen on screen 1 and kept in sessionStorage (default on miss) */
    var locale = KioskUtils.getSavedLocale();

    try {
      await KioskUtils.loadLocale(locale);
    } catch (err) {
      console.error('[gate] Failed to load locale "' + locale + '":', err);
      if (locale !== KioskUtils.DEFAULT_LOCALE) {
        try {
          await KioskUtils.loadLocale(KioskUtils.DEFAULT_LOCALE);
          locale = KioskUtils.DEFAULT_LOCALE;
        } catch (_) { /* static HTML fallback strings remain visible */ }
      }
    }

    document.documentElement.lang = locale;
    applyTranslations();
    loadUnitForms();
    renderSeconds(DURATION_S);   /* shows "30" + the translated unit before the countdown starts */

    /* Ring length: read the radius from the SVG itself instead of
       hard-coding it here, so changing r in gate.html needs no JS edit. */
    circumference = 2 * Math.PI * dom.arc.r.baseVal.value;
    dom.arc.style.strokeDasharray = circumference + ' ' + circumference;
    renderArc(1);

    /* While the request is in flight, a dead connection shows the "go to the
       reception" card within seconds instead of after the 20 s request limit. */
    KioskUtils.initConnectionMonitor();

    /* The one and only checkout request for this visit. */
    var ok = await requestCheckout(payload);

    if (ok) {
      showCountdown();
    } else {
      showFailure();
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }

}());
