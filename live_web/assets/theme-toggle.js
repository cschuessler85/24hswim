/**
 * @doc-file
 * @doc-id live_web.assets.theme-toggle
 * @doc-kind frontend-controller
 * @doc-purpose Verdrahtet den gemeinsamen Hell/Dunkel-Umschalter (#theme_toggle) klickbar, ohne Inline-JavaScript
 *             (ARCH-07/ARCH-01). Ersetzt die zuvor in mehreren PHP-Seiten duplizierte Theme-Logik.
 * @doc-entry Wird am Ende von Seiten mit #theme_toggle per <script src=".../theme-toggle.js"> geladen.
 * @doc-input Das vorhandene data-theme am <html>-Element (aus theme-init.js) und der Button #theme_toggle.
 * @doc-output Aktualisiert data-theme, aria-pressed und die Button-Beschriftung.
 * @doc-side-effects Schreibt die Auswahl unter dem Schluessel admin_theme in den LocalStorage und speichert
 *                  sie zusaetzlich serverseitig in den Benutzereinstellungen (window.appSaveUserPrefs), damit
 *                  die Auswahl beim Neuladen und auf anderen Geraeten erhalten bleibt.
 */
(function () {
  'use strict';

  var root = document.documentElement;

  /**
   * @doc-function live_web.assets.theme-toggle.applyTheme
   * @doc-purpose Setzt das Farbschema und aktualisiert Beschriftung/Zustand des Umschalters.
   * @param {string} theme Ziel-Theme ("dark" oder "light").
   * @param {boolean} persist Ob die Auswahl persistiert werden soll.
   * @returns {void}
   */
  function applyTheme(theme, persist) {
    var next = theme === 'dark' ? 'dark' : 'light';
    root.setAttribute('data-theme', next);
    if (persist) {
      try {
        localStorage.setItem('admin_theme', next);
      } catch (e) {}
      // @doc-note Serverseitige Speicherung (geraeteuebergreifend); ohne Dateninsel ist der Aufruf ein No-Op.
      if (typeof window.appSaveUserPrefs === 'function') {
        window.appSaveUserPrefs({ theme: next });
      }
    }
    var btn = document.getElementById('theme_toggle');
    if (btn) {
      btn.setAttribute('aria-pressed', next === 'dark' ? 'true' : 'false');
      btn.textContent = next === 'dark' ? 'Hellmodus' : 'Dunkelmodus';
    }
  }

  /**
   * @doc-function live_web.assets.theme-toggle.init
   * @doc-purpose Setzt die Ausgangsbeschriftung und bindet den Klick-Handler des Umschalters.
   * @returns {void}
   */
  function init() {
    var btn = document.getElementById('theme_toggle');
    applyTheme(root.getAttribute('data-theme') === 'dark' ? 'dark' : 'light', false);
    if (!btn) {
      return;
    }
    btn.addEventListener('click', function () {
      var current = root.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
      applyTheme(current === 'dark' ? 'light' : 'dark', true);
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
