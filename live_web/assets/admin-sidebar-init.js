/**
 * @doc-file
 * @doc-id live_web.assets.admin-sidebar-init
 * @doc-kind frontend-controller
 * @doc-purpose Setzt den gemerkten Einklapp-Zustand der Admin-Navigation vor dem Rendern, damit die Sidebar nicht kurz aufblitzt.
 * @doc-entry Wird synchron im <body> von live_app/admin.php vor der Navigation geladen.
 * @doc-input LocalStorage-Schluessel admin_sidebar_collapsed_v1.
 * @doc-output Setzt die Klasse admin-sidebar-collapsed am <html>-Element.
 * @doc-side-effects Liest LocalStorage und veraendert das Wurzelelement.
 */
(function () {
  'use strict';

  // @doc-note ARCH-01: Vorab-Init ohne Inline-Script; muss vor der Navigation ausgefuehrt werden.
  try {
    if (localStorage.getItem('admin_sidebar_collapsed_v1') === '1') {
      document.documentElement.classList.add('admin-sidebar-collapsed');
    }
  } catch (e) {
  }
})();
