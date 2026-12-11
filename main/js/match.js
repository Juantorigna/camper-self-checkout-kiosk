/**
 * match.js — Screen 3: License Plate + Key Number Entry & Lookup
 *
 * Responsibilities
 *   · On-screen keyboard drives two input fields (plate, key).
 *   · Tapping an input field sets it as the active target.
 *   · "Search" POSTs to the lookup API with plate + key.
 *   · On match  → populates the result card and switches to view-result.
 *   · No match  → switches to view-nomatch with a 5-second countdown
 *                  that redirects to checkout.html (language selection).
 *   · "Back" on the result view returns to entry.
 *   · "Confirm" on the result view navigates to the key drop-box screen (key_box.html)
 *     and then the gate, handing over only the one-time checkout token that the
 *     lookup returned (no plate, no key).
 *   · "Try again" on no-match cancels countdown and returns to entry.
 *   · Inactivity timeout → clearLocale() + redirect to checkout.html.
 *
 * Security
 *   · Plate input is sanitised to A-Z 0-9 only, max 10 chars.
 *   · Key input is sanitised to 0-9 only, max 3 chars.
 *   · All DOM writes use textContent — never innerHTML.
 *   · fetch() uses credentials:'same-origin', POST + JSON body.
 *   · API URL is a relative same-origin path — no user-controlled URLs.
 *
 * Depends on: utils.js (KioskUtils — must load first)
 */

'use strict';

