/**
 * utils.js — Shared Kiosk Utilities  (KioskUtils namespace)
 *
 * Load order: utils.js  →  [page].js
 *
 * Provides
 *   · Locale management  (validate / save / read / load JSON)
 *   · i18n string lookup (dot-notation keys)
 *   · Inactivity timer   (warning overlay + hard-reset callback)
 *   · Connection monitor (full-screen "go to the reception" card while the
 *                         server or its database cannot be reached)
 *   · Click sound        (a short tick on every button press, on every page: see playClick)
 *   · Service hours      (black screen 20:00-08:00 Rome time, "reception hours only" card;
 *                         starts by itself on every page except gate.html)
 *
 * Security notes
 *   · Locale codes are whitelisted — never echoed raw.
 *   · fetch() uses credentials:'same-origin'; no cross-origin requests.
 *   · t() always returns a plain string — callers must use textContent.
 */

'use strict';

/* exported KioskUtils */
var KioskUtils = (function () {

  /* ── Constants ──────────────────────────────────────────────── */
  var ALLOWED_LOCALES = Object.freeze(['it', 'en', 'de', 'fr', 'es']);
  var DEFAULT_LOCALE  = 'it';
  var SESSION_KEY     = 'kiosk_locale';
  var INACTIVITY_MS   = 60000;   /* 60 s  → trigger callback  */
  var WARNING_MS      = 50000;   /* 50 s  → show overlay      */

  /* Connection monitor: ping health.php every 3 s, each ping gives up after 3 s,
     two failures in a row (≈ 6 s) show the card; one success hides it again.
     A Wi-Fi drop is faster still: the browser's "offline" event triggers a check
     at once and that single failed check is enough (see initConnectionMonitor). */
  var HEALTH_URL        = '../../app/api/health.php';
  var HEALTH_EVERY_MS   = 3000;
  var HEALTH_TIMEOUT_MS = 3000;
  var HEALTH_FAILS_MAX  = 2;

  /* Texts of the "connection problem" card. They live HERE and not in the
     main/lang files on purpose: when the card is needed, the server that serves
     those files cannot be reached, so they could not be fetched any more.
     Order = order of the language buttons on screen 1. */
  var CONNECTION_TEXT = Object.freeze({
    it: Object.freeze(['Problema di connessione',
        'Il chiosco ha perso il collegamento con il sistema. Rivolgiti alla reception per assistenza.']),
    en: Object.freeze(['Connection problem',
        'The kiosk has lost its connection to the system. Please go to the reception for help.']),
    fr: Object.freeze(['Problème de connexion',
        'La borne a perdu la connexion avec le système. Veuillez vous rendre à la réception pour obtenir de l\'aide.']),
    de: Object.freeze(['Verbindungsproblem',
        'Der Kiosk hat die Verbindung zum System verloren. Bitte wenden Sie sich an die Rezeption.']),
    es: Object.freeze(['Problema de conexión',
        'El quiosco ha perdido la conexión con el sistema. Por favor, acuda a la recepción para recibir ayuda.']),
  });

  /* ── Private state ──────────────────────────────────────────── */
  var _strings      = {};
  var _timerWarning = null;
  var _timerAction  = null;
  var _onTimeout    = null;

  var _healthTimer    = null;
  var _beating        = false;   /* a check is in flight: do not start another  */
  var _listening      = false;   /* online/offline listeners installed          */
  var _healthFails    = 0;
  var _offline        = false;   /* true while the connection card is shown        */
  var _timeoutPending = false;   /* inactivity fired while offline: run it on recovery */
  var _overlay        = null;
  var _textBox        = null;    /* holds the title/body blocks, rebuilt at each showing */
  var _allLanguages   = false;   /* true on screen 1: no language chosen yet → show all five */

  /* ══════════════════════════════════════════════════════════════
     LOCALE HELPERS
     ══════════════════════════════════════════════════════════════ */

  /**
   * Returns true only for codes in ALLOWED_LOCALES.
   * Constant-time indexOf is fine here — list is tiny and not a
   * secret comparison; we just need to reject unknowns safely.
   *
   * @param   {string}  code
   * @returns {boolean}
   */
  function isAllowedLocale(code) {
    return typeof code === 'string' &&
           ALLOWED_LOCALES.indexOf(code) !== -1;
  }

  /**
   * Writes the chosen locale to sessionStorage.
   * Silently ignores unknown codes and storage exceptions.
   *
   * @param {string} code
   */
  function saveLocale(code) {
    if (!isAllowedLocale(code)) { return; }
    try {
      sessionStorage.setItem(SESSION_KEY, code);
    } catch (_) { /* storage blocked — not fatal */ }
  }

  /**
   * Reads the locale from sessionStorage.
   * Falls back to DEFAULT_LOCALE when absent, invalid, or blocked.
   *
   * @returns {string}
   */
  function getSavedLocale() {
    var stored = null;
    try {
      stored = sessionStorage.getItem(SESSION_KEY);
    } catch (_) { /* storage blocked */ }
    return isAllowedLocale(stored) ? stored : DEFAULT_LOCALE;
  }

  /**
   * Clears the saved locale from sessionStorage.
   * Call when resetting to the language-selection screen.
   */
  function clearLocale() {
    try {
      sessionStorage.removeItem(SESSION_KEY);
    } catch (_) { /* storage blocked */ }
  }

  /**
   * Wipes every kiosk key from sessionStorage (locale, checkout hand-off…).
   * Called when the language screen loads so no guest data survives into
   * the next guest's session, whichever path led back home.
   */
  function clearSession() {
    try {
      sessionStorage.clear();
    } catch (_) { /* storage blocked */ }
  }

  /**
   * Fetches and parses the JSON locale file for the given code.
   * Populates the internal _strings map used by t().
   *
   * @param   {string}          code — e.g. 'it', 'en'
   * @returns {Promise<Object>}
   * @throws  {Error}           on network failure or non-OK response
   */
  async function loadLocale(code) {
    if (!isAllowedLocale(code)) { code = DEFAULT_LOCALE; }

    /* Build a safe, same-origin URL — no user input is interpolated
       beyond the whitelisted code string.                          */
    var url = '../lang/' + code + '.json';

    var response;
    try {
      response = await fetch(url, {
        method      : 'GET',
        credentials : 'same-origin',
        headers     : { 'Accept': 'application/json' },
      });
    } catch (networkErr) {
      throw new Error('[KioskUtils] Network error loading locale "' +
                      code + '": ' + networkErr.message);
    }

    if (!response.ok) {
      throw new Error('[KioskUtils] HTTP ' + response.status +
                      ' loading locale "' + code + '"');
    }

    var data;
    try {
      data = await response.json();
    } catch (parseErr) {
      throw new Error('[KioskUtils] Invalid JSON in locale "' + code + '"');
    }

    if (typeof data !== 'object' || data === null || Array.isArray(data)) {
      throw new Error('[KioskUtils] Locale "' + code + '" is not a JSON object');
    }

    _strings = data;
    return _strings;
  }

  /* ══════════════════════════════════════════════════════════════
     i18n
     ══════════════════════════════════════════════════════════════ */

  /**
   * Resolves a dot-notation key against the loaded strings.
   * Returns the key itself (never throws) when the path is absent,
   * so missing translations are visible in the UI rather than silent.
   *
   * @param   {string} key — e.g. 'exitBar.question'
   * @returns {string}
   */
  function t(key) {
    if (typeof key !== 'string' || key === '') { return ''; }
    var parts  = key.split('.');
    var cursor = _strings;
    for (var i = 0; i < parts.length; i++) {
      if (cursor === null || typeof cursor !== 'object') { return key; }
      cursor = Object.prototype.hasOwnProperty.call(cursor, parts[i])
               ? cursor[parts[i]]
               : undefined;
    }
    return typeof cursor === 'string' ? cursor : key;
  }

  /* ══════════════════════════════════════════════════════════════
     INACTIVITY TIMER
     ══════════════════════════════════════════════════════════════ */

  /** Hides the overlay and restarts both timers. */
  function _reset() {
    clearTimeout(_timerWarning);
    clearTimeout(_timerAction);

    var overlay = document.getElementById('inactivity-warning');
    if (overlay) { overlay.hidden = true; }

    _timerWarning = setTimeout(_showWarning, WARNING_MS);
    _timerAction  = setTimeout(_fire,        INACTIVITY_MS);
  }

  function _showWarning() {
    var overlay = document.getElementById('inactivity-warning');
    if (overlay) { overlay.hidden = false; }
  }

  function _fire() {
    /* Offline: going "home" would load a page from a server that does not answer
       (the browser's own error page). Wait; _hideOffline() runs it on recovery. */
    if (_offline) { _timeoutPending = true; return; }
    if (typeof _onTimeout === 'function') { _onTimeout(); }
  }

  /**
   * Starts the inactivity watcher.
   * Any touch, click, or keydown resets the countdown.
   *
   * @param {Function} onTimeout — called when 60 s of inactivity elapses
   */
  function initInactivityTimer(onTimeout) {
    _onTimeout = onTimeout;
    _reset();
    document.addEventListener('touchstart', _reset, { passive: true });
    document.addEventListener('click',      _reset, { passive: true });
    document.addEventListener('keydown',    _reset, { passive: true });
  }

  /**
   * Dismisses the warning overlay and resets the countdown.
   * Bind to the "Continue" button inside #inactivity-warning.
   */
  function dismissInactivityWarning() {
    _reset();
  }

  /* ══════════════════════════════════════════════════════════════
     CONNECTION MONITOR
     ══════════════════════════════════════════════════════════════ */

  /**
   * One health check. Resolves true only if health.php answered 200 in time.
   * Never throws: a refused connection, a timeout (abort) or an HTTP error all
   * mean "not reachable".
   *
   * @returns {Promise<boolean>}
   */
  async function _ping() {
    var controller = new AbortController();
    var timer = setTimeout(function () { controller.abort(); }, HEALTH_TIMEOUT_MS);
    try {
      var response = await fetch(HEALTH_URL, {
        method      : 'POST',
        credentials : 'same-origin',
        cache       : 'no-store',
        headers     : { 'Content-Type': 'application/json', 'Accept': 'application/json' },
        body        : '{}',
        signal      : controller.signal,
      });
      return response.ok;
    } catch (_) {
      return false;
    } finally {
      clearTimeout(timer);
    }
  }

  /** Builds the card once (DOM API + textContent only, never innerHTML). */
  function _buildOverlay() {
    _overlay = document.createElement('div');
    _overlay.className = 'connection-overlay';
    _overlay.hidden = true;
    _overlay.setAttribute('role', 'alertdialog');
    _overlay.setAttribute('aria-modal', 'true');

    var card = document.createElement('div');
    card.className = 'connection-card';

    var icon = document.createElement('div');
    icon.className = 'connection-icon';
    icon.setAttribute('aria-hidden', 'true');
    icon.textContent = '!';

    _textBox = document.createElement('div');

    card.appendChild(icon);
    card.appendChild(_textBox);
    _overlay.appendChild(card);
    document.body.appendChild(_overlay);
  }

  /** One language block: title + body, tagged with its language for screen readers. */
  function _textBlock(code) {
    var block = document.createElement('div');
    block.className = 'connection-block';
    block.setAttribute('lang', code);
    var title = document.createElement('p');
    title.className = 'connection-title';
    title.textContent = CONNECTION_TEXT[code][0];
    var body = document.createElement('p');
    body.className = 'connection-body';
    body.textContent = CONNECTION_TEXT[code][1];
    block.appendChild(title);
    block.appendChild(body);
    return block;
  }

  /** Language of the screen the guest is on (set by each page at boot). */
  function _pageLocale() {
    var lang = document.documentElement.lang;
    return isAllowedLocale(lang) ? lang : getSavedLocale();
  }

  function _showOffline() {
    if (!_overlay) { _buildOverlay(); }
    while (_textBox.firstChild) { _textBox.removeChild(_textBox.firstChild); }

    var codes = _allLanguages ? Object.keys(CONNECTION_TEXT) : [_pageLocale()];   /* it, en, fr, de, es */
    _overlay.classList.toggle('connection-overlay--multi', codes.length > 1);
    for (var i = 0; i < codes.length; i++) { _textBox.appendChild(_textBlock(codes[i])); }

    _overlay.hidden = false;
    _offline = true;
  }

  function _hideOffline() {
    if (_overlay) { _overlay.hidden = true; }
    _offline = false;
    _healthFails = 0;
    /* The guest walked away while the card was up: now that the server is back,
       do what the inactivity timer wanted (return to screen 1). */
    if (_timeoutPending) {
      _timeoutPending = false;
      _fire();
    }
  }

  async function _beat() {
    if (_beating) { return; }
    _beating = true;
    try {
      var ok = await _ping();
      if (_healthTimer === null) { return; }          /* monitor stopped meanwhile */
      if (ok) {
        _healthFails = 0;
        if (_offline) { _hideOffline(); }
      } else {
        _healthFails++;
        if (_healthFails >= HEALTH_FAILS_MAX && !_offline) { _showOffline(); }
      }
    } finally {
      _beating = false;
    }
  }

  /** The browser says the network went away or came back: check immediately. */
  function _onNetworkEvent(e) {
    if (_healthTimer === null) { return; }
    /* "offline" is strong evidence: one failed check is then enough to show the card.
       (If the check succeeds, it was a false alarm and _beat() resets the counter.) */
    if (e.type === 'offline') { _healthFails = HEALTH_FAILS_MAX - 1; }
    _beat();
  }

  /**
   * Starts the monitor. Call once per page.
   *
   * @param {{allLanguages?: boolean}} [options]  allLanguages: show the card in
   *        all five languages (screen 1, where no language has been chosen yet).
   */
  function initConnectionMonitor(options) {
    if (_healthTimer !== null) { return; }
    _allLanguages = !!(options && options.allLanguages);
    _healthFails = 0;
    _healthTimer = setInterval(_beat, HEALTH_EVERY_MS);
    if (!_listening) {
      window.addEventListener('offline', _onNetworkEvent);
      window.addEventListener('online',  _onNetworkEvent);
      _listening = true;
    }
  }

  /**
   * Stops the monitor and hides the card. gate.html calls it once the server has
   * answered the checkout request: from then on that page needs nothing more
   * from the server except the final trip back to screen 1 (see whenOnline).
   */
  function stopConnectionMonitor() {
    if (_healthTimer !== null) { clearInterval(_healthTimer); _healthTimer = null; }
    if (_overlay) { _overlay.hidden = true; }
    _offline = false;
    _healthFails = 0;
    _timeoutPending = false;
  }

  /**
   * Checks the connection NOW; runs onOnline() if it is fine, otherwise shows
   * the card and does not run it. Use before a step that needs the server
   * (the move to the gate screen), so a dropped link shows the reception card
   * instead of the browser's error page.
   *
   * @param {Function} onOnline
   */
  async function ensureOnline(onOnline) {
    var ok = await _ping();
    if (ok) {
      _healthFails = 0;
      onOnline();
    } else {
      _showOffline();
    }
  }

  /**
   * Runs onOnline() as soon as the server answers: at once if it does now,
   * otherwise it shows the card and checks again every few seconds. Use for
   * navigations the guest did not choose (end of the gate countdown, return
   * to screen 1 after a failure), so the browser's own error page never shows.
   *
   * @param {Function} onOnline
   */
  async function whenOnline(onOnline) {
    var ok = await _ping();
    if (ok) {
      onOnline();
    } else {
      _showOffline();
      setTimeout(function () { whenOnline(onOnline); }, HEALTH_EVERY_MS);
    }
  }

  /* ══════════════════════════════════════════════════════════════
     CLICK SOUND
     One listener on the whole page: any press on a <button> (the on-screen keyboard keys
     included) or on an element with role="button" plays a short tick, like a phone keyboard.
     Because it listens on `document`, it also covers buttons that are created later and every
     page that loads utils.js: no page needs its own code.

     The tick is SYNTHESISED with the Web Audio API (a 50 ms falling tone), so there is no sound
     file to load. That matters here: the pages' Content-Security-Policy is default-src 'none',
     and a sound file would be blocked unless a media-src rule were added. Nothing is loaded, so
     the policy stays untouched.

     Browsers only let a page make sound after the user has touched it. The first press creates
     the AudioContext; a touch screen press counts, so the tick plays from the first tap.
     To switch the sound off for the whole kiosk, set CLICK_SOUND_ON to false.

     KEEP-AWAKE TONE. The screen's speakers are fed over HDMI, and their amplifier sleeps when
     no audio stream is open: a 50 ms tick then ends before the amplifier has woken up and
     is never heard (measured on the real kiosk 2026-12-01: a long beep played, a 50 ms tick
     did not). So, as soon as the page is allowed to make sound, it keeps ONE stream open with a
     constant 40 Hz tone at -50 dB: too low in pitch for the small speakers to reproduce and
     too quiet to hear, but not digital silence, which browsers and amplifiers treat as
     "nothing playing". Set KEEP_AWAKE_LEVEL to 0 to turn this off.
     ══════════════════════════════════════════════════════════════ */
  var CLICK_SOUND_ON   = true;
  var CLICK_VOLUME     = 0.25;   /* 0 (silent) … 1 (full); the loudness is also set on the Pi */
  var KEEP_AWAKE_LEVEL = 0.003;  /* 0 = off; 0.003 is about -50 dB */
  var _audioCtx        = null;
  var _keepAwakeOn     = false;

  function getAudioContext() {
    if (_audioCtx) { return _audioCtx; }
    var Ctor = window.AudioContext || window.webkitAudioContext;
    if (!Ctor) { return null; }
    try { _audioCtx = new Ctor(); } catch (e) { _audioCtx = null; }
    return _audioCtx;
  }

  /* Starts the inaudible tone once per page. Safe to call again and again. */
  function startKeepAwake() {
    if (_keepAwakeOn || KEEP_AWAKE_LEVEL <= 0) { return; }
    var ctx = getAudioContext();
    if (!ctx) { return; }
    var osc  = ctx.createOscillator();
    var gain = ctx.createGain();
    osc.type = 'sine';
    osc.frequency.value = 40;
    gain.gain.value = KEEP_AWAKE_LEVEL;
    osc.connect(gain);
    gain.connect(ctx.destination);
    osc.start();
    _keepAwakeOn = true;
  }

  function playClick() {
    var ctx = getAudioContext();
    if (!ctx) { return; }
    if (ctx.state === 'suspended') { ctx.resume(); }

    var now  = ctx.currentTime;
    var osc  = ctx.createOscillator();
    var gain = ctx.createGain();

    osc.type = 'sine';
    osc.frequency.setValueAtTime(1600, now);                       /* starts high ...        */
    osc.frequency.exponentialRampToValueAtTime(900, now + 0.04);   /* ... and drops: "tick"  */

    gain.gain.setValueAtTime(0.0001, now);                         /* fade in 3 ms: no pop   */
    gain.gain.exponentialRampToValueAtTime(CLICK_VOLUME, now + 0.003);
    gain.gain.exponentialRampToValueAtTime(0.0001, now + 0.05);    /* fade out               */

    osc.connect(gain);
    gain.connect(ctx.destination);
    osc.start(now);
    osc.stop(now + 0.06);
  }

  function initClickSound() {
    if (!CLICK_SOUND_ON) { return; }

    /* Create the context and the keep-awake tone at page load. If the browser still blocks
       sound (no touch yet), they start the moment the first touch lets the context resume. */
    startKeepAwake();

    /* pointerdown (not click): the tick is heard the moment the finger lands, like on a phone.
       Capture phase (third argument true) so a page that stops the event still gets the sound. */
    document.addEventListener('pointerdown', function (e) {
      /* ANY first touch wakes the audio (not only a button), so it is ready for the first tick. */
      var ctx = getAudioContext();
      if (ctx && ctx.state === 'suspended') { ctx.resume(); }

      var el = (e.target && e.target.closest) ? e.target.closest('button, [role="button"]') : null;
      if (!el) { return; }
      if (el.disabled || el.getAttribute('aria-disabled') === 'true') { return; }  /* nothing happens, so no tick */
      playClick();
    }, true);
  }

  initClickSound();

  /* ══════════════════════════════════════════════════════════════
     SERVICE HOURS
     Black screen at night + "reception hours only" card.

     WHAT THE GUEST SEES  (all times are Italian wall-clock time)
       08:30 - 19:45   open    : the kiosk works normally, nothing is drawn on top.
       19:45 - 20:00   closed  : the screen is lit, but a card (all five languages) covers it
       08:00 - 08:30           and says self-checkout is only allowed 08:30 - 19:45.
       20:00 - 08:00   dark    : a black screen. A touch shows the same card for a few seconds,
                                 then the screen goes black again.
     (08:00-08:30 and 19:45-20:00 are not black because the brief only asked for black from
     20:00 to 08:00; they are still "cut off" because self-checkout is allowed 08:30-19:45.)

     WHY THE CLOCK IS READ THROUGH Intl.DateTimeFormat AND NOT WITH date.getHours()
       Daylight saving time (DST) moves Italy between UTC+1 (winter, CET) and UTC+2 (summer, CEST):
       on the last Sunday of March the clocks jump 02:00 -> 03:00, on the last Sunday of October
       they fall back 03:00 -> 02:00. So "20:00 in Rome" is 19:00 UTC in winter and 18:00 UTC in
       summer. Three ways to get this wrong, all avoided here:
         1. date.getHours() uses the time zone of the Raspberry Pi's operating system. If that is
            ever not Europe/Rome (reinstall, wrong setting), the screen goes dark at the wrong hour.
         2. Doing the sum yourself ("UTC hour + 1") is right in winter and one hour off in summer.
         3. Scheduling "wake me in N hours" with setTimeout is wrong on the two days a year when a
            day has 23 or 25 hours.
       Instead: ask the browser "what do the clocks on the wall in Europe/Rome show at this exact
       instant?". The browser's built-in time zone database knows every DST date, so the answer is
       right on every day of the year, with nothing for us to maintain.

     WHY IT POLLS EVERY SECOND INSTEAD OF SCHEDULING THE NEXT CHANGE
       Each second the state is recomputed from the CURRENT instant, with no memory of the past.
       There is nothing to drift, nothing to get wrong on a 23- or 25-hour day, and it corrects
       itself at once when the Pi's clock is stepped by NTP after a boot or a power cut (the Pi has
       no battery clock). One Intl call per second costs next to nothing.

     BOUNDARIES: start times are inclusive, end times exclusive. 19:44:59 is open, 19:45:00 is
     closed; 07:59:59 is dark, 08:00:00 is closed; 08:29:59 is closed, 08:30:00 is open.

     WHERE THE PIECES LIVE
       · this section        the rules, the timer and the overlay (built with the DOM API, as the
                             connection card is: textContent only, never innerHTML)
       · css/service-hours.css   how the overlay looks (must be linked in each page's <head>)
       · gate.html           opts out with <body data-service-hours="off"> (see _initServiceHours)
       · dev/test-service-hours.js   checks the rules on DST and ordinary days
     To change a time, edit the four *_MIN constants below; the card text updates by itself.
     ══════════════════════════════════════════════════════════════ */
  var SERVICE_TZ        = 'Europe/Rome';   /* IANA name: includes the DST rules                    */
  var DARK_FROM_MIN     = 20 * 60;         /* 20:00  black screen starts   (minutes after midnight) */
  var DARK_TO_MIN       = 8 * 60;          /* 08:00  black screen ends                              */
  var OPEN_FROM_MIN     = 8 * 60 + 30;     /* 08:30  self-checkout allowed from here                */
  var OPEN_TO_MIN       = 19 * 60 + 45;    /* 19:45  ... until here (this minute is already closed) */
  var HOURS_CHECK_MS    = 1000;            /* how often the state is recomputed                     */
  var HOURS_CARD_MS     = 10000;           /* a touch on the black screen shows the card this long  */
  var HOME_PAGE         = 'checkout.html'; /* screen 1; all pages sit in the same folder            */

  /* The card text. {from} and {to} are replaced with OPEN_FROM_MIN / OPEN_TO_MIN, so the times
     are written once. Kept here and not in main/lang: the card appears before any language has
     been chosen and when the server cannot be reached (same reason as CONNECTION_TEXT).
     Order = order of the language buttons on screen 1. */
  var SERVICE_TEXT = Object.freeze({
    it: Object.freeze(['Self-checkout non disponibile',
        'Il self-checkout è consentito solo durante gli orari della reception, dalle {from} alle {to}.']),
    en: Object.freeze(['Self-checkout unavailable',
        'Self-checkout is permitted during reception hours only, from {from} to {to}.']),
    fr: Object.freeze(['Self-checkout indisponible',
        'Le self-checkout n\'est autorisé que pendant les heures d\'ouverture de la réception, de {from} à {to}.']),
    de: Object.freeze(['Self-Checkout nicht verfügbar',
        'Das Self-Checkout ist nur während der Öffnungszeiten der Rezeption möglich, von {from} bis {to} Uhr.']),
    es: Object.freeze(['Self-checkout no disponible',
        'El self-checkout solo está permitido durante el horario de recepción, de {from} a {to}.']),
  });

  var _romeClock    = null;      /* the Intl formatter, built on first use and then reused        */
  var _hoursState   = 'open';    /* 'open' | 'closed' | 'dark', as of the last check               */
  var _hoursTimer   = null;      /* setInterval handle of the once-a-second check                  */
  var _hoursOverlay = null;      /* full-screen layer; stays in place, so a touch never "clicks through" */
  var _hoursCard    = null;      /* the white card inside it                                      */
  var _cardTouched  = false;     /* dark state only: a touch asked to show the card                */
  var _cardTimer    = null;      /* hides the card again after HOURS_CARD_MS                       */
  var _leaving      = false;     /* already on the way to screen 1: do not start a second trip     */

  /**
   * Minutes since midnight on the wall clocks of Rome at the given instant (0 to 1439).
   *
   * `hourCycle: 'h23'` forces hours 00-23. (Plain `hour12: false` makes some engines print
   * "24" for midnight, hence the `% 24` as a second safety net.)
   *
   * @param   {Date} date  an absolute instant; the Pi's own time zone does not matter
   * @returns {number}
   */
  function _romeMinuteOfDay(date) {
    if (_romeClock === null) {
      _romeClock = new Intl.DateTimeFormat('en-GB', {
        timeZone  : SERVICE_TZ,
        hourCycle : 'h23',
        hour      : '2-digit',
        minute    : '2-digit',
      });
    }
    var parts = _romeClock.formatToParts(date);
    var hour = 0, minute = 0;
    for (var i = 0; i < parts.length; i++) {
      if (parts[i].type === 'hour')   { hour   = parseInt(parts[i].value, 10); }
      if (parts[i].type === 'minute') { minute = parseInt(parts[i].value, 10); }
    }
    return (hour % 24) * 60 + minute;
  }

  /**
   * The rule: which of the three states applies at this instant.
   * Public (see the API below) so dev/test-service-hours.js can feed it chosen instants.
   *
   * If the browser cannot do time zones (no Intl data) it answers 'open': a kiosk that
   * stays usable at night is a smaller problem than one that is dead all day.
   *
   * @param   {Date} date
   * @returns {'open'|'closed'|'dark'}
   */
  function serviceStateAt(date) {
    var m;
    try {
      m = _romeMinuteOfDay(date);
    } catch (err) {
      console.error('[KioskUtils] Cannot read the time in ' + SERVICE_TZ + ': ' + err.message);
      return 'open';
    }
    if (m >= DARK_FROM_MIN || m < DARK_TO_MIN) { return 'dark'; }   /* 20:00 .. 07:59 */
    if (m >= OPEN_FROM_MIN && m < OPEN_TO_MIN) { return 'open'; }   /* 08:30 .. 19:44 */
    return 'closed';                                                /* 08:00-08:29, 19:45-19:59 */
  }

  /** 510 -> "08:30". */
  function _hhmm(minutes) {
    var h = Math.floor(minutes / 60), m = minutes % 60;
    return (h < 10 ? '0' : '') + h + ':' + (m < 10 ? '0' : '') + m;
  }

  /** Builds the layer once. Hidden until the first check says otherwise. */
  function _buildHoursOverlay() {
    _hoursOverlay = document.createElement('div');
    _hoursOverlay.className = 'service-overlay';
    _hoursOverlay.hidden = true;

    _hoursCard = document.createElement('div');
    _hoursCard.className = 'service-card';
    _hoursCard.hidden = true;
    _hoursCard.setAttribute('role', 'alertdialog');
    _hoursCard.setAttribute('aria-modal', 'true');

    /* The hours, big, above the text: readable even by someone who reads none of the five languages. */
    var range = document.createElement('p');
    range.className = 'service-range';
    range.textContent = _hhmm(OPEN_FROM_MIN) + ' – ' + _hhmm(OPEN_TO_MIN);
    _hoursCard.appendChild(range);

    var codes = Object.keys(SERVICE_TEXT);   /* it, en, fr, de, es */
    for (var i = 0; i < codes.length; i++) {
      var block = document.createElement('div');
      block.className = 'service-block';
      block.setAttribute('lang', codes[i]);   /* screen readers pick the right voice */
      var title = document.createElement('p');
      title.className = 'service-title';
      title.textContent = SERVICE_TEXT[codes[i]][0];
      var body = document.createElement('p');
      body.className = 'service-body';
      body.textContent = SERVICE_TEXT[codes[i]][1]
        .replace('{from}', _hhmm(OPEN_FROM_MIN))
        .replace('{to}',   _hhmm(OPEN_TO_MIN));
      block.appendChild(title);
      block.appendChild(body);
      _hoursCard.appendChild(block);
    }

    _hoursOverlay.appendChild(_hoursCard);
    document.body.appendChild(_hoursOverlay);
    _hoursOverlay.addEventListener('pointerdown', _onOverlayTouch);
  }

  /** Makes the layer match _hoursState (and _cardTouched, in the dark state). */
  function _renderHours() {
    _hoursOverlay.hidden = (_hoursState === 'open');
    /* "lit" = navy background (screen on, guest is told); otherwise black. */
    _hoursOverlay.classList.toggle('service-overlay--lit', _hoursState === 'closed');
    _hoursCard.hidden = !(_hoursState === 'closed' || (_hoursState === 'dark' && _cardTouched));
  }

  /** A finger on the black screen: show the card for HOURS_CARD_MS (a new touch restarts the time). */
  function _onOverlayTouch() {
    if (_hoursState !== 'dark') { return; }
    _cardTouched = true;
    clearTimeout(_cardTimer);
    _cardTimer = setTimeout(function () { _cardTouched = false; _renderHours(); }, HOURS_CARD_MS);
    _renderHours();
  }

  /** True when the kiosk is already on screen 1 (nothing of a guest to wipe). */
  function _onHomePage() {
    return /(^|\/)checkout\.html$/.test(window.location.pathname);
  }

  /**
   * The once-a-second check. Recomputes the state from the current instant, redraws if it
   * changed, and, whenever the kiosk is NOT open and a guest page is on screen, sends it home.
   * Why home: the overlay only covers the page, it does not close it. Without this, the plate
   * and the bill of a guest who was mid-checkout at 19:45 would sit under the black screen all
   * night and reappear at 08:30. clearSession() erases what that guest left in sessionStorage.
   */
  function _hoursCheck() {
    var state = serviceStateAt(new Date());
    if (state !== _hoursState) {
      _hoursState  = state;
      _cardTouched = false;
      clearTimeout(_cardTimer);
      _renderHours();
    }
    if (state !== 'open' && !_leaving && !_onHomePage()) {
      _leaving = true;
      clearSession();
      window.location.replace(HOME_PAGE);   /* replace(): the Back gesture cannot return to the guest page */
    }
  }

  /**
   * Starts the guard. Runs by itself when utils.js loads (below), at the END of <body>, so the
   * layer exists before the page's own script has even started: no flash of the guest screen at
   * night after each page load.
   *
   * A page can opt out with <body data-service-hours="off">. Only gate.html does: once the
   * guest has passed the previous screens, the barrier is being opened and a 30-second countdown
   * is running; a card at 19:45:00 would hide it while the guest drives through. The gate page
   * ends on screen 1, where the guard applies.
   */
  function _initServiceHours() {
    if (_hoursTimer !== null || !document.body) { return; }
    if (document.body.getAttribute('data-service-hours') === 'off') { return; }
    _buildHoursOverlay();
    _hoursCheck();                                       /* first answer now, not after one second */
    _hoursTimer = setInterval(_hoursCheck, HOURS_CHECK_MS);
  }

  _initServiceHours();

  /* ══════════════════════════════════════════════════════════════
     STYLESHEET REPAIR
     ══════════════════════════════════════════════════════════════
     PROBLEM (seen 2026-12-01 and again 2026-12-02): on a weak Wi-Fi link, for example the
     seconds right after the network comes back, the page's HTML arrives but one of its
     .css files does not. Chromium tries a stylesheet ONCE and never again, so the guest
     sees the plain, unstyled page until the next reload.

     FIX: after the page has finished loading, look at every stylesheet link. Any that
     failed is replaced by a fresh <link> to the same address, which makes the browser
     request the file again. Up to STYLE_RETRIES tries, STYLE_RETRY_MS apart, then stop
     (a missing file must not loop forever).

     WHY NOT location.reload(): if the server is down at that moment, a reload would end
     on Chromium's own grey error page. Re-requesting one file cannot break the page
     that is already on screen. */
  var STYLE_RETRIES  = 5;
  var STYLE_RETRY_MS = 2000;

  /**
   * True when the stylesheet of this <link> really loaded.
   *
   * HOW WE KNOW (checked in Chromium, 2026-12-02): after a failed download the browser
   * still gives the element a `sheet` object, so `link.sheet === null` is NOT a safe test.
   * But reading `sheet.cssRules` of a failed sheet throws a SecurityError, and a good
   * sheet of this site always holds at least one rule. So: readable and not empty = loaded.
   *
   * @param   {HTMLLinkElement} link
   * @returns {boolean}
   */
  function _sheetLoaded(link) {
    try {
      return !!link.sheet && link.sheet.cssRules.length > 0;
    } catch (_) {
      return false;                       /* SecurityError: the download failed */
    }
  }

  /**
   * Re-requests one failed stylesheet, then checks it again after STYLE_RETRY_MS.
   *
   * @param {HTMLLinkElement} link   the failed link element
   * @param {number}          left   tries still allowed
   */
  function _retryStylesheet(link, left) {
    if (left <= 0 || !link.parentNode) { return; }

    /* A new element = a new request. Changing href on the old one to the same value
       would not trigger a download. getAttribute keeps the relative address as written. */
    var fresh = document.createElement('link');
    fresh.rel  = 'stylesheet';
    fresh.href = link.getAttribute('href');

    /* Both load and error mean "this try is over": wait, then judge the result. */
    function judge() {
      setTimeout(function () {
        if (!_sheetLoaded(fresh)) { _retryStylesheet(fresh, left - 1); }
      }, STYLE_RETRY_MS);
    }
    fresh.addEventListener('load',  judge);
    fresh.addEventListener('error', judge);

    link.parentNode.insertBefore(fresh, link);   /* new one first, so the cascade order stays */
    link.remove();
  }

  function repairStylesheets() {
    var links = document.querySelectorAll('link[rel="stylesheet"]');
    for (var i = 0; i < links.length; i++) {
      if (!_sheetLoaded(links[i])) { _retryStylesheet(links[i], STYLE_RETRIES); }
    }
  }

  /* The window "load" event fires once every stylesheet, image and script has finished,
     successfully or not, so by then a missing sheet is a real failure, not "still coming".
     If utils.js ever runs after that moment, check straight away. */
  if (document.readyState === 'complete') {
    repairStylesheets();
  } else {
    window.addEventListener('load', repairStylesheets);
  }

  /* ── Public API ─────────────────────────────────────────────── */
  return Object.freeze({
    ALLOWED_LOCALES         : ALLOWED_LOCALES,
    DEFAULT_LOCALE          : DEFAULT_LOCALE,
    isAllowedLocale         : isAllowedLocale,
    saveLocale              : saveLocale,
    getSavedLocale          : getSavedLocale,
    clearLocale             : clearLocale,
    clearSession            : clearSession,
    loadLocale              : loadLocale,
    t                       : t,
    initInactivityTimer     : initInactivityTimer,
    dismissInactivityWarning: dismissInactivityWarning,
    initConnectionMonitor   : initConnectionMonitor,
    stopConnectionMonitor   : stopConnectionMonitor,
    ensureOnline            : ensureOnline,
    whenOnline              : whenOnline,
    serviceStateAt          : serviceStateAt,
  });

}());