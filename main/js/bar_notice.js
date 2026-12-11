/**
 * bar_notice.js — Exit-barrier notice (between the key drop-box and the gate screen)
 *
 * Responsibilities
 *   · Read the locale saved by the earlier screens (sessionStorage).
 *   · Load the matching lang JSON and apply translations to [data-i18n] nodes
 *     via textContent (never innerHTML).
 *   · "Proceed with the checkout" → navigate to gate.html (not built yet).
 *   · Inactivity (60 s) → clearLocale() + navigate back to checkout.html.
 *   · Inactivity overlay "Continue" → dismiss and reset the countdown.
 *
 * The screen only informs the guest that the barrier closes after 30 s. Nothing
 * is handed over here: plate + key were stored in sessionStorage by match.js and
 * stay there for the gate screen to pick up.
 *
 * Depends on: utils.js (defines KioskUtils — must load first)
 */

'use strict';

(function () {

  /* ── Navigation targets ─────────────────────────────────────────────── */
  var HOME_URL = 'checkout.html';  /* Screen 1 — language selection          */
  var NEXT_URL = 'gate.html';      /* 30 s countdown, then back to screen 1  */

  /* Button label: start at the largest size, shrink only if the text would not fit */
  var LABEL_MAX_PX = 48;
  var LABEL_MIN_PX = 18;

  /* ── DOM references — resolved once inside boot() ───────────────────── */
  var dom = {
    btnProceed          : null,
    btnProceedLabel     : null,
    btnInactivityContinue: null,
  };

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
   * Keeps the button label on a single line in every language.
   * The label is capitalised and nowrap (see bar_notice.css), so a long
   * translation would overflow. Starting from LABEL_MAX_PX we lower the
   * button's font-size 1 px at a time until the text plus the arrow icon fit
   * inside the button's inner width (never below LABEL_MIN_PX).
   */
  function fitProceedLabel() {
    var btn   = dom.btnProceed;
    var label = dom.btnProceedLabel;
    var icon  = btn.querySelector('.btn-icon');
    var cs    = getComputedStyle(btn);
    var gap   = parseFloat(cs.columnGap) || parseFloat(cs.gap) || 0;
    var avail = btn.clientWidth
              - parseFloat(cs.paddingLeft) - parseFloat(cs.paddingRight)
              - icon.getBoundingClientRect().width - gap;

    var size = LABEL_MAX_PX;
    btn.style.fontSize = size + 'px';
    while (size > LABEL_MIN_PX && label.getBoundingClientRect().width > avail) {
      size -= 1;
      btn.style.fontSize = size + 'px';
    }
  }

  /* ══════════════════════════════════════════════════════════════════════
     NAVIGATION
     ══════════════════════════════════════════════════════════════════════ */

  function goHome() {
    KioskUtils.clearLocale();
    window.location.href = HOME_URL;
  }

  function goNext() {
    /* The next page asks the server to open the barrier. Check the connection
       first: if it is down, the guest sees the "go to the reception" card instead
       of the browser's own error page. */
    KioskUtils.ensureOnline(function () {
      window.location.href = NEXT_URL;
    });
  }

  /* ══════════════════════════════════════════════════════════════════════
     BOOT
     ══════════════════════════════════════════════════════════════════════ */
  async function boot() {
    dom.btnProceed           = document.getElementById('btn-proceed');
    dom.btnProceedLabel      = document.getElementById('btn-proceed-label');
    dom.btnInactivityContinue = document.getElementById('btn-inactivity-continue');

    if (!dom.btnProceed) {
      console.error('[bar_notice] Proceed button missing from DOM.');
      return;
    }

    /* Locale chosen on screen 1 and kept in sessionStorage (default on miss) */
    var locale = KioskUtils.getSavedLocale();

    try {
      await KioskUtils.loadLocale(locale);
    } catch (err) {
      console.error('[bar_notice] Failed to load locale "' + locale + '":', err);
      if (locale !== KioskUtils.DEFAULT_LOCALE) {
        try {
          await KioskUtils.loadLocale(KioskUtils.DEFAULT_LOCALE);
          locale = KioskUtils.DEFAULT_LOCALE;
        } catch (_) { /* static HTML fallback strings remain visible */ }
      }
    }

    document.documentElement.lang = locale;
    applyTranslations();

    /* Fit now, again once the web font has loaded (its metrics differ from the
       fallback font), and again if the window size changes. */
    fitProceedLabel();
    if (document.fonts && document.fonts.ready) {
      document.fonts.ready.then(fitProceedLabel);
    }
    window.addEventListener('resize', fitProceedLabel);

    dom.btnProceed.addEventListener('click', goNext);

    if (dom.btnInactivityContinue) {
      dom.btnInactivityContinue.addEventListener('click', function () {
        KioskUtils.dismissInactivityWarning();
      });
    }

    /* Inactivity timeout returns to language selection */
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