(function () {

  /* ── Constants ── */
  var HOME_URL       = 'checkout.html';
  var NEXT_URL       = 'key_box.html';       /* Key drop-box reminder, then the gate (TBD) */
  var API_LOOKUP_URL = '../../app/api/lookup.php';
  var PLATE_MAX      = 10;
  var KEY_MAX        = 3;
  var PLATE_REGEX    = /^[A-Z0-9]+$/;
  var KEY_REGEX      = /^[0-9]+$/;
  var COUNTDOWN_SEC  = 5;
  var PLATE_SHOW_MAX = 14;  /* characters the plate field may SHOW (10 letters/digits + a few dashes) */
  var ERROR_COUNTDOWN_SEC = 12;   /* service-unavailable text is longer: more time to read it */
  var LOOKUP_LIMIT_MS     = 10000; /* give up on a silent server after 10 s */

  /* ── DOM references (resolved in boot) ── */
  var dom = {};

  /* ── State ── */
  var activeField       = null;   /* 'plate' | 'key' */
  var countdownTimer    = null;
  var countdownValue    = 0;
  var mustPay           = false;   /* true → the button reads "OK" and returns to screen 1 */
  var currentRegistration = null;   /* stashed for confirm navigation */
  var currentToken        = null;   /* one-time checkout token from lookup.php (null while money is due) */

  /* ══════════════════════════════════════════════════════════════
     VIEW MANAGEMENT
     ══════════════════════════════════════════════════════════════ */

  function showView(id) {
    var views = document.querySelectorAll('.view');
    for (var i = 0; i < views.length; i++) {
      views[i].classList.remove('active');
    }
    var target = document.getElementById(id);
    if (target) { target.classList.add('active'); }
  }

  /* ══════════════════════════════════════════════════════════════
     INPUT FOCUS MANAGEMENT
     ══════════════════════════════════════════════════════════════ */

  function setActiveField(field) {
    activeField = field;
    dom.inputPlate.classList.toggle('focused', field === 'plate');
    dom.inputKey.classList.toggle('focused', field === 'key');
  }

  /* ══════════════════════════════════════════════════════════════
     PLATE: WHAT IS SHOWN vs WHAT IS SEARCHED
     The Ö Ü - keys are "for show": the field displays exactly what was typed (AB-123-CD, Ö, Ü),
     but everything that matters (validation, the Search button, the request) reads cleanPlate().
     Ö → O , Ü → U , "-" removed, so AB-123-CD is searched as AB123CD and the lookup logic
     (client and server) stays exactly as it was.
     ══════════════════════════════════════════════════════════════ */

  function cleanPlate() {
    return dom.inputPlate.value
      .toUpperCase()
      .replace(/\u00D6/g, 'O')
      .replace(/\u00DC/g, 'U')
      .replace(/-/g, '')
      .trim();
  }

  /* ══════════════════════════════════════════════════════════════
     ON-SCREEN KEYBOARD
     ══════════════════════════════════════════════════════════════ */

  function handleKeyPress(char) {
    if (!activeField) { return; }

    if (activeField === 'plate') {
      /* Letters/digits count toward PLATE_MAX; a dash does not (it is removed before searching).
         PLATE_SHOW_MAX only stops the field from filling up with dashes. */
      var shown = dom.inputPlate.value;
      if (shown.length < PLATE_SHOW_MAX && (char === '-' || cleanPlate().length < PLATE_MAX)) {
        dom.inputPlate.value = shown + char.toUpperCase();
      }
      clearFieldError('plate');
    } else if (activeField === 'key') {
      /* Key field only accepts digits */
      if (!/^[0-9]$/.test(char)) { return; }
      var key = dom.inputKey.value;
      if (key.length < KEY_MAX) {
        dom.inputKey.value = key + char;
      }
      clearFieldError('key');
    }

    updateSearchButton();
  }

  function handleBackspace() {
    if (!activeField) { return; }

    if (activeField === 'plate') {
      dom.inputPlate.value = dom.inputPlate.value.slice(0, -1);
    } else if (activeField === 'key') {
      dom.inputKey.value = dom.inputKey.value.slice(0, -1);
    }

    updateSearchButton();
  }

  /* ══════════════════════════════════════════════════════════════
     VALIDATION
     ══════════════════════════════════════════════════════════════ */

  function clearFieldError(field) {
    if (field === 'plate') {
      dom.errorPlate.textContent = '';
      dom.inputPlate.classList.remove('error');
    } else {
      dom.errorKey.textContent = '';
      dom.inputKey.classList.remove('error');
    }
  }

  function validate() {
    var plate = cleanPlate();
    var key   = dom.inputKey.value.trim();
    var valid = true;

    if (plate.length === 0) {
      dom.errorPlate.textContent = KioskUtils.t('match.errorPlateEmpty');
      dom.inputPlate.classList.add('error');
      valid = false;
    } else if (!PLATE_REGEX.test(plate)) {
      dom.errorPlate.textContent = KioskUtils.t('match.errorPlateInvalid');
      dom.inputPlate.classList.add('error');
      valid = false;
    } else {
      clearFieldError('plate');
    }

    if (key.length === 0) {
      dom.errorKey.textContent = KioskUtils.t('match.errorKeyEmpty');
      dom.inputKey.classList.add('error');
      valid = false;
    } else if (!KEY_REGEX.test(key)) {
      dom.errorKey.textContent = KioskUtils.t('match.errorKeyInvalid');
      dom.inputKey.classList.add('error');
      valid = false;
    } else {
      clearFieldError('key');
    }

    return valid;
  }

  function updateSearchButton() {
    var plate = cleanPlate();
    var key   = dom.inputKey.value.trim();
    dom.btnSearch.disabled = (plate.length === 0 || key.length === 0);
  }

  /* ══════════════════════════════════════════════════════════════
     API LOOKUP
     ══════════════════════════════════════════════════════════════ */

  async function doLookup() {
    if (!validate()) { return; }

    var plate = cleanPlate();
    var key   = dom.inputKey.value.trim();

    dom.loadingOverlay.hidden = false;

    /* AbortController cancels the request if the server does not answer in time,
       so the guest is never left on "Searching…" forever. */
    var controller = new AbortController();
    var abortTimer = setTimeout(function () { controller.abort(); }, LOOKUP_LIMIT_MS);

    var response;
    var data = null;
    try {
      response = await fetch(API_LOOKUP_URL, {
        method      : 'POST',
        credentials : 'same-origin',
        headers     : {
          'Content-Type' : 'application/json',
          'Accept'       : 'application/json',
        },
        body: JSON.stringify({
          plate      : plate,
          key_number : key,
        }),
        signal: controller.signal,
      });

      /* A 404 / 400 answer is a normal "not found": read it only when it is OK. */
      if (response.ok) { data = await response.json(); }

    } catch (err) {
      /* Network down, server stopped, timeout (abort) or unreadable JSON:
         this is NOT the guest's mistake — send them to reception. */
      console.error('[match] Lookup failed:', err);
      dom.loadingOverlay.hidden = true;
      showServiceError();
      return;

    } finally {
      clearTimeout(abortTimer);
    }

    dom.loadingOverlay.hidden = true;

    if (!response.ok) {
      /* 404 = no such guest, 400 = invalid input: the guest should re-check the data.
         Anything else (500, 502, 429 …) is a server-side problem. */
      if (response.status === 404 || response.status === 400) {
        showNoMatch();
      } else {
        console.error('[match] HTTP error:', response.status);
        showServiceError();
      }
      return;
    }

    if (data && data.found === true && data.registration) {
      currentToken = (typeof data.checkout_token === 'string') ? data.checkout_token : null;
      showResult(data.registration, data.bill);
    } else {
      showNoMatch();
    }
  }

  /* ══════════════════════════════════════════════════════════════
     RESULT VIEW — populate table
     ══════════════════════════════════════════════════════════════ */

  /**
   * Safely escapes a value for textContent insertion.
   * Returns '—' for null/undefined/empty.
   */
  function safe(val) {
    if (val === null || val === undefined || val === '') { return '\u2014'; }
    return String(val);
  }

  function formatDate(dateStr) {
    if (!dateStr) { return '\u2014'; }
    /* Expect ISO date or datetime — extract date part */
    var d = new Date(dateStr);
    if (isNaN(d.getTime())) { return safe(dateStr); }
    return d.toLocaleDateString('it-IT', {
      day: '2-digit', month: '2-digit', year: 'numeric',
    });
  }

  /* Format a DB datetime value showing both date and time in Rome timezone */
  function formatDateTime(dateStr) {
    if (!dateStr) { return '\u2014'; }
    var d = new Date(dateStr);
    if (isNaN(d.getTime())) { return safe(dateStr); }
    return d.toLocaleString('it-IT', {
      day: '2-digit', month: '2-digit', year: 'numeric',
      hour: '2-digit', minute: '2-digit',
      timeZone: 'Europe/Rome',
    });
  }

  /* Integer cents (as sent by the server) → "12,50 €". The browser only formats;
     it never computes prices. Returns an em dash if the value is not a number. */
  function formatEuro(cents) {
    if (typeof cents !== 'number' || !isFinite(cents)) { return '—'; }
    return (cents / 100).toLocaleString('it-IT', {
      style: 'currency', currency: 'EUR',
    });
  }

  /* "1 giorno" / "3 giorni": each unit string in the locale file holds
     "singular|plural". Plural applies to everything except exactly 1
     (French also uses the singular for 0). */
  function formatCount(n, unitKey) {
    var forms = KioskUtils.t(unitKey).split('|');
    var singular = (n === 1) || (n === 0 && document.documentElement.lang === 'fr');
    return String(n) + ' ' + (singular ? forms[0] : (forms[1] || forms[0]));
  }

  /* Days / hours / minutes → "3 giorni, 1 ora, 29 minuti". Zero parts are
     skipped, except that an all-zero duration prints "0 minuti". */
  function formatDuration(days, hours, minutes) {
    var parts = [];
    if (days > 0)    { parts.push(formatCount(days,    'match.unitDay')); }
    if (hours > 0)   { parts.push(formatCount(hours,   'match.unitHour')); }
    if (minutes > 0) { parts.push(formatCount(minutes, 'match.unitMinute')); }
    return parts.length ? parts.join(', ') : formatCount(0, 'match.unitMinute');
  }

  /* Section title for one bill line (stay / car / electricity). */
  function billLineTitle(line) {
    if (line.key === 'car')   { return KioskUtils.t('match.billCar'); }
    if (line.key === 'power') { return KioskUtils.t('match.billPower') + ' (' + String(line.amps) + ' A)'; }
    return KioskUtils.t('match.billStay');
  }

  /* Rows that itemise the bill, mirroring the management system:
       Sosta                          15,00 €
         Tariffa base (0 giorni)       0,00 €
         Ore extra (4 ore, 17 minuti) 15,00 €
     The "extra hours" row is shown only when it costs something (so a free 4 A
     line shows just its base row, as in the management system). */
  function billRows(bill) {
    var rows = [];
    rows.push({
      label: KioskUtils.t('match.infoDuration'),
      value: formatDuration(bill.duration.days, bill.duration.hours, bill.duration.minutes),
    });

    for (var i = 0; i < bill.lines.length; i++) {
      var line = bill.lines[i];
      rows.push({
        label: billLineTitle(line),
        value: formatEuro(line.total_cents),
        cls  : 'info-row--section',
      });
      rows.push({
        label: KioskUtils.t('match.billBase') + ' (' + formatCount(line.days, 'match.unitDay') + ')',
        value: formatEuro(line.base_cents),
        cls  : 'info-row--sub',
      });
      if (line.extra_cents > 0) {
        rows.push({
          label: KioskUtils.t('match.billExtra') + ' (' +
                 formatDuration(0, Math.floor(line.extra_minutes / 60), line.extra_minutes % 60) + ')',
          value: formatEuro(line.extra_cents),
          cls  : 'info-row--sub',
        });
      }
    }
    return rows;
  }

  /* Show the numeric amperage (4, 7, 10) or "No" if absent/zero */
  function formatElectricity(val) {
    if (val === null || val === undefined || val === '' || val === 0 || val === '0') {
      return KioskUtils.t('match.no');
    }
    var n = parseFloat(val);
    if (!isNaN(n) && n > 0) { return String(n) + ' A'; }
    var s = String(val).trim().toLowerCase();
    if (s === 'no' || s === 'n' || s === 'false') {
      return KioskUtils.t('match.no');
    }
    return safe(val);
  }

  function yesNo(val) {
    if (!val) { return 'no'; }
    var s = String(val).trim().toLowerCase();
    return (s === 'yes' || s === 'si' || s === 'sì' || s === 'y' || s === '1')
      ? 'yes' : 'no';
  }

  /* Appends {label, value, cls} rows to a <tbody>. `value` is a string or an
     element (the yes/no badge). textContent only — never innerHTML. */
  function appendRows(tbody, rows) {
    for (var i = 0; i < rows.length; i++) {
      var tr = document.createElement('tr');
      if (rows[i].cls) { tr.className = rows[i].cls; }

      var th = document.createElement('th');
      th.textContent = rows[i].label;
      tr.appendChild(th);

      var td = document.createElement('td');
      if (rows[i].value instanceof HTMLElement) {
        td.appendChild(rows[i].value);
      } else {
        td.textContent = rows[i].value;
      }
      tr.appendChild(td);

      tbody.appendChild(tr);
    }
  }

  function showResult(reg, bill) {
    currentRegistration = reg;

    var tbody = dom.infoTbody;
    /* Clear previous rows */
    while (tbody.firstChild) { tbody.removeChild(tbody.firstChild); }
    while (dom.summaryTbody.firstChild) { dom.summaryTbody.removeChild(dom.summaryTbody.firstChild); }

    /* Bill validation. If the server could not price the stay (complete=false)
       or sent no bill at all, show dashes and always send the guest to reception:
       a wrong low number is worse than no number. */
    var hasBill  = bill && typeof bill === 'object';
    var complete = hasBill && bill.complete === true &&
                   Array.isArray(bill.lines) && !!bill.duration;
    var dueCents = hasBill ? bill.due_cents : null;
    var mustGoToReception = !complete || dueCents > 0;
    mustPay = mustGoToReception;   /* remembered for goConfirm() */

    /* Balance due → the guest cannot continue to the gate, so the primary button
       becomes a plain "OK" (no arrow) that sends them back to screen 1.
       Otherwise it is the normal "Confirm" button. */
    var confirmLabelKey = mustPay ? 'match.ok' : 'match.confirm';
    dom.btnResultConfirmLabel.setAttribute('data-i18n', confirmLabelKey);
    dom.btnResultConfirmLabel.textContent = KioskUtils.t(confirmLabelKey);
    dom.btnResultConfirm.classList.toggle('is-ok', mustPay);

    var rows = [
      { label: KioskUtils.t('match.infoName'),        value: safe(reg.Name) },
      { label: KioskUtils.t('match.infoPlate'),        value: safe(reg.Plate) },
      { label: KioskUtils.t('match.infoKey'),          value: safe(reg.Chiavetta) },
      { label: KioskUtils.t('match.infoPitch'),        value: safe(reg.Piazzola) },
      { label: KioskUtils.t('match.infoArrival'),      value: formatDateTime(reg['Arrival DateTime']) },
      { label: KioskUtils.t('match.infoDeparture'),    value: formatDateTime(reg['Departure DateTime']) },
      { label: KioskUtils.t('match.infoCategory'),     value: safe(reg.Category) },
      { label: KioskUtils.t('match.infoElectricity'),  value: formatElectricity(reg.Corrente) },
      { label: KioskUtils.t('match.infoHasCar'),       value: badgeHtml(reg['Has Car']) },
    ];

    /* Itemised bill only when the server could price everything. */
    if (complete) { rows = rows.concat(billRows(bill)); }

    /* The three summary rows live in their own table, pinned under the scrolling
       details, so the amount due is always visible however long the breakdown is. */
    var summaryRows = [
      { label: KioskUtils.t('match.infoTotal'), value: complete ? formatEuro(bill.total_cents) : '—' },
      { label: KioskUtils.t('match.infoPaid'),  value: hasBill ? formatEuro(bill.paid_cents) : '—' },
      { label: KioskUtils.t('match.infoDue'),   value: complete ? formatEuro(dueCents) : '—',
        cls: 'info-row--due' },
    ];

    appendRows(tbody, rows);
    appendRows(dom.summaryTbody, summaryRows);

    /* Reception alert: `hidden` attribute is toggled, text comes from the locale file. */
    dom.payAlert.hidden = !mustGoToReception;

    showView('view-result');
  }

  /**
   * Returns a <span> badge element for yes/no values.
   * Never uses innerHTML — builds elements programmatically.
   */
  function badgeHtml(val) {
    var isYes = yesNo(val) === 'yes';
    var span  = document.createElement('span');
    span.className = 'badge ' + (isYes ? 'badge--yes' : 'badge--no');
    span.textContent = isYes
      ? KioskUtils.t('match.yes')
      : KioskUtils.t('match.no');
    return span;
  }

  /* ══════════════════════════════════════════════════════════════
     NO-MATCH VIEW — countdown + redirect
     ══════════════════════════════════════════════════════════════ */

  /* One card, two wordings: "no match" (the guest checks the data) and
     "service unavailable" (the guest goes to the reception). */
  function showMessage(titleKey, bodyKey, seconds) {
    dom.nomatchTitle.setAttribute('data-i18n', titleKey);
    dom.nomatchTitle.textContent = KioskUtils.t(titleKey);
    dom.nomatchBody.setAttribute('data-i18n', bodyKey);
    dom.nomatchBody.textContent = KioskUtils.t(bodyKey);
    showView('view-nomatch');
    startCountdown(seconds);
  }

  function showNoMatch() {
    showMessage('match.nomatchTitle', 'match.nomatchBody', COUNTDOWN_SEC);
  }

  function showServiceError() {
    showMessage('match.errorTitle', 'match.errorBody', ERROR_COUNTDOWN_SEC);
  }

  function startCountdown(seconds) {
    stopCountdown();
    countdownValue = seconds;
    dom.countdownNumber.textContent = String(countdownValue);

    countdownTimer = setInterval(function () {
      countdownValue--;
      if (countdownValue <= 0) {
        stopCountdown();
        goHome();
        return;
      }
      dom.countdownNumber.textContent = String(countdownValue);
    }, 1000);
  }

  function stopCountdown() {
    if (countdownTimer !== null) {
      clearInterval(countdownTimer);
      countdownTimer = null;
    }
  }

  /* ══════════════════════════════════════════════════════════════
     NAVIGATION
     ══════════════════════════════════════════════════════════════ */

  function goHome() {
    stopCountdown();
    KioskUtils.clearLocale();
    window.location.href = HOME_URL;
  }

  function goBackToEntry() {
    stopCountdown();
    mustPay = false;
    currentRegistration = null;
    currentToken        = null;
    showView('view-entry');
    dom.inputPlate.value = '';
    dom.inputKey.value   = '';
    clearFieldError('plate');
    clearFieldError('key');
    updateSearchButton();
    setActiveField('plate');
  }

  function goConfirm() {
    /* Money due (or bill not computable): do not go to the gate. The button
       reads "OK" in this case and simply returns to screen 1. */
    if (mustPay) {
      goHome();
      return;
    }

    /* No token (the server issues one only when nothing is due): there is nothing
       the gate could present to checkout.php, so do not go there. */
    if (!currentToken) {
      console.error('[match] No checkout token to hand over');
      showServiceError();
      return;
    }

    /* Navigate to next screen — only the one-time checkout token is handed over.
       The server finds the guest from the token, re-prices the stay and refuses
       a used, expired or foreign token. */
    try {
      sessionStorage.setItem('kiosk_checkout', JSON.stringify({
        checkout_token : currentToken,
      }));
    } catch (_) { /* storage blocked: the gate will find nothing and go home */ }
    window.location.href = NEXT_URL;
  }

  /* ══════════════════════════════════════════════════════════════
     i18n
     ══════════════════════════════════════════════════════════════ */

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

  /* ══════════════════════════════════════════════════════════════
     LOCALE RESOLUTION (same pattern as exit_bar.js)
     ══════════════════════════════════════════════════════════════ */

  function resolveLocale() {
    var stored = KioskUtils.getSavedLocale();
    return stored;
  }

  /* ══════════════════════════════════════════════════════════════
     EVENT BINDING
     ══════════════════════════════════════════════════════════════ */

  function bindEvents() {
    /* Input field focus */
    dom.inputPlate.addEventListener('click', function () { setActiveField('plate'); });
    dom.inputKey.addEventListener('click',   function () { setActiveField('key'); });

    /* Keyboard keys */
    var keys = document.querySelectorAll('.key[data-key]');
    for (var i = 0; i < keys.length; i++) {
      keys[i].addEventListener('click', function (e) {
        handleKeyPress(e.currentTarget.getAttribute('data-key'));
      });
    }

    /* Backspace */
    dom.keyBackspace.addEventListener('click', handleBackspace);

    /* Search */
    dom.btnSearch.addEventListener('click', doLookup);

    /* Result actions */
    dom.btnResultBack.addEventListener('click', goBackToEntry);
    dom.btnResultConfirm.addEventListener('click', goConfirm);

    /* No-match retry */
    dom.btnRetry.addEventListener('click', goBackToEntry);

    /* Inactivity continue */
    if (dom.btnInactivityContinue) {
      dom.btnInactivityContinue.addEventListener('click', function () {
        KioskUtils.dismissInactivityWarning();
      });
    }
  }

  /* ══════════════════════════════════════════════════════════════
     BOOT
     ══════════════════════════════════════════════════════════════ */

  async function boot() {
    dom.inputPlate            = document.getElementById('input-plate');
    dom.inputKey              = document.getElementById('input-key');
    dom.errorPlate            = document.getElementById('error-plate');
    dom.errorKey              = document.getElementById('error-key');
    dom.keyBackspace          = document.getElementById('key-backspace');
    dom.btnSearch             = document.getElementById('btn-search');
    dom.loadingOverlay        = document.getElementById('loading-overlay');
    dom.infoTbody             = document.getElementById('info-tbody');
    dom.summaryTbody          = document.getElementById('summary-tbody');
    dom.payAlert              = document.getElementById('pay-alert');
    dom.btnResultBack         = document.getElementById('btn-result-back');
    dom.btnResultConfirm      = document.getElementById('btn-result-confirm');
    dom.btnResultConfirmLabel = document.getElementById('btn-result-confirm-label');
    dom.btnRetry              = document.getElementById('btn-retry');
    dom.countdownNumber       = document.getElementById('countdown-number');
    dom.nomatchTitle          = document.getElementById('nomatch-title');
    dom.nomatchBody           = document.getElementById('nomatch-body');
    dom.btnInactivityContinue = document.getElementById('btn-inactivity-continue');

    /* Resolve locale */
    var locale = resolveLocale();

    try {
      await KioskUtils.loadLocale(locale);
    } catch (err) {
      console.error('[match] Failed to load locale:', err);
      if (locale !== KioskUtils.DEFAULT_LOCALE) {
        try {
          await KioskUtils.loadLocale(KioskUtils.DEFAULT_LOCALE);
        } catch (_) { /* static fallback */ }
      }
    }

    document.documentElement.lang = locale;
    applyTranslations();

    /* Default focus to plate field */
    setActiveField('plate');

    bindEvents();

    /* Inactivity → reset to language screen */
    KioskUtils.initInactivityTimer(goHome);

    /* Full-screen "go to the reception" card while the server cannot be reached. */
    KioskUtils.initConnectionMonitor();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }

}());