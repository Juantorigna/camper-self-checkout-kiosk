/**
 * key_box.js — Key drop-box reminder (between "Confirm" and the gate screen)
 *
 * Responsibilities
 *   · Read the locale saved by the earlier screens (sessionStorage).
 *   · Load the matching lang JSON and apply translations to [data-i18n] nodes
 *     via textContent (never innerHTML).
 *   · "I've put my key into the box" → navigate to bar_notice.html.
 *   · Inactivity (60 s) → clearLocale() + navigate back to checkout.html.
 *   · Inactivity overlay "Continue" → dismiss and reset the countdown.
 *
 * Nothing is handed over here: plate + key were stored in sessionStorage by
 * match.js and stay there for the gate screen to pick up.
 *
 * Depends on: utils.js (defines KioskUtils — must load first)
 */

'use strict';

(function () {

  /* ── Navigation targets ─────────────────────────────────────────────── */
  var HOME_URL = 'checkout.html';  /* Screen 1 — language selection          */
  var NEXT_URL = 'bar_notice.html'; /* Exit-barrier notice, then the gate (TBD) */

  /* ── DOM references — resolved once inside boot() ───────────────────── */
  var dom = {
    btnContinue          : null,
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

  /* ══════════════════════════════════════════════════════════════════════
     NAVIGATION
     ══════════════════════════════════════════════════════════════════════ */

  function goHome() {
    KioskUtils.clearLocale();
    window.location.href = HOME_URL;
  }

  function goNext() {
    window.location.href = NEXT_URL;
  }

  /* ══════════════════════════════════════════════════════════════════════
     BOOT
     ══════════════════════════════════════════════════════════════════════ */
  async function boot() {
    dom.btnContinue           = document.getElementById('btn-continue');
    dom.btnInactivityContinue = document.getElementById('btn-inactivity-continue');

    if (!dom.btnContinue) {
      console.error('[key_box] Continue button missing from DOM.');
      return;
    }

    /* Locale chosen on screen 1 and kept in sessionStorage (default on miss) */
    var locale = KioskUtils.getSavedLocale();

    try {
      await KioskUtils.loadLocale(locale);
    } catch (err) {
      console.error('[key_box] Failed to load locale "' + locale + '":', err);
      if (locale !== KioskUtils.DEFAULT_LOCALE) {
        try {
          await KioskUtils.loadLocale(KioskUtils.DEFAULT_LOCALE);
          locale = KioskUtils.DEFAULT_LOCALE;
        } catch (_) { /* static HTML fallback strings remain visible */ }
      }
    }

    document.documentElement.lang = locale;
    applyTranslations();

    dom.btnContinue.addEventListener('click', goNext);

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
