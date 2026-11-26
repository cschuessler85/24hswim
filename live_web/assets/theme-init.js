/**
 * @doc-file
 * @doc-id live_web.assets.theme-init
 * @doc-kind frontend-controller
 * @doc-purpose Setzt das gespeicherte Farbschema (und die Akzentfarbe) vor dem ersten Rendern, damit die Seite nicht kurz im falschen Theme aufblitzt.
 * @doc-entry Wird synchron im <head> jeder Seite per <script src=".../theme-init.js"> geladen.
 * @doc-input LocalStorage (admin_theme, admin_accent, event_live_theme), prefers-color-scheme, data-theme-scope am <html>-Element.
 * @doc-output Setzt data-theme und optional --dlrg-rot am <html>-Element.
 * @doc-side-effects Liest LocalStorage und veraendert das Wurzelelement.
 */
(function () {
  'use strict';

  var ADMIN_THEME_KEY = 'admin_theme';
  var EVENT_THEME_KEY = 'event_live_theme';
  var root = document.documentElement;

  /**
   * @doc-function live_web.assets.theme-init.readStorage
   * @doc-purpose Liest einen Wert defensiv aus dem LocalStorage (Datenschutzmodus-tolerant).
   * @param {string} key Schluesselname.
   * @returns {string} Gespeicherter Wert oder Leerstring.
   */
  function readStorage(key) {
    try {
      return String(localStorage.getItem(key) || '');
    } catch (e) {
      return '';
    }
  }

  /**
   * @doc-function live_web.assets.theme-init.prefersDark
   * @doc-purpose Ermittelt die System-Praeferenz fuer ein dunkles Farbschema.
   * @returns {boolean} true, wenn das Betriebssystem Dunkelmodus bevorzugt.
   */
  function prefersDark() {
    return typeof window !== 'undefined'
      && typeof window.matchMedia === 'function'
      && window.matchMedia('(prefers-color-scheme: dark)').matches;
  }

  // @doc-note Kiosk/Event-Live nutzt einen eigenen Schluessel und defaultet auf Dunkel.
  if (root.getAttribute('data-theme-scope') === 'event') {
    var eventTheme = readStorage(EVENT_THEME_KEY);
    if (eventTheme !== 'light' && eventTheme !== 'dark') {
      eventTheme = 'dark';
    }
    root.setAttribute('data-theme', eventTheme);
    return;
  }

  var theme = readStorage(ADMIN_THEME_KEY);
  if (theme !== 'dark' && theme !== 'light') {
    theme = prefersDark() ? 'dark' : 'light';
  }
  root.setAttribute('data-theme', theme);

  // @doc-note Akzentfarbe (DLRG Rot/Blau/Gelb) ueberschreibt die CSS-Variable --dlrg-rot.
  var accent = readStorage('admin_accent');
  var colors = { rot: '#E30613', blau: '#0569b4', gelb: '#FFED00' };
  if (accent && colors[accent]) {
    root.style.setProperty('--dlrg-rot', colors[accent]);
  }
})();
