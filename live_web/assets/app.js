/**
 * @doc-file
 * @doc-id live_web.assets.app
 * @doc-kind frontend-controller
 * @doc-purpose Initialisiert globale UI-Helfer, Modale, Tabellenwerkzeuge und AJAX-Aktionen der Weboberflaeche.
 * @doc-entry Browser laedt die zentrale Frontend-Datei.
 * @doc-input DOM, Fetch-Endpunkte, LocalStorage und CSS-Klassen.
 * @doc-output Interaktive Bedienlogik fuer Admin- und Dashboard-Seiten.
 * @doc-side-effects Veraendert DOM, sendet HTTP-Requests und speichert UI-Zustand im Browser.
 */
/**
 * @doc-function live_web.assets.app.escapeHtml
 * @doc-purpose Wandelt einen Wert in HTML-sichere Ausgabe um (Schutz vor XSS bei dynamischem Markup).
 * @param {*} str Rohwert.
 * @returns {string} HTML-escaped String.
 */
const escapeHtml = (str) => {
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;')
    .replace(/'/g, '&#039;');
};

/**
 * @doc-function live_web.assets.app.appBack
 * @doc-purpose Geht einen Schritt in der Browser-Historie zurueck, alternativ per Fallback-URL weiter.
 * @doc-note Der Fallback greift nur, wenn die vorherige Seite aus derselben Anwendung stammt
 *           (gleicher Origin als Referrer) und ein Verlaufseintrag existiert. Bei einem Deep-Link
 *           (neuer Tab, leere Historie oder fremder Referrer) wird zuverlaessig die Fallback-URL
 *           angesteuert, damit der Nutzer nicht aus der Anwendung herausfaellt.
 * @param {string} [fallbackUrl] Ziel-URL, falls kein passender Verlaufseintrag verfuegbar ist.
 * @returns {void}
 */
window.appBack = (fallbackUrl) => {
  let sameOriginReferrer = false;
  try {
    if (document.referrer) {
      sameOriginReferrer = new URL(document.referrer, window.location.href).origin === window.location.origin;
    }
  } catch (e) {
    sameOriginReferrer = false;
  }
  try {
    if (sameOriginReferrer && window.history && window.history.length > 1) {
      window.history.back();
      return;
    }
  } catch (e) {
  }
  if (fallbackUrl) {
    window.location.href = String(fallbackUrl);
  }
};

/**
 * @doc-ui-flow app-back-button
 * @doc-ui-step 1 Ein Klick auf ein Element mit data-app-back wird dokumentweit abgefangen.
 * @doc-ui-step 2 window.appBack() nutzt bevorzugt die Browser-Historie.
 * @doc-ui-step 3 Ohne Verlaufseintrag greift das serverseitige Fallback-Ziel aus data-app-back.
 * @doc-ui-result Der Nutzer landet zuverlaessig auf der vorherigen Ansicht bzw. der Teilnehmerliste.
 */
// @doc-note Zentraler Klick-Handler fuer alle Zurueck-Buttons ([data-app-back]). Ein Inline-onclick waere laut
//           CSP (script-src ohne 'unsafe-inline') nicht erlaubt; daher gebuendelt hier registriert.
document.addEventListener('click', (event) => {
  const target = event.target;
  if (!target || typeof target.closest !== 'function') {
    return;
  }
  const backBtn = target.closest('[data-app-back]');
  if (!backBtn) {
    return;
  }
  event.preventDefault();
  window.appBack(backBtn.getAttribute('data-app-back') || undefined);
});

// @doc-section app-navigation
// @doc-purpose Einheitlicher In-App-Navigationsstack fuer alle Seiten. Die native System-Zurueck-Geste
//             (Android-Gesten-Navigation, z. B. Pixel 8 Pro) fuehrt zuerst geoeffnete Overlays (Modale)
//             und danach die registrierten In-Page-Ansichten (z. B. Admin-Sektionen) zurueck. Erst auf
//             der Basisseite ohne eigenen In-App-Eintrag verlaesst die Geste die Anwendung.
// @doc-ui-flow system-back
// @doc-ui-step 1 Nutzer wechselt eine In-Page-Ansicht oder oeffnet ein Modal.
// @doc-ui-step 2 appNav legt dafuer einen History-Eintrag mit Zustandskennung an.
// @doc-ui-step 3 Die System-Zurueck-Geste loest popstate aus und appNav stellt die vorherige Ansicht wieder her.
// @doc-ui-step 4 Auf der Basisseite ohne eigenen Eintrag beendet die Geste die Anwendung (Browser-Standard).
// @doc-ui-result Die Zurueck-Geste navigiert in jedem Anwendungsfall zur vorherigen Ansicht statt die App zu beenden.
window.appNav = (() => {
  const viewRestorers = [];
  const layers = [];
  let selfCloseCount = 0;

  const buildState = (state) => Object.assign({ __appNav: true }, state || {});
  const resolveUrl = (hash) => (typeof hash === 'string' && hash !== '' ? hash : window.location.href);

  /**
   * @doc-function live_web.assets.app.appNav.push
   * @doc-purpose Legt einen neuen In-App-Navigationseintrag an, damit die System-Zurueck-Geste hierhin zurueckfuehrt.
   * @param {Object} state Zustandskennung der Zielansicht (z. B. { adminSection } oder { appOverlay }).
   * @param {string} [hash] Optionaler URL-Hash fuer Deep-Links (leer = aktuelle URL unveraendert beibehalten).
   * @returns {void}
   */
  const push = (state, hash) => {
    try {
      window.history.pushState(buildState(state), '', resolveUrl(hash));
    } catch (e) {
    }
  };

  /**
   * @doc-function live_web.assets.app.appNav.replace
   * @doc-purpose Ersetzt den aktuellen Eintrag (z. B. Basiszustand beim Laden) ohne zusaetzlichen History-Schritt.
   * @param {Object} state Zustandskennung der aktuellen Ansicht.
   * @param {string} [hash] Optionaler URL-Hash (leer = aktuelle URL unveraendert beibehalten).
   * @returns {void}
   */
  const replace = (state, hash) => {
    try {
      window.history.replaceState(buildState(state), '', resolveUrl(hash));
    } catch (e) {
    }
  };

  /**
   * @doc-function live_web.assets.app.appNav.registerViewRestorer
   * @doc-purpose Registriert eine Rueckruf-Funktion, die bei der System-Zurueck-Geste eine In-Page-Ansicht wiederherstellt.
   * @param {function(Object|null, PopStateEvent): boolean} restorer Wird mit dem History-Zustand aufgerufen; true = uebernommen.
   * @returns {void}
   */
  const registerViewRestorer = (restorer) => {
    if (typeof restorer === 'function') {
      viewRestorers.push(restorer);
    }
  };

  // @doc-note Entfernt eine Ebene aus dem Stack und nimmt ihren eigenen History-Eintrag zurueck.
  const closeLayerHandle = (layer) => {
    const index = layers.indexOf(layer);
    if (index === -1) {
      return;
    }
    layers.splice(index, 1);
    selfCloseCount += 1;
    try {
      window.history.back();
    } catch (e) {
      selfCloseCount -= 1;
    }
  };

  /**
   * @doc-function live_web.assets.app.appNav.openLayer
   * @doc-purpose Oeffnet eine Overlay-Ebene (z. B. Modal) als eigenen Navigationseintrag; die System-Zurueck-Geste schliesst sie zuerst.
   * @param {Object} state Zustandskennung der Ebene (z. B. { appOverlay }).
   * @param {function} closeFn Wird bei der System-Zurueck-Geste aufgerufen und blendet die Ebene nur aus.
   * @returns {{close: function, isOpen: function}} Handle zum manuellen Schliessen (raeumt den History-Eintrag auf).
   */
  const openLayer = (state, closeFn) => {
    push(state);
    const layer = { close: closeFn };
    layers.push(layer);
    return {
      close: () => closeLayerHandle(layer),
      isOpen: () => layers.indexOf(layer) !== -1
    };
  };

  window.addEventListener('popstate', (event) => {
    // @doc-note Eigene Bereinigung nach manuellem Schliessen ignorieren (der Eintrag wurde bereits entfernt).
    if (selfCloseCount > 0) {
      selfCloseCount -= 1;
      return;
    }
    // @doc-note 1) Eine offene Overlay-Ebene (Modal) hat Vorrang: die Geste schliesst nur diese.
    if (layers.length > 0) {
      const layer = layers.pop();
      if (typeof layer.close === 'function') {
        layer.close();
      }
      return;
    }
    // @doc-note 2) Registrierte In-Page-Ansichten von zuletzt registriert nach zuerst abfragen.
    const state = event.state || null;
    for (let i = viewRestorers.length - 1; i >= 0; i -= 1) {
      if (viewRestorers[i](state, event) === true) {
        return;
      }
    }
  });

  return { push, replace, registerViewRestorer, openLayer };
})();

/**
 * @doc-function live_web.assets.app.appFetchJson
 * @doc-purpose Fuehrt einen JSON-Fetch mit AbortController-Timeout und einheitlicher Rueckgabe aus.
 * @doc-param {string} url Ziel-URL des Requests.
 * @doc-param {Object} [options] Zusaetzliche Fetch-Optionen (werden zusammengefuehrt).
 * @doc-param {number} [timeoutMs=10000] Timeout in Millisekunden, nach dem der Request abgebrochen wird.
 * @doc-return {Promise<{ok: boolean, status: number, data: any}>} Ergebnis mit Status und geparster JSON-Nutzlast.
 *
 * @param {string} url
 * @param {Object} [options]
 * @param {number} [timeoutMs]
 * @returns {Promise<{ok: boolean, status: number, data: any}>}
 */
window.appFetchJson = async (url, options = {}, timeoutMs = 10000) => {
  const controller = new AbortController();
  const timer = window.setTimeout(() => controller.abort(), timeoutMs);
  const externalSignal = options && options.signal ? options.signal : null;
  const onExternalAbort = () => controller.abort();
  if (externalSignal) {
    if (externalSignal.aborted) {
      controller.abort();
    } else {
      externalSignal.addEventListener('abort', onExternalAbort, { once: true });
    }
  }
  try {
    const res = await fetch(url, {
      credentials: 'same-origin',
      ...options,
      signal: controller.signal,
    });
    const data = await res.json().catch(() => null);
    return { ok: res.ok, status: res.status, data };
  } finally {
    window.clearTimeout(timer);
    if (externalSignal) {
      externalSignal.removeEventListener('abort', onExternalAbort);
    }
  }
};

// @doc-section app-user-prefs
// @doc-purpose Buendelt das serverseitige Speichern persoenlicher Anzeigeeinstellungen (Theme, Akzentfarbe,
//             Sprache) an einer Stelle. admin.js und theme-toggle.js nutzen denselben Weg, damit die Auswahl
//             auf jeder Seite erhalten bleibt und nicht nur im LocalStorage liegt. Ausgangswerte liefert die
//             JSON-Dateninsel #user_prefs (servergespeichert); ohne Dateninsel (nicht angemeldet) sind die
//             Helfer bewusst No-Ops.
// @doc-ui-flow user-prefs-save
// @doc-ui-step 1 Der Nutzer aendert eine Anzeigeeinstellung (z. B. Hell/Dunkel).
// @doc-ui-step 2 appSaveUserPrefs() sendet die vollstaendige Einstellungsstruktur samt Basisversion an prefs_save.
// @doc-ui-step 3 Bei einem Versionskonflikt (Aenderung auf einem anderen Geraet) wird der Serverstand uebernommen
//               und die eigene Aenderung einmalig erneut gespeichert.
// @doc-ui-result Die Auswahl ist serverseitig gespeichert und gilt geraeteuebergreifend.
(function () {
  'use strict';

  const PREFS_ENDPOINT = 'admin.php';
  let state = null;
  let retried = false;

  /**
   * @doc-function live_web.assets.app.readUserPrefsIsland
   * @doc-purpose Liest die servergespeicherten Einstellungen samt Sync-Version aus der JSON-Dateninsel.
   * @returns {Object|null} Zustand {version, prefs} oder null, wenn keine Dateninsel vorhanden ist.
   */
  const readUserPrefsIsland = () => {
    const node = document.getElementById('user_prefs');
    if (!node) {
      return null;
    }
    try {
      const data = JSON.parse(node.textContent || '{}');
      return {
        version: Number(data && data.version) || 0,
        prefs: Object.assign({}, (data && typeof data.prefs === 'object' && data.prefs !== null) ? data.prefs : {})
      };
    } catch (e) {
      return null;
    }
  };

  /**
   * @doc-function live_web.assets.app.userPrefsState
   * @doc-purpose Liefert den einmalig aus der Dateninsel gelesenen Einstellungszustand (gecacht).
   * @returns {Object|false} Zustand {version, prefs} oder false, wenn keine Dateninsel vorhanden ist.
   */
  const userPrefsState = () => {
    if (state === null) {
      state = readUserPrefsIsland() || false;
    }
    return state;
  };

  /**
   * @doc-function live_web.assets.app.appGetUserPref
   * @doc-purpose Liefert eine Anzeigeeinstellung: bevorzugt aus den Server-Einstellungen, sonst aus dem LocalStorage.
   * @param {string} key Schluessel in den Server-Einstellungen.
   * @param {string} storageKey Fallback-Schluessel im LocalStorage.
   * @returns {string|null} Gespeicherter Wert oder null.
   */
  window.appGetUserPref = (key, storageKey) => {
    const current = userPrefsState();
    if (current && typeof current.prefs[key] === 'string' && current.prefs[key] !== '') {
      return current.prefs[key];
    }
    try {
      return localStorage.getItem(storageKey);
    } catch (e) {
      return null;
    }
  };

  /**
   * @doc-function live_web.assets.app.appSaveUserPrefs
   * @doc-purpose Speichert geaenderte Anzeigeeinstellungen serverseitig (Upsert mit Versionsvergleich).
   * @param {Object} patch Zu aendernde Schluessel/Werte (wird mit dem vorhandenen Stand zusammengefuehrt).
   * @returns {void}
   */
  window.appSaveUserPrefs = (patch) => {
    const current = userPrefsState();
    if (!current) {
      return;
    }
    Object.assign(current.prefs, patch);
    const fetchJson = window.appFetchJson;
    if (typeof fetchJson !== 'function') {
      return;
    }
    const csrfMeta = document.querySelector('meta[name="csrf-token"]');
    fetchJson(PREFS_ENDPOINT, {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({
        ajax_action: 'prefs_save',
        prefs: JSON.stringify(current.prefs),
        base_version: String(current.version),
        csrf_token: csrfMeta ? csrfMeta.content : ''
      })
    }, 8000)
      .then(({ ok, data }) => {
        if (data && typeof data.version === 'number') {
          current.version = data.version;
        }
        if (ok && data && data.success) {
          if (data.prefs) {
            current.prefs = Object.assign(current.prefs, data.prefs);
          }
          return;
        }
        // @doc-note Konflikt: Serverstand uebernehmen und eigene Aenderung einmalig erneut senden.
        if (data && data.conflict && !retried) {
          retried = true;
          if (data.prefs) {
            current.prefs = Object.assign({}, data.prefs);
          }
          window.appSaveUserPrefs(patch);
        }
      })
      .catch(() => {});
  };
})();

// @doc-section app-toasts
// @doc-purpose Additives, schwebendes Toast-System. Es spiegelt Erfolg-/Warn-/Fehler-/Hinweismeldungen
//             oben mittig ueber dem Inhalt und ergaenzt die bestehenden Inline-.alert-Kaesten, statt sie
//             zu ersetzen. So bleiben Hinweise auch dann sichtbar, wenn ihr Kasten in einer zugeklappten
//             Admin-Sektion liegt. Zentrale Ausgabe erfolgt ueber window.appShowToast().
/**
 * @doc-function live_web.assets.app.appShowToast
 * @doc-purpose Blendet eine schwebende Statusmeldung oben mittig ein und entfernt sie automatisch.
 * @doc-param {string} type Meldungstyp ("success", "warn", "error" oder "info").
 * @doc-param {string} message Anzuzeigender Text (wird als reiner Text eingefuegt).
 * @doc-param {Object} [options] Optionen; duration in Millisekunden (0 = kein Auto-Hide).
 * @doc-return {HTMLElement|null} Das erzeugte Toast-Element oder null bei leerem Text.
 *
 * @param {string} type
 * @param {string} message
 * @param {Object} [options]
 * @returns {HTMLElement|null}
 */
window.appShowToast = (function () {
  const TYPE_META = {
    success: { icon: '\u2713' },
    warn: { icon: '!' },
    error: { icon: '\u2715' },
    info: { icon: 'i' },
  };
  const DEFAULT_DURATION_MS = 6000;

  const getStack = () => {
    let el = document.getElementById('app_toast_stack');
    if (!el) {
      el = document.createElement('div');
      el.id = 'app_toast_stack';
      el.className = 'app-toast-stack';
      el.setAttribute('aria-live', 'polite');
      el.setAttribute('aria-atomic', 'false');
      document.body.appendChild(el);
    }
    return el;
  };

  return (type, message, options = {}) => {
    const text = (message == null ? '' : String(message)).trim();
    if (text === '') return null;
    const kind = Object.prototype.hasOwnProperty.call(TYPE_META, type) ? type : 'info';
    const meta = TYPE_META[kind];

    const toast = document.createElement('div');
    toast.className = 'app-toast app-toast--' + kind;
    toast.setAttribute('role', kind === 'error' ? 'alert' : 'status');

    const icon = document.createElement('span');
    icon.className = 'app-toast__icon';
    icon.setAttribute('aria-hidden', 'true');
    icon.textContent = meta.icon;

    const body = document.createElement('span');
    body.className = 'app-toast__text';
    body.textContent = text;

    toast.appendChild(icon);
    toast.appendChild(body);
    getStack().appendChild(toast);

    let removed = false;
    const remove = () => {
      if (removed) return;
      removed = true;
      toast.classList.remove('is-visible');
      toast.classList.add('is-leaving');
      window.setTimeout(() => toast.remove(), 250);
    };
    toast.addEventListener('click', remove);

    window.requestAnimationFrame(() => toast.classList.add('is-visible'));

    const duration = Number.isFinite(options.duration) ? Number(options.duration) : DEFAULT_DURATION_MS;
    if (duration > 0) {
      window.setTimeout(remove, duration);
    }
    return toast;
  };
})();

/**
 * @doc-function live_web.assets.app.appSetupResizableTable
 * @doc-purpose Macht eine Tabelle per Ziehgriff in der Kopfzeile spaltengenau veraenderbar und merkt
 *             sich die Breiten im LocalStorage.
 * @doc-param {HTMLTableElement} table Die zu aktivierende Tabelle (benoetigt einen thead).
 * @doc-param {Object} [options] Konfiguration mit storageKey und minWidth.
 * @doc-return {void}
 *
 * @param {HTMLTableElement} table
 * @param {Object} [options]
 * @returns {void}
 */
window.appSetupResizableTable = (table, options = {}) => {
  if (!table || !table.tHead || !table.tHead.rows.length) {
    return;
  }

  const storageKey = options.storageKey ? options.storageKey : ('resizable_' + (table.id || 'table'));
  const minWidth = options.minWidth ? options.minWidth : 110;
  const headers = Array.prototype.slice.call(table.tHead.rows[0].cells);
  let colgroup = table.querySelector('colgroup');
  let resizeState = null;

  if (!colgroup) {
    colgroup = document.createElement('colgroup');
    headers.forEach(() => {
      colgroup.appendChild(document.createElement('col'));
    });
    table.insertBefore(colgroup, table.firstChild);
  }

  const cols = Array.prototype.slice.call(colgroup.children);

  // @doc-note ARCH-17: Ein gemeinsames Listener-Paar wird erst bei 'pointerdown' gebunden und nach
  //           'pointerup' entfernt, statt pro Tabelle dauerhaft globale Listener zu registrieren.
  const onPointerMove = (event) => {
    if (!resizeState || !cols[resizeState.index]) return;
    cols[resizeState.index].style.width = Math.max(minWidth, resizeState.startWidth + (event.clientX - resizeState.startX)) + 'px';
  };

  const onPointerUp = () => {
    if (!resizeState) return;
    resizeState.handle.classList.remove('is-active');
    document.body.style.cursor = '';
    document.body.style.userSelect = '';
    try {
      const current = JSON.parse(localStorage.getItem(storageKey) || '{}');
      current[resizeState.index] = Math.round(cols[resizeState.index].getBoundingClientRect().width);
      localStorage.setItem(storageKey, JSON.stringify(current));
    } catch (e) {}
    window.removeEventListener('pointermove', onPointerMove);
    window.removeEventListener('pointerup', onPointerUp);
    resizeState = null;
  };

  headers.forEach((th, index) => {
    if (!cols[index]) return;
    const defaultWidth = Number(th.dataset.defaultWidth || 0);
    const measuredWidth = Math.round(th.getBoundingClientRect().width);
    cols[index].style.width = Math.max(minWidth, defaultWidth || measuredWidth) + 'px';
    if (th.dataset.noResize === 'true') {
      return;
    }
    th.classList.add('is-resizable');
    if (!th.querySelector('.table-resize-handle')) {
      const handle = document.createElement('span');
      handle.className = 'table-resize-handle';
      handle.setAttribute('aria-hidden', 'true');
      handle.addEventListener('pointerdown', (event) => {
        resizeState = {
          index,
          startX: event.clientX,
          startWidth: Math.max(minWidth, Math.round(cols[index].getBoundingClientRect().width || th.getBoundingClientRect().width)),
          handle,
        };
        handle.classList.add('is-active');
        document.body.style.cursor = 'col-resize';
        document.body.style.userSelect = 'none';
        window.addEventListener('pointermove', onPointerMove);
        window.addEventListener('pointerup', onPointerUp);
        event.preventDefault();
      });
      th.appendChild(handle);
    }
  });

  try {
    const savedWidths = JSON.parse(localStorage.getItem(storageKey) || '{}');
    Object.keys(savedWidths).forEach((key) => {
      const index = Number(key);
      if (!cols[index] || !headers[index] || headers[index].dataset.noResize === 'true') {
        return;
      }
      if (Number(savedWidths[key]) > 0) {
        const defaultWidth = Number(headers[index].dataset.defaultWidth || 0);
        cols[index].style.width = Math.max(minWidth, defaultWidth || 0, Number(savedWidths[key])) + 'px';
      }
    });
  } catch (e) {}
};

document.addEventListener('DOMContentLoaded', () => {
  // @doc-section scroll-to-top
  // @doc-purpose Setzt beim Laden jeder Seite die Scrollposition auf den oberen Viewport-Rand.
  try {
    window.scrollTo(0, 0);
    document.documentElement.scrollTop = 0;
    document.body.scrollTop = 0;
    const adminScroll = document.getElementById('admin_content_scroll');
    if (adminScroll) {
      adminScroll.scrollTop = 0;
    }
  } catch (e) {}

  // @doc-section alerts
  // @doc-purpose Steuert das automatische Ausblenden neuer und bestehender Statusmeldungen und spiegelt
  //             jede .alert-Meldung zusaetzlich als schwebenden Toast (window.appShowToast).
  // @doc-ui-flow alerts-autohide
  // @doc-ui-step 1 Eine Meldung mit der Klasse .alert erscheint im DOM.
  // @doc-ui-step 2 Das Skript markiert die Meldung als verarbeitet, zeigt einen Toast und blendet den Kasten zeitverzoegert aus.
  // @doc-ui-result Kurzlebige Hinweise verschwinden automatisch, waehrend no-autohide-Meldungen stehen bleiben.
  const hideAlert = (alert) => {
    if (alert.classList.contains('no-autohide')) return;
    if (alert.dataset.autohide) return;
    alert.dataset.autohide = 'true';
    setTimeout(() => {
      alert.style.transition = 'opacity 0.5s ease';
      alert.style.opacity = '0';
      setTimeout(() => alert.remove(), 500);
    }, 3000);
  };

  // @doc-note Bug 3: Bestehende Inline-Meldungen werden unveraendert weitergenutzt, aber zusaetzlich als
  //           schwebender Toast gespiegelt, damit Hinweise auch in zugeklappten Sektionen sichtbar sind.
  // @doc-ui-flow alert-to-toast
  // @doc-ui-step 1 Der Typ wird aus der alert-Klasse abgeleitet (success/warn/error, sonst info).
  // @doc-ui-step 2 Der sichtbare Text wird einmalig pro Element an window.appShowToast() uebergeben.
  // @doc-ui-result Jede Meldung erscheint zusaetzlich als Toast, ohne den Inline-Kasten zu veraendern.
  const toastFromAlert = (alert) => {
    if (!alert || alert.dataset.toastShown === 'true') return;
    alert.dataset.toastShown = 'true';
    const text = (alert.textContent || '').replace(/\s+/g, ' ').trim();
    if (text === '' || typeof window.appShowToast !== 'function') return;
    let type = 'info';
    if (alert.classList.contains('alert-success') || alert.classList.contains('alert--ok')) {
      type = 'success';
    } else if (alert.classList.contains('alert-error') || alert.classList.contains('alert-danger')) {
      type = 'error';
    } else if (alert.classList.contains('alert-warn') || alert.classList.contains('alert-warning')) {
      type = 'warn';
    }
    window.appShowToast(type, text);
  };

  const processAlert = (alert) => {
    toastFromAlert(alert);
    hideAlert(alert);
  };

  document.querySelectorAll('.alert').forEach(processAlert);

  const alertObserver = new MutationObserver((mutations) => {
    mutations.forEach((mutation) => {
      mutation.addedNodes.forEach((node) => {
        if (node.nodeType === 1) {
          if (node.classList.contains('alert')) {
            processAlert(node);
          } else {
            node.querySelectorAll('.alert').forEach(processAlert);
          }
        }
      });
    });
  });
  alertObserver.observe(document.body, { childList: true, subtree: true });

  // @doc-note ARCH-14: Globaler Double-Submit-Schutz fuer native POST-Formulare. Nach dem ersten
  //           Absenden wird das Formular als "submitting" markiert; weitere Submit-Events werden
  //           verworfen, bis die Seite neu geladen wird.
  document.addEventListener('submit', (event) => {
    if (event.defaultPrevented) return;
    const form = event.target;
    if (!(form instanceof HTMLFormElement)) return;
    const method = String(form.getAttribute('method') || '').toLowerCase();
    if (method !== 'post') return;
    if (form.dataset.submitting === 'true') {
      event.preventDefault();
      return;
    }
    form.dataset.submitting = 'true';
  });

  // @doc-note ARCH-01/SEC-08: Globale Bestaetigungs-Delegation ersetzt Inline-onclick="return confirm(...)".
  //           Elemente mit data-confirm werden vor ihrer Standardaktion (Submit/Link) abgesichert.
  // @doc-ui-flow confirm-delegation
  // @doc-ui-step 1 Der Nutzer klickt ein Element mit data-confirm.
  // @doc-ui-step 2 Bei Abbruch wird die Standardaktion unterdrueckt, sonst laeuft sie unveraendert weiter.
  // @doc-ui-result CSP-konforme Bestaetigungen ohne Inline-JavaScript.
  document.addEventListener('click', (event) => {
    const target = event.target;
    if (!(target instanceof Element)) return;
    const trigger = target.closest('[data-confirm]');
    if (!trigger) return;
    const message = trigger.getAttribute('data-confirm') || 'Wirklich fortsetzen?';
    if (!window.confirm(message)) {
      event.preventDefault();
      event.stopPropagation();
    }
  });

  // @doc-note ARCH-01: Globale Schritt-Delegation ersetzt Inline-onclick fuer Zahleneingaben (+/-).
  //           Schaltflaechen mit data-num-step veraendern das Feld data-num-target unter Beachtung von min/max.
  // @doc-ui-flow number-step-delegation
  // @doc-ui-step 1 Der Nutzer klickt eine Schaltflaeche mit data-num-step.
  // @doc-ui-step 2 Der Wert im Zielfeld wird um den Schritt erhoeht bzw. verringert und auf min/max begrenzt.
  // @doc-ui-result CSP-konforme Zahlenschritte ohne Inline-JavaScript.
  document.addEventListener('click', (event) => {
    const el = event.target;
    if (!(el instanceof Element)) return;
    const trigger = el.closest('[data-num-step]');
    if (!trigger) return;
    const input = document.getElementById(trigger.getAttribute('data-num-target') || '');
    if (!(input instanceof HTMLInputElement)) return;
    event.preventDefault();
    const step = parseInt(trigger.getAttribute('data-num-step') || '0', 10) || 0;
    const min = input.min !== '' ? parseInt(input.min, 10) : -Infinity;
    const max = input.max !== '' ? parseInt(input.max, 10) : Infinity;
    let value = parseInt(input.value, 10) || 0;
    value = Math.min(max, Math.max(min, value + step));
    input.value = String(value);
  });

  const pwIcon = (visible) => {
    if (visible) {
      return `
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
          <path fill="currentColor" d="M12 5c-7 0-10 7-10 7s3 7 10 7 10-7 10-7-3-7-10-7Zm0 12a5 5 0 1 1 0-10 5 5 0 0 1 0 10Zm0-8a3 3 0 1 0 0 6 3 3 0 0 0 0-6Z"/>
        </svg>
      `;
    }
    return `
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
        <path fill="currentColor" d="M2.1 3.5 3.5 2.1 21.9 20.5 20.5 21.9l-3.2-3.2c-1.6.9-3.4 1.3-5.3 1.3-7 0-10-7-10-7 1.1-2.1 2.7-3.9 4.7-5.2L2.1 3.5Zm7.2 7.2a3 3 0 0 0 4.2 4.2l-4.2-4.2Zm2.7-5.7c7 0 10 7 10 7-.9 1.7-2.1 3.2-3.6 4.3l-2-2A5 5 0 0 0 9.4 7.6L7.9 6.1c1.3-.7 2.7-1.1 4.1-1.1Z"/>
      </svg>
    `;
  };

  const initPasswordToggles = () => {
    const inputs = Array.from(document.querySelectorAll('input[type="password"]'));
    inputs.forEach((input) => {
      if (input.closest('.pw-wrap')) return;
      const wrap = document.createElement('div');
      wrap.className = 'pw-wrap';
      const parent = input.parentNode;
      if (!parent) return;
      parent.insertBefore(wrap, input);
      wrap.appendChild(input);

      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'pw-toggle';
      btn.setAttribute('aria-label', 'Passwort anzeigen');
      btn.setAttribute('aria-pressed', 'false');
      btn.innerHTML = pwIcon(false);
      btn.addEventListener('click', () => {
        const isVisible = input.type === 'text';
        input.type = isVisible ? 'password' : 'text';
        btn.setAttribute('aria-pressed', isVisible ? 'false' : 'true');
        btn.setAttribute('aria-label', isVisible ? 'Passwort anzeigen' : 'Passwort verbergen');
        btn.innerHTML = pwIcon(!isVisible);
        input.focus();
      });
      wrap.appendChild(btn);
    });
  };

  initPasswordToggles();

  // @doc-section display-mode
  // @doc-purpose Erkennt die verfuegbare Anzeigebreite und markiert die Seite explizit als Mobil- oder Desktopmodus.
  // @doc-ui-flow display-mode
  // @doc-ui-step 1 Die Anzeige wird automatisch anhand der Anzeigebreite ermittelt (bis 720px gilt als mobil).
  // @doc-ui-step 2 Der ermittelte Modus wird am html-Element gesetzt und per Ereignis an die Oberflaeche gemeldet.
  // @doc-ui-result Die Oberflaeche passt sich automatisch an die Geraetebreite an.
  const DISPLAY_MODE_MOBILE_MAX = 720;

  const initDisplayMode = () => {
    const root = document.documentElement;
    const body = document.body;
    const mobileQuery = window.matchMedia ? window.matchMedia(`(max-width: ${DISPLAY_MODE_MOBILE_MAX}px)`) : null;

    /* @doc-note Bewusst window.innerWidth (stabile Layout-Viewport-Breite) statt visualViewport.width:
       Letzteres aendert sich auf Mobilgeraeten beim Ein-/Ausblenden der Adressleiste waehrend des
       Scrollens und wuerde ein wiederholtes Neuberechnen samt Layout-Versatz ausloesen. */
    const resolveMode = () => {
      const viewportWidth = window.innerWidth;
      return (mobileQuery && mobileQuery.matches) || viewportWidth <= DISPLAY_MODE_MOBILE_MAX ? 'mobile' : 'desktop';
    };

    const applyMode = () => {
      const mode = resolveMode();

      /* @doc-note Idempotenz-Guard: bei unveraendertem Modus keine DOM-Schreibvorgaenge.
         Verhindert Layout-Versatz, wenn Resize-/Scroll-Ereignisse mehrfach feuern. */
      if (root.getAttribute('data-display-mode') === mode) {
        return;
      }

      root.setAttribute('data-display-mode', mode);
      body.setAttribute('data-display-mode', mode);
      body.classList.toggle('is-mobile-mode', mode === 'mobile');
      body.classList.toggle('is-desktop-mode', mode === 'desktop');
      window.appDisplayMode = mode;

      window.dispatchEvent(new CustomEvent('app:display-mode-change', {
        detail: { mode }
      }));
    };

    applyMode();
    window.addEventListener('resize', applyMode, { passive: true });
    window.addEventListener('orientationchange', applyMode);
    /* @doc-note Kein visualViewport-Listener mehr: Er feuerte beim mobilen Scrollen (Adressleiste)
       und verursachte den unkontrollierten Seitenversatz. Reale Breitenwechsel deckt 'resize' ab. */
    if (mobileQuery) {
      if (typeof mobileQuery.addEventListener === 'function') {
        mobileQuery.addEventListener('change', applyMode);
      } else if (typeof mobileQuery.addListener === 'function') {
        mobileQuery.addListener(applyMode);
      }
    }
  };

  initDisplayMode();

  // @doc-section registration-autoscroll
  // @doc-purpose Scrollt nach dem Laden sanft bis knapp unter das DLRG-Logo, falls der eigentliche Seiteninhalt sonst noch verdeckt waere.
  const initHeaderAutoScroll = () => {
    if (window.location.hash) return;
    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

    const header = document.querySelector('.reg-header');
    const logo = header ? header.querySelector('.reg-logo') : null;
    if (!header || !logo) return;

    const container = header.closest('.container');
    const contentStart = (() => {
      if (!container) return null;
      const children = Array.from(container.children).filter((el) => el !== header && !el.hidden);
      return children.find((el) => {
        if (!(el instanceof HTMLElement)) return false;
        const rect = el.getBoundingClientRect();
        return rect.height > 0 || el.querySelector('*');
      }) || null;
    })();
    if (!contentStart) return;

    const cancelEvents = ['pointerdown', 'touchstart', 'wheel', 'keydown'];
    let rafId = 0;
    let cancelled = false;

    const cleanup = () => {
      if (rafId) {
        window.cancelAnimationFrame(rafId);
        rafId = 0;
      }
      cancelEvents.forEach((eventName) => {
        window.removeEventListener(eventName, cancelScroll, { capture: true });
      });
      try {
        if ('scrollRestoration' in window.history) {
          window.history.scrollRestoration = 'auto';
        }
      } catch {
      }
    };

    const cancelScroll = () => {
      cancelled = true;
      cleanup();
    };

    const run = () => {
      if (cancelled) return;
      if (window.scrollY > 4) return;

      const contentRect = contentStart.getBoundingClientRect();
      if (contentRect.top <= window.innerHeight - 24) return;

      const documentHeight = Math.max(
        document.body.scrollHeight,
        document.documentElement.scrollHeight
      );
      const maxScrollTop = Math.max(0, documentHeight - window.innerHeight);
      if (maxScrollTop <= 0) return;

      const logoRect = logo.getBoundingClientRect();
      const headerStyle = window.getComputedStyle(header);
      const extraOffset = Math.max(12, Math.round(parseFloat(headerStyle.paddingBottom || '0') / 2) || 0);
      const targetTop = Math.min(
        maxScrollTop,
        Math.max(0, Math.round(window.scrollY + logoRect.bottom + extraOffset))
      );
      if (targetTop <= 24) return;

      const startTop = window.scrollY;
      const distance = targetTop - startTop;
      if (distance <= 0) return;

      try {
        if ('scrollRestoration' in window.history) {
          window.history.scrollRestoration = 'manual';
        }
      } catch {
      }

      cancelEvents.forEach((eventName) => {
        window.addEventListener(eventName, cancelScroll, { passive: true, capture: true });
      });

      const duration = Math.min(1400, Math.max(650, distance * 1.5));
      const easeInOut = (progress) => (progress < 0.5
        ? 4 * progress * progress * progress
        : 1 - Math.pow(-2 * progress + 2, 3) / 2);
      let startTime = null;

      const step = (timestamp) => {
        if (cancelled) return;
        if (startTime === null) startTime = timestamp;
        const elapsed = timestamp - startTime;
        const progress = Math.min(1, elapsed / duration);
        const nextTop = startTop + distance * easeInOut(progress);
        window.scrollTo(0, nextTop);
        if (progress < 1) {
          rafId = window.requestAnimationFrame(step);
          return;
        }
        cleanup();
      };

      rafId = window.requestAnimationFrame(step);
    };

    window.addEventListener('load', () => {
      window.setTimeout(run, 180);
    }, { once: true });
  };

  initHeaderAutoScroll();

  // @doc-section team-selection
  // @doc-purpose Steuert die Umschaltung zwischen bestehender Teamauswahl und Eingabe eines neuen Teams.
  // @doc-ui-flow team-create-inline
  // @doc-ui-step 1 Nutzer waehlt im Team-Dropdown den Sonderwert fuer ein neues Team.
  // @doc-ui-step 2 Das Eingabefeld fuer den neuen Teamnamen wird sichtbar und verpflichtend.
  // @doc-ui-result Neue Teams koennen direkt im Formular angelegt werden.
  const teamSelect = document.getElementById('team_select');
  const newTeamWrapper = document.getElementById('new_team_wrapper');
  const newTeamInput = document.getElementById('new_team_input');

  const syncTeamUi = () => {
    if (!teamSelect || !newTeamWrapper || !newTeamInput) return;
    if (teamSelect.value === '__NEW__') {
      newTeamWrapper.style.display = 'block';
      newTeamInput.required = true;
      newTeamInput.setAttribute('aria-required', 'true');
      newTeamInput.focus();
    } else {
      newTeamWrapper.style.display = 'none';
      newTeamInput.required = false;
      newTeamInput.removeAttribute('aria-required');
      newTeamInput.value = '';
    }
  };

  if (teamSelect) {
    teamSelect.addEventListener('change', syncTeamUi);
    syncTeamUi();
  }


  // @doc-section modal-base
  // @doc-purpose Kapselt das generische Oeffnen und Schliessen von Modalen inklusive Fokusfuehrung.
  const modalOverlays = Array.from(document.querySelectorAll('.modal-overlay'));
  let activeModal = null;
  let lastFocusEl = null;
  let modalLayerHandle = null;

  const closeModal = (overlay, fromHistory) => {
    if (!overlay) return;
    const handle = modalLayerHandle;
    modalLayerHandle = null;
    overlay.setAttribute('aria-hidden', 'true');
    document.body.style.overflow = '';
    activeModal = null;
    const el = lastFocusEl;
    lastFocusEl = null;
    if (el && typeof el.focus === 'function') el.focus();
    // @doc-note Bei manuellem Schliessen (X/Backdrop/Escape) wird der eigene History-Eintrag
    //           zurueckgenommen, damit die System-Zurueck-Geste nicht doppelt gedrueckt werden muss.
    if (!fromHistory && handle) {
      handle.close();
    }
  };

  const openModal = (overlay) => {
    if (!overlay) return;
    if (activeModal === overlay) return;
    lastFocusEl = document.activeElement;
    modalOverlays.forEach((o) => o.setAttribute('aria-hidden', 'true'));
    overlay.setAttribute('aria-hidden', 'false');
    document.body.style.overflow = 'hidden';
    activeModal = overlay;
    // @doc-note Navigationsstack: Das Oeffnen legt einen History-Eintrag an, damit die System-Zurueck-Geste
    //           das Modal schliesst statt die Anwendung zu verlassen.
    if (window.appNav && !modalLayerHandle) {
      modalLayerHandle = window.appNav.openLayer(
        { appOverlay: overlay.id },
        () => closeModal(activeModal, true)
      );
    }
    const panel = overlay.querySelector('.modal-panel');
    if (panel && typeof panel.focus === 'function') panel.focus();
  };

  // @doc-note Zentrale Modal-Steuerung fuer weitere Module (z. B. Kassen-Dialoge in admin.js und
  //           Startnummerndialoge in numbers.js), damit auch dort die System-Zurueck-Geste greift.
  window.appOpenModal = (overlay) => openModal(overlay);
  window.appCloseModal = (overlay) => closeModal(overlay);

  if (modalOverlays.length) {
    document.querySelectorAll('[data-modal-open]').forEach((btn) => {
      const targetId = btn.getAttribute('data-modal-open');
      if (!targetId) return;
      const overlay = document.getElementById(targetId);
      if (!overlay) return;
      btn.addEventListener('click', () => openModal(overlay));
    });

    modalOverlays.forEach((overlay) => {
      overlay.querySelectorAll('[data-modal-close]').forEach((btn) => {
        btn.addEventListener('click', () => closeModal(overlay));
      });
      overlay.addEventListener('click', (e) => {
        if (e.target === overlay) closeModal(overlay);
      });
    });

    document.addEventListener('keydown', (e) => {
      if (e.key === 'Escape' && activeModal) closeModal(activeModal);
    });
  }

  // @doc-section participant-lane-windows
  // @doc-purpose Rendert die Bahnen je Zeitfenster (Urkundengrundlage) in einen beliebigen Container.
  // @doc-note Wird von der schreibgeschuetzten Detailansicht und vom Bearbeiten-Dialog gemeinsam genutzt.
  const formatLaneWindowRange = (startAt, endAt) => {
    const toText = (value) => {
      const m = String(value || '').match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/);
      return m ? `${m[3]}.${m[2]}. ${m[4]}:${m[5]}` : String(value || '');
    };
    return `${toText(startAt)} – ${toText(endAt)}`;
  };
  const renderLaneWindowsInto = (container, data) => {
    if (!container) return;
    container.textContent = '';
    if (!data || !Array.isArray(data.windows)) return;

    const title = document.createElement('div');
    title.className = 'hint';
    title.style.marginBottom = '6px';
    title.textContent = 'Bahnen je Zeitfenster (Grundlage für die Urkunde)';
    container.appendChild(title);

    const table = document.createElement('table');
    table.className = 'data-table';
    const thead = document.createElement('thead');
    const headRow = document.createElement('tr');
    ['Zeitfenster', 'Zeitraum', 'Bahnen'].forEach((label) => {
      const th = document.createElement('th');
      th.textContent = label;
      headRow.appendChild(th);
    });
    thead.appendChild(headRow);
    table.appendChild(thead);

    const tbody = document.createElement('tbody');
    data.windows.forEach((w) => {
      const tr = document.createElement('tr');
      const nameCell = document.createElement('td');
      nameCell.textContent = String(w.name || '');
      const rangeCell = document.createElement('td');
      rangeCell.textContent = formatLaneWindowRange(w.start_at, w.end_at);
      const lapCell = document.createElement('td');
      lapCell.textContent = String(parseInt(w.bahnen, 10) || 0);
      tr.appendChild(nameCell);
      tr.appendChild(rangeCell);
      tr.appendChild(lapCell);
      tbody.appendChild(tr);
    });

    const outside = parseInt(data.outside, 10) || 0;
    if (outside !== 0) {
      const tr = document.createElement('tr');
      const nameCell = document.createElement('td');
      nameCell.textContent = 'Außerhalb der Fenster';
      const rangeCell = document.createElement('td');
      rangeCell.textContent = '';
      const lapCell = document.createElement('td');
      lapCell.textContent = String(outside);
      tr.appendChild(nameCell);
      tr.appendChild(rangeCell);
      tr.appendChild(lapCell);
      tbody.appendChild(tr);
    }
    table.appendChild(tbody);
    container.appendChild(table);

    const sum = document.createElement('div');
    sum.className = 'hint';
    sum.style.marginTop = '6px';
    sum.textContent = `Gesamt gespiegelt: ${parseInt(data.event_total, 10) || 0} Bahnen`;
    container.appendChild(sum);
  };
  const loadLaneWindowsInto = async (container, id) => {
    if (!container) return;
    container.textContent = '';
    const loading = document.createElement('div');
    loading.className = 'hint';
    loading.textContent = 'Lade Bahnen je Zeitfenster …';
    container.appendChild(loading);
    try {
      const { ok, data } = await appFetchJson(`admin.php?ajax_action=participant_lane_windows&id=${encodeURIComponent(id)}`);
      if (!ok || !data || !data.success) {
        throw new Error(data && data.error ? String(data.error) : 'Laden fehlgeschlagen.');
      }
      renderLaneWindowsInto(container, data.data || {});
    } catch (err) {
      container.textContent = '';
      const box = document.createElement('div');
      box.className = 'hint';
      box.textContent = err && err.message ? String(err.message) : 'Laden fehlgeschlagen.';
      container.appendChild(box);
    }
  };

  const participantEditOverlay = document.getElementById('modal_participant_edit');
  if (participantEditOverlay) {
    // @doc-section participant-edit
    // @doc-purpose Oeffnet die Bearbeitung eines Teilnehmers, befuellt das Formular und uebernimmt Aenderungen per AJAX.
    // @doc-ui-flow participant-edit
    // @doc-ui-step 1 Nutzer klickt in der Teilnehmerliste auf Bearbeiten.
    // @doc-ui-step 2 Das Modal wird mit den Datensaetzen des geklickten Teilnehmers vorbefuellt.
    // @doc-ui-step 3 Nach dem Speichern aktualisiert das Skript die sichtbare Tabellenzeile ohne Seitenreload.
    // @doc-ui-result Teilnehmerdaten bleiben direkt in der Liste synchron.
    const form = document.getElementById('participant_edit_form');
    const msg = document.getElementById('participant_edit_msg');
    const idInput = document.getElementById('participant_edit_id');
    const vornameInput = document.getElementById('participant_edit_vorname');
    const nachnameInput = document.getElementById('participant_edit_nachname');
    const volljaehrigSelect = document.getElementById('participant_edit_volljaehrig');
    const geschlechtSelect = document.getElementById('participant_edit_geschlecht');
    const teamSelect = document.getElementById('participant_edit_team_select');

    // @doc-note SEC-08: Ausgabe ueber DOM-API statt innerHTML, damit keine ungefilterten Werte als Markup landen.
    const setMsg = (text) => {
      if (!msg) return;
      msg.replaceChildren();
      const message = (text == null ? '' : String(text)).trim();
      if (message === '') return;
      const box = document.createElement('div');
      box.className = 'alert alert-error';
      const label = document.createElement('strong');
      label.textContent = 'Fehler:';
      box.appendChild(label);
      box.appendChild(document.createTextNode(' ' + message));
      msg.appendChild(box);
    };

    // @doc-note Bahnen je Zeitfenster (Urkundengrundlage): wird beim Oeffnen des Dialogs nachgeladen.
    const laneWindowsBox = document.getElementById('participant_edit_lane_windows');

    document.addEventListener('click', (e) => {
      const btn = e.target.closest('.btn-participant-edit');
      if (!btn) return;
      const id = btn.getAttribute('data-id') || '';
      if (!idInput || !vornameInput || !nachnameInput || !volljaehrigSelect || !geschlechtSelect || !teamSelect) return;
      idInput.value = id;
      vornameInput.value = btn.getAttribute('data-vorname') || '';
      nachnameInput.value = btn.getAttribute('data-nachname') || '';
      volljaehrigSelect.value = btn.getAttribute('data-volljaehrig') || '';
      geschlechtSelect.value = btn.getAttribute('data-geschlecht') || '';
      const teamIdRaw = btn.getAttribute('data-team-id') || '';
      const teamId = parseInt(teamIdRaw, 10);
      if (!Number.isNaN(teamId) && teamId > 0) {
        teamSelect.value = String(teamId);
      } else {
        teamSelect.value = '';
        const teamname = (btn.getAttribute('data-teamname') || '').trim();
        if (teamname !== '') {
          const opt = Array.from(teamSelect.options).find((o) => (o.textContent || '').trim().toLowerCase() === teamname.toLowerCase());
          if (opt) teamSelect.value = opt.value;
        }
      }
      setMsg('');
      openModal(participantEditOverlay);
      loadLaneWindowsInto(laneWindowsBox, id);
      vornameInput.focus();
    });

    if (form) {
      form.addEventListener('submit', async (e) => {
        e.preventDefault();
        const submitBtn = form.querySelector('button[type="submit"]');
        if (submitBtn) submitBtn.disabled = true;
        setMsg('');
        try {
          const body = new URLSearchParams(new FormData(form));
          const { ok, data } = await appFetchJson('admin.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
            body: body.toString(),
          });
          if (!ok || !data || !data.success) {
            const err = data && data.error ? String(data.error) : 'Speichern fehlgeschlagen.';
            setMsg(err);
            return;
          }

          const updated = data.data || {};
          const id = String(updated.id ?? '');
          // @doc-note SEC-08: CSS.escape verhindert, dass Sonderzeichen im id-Wert den Selektor aufbrechen.
          const row = id ? document.querySelector(`tr[data-participant-id="${CSS.escape(id)}"]`) : null;
          if (row) {
            const lastnameCell = getCellByColKey(row, 'participant_lastname');
            const firstnameCell = getCellByColKey(row, 'participant_firstname');
            const adultCell = getCellByColKey(row, 'participant_adult');
            const genderCell = getCellByColKey(row, 'participant_gender');
            const teamCell = getCellByColKey(row, 'participant_team');

            if (lastnameCell) lastnameCell.textContent = String(updated.nachname ?? '');
            if (firstnameCell) firstnameCell.textContent = String(updated.vorname ?? '');
            if (adultCell) adultCell.textContent = parseInt(updated.volljaehrig, 10) === 1 ? 'Ja' : 'Nein';
            if (genderCell) genderCell.textContent = String(updated.geschlecht ?? '');
            if (teamCell) {
              const team = updated.teamname ? String(updated.teamname) : '';
              teamCell.textContent = team;
            }

            const editBtn = row.querySelector('.btn-participant-edit');
            if (editBtn) {
              editBtn.setAttribute('data-vorname', String(updated.vorname ?? ''));
              editBtn.setAttribute('data-nachname', String(updated.nachname ?? ''));
              editBtn.setAttribute('data-volljaehrig', String(updated.volljaehrig ?? ''));
              editBtn.setAttribute('data-geschlecht', String(updated.geschlecht ?? ''));
              editBtn.setAttribute('data-team-id', String(updated.team_id ?? '0'));
              editBtn.setAttribute('data-teamname', String(updated.teamname ?? ''));
            }
          }

          closeModal(participantEditOverlay);
        } catch {
          setMsg('Netzwerkfehler.');
        } finally {
          if (submitBtn) submitBtn.disabled = false;
        }
      });
    }
  }

  // @doc-section participant-lanes-view
  // @doc-purpose Oeffnet die schreibgeschuetzte Detailansicht der gespiegelten Bahnen je Zeitfenster (Urkundengrundlage).
  // @doc-note Bewusst ausserhalb der Bearbeiten-Pruefung, damit auch Rollen ohne participants.edit (z. B. viewer) die Ansicht oeffnen koennen.
  const participantLanesOverlay = document.getElementById('modal_participant_lanes');
  if (participantLanesOverlay) {
    document.addEventListener('click', (e) => {
      const btn = e.target.closest('.btn-participant-lanes');
      if (!btn) return;
      const id = btn.getAttribute('data-id') || '';
      if (!id) return;
      const name = (btn.getAttribute('data-name') || '').trim();
      const subtitle = document.getElementById('participant_lanes_subtitle');
      if (subtitle) subtitle.textContent = name !== '' ? `Teilnehmer: ${name}` : '';
      openModal(participantLanesOverlay);
      loadLaneWindowsInto(document.getElementById('participant_lanes_body'), id);
    });
  }

  document.addEventListener('click', async (e) => {
    // @doc-section participant-delete
    // @doc-purpose Loescht einen Teilnehmer nach Rueckfrage und aktualisiert die Liste direkt im Browser.
    const btn = e.target.closest('.btn-participant-delete');
    if (!btn) return;

    const id = btn.getAttribute('data-id') || '';
    const name = btn.getAttribute('data-name') || '';
    if (!id) return;

    const label = name ? `${name} (ID ${id})` : `ID ${id}`;
    if (!confirm(`Teilnehmer ${label} wirklich löschen? Das kann nicht rückgängig gemacht werden.`)) return;

    const showMsg = (type, text) => {
      const panel = document.getElementById('participants_list');
      if (!panel) {
        alert(text);
        return;
      }
      const box = document.createElement('div');
      box.className = `alert ${type === 'success' ? 'alert-success' : 'alert-error'}`;
      const strong = document.createElement('strong');
      strong.textContent = type === 'success' ? 'Erfolg:' : 'Fehler:';
      box.appendChild(strong);
      box.appendChild(document.createTextNode(` ${text}`));
      const h2 = panel.querySelector('h2');
      if (h2) {
        h2.insertAdjacentElement('afterend', box);
      } else {
        panel.insertBefore(box, panel.firstChild);
      }
    };

    btn.disabled = true;
    try {
      const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
      const body = new URLSearchParams();
      body.set('ajax_action', 'delete_participant');
      body.set('id', String(id));
      body.set('csrf_token', csrfToken);

      const { ok, data } = await appFetchJson('admin.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
        body: body.toString(),
      });

      if (!ok || !data || !data.success) {
        const err = data && data.error ? String(data.error) : 'Teilnehmer konnte nicht gelöscht werden.';
        showMsg('error', err);
        return;
      }

      const row = btn.closest('tr[data-participant-id]');
      if (row) row.remove();
      showMsg('success', `Teilnehmer ${label} wurde gelöscht.`);
    } catch {
      showMsg('error', 'Netzwerkfehler.');
    } finally {
      btn.disabled = false;
    }
  });

  const globalTableSearchInput = document.getElementById('table_search');
  const tables = Array.from(document.querySelectorAll('table.data-table, table.dash2-table'))
    .filter((table) => table.dataset.tableManaged !== 'external');

  const safeParseJson = (raw) => {
    if (!raw) return null;
    try {
      return JSON.parse(raw);
    } catch {
      return null;
    }
  };

  // @doc-section table-state-storage
  // @doc-purpose Verwaltet den gespeicherten Tabellenzustand fuer Sichtbarkeit und stabile Identifikation pro Tabelle.
  // @doc-ui-flow table-state-storage
  // @doc-ui-step 1 Fuer jede Tabelle wird aus Pfad, ID und Versionskennung ein eindeutiger Storage-Key erzeugt.
  // @doc-ui-step 2 Im Browser wird nur noch gespeichert, welche Spalten ausgeblendet sind; Breitenanpassungen werden nicht mehr persistiert.
  // @doc-ui-result Tabellen bleiben zwischen Seitenaufrufen konsistent, ohne veraltete Resizing-Daten zu uebernehmen.
  const getTableStorageKey = (table, tableIndex) => {
    const idPart = table && table.id ? String(table.id) : `idx-${tableIndex}`;
    const pathPart = window.location && window.location.pathname ? String(window.location.pathname) : '';
    const versionPart = table && table.dataset && table.dataset.tableVersion ? String(table.dataset.tableVersion) : 'v1';
    return `table_state:${pathPart}:${idPart}:${versionPart}`;
  };

  const loadTableState = (storageKey) => {
    try {
      const raw = window.localStorage ? window.localStorage.getItem(storageKey) : null;
      const parsed = safeParseJson(raw);
      const hiddenColumns = parsed && typeof parsed === 'object' && parsed.hiddenColumns && typeof parsed.hiddenColumns === 'object' ? parsed.hiddenColumns : {};
      return { hiddenColumns };
    } catch {
      return { hiddenColumns: {} };
    }
  };

  const saveTableState = (storageKey, state) => {
    try {
      if (!window.localStorage) return;
      const hiddenColumns = state && typeof state === 'object' && state.hiddenColumns && typeof state.hiddenColumns === 'object' ? state.hiddenColumns : {};
      window.localStorage.setItem(storageKey, JSON.stringify({ hiddenColumns }));
    } catch {
    }
  };

  const slugify = (text) => {
    return String(text || '')
      .trim()
      .toLowerCase()
      .replace(/\s+/g, '-')
      .replace(/[^a-z0-9_-]/g, '');
  };

  const ensureColgroup = (table, count) => {
    if (!table) return null;
    const existing = table.querySelector(':scope > colgroup');
    const colgroup = existing || document.createElement('colgroup');
    if (!existing) {
      table.insertBefore(colgroup, table.firstChild);
    }
    while (colgroup.children.length < count) {
      colgroup.appendChild(document.createElement('col'));
    }
    while (colgroup.children.length > count) {
      colgroup.removeChild(colgroup.lastElementChild);
    }
    return colgroup;
  };

  const parseSortValue = (text) => {
    const raw = String(text || '').trim();
    const dateMatch = /^(\d{2})\.(\d{2})\.(\d{4})(?:\s+(\d{2}):(\d{2}))?$/.exec(raw);
    if (dateMatch) {
      const [, d, m, y, h, min] = dateMatch;
      return new Date(y, m - 1, d, h || 0, min || 0).getTime();
    }
    if (/^-?\d+(?:[.,]\d+)?$/.test(raw)) {
      return parseFloat(raw.replace(',', '.'));
    }
    return raw.toLowerCase();
  };

  // @doc-section table-search-toolkit
  // @doc-purpose Stellt die Bausteine der Live-Suche fuer Tabellen bereit: Normalisierung, unscharfer Wortvergleich und Trefferhervorhebung.
  // @doc-note Hervorgehoben werden nur zusammenhaengende Treffer; unscharfe Treffer werden gefiltert, aber nicht markiert.
  const SEARCH_HIT_CLASS = 'table-search-hit';
  const SEARCH_SKIP_SELECTOR = 'button, .btn, input, select, textarea, summary, svg, img';

  // @doc-function normalizeSearchText
  // @doc-purpose Vereinheitlicht Suchtexte fuer den Vergleich (Kleinschreibung, einfache Leerzeichen).
  // @doc-param value Beliebiger Text.
  // @doc-return Normalisierter Text.
  const normalizeSearchText = (value) => String(value || '').toLowerCase().replace(/\s+/g, ' ').trim();

  const isSubsequenceMatch = (needle, haystack) => {
    if (!needle || !haystack || needle.length > haystack.length) return false;
    let cursor = 0;
    for (let i = 0; i < haystack.length && cursor < needle.length; i += 1) {
      if (haystack.charAt(i) === needle.charAt(cursor)) cursor += 1;
    }
    return cursor === needle.length;
  };

  const isWithinEditDistance = (word, needle, maxDistance) => {
    if (!word || !needle) return false;
    if (Math.abs(word.length - needle.length) > maxDistance) return false;
    let previous = [];
    for (let j = 0; j <= needle.length; j += 1) previous.push(j);
    for (let i = 1; i <= word.length; i += 1) {
      const current = [i];
      let rowMinimum = i;
      for (let j = 1; j <= needle.length; j += 1) {
        const cost = word.charAt(i - 1) === needle.charAt(j - 1) ? 0 : 1;
        const candidate = Math.min(previous[j] + 1, current[j - 1] + 1, previous[j - 1] + cost);
        current.push(candidate);
        if (candidate < rowMinimum) rowMinimum = candidate;
      }
      if (rowMinimum > maxDistance) return false;
      previous = current;
    }
    return previous[needle.length] <= maxDistance;
  };

  // @doc-function wordMatchesTerm
  // @doc-purpose Prueft ein einzelnes Wort auf Teilstring-, unscharfen oder tippfehlertoleranten Treffer.
  // @doc-param word Normalisiertes Wort aus der Zelle.
  // @doc-param term Normalisierter Suchbegriff.
  // @doc-return true, wenn das Wort als Treffer gilt.
  const wordMatchesTerm = (word, term) => {
    if (!word || !term) return false;
    if (word.indexOf(term) !== -1) return true;
    if (term.length >= 3 && isSubsequenceMatch(term, word)) return true;
    if (term.length >= 4 && isWithinEditDistance(word, term, 1)) return true;
    return false;
  };

  const textMatchesTerm = (haystack, term) => {
    if (!term) return true;
    if (!haystack) return false;
    if (haystack.indexOf(term) !== -1) return true;
    return haystack.split(' ').some((word) => wordMatchesTerm(word, term));
  };

  const collectSearchText = (cell) => {
    const parts = [];
    const walk = (node) => {
      if (node.nodeType === 3) {
        if (node.nodeValue) parts.push(node.nodeValue);
        return;
      }
      if (node.nodeType !== 1) return;
      if (node.matches(SEARCH_SKIP_SELECTOR)) return;
      Array.from(node.childNodes).forEach(walk);
    };
    Array.from(cell.childNodes).forEach(walk);
    return normalizeSearchText(parts.join(' '));
  };

  const clearSearchHighlights = (root) => {
    const marks = Array.from(root.querySelectorAll(`mark.${SEARCH_HIT_CLASS}`));
    if (!marks.length) return;
    marks.forEach((mark) => {
      const parent = mark.parentNode;
      if (!parent) return;
      parent.replaceChild(document.createTextNode(mark.textContent || ''), mark);
      parent.normalize();
    });
  };

  const highlightCellTerms = (cell, terms) => {
    if (!terms.length) return;
    const nodes = [];
    const walk = (node) => {
      if (node.nodeType === 3) {
        if (node.nodeValue && node.nodeValue.trim()) nodes.push(node);
        return;
      }
      if (node.nodeType !== 1 || node.tagName === 'MARK') return;
      if (node.matches(SEARCH_SKIP_SELECTOR)) return;
      Array.from(node.childNodes).forEach(walk);
    };
    Array.from(cell.childNodes).forEach(walk);

    nodes.forEach((node) => {
      const text = node.nodeValue || '';
      const lower = text.toLowerCase();
      const ranges = [];
      terms.forEach((term) => {
        let from = 0;
        while (from < lower.length) {
          const index = lower.indexOf(term, from);
          if (index === -1) break;
          ranges.push([index, index + term.length]);
          from = index + term.length;
        }
      });
      if (!ranges.length) return;
      ranges.sort((a, b) => a[0] - b[0]);

      const merged = [];
      ranges.forEach((range) => {
        const last = merged[merged.length - 1];
        if (last && range[0] <= last[1]) {
          last[1] = Math.max(last[1], range[1]);
          return;
        }
        merged.push([range[0], range[1]]);
      });

      const fragment = document.createDocumentFragment();
      let cursor = 0;
      merged.forEach((range) => {
        if (range[0] > cursor) fragment.appendChild(document.createTextNode(text.slice(cursor, range[0])));
        const mark = document.createElement('mark');
        mark.className = SEARCH_HIT_CLASS;
        mark.textContent = text.slice(range[0], range[1]);
        fragment.appendChild(mark);
        cursor = range[1];
      });
      if (cursor < text.length) fragment.appendChild(document.createTextNode(text.slice(cursor)));
      if (node.parentNode) node.parentNode.replaceChild(fragment, node);
    });
  };

  // @doc-function parseSearchQuery
  // @doc-purpose Zerlegt die Eingabe in Suchbegriffe und erkennt Spaltenpraefixe wie team: oder name:.
  // @doc-param raw Rohe Eingabe aus dem Suchfeld.
  // @doc-return Liste aus Begriffen mit optionalem Spaltenalias.
  const parseSearchQuery = (raw) => {
    return normalizeSearchText(raw).split(' ').filter(Boolean).map((token) => {
      const prefix = /^([a-zäöüß][a-zäöüß0-9_-]*):(.+)$/.exec(token);
      if (prefix) return { alias: prefix[1], value: prefix[2] };
      return { alias: '', value: token };
    });
  };

  const getColumnIndexByKey = (table, colKey) => {
    if (!table || !colKey || !table.tHead || !table.tHead.rows || !table.tHead.rows.length) return -1;
    const headerRow = table.tHead.rows[0];
    return Array.from(headerRow.children).findIndex((cell) => cell && cell.dataset && cell.dataset.colKey === colKey);
  };

  const getCellByColKey = (row, colKey) => {
    if (!row || !colKey) return null;
    const table = row.closest('table');
    if (!table) return null;
    const index = getColumnIndexByKey(table, colKey);
    return index >= 0 && row.children[index] ? row.children[index] : null;
  };

  const lockedTableColumnKeys = new Set(['participant_actions']);

  const isLockedTableColumn = (key) => lockedTableColumnKeys.has(String(key || ''));

  const enhanceTable = (table, tableIndex) => {
    // @doc-section data-table-enhancement
    // @doc-purpose Erweitert Tabellen um Filter, Sortierung, Spaltenauswahl und Drag-and-drop.
    // @doc-side-effects Liest und schreibt Tabellenzustand in LocalStorage und veraendert DOM-Struktur.
    const thead = table.tHead;
    const tbody = table.tBodies && table.tBodies.length ? table.tBodies[0] : null;
    if (!thead || !tbody) return;

    const headerRow = thead.rows && thead.rows.length ? thead.rows[0] : null;
    if (!headerRow) return;

    const headers = Array.from(headerRow.querySelectorAll('th'));
    if (!headers.length) return;

    const getCurrentColIndex = (headerEl) => Array.from(headerRow.children).indexOf(headerEl);
    const storageKey = getTableStorageKey(table, tableIndex);
    const state = loadTableState(storageKey);

    const colgroup = ensureColgroup(table, headers.length);

    headers.forEach((th, i) => {
      const key = th.dataset.colKey || `t${tableIndex}_${i}_${slugify(th.textContent) || 'col'}`;
      th.dataset.colKey = key;
      if (!th.dataset.colLabel) {
        th.dataset.colLabel = String(th.textContent || '').trim();
      }
      if (colgroup && colgroup.children[i]) colgroup.children[i].dataset.colKey = key;
      if (isLockedTableColumn(key)) {
        if (state.hiddenColumns && Object.prototype.hasOwnProperty.call(state.hiddenColumns, key)) {
          delete state.hiddenColumns[key];
        }
      }
    });

    // @doc-section table-live-search
    // @doc-purpose Ermoeglicht das schnelle Finden von Eintraegen in langen Listen ueber eine sofort filternde Suche direkt an der Tabelle.
    // @doc-ui-flow table-live-search
    // @doc-ui-step 1 Jede Tabelle erhaelt in ihrer Werkzeugleiste ein Suchfeld mit Trefferzaehler und Loeschknopf.
    // @doc-ui-step 2 Suchbegriffe werden an Leerzeichen getrennt und muessen alle vorkommen; Praefixe wie team: oder name: grenzen die Spalte ein.
    // @doc-ui-step 3 Treffer werden in der Zeile hervorgehoben, unscharfe Treffer und eine Leermeldung ergaenzen die Rueckmeldung.
    // @doc-ui-result Lange Listen lassen sich ohne Serveraufruf auf wenige Zeilen reduzieren.
    const columnAliases = new Map();
    const registerColumnAlias = (alias, index) => {
      const normalized = normalizeSearchText(alias);
      if (!normalized) return;
      if (!columnAliases.has(normalized)) columnAliases.set(normalized, new Set());
      columnAliases.get(normalized).add(index);
    };

    headers.forEach((th, index) => {
      const key = normalizeSearchText(th.dataset.colKey || '');
      const label = normalizeSearchText(th.dataset.colLabel || th.textContent || '');
      registerColumnAlias(key, index);
      registerColumnAlias(label, index);
      registerColumnAlias(slugify(label), index);
      const separator = key.indexOf('_');
      if (separator > -1) registerColumnAlias(key.slice(separator + 1), index);
    });

    // @doc-note Deutsche Kurzformen ergaenzen die Spaltennamen, damit Praefixe wie team: oder name: ohne Nachschlagen funktionieren.
    const aliasShortcuts = {
      name: ['participant_firstname', 'participant_lastname'],
      vorname: ['participant_firstname'],
      nachname: ['participant_lastname'],
      team: ['participant_team'],
      token: ['participant_code'],
      code: ['participant_code'],
      startnummer: ['participant_number'],
      startnr: ['participant_number'],
      nummer: ['participant_number'],
      geschlecht: ['participant_gender'],
      bezahlt: ['participant_paid'],
      volljaehrig: ['participant_adult'],
      anmeldung: ['participant_registered_at'],
    };
    Object.keys(aliasShortcuts).forEach((alias) => {
      aliasShortcuts[alias].forEach((key) => {
        const index = headers.findIndex((th) => th.dataset.colKey === key);
        if (index > -1) registerColumnAlias(alias, index);
      });
    });

    const buildSearchTokens = (raw) => {
      return parseSearchQuery(raw).map((token) => {
        if (!token.alias) return token;
        const indexes = columnAliases.get(token.alias);
        if (!indexes || !indexes.size) {
          return { alias: '', value: `${token.alias}:${token.value}` };
        }
        return { alias: token.alias, value: token.value, indexes: Array.from(indexes) };
      });
    };

    const isSearchableColumn = (index) => {
      const header = headers[index];
      if (!header || header.style.display === 'none') return false;
      const key = header.dataset.colKey || '';
      return !(key && isLockedTableColumn(key));
    };

    const rowMatchesSearch = (row, tokens) => {
      if (!tokens.length) return true;
      const texts = headers.map((header, index) => {
        if (!isSearchableColumn(index)) return '';
        const cell = row.children[index];
        return cell ? collectSearchText(cell) : '';
      });
      return tokens.every((token) => {
        if (token.indexes) {
          return token.indexes.some((index) => textMatchesTerm(texts[index] || '', token.value));
        }
        return texts.some((text) => textMatchesTerm(text, token.value));
      });
    };

    const highlightRowMatches = (row, tokens) => {
      const terms = tokens.filter((token) => token.value);
      if (!terms.length) return;
      headers.forEach((header, index) => {
        if (!isSearchableColumn(index)) return;
        const applicable = terms
          .filter((token) => !token.indexes || token.indexes.indexOf(index) !== -1)
          .map((token) => token.value);
        if (!applicable.length) return;
        const cell = row.children[index];
        if (cell) highlightCellTerms(cell, applicable);
      });
    };

    let filterInput = null;
    let searchCountEl = null;
    let searchEmptyEl = null;
    let searchTimer = null;
    const tableWrap = table.closest('.table-wrap');
    const tableToolsParent = tableWrap ? tableWrap.parentElement : null;
    let tools = null;
    if (tableToolsParent) {
      tools = tableToolsParent.querySelector(`.table-tools[data-table-tools="${tableIndex}"]`);
      if (!tools) {
        tools = document.createElement('div');
        tools.className = 'table-tools';
        tools.setAttribute('data-table-tools', String(tableIndex));
        tableToolsParent.insertBefore(tools, tableWrap);
      }
    }

    // @doc-note Sehr kurze Tabellen erhalten kein eigenes Suchfeld, weil dort nichts zu finden waere.
    if (tools && tbody.rows.length >= 4) {
      const searchField = document.createElement('div');
      searchField.className = 'table-tool-field table-tool-search';
      searchField.setAttribute('data-table-search-wrap', String(tableIndex));

      filterInput = document.createElement('input');
      filterInput.type = 'text';
      filterInput.className = 'table-search-input';
      filterInput.inputMode = 'search';
      filterInput.placeholder = 'Suchen… z. B. name:max team:t1';
      filterInput.setAttribute('data-table-search', String(tableIndex));
      filterInput.setAttribute('autocomplete', 'off');
      filterInput.setAttribute('aria-label', 'Liste durchsuchen');

      const clearButton = document.createElement('button');
      clearButton.type = 'button';
      clearButton.className = 'table-search-clear';
      clearButton.textContent = '×';
      clearButton.setAttribute('aria-label', 'Suche zurücksetzen');
      clearButton.hidden = true;

      searchCountEl = document.createElement('span');
      searchCountEl.className = 'table-search-count';
      searchCountEl.setAttribute('aria-live', 'polite');

      searchField.appendChild(filterInput);
      searchField.appendChild(clearButton);
      searchField.appendChild(searchCountEl);
      tools.insertBefore(searchField, tools.firstChild);

      const syncClearButton = () => {
        clearButton.hidden = !filterInput.value;
      };

      filterInput.addEventListener('input', () => {
        syncClearButton();
        if (searchTimer) window.clearTimeout(searchTimer);
        searchTimer = window.setTimeout(() => {
          searchTimer = null;
          applyFilter();
        }, 140);
      });
      filterInput.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || !filterInput.value) return;
        filterInput.value = '';
        syncClearButton();
        applyFilter();
      });
      clearButton.addEventListener('click', () => {
        filterInput.value = '';
        syncClearButton();
        applyFilter();
        filterInput.focus();
      });
    }

    if (tableToolsParent) {
      searchEmptyEl = document.createElement('p');
      searchEmptyEl.className = 'table-empty-hint';
      searchEmptyEl.setAttribute('data-table-empty-hint', String(tableIndex));
      searchEmptyEl.hidden = true;
      if (tableWrap && tableWrap.parentNode) {
        tableWrap.parentNode.insertBefore(searchEmptyEl, tableWrap.nextSibling);
      } else {
        tableToolsParent.appendChild(searchEmptyEl);
      }
    }

    if (globalTableSearchInput) {
      globalTableSearchInput.addEventListener('input', () => {
        const section = table.closest('.admin-section');
        if (section && section.hidden) return;
        applyFilter();
      });
    }

    headers.forEach((header) => {
      header.classList.add('sortable');
      header.addEventListener('click', () => {
        const isAscending = header.classList.contains('asc');
        const direction = isAscending ? -1 : 1;
        headers.forEach((th) => th.classList.remove('asc', 'desc'));
        header.classList.add(isAscending ? 'desc' : 'asc');

        const rowsArray = Array.from(tbody.querySelectorAll('tr'));
        rowsArray.sort((a, b) => {
          const currentIndex = getCurrentColIndex(header);
          const aText = a.children[currentIndex] ? a.children[currentIndex].textContent : '';
          const bText = b.children[currentIndex] ? b.children[currentIndex].textContent : '';
          const aVal = parseSortValue(aText);
          const bVal = parseSortValue(bText);

          if (typeof aVal === 'string' && typeof bVal === 'string') {
            return aVal.localeCompare(bVal, 'de', { numeric: true }) * direction;
          }
          if (aVal < bVal) return -1 * direction;
          if (aVal > bVal) return 1 * direction;
          return 0;
        });
        rowsArray.forEach((row) => tbody.appendChild(row));
        applyFilter();
      });
    });

    // @doc-function applyFilter
    // @doc-purpose Blendet Zeilen aus und ein, die zu lokaler und globaler Suche passen, und pflegt Trefferzaehler sowie Leermeldung.
    // @doc-side-effects Setzt display der Tabellenzeilen, schreibt Hervorhebungen und aktualisiert die Rueckmeldung.
    const applyFilter = () => {
      const localQuery = filterInput ? filterInput.value : '';
      const globalQuery = globalTableSearchInput ? globalTableSearchInput.value : '';
      const query = `${localQuery} ${globalQuery}`.trim();
      const tokens = [...buildSearchTokens(localQuery), ...buildSearchTokens(globalQuery)];
      const rows = Array.from(tbody.querySelectorAll('tr'));
      let visibleCount = 0;

      rows.forEach((row) => {
        if (rowMatchesSearch(row, tokens)) {
          row.style.display = '';
          visibleCount += 1;
          if (tokens.length) {
            highlightRowMatches(row, tokens);
          } else {
            clearSearchHighlights(row);
          }
          return;
        }
        row.style.display = 'none';
        clearSearchHighlights(row);
      });

      if (searchCountEl) {
        searchCountEl.textContent = query ? `${visibleCount} von ${rows.length}` : '';
      }
      if (searchEmptyEl) {
        const isEmpty = Boolean(query) && visibleCount === 0;
        searchEmptyEl.hidden = !isEmpty;
        if (isEmpty) searchEmptyEl.textContent = `Keine Treffer für „${query}“.`;
      }
    };

    const applyColumnVisibility = () => {
      headers.forEach((header) => {
        const key = header.dataset.colKey || '';
        const hidden = isLockedTableColumn(key) ? false : Boolean(key && state.hiddenColumns && state.hiddenColumns[key]);
        const currentIndex = getCurrentColIndex(header);
        const colEl = colgroup && currentIndex >= 0 ? colgroup.children[currentIndex] : null;

        header.style.display = hidden ? 'none' : '';
        if (colEl) colEl.style.display = hidden ? 'none' : '';

        Array.from(tbody.querySelectorAll('tr')).forEach((row) => {
          if (currentIndex >= 0 && row.children[currentIndex]) {
            row.children[currentIndex].style.display = hidden ? 'none' : '';
          }
        });
      });
      applyFilter();
    };

    if (tools && !tools.querySelector(`details[data-table-column-picker="${tableIndex}"]`)) {
      const picker = document.createElement('details');
      picker.className = 'table-column-picker';
      picker.setAttribute('data-table-column-picker', String(tableIndex));

      const summary = document.createElement('summary');
      summary.textContent = 'Spalten';
      picker.appendChild(summary);

      const options = document.createElement('div');
      options.className = 'table-column-options';

      headers.forEach((header) => {
        const key = header.dataset.colKey || '';
        if (isLockedTableColumn(key)) return;
        const optionLabel = document.createElement('label');
        optionLabel.className = 'table-column-option';

        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.checked = !(key && state.hiddenColumns && state.hiddenColumns[key]);
        checkbox.setAttribute('data-col-toggle', key);

        checkbox.addEventListener('change', () => {
          if (!key) return;
          state.hiddenColumns = state.hiddenColumns || {};
          if (checkbox.checked) {
            delete state.hiddenColumns[key];
          } else {
            state.hiddenColumns[key] = true;
          }
          saveTableState(storageKey, state);
          applyColumnVisibility();
        });

        const optionText = document.createElement('span');
        optionText.textContent = header.dataset.colLabel || String(header.textContent || '').trim() || 'Spalte';

        optionLabel.appendChild(checkbox);
        optionLabel.appendChild(optionText);
        options.appendChild(optionLabel);
      });

      picker.appendChild(options);
      tools.appendChild(picker);
    }

    let draggedIndex = -1;
    headers.forEach((th) => {
      th.setAttribute('draggable', 'true');
      th.addEventListener('dragstart', (e) => {
        draggedIndex = getCurrentColIndex(th);
        e.dataTransfer.effectAllowed = 'move';
        e.dataTransfer.setData('text/plain', '');
      });
      th.addEventListener('dragover', (e) => {
        e.preventDefault();
        e.dataTransfer.dropEffect = 'move';
      });
      th.addEventListener('drop', (e) => {
        e.preventDefault();
        const targetIndex = getCurrentColIndex(th);
        if (draggedIndex === -1 || draggedIndex === targetIndex) return;

        const sourceIndex = draggedIndex;
        const sourceHeader = headerRow.children[sourceIndex];
        if (!sourceHeader) return;

        if (sourceIndex < targetIndex) {
          th.after(sourceHeader);
        } else {
          th.before(sourceHeader);
        }

        if (colgroup) {
          const sourceCol = colgroup.children[sourceIndex];
          const targetCol = colgroup.children[targetIndex];
          if (sourceCol && targetCol) {
            if (sourceIndex < targetIndex) {
              targetCol.after(sourceCol);
            } else {
              targetCol.before(sourceCol);
            }
          }
        }

        const rows = Array.from(tbody.querySelectorAll('tr'));
        rows.forEach((row) => {
          const sourceCell = row.children[sourceIndex];
          const targetCell = row.children[targetIndex];
          if (!sourceCell || !targetCell) return;
          if (sourceIndex < targetIndex) {
            targetCell.after(sourceCell);
          } else {
            targetCell.before(sourceCell);
          }
        });
      });
    });

    applyColumnVisibility();
    applyFilter();
  };

  tables.forEach((t, i) => enhanceTable(t, i));

  // @doc-note ARCH-04: Die Admin-Navigation wird zentral in admin.js verdrahtet
  //           (adminSections/adminNavButtons/appNav-popstate). Ein zweiter Handler hier
  //           haette jeden Klick doppelt ausgeloest und wurde daher entfernt.

  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
  const teamManageOverlay = document.getElementById('modal_team_manage');
  const teamManageNameEl = document.getElementById('team_manage_name');
  const teamManageMsg = document.getElementById('team_manage_msg');
  const teamMembersList = document.getElementById('team_members_list');
  const teamUnassignedSelect = document.getElementById('team_unassigned_select');
  const teamUnassignedAddBtn = document.getElementById('team_unassigned_add');
  const teamSearchInput = document.getElementById('team_member_search');
  const teamSearchList = document.getElementById('team_search_list');
  const teamManageRenameBtn = document.getElementById('team_manage_rename');
  const teamManageDeleteBtn = document.getElementById('team_manage_delete');

  if (
    teamManageOverlay &&
    teamManageNameEl &&
    teamMembersList &&
    teamSearchInput &&
    teamSearchList &&
    teamUnassignedSelect &&
    teamUnassignedAddBtn &&
    teamManageRenameBtn &&
    teamManageDeleteBtn
  ) {
    // @doc-section team-management
    // @doc-purpose Verwaltet Teammitglieder in einem Modal und verbindet Suche, Zuordnung und Entfernen per AJAX.
    // @doc-ui-flow team-management
    // @doc-ui-step 1 Nutzer oeffnet Team verwalten an einer Team-Zeile.
    // @doc-ui-step 2 Das Modal laedt aktuelle Mitglieder und unzugeordnete Teilnehmer.
    // @doc-ui-step 3 Suche und Buttons aendern die Teamzuordnung ohne Vollreload.
    // @doc-ui-result Teamlisten bleiben waehrend der Bearbeitung aktuell sichtbar.
    let activeTeam = '';
    let searchTimer = null;
    let lastSearch = '';

    // @doc-note SEC-08: Ausgabe ueber DOM-API statt innerHTML, damit keine ungefilterten Werte als Markup landen.
    const setMsg = (text) => {
      if (!teamManageMsg) return;
      teamManageMsg.replaceChildren();
      const message = (text == null ? '' : String(text)).trim();
      if (message === '') return;
      const box = document.createElement('div');
      box.className = 'alert alert-error';
      const label = document.createElement('strong');
      label.textContent = 'Fehler:';
      box.appendChild(label);
      box.appendChild(document.createTextNode(' ' + message));
      teamManageMsg.appendChild(box);
    };

    const setUnassignedLoading = () => {
      teamUnassignedSelect.disabled = true;
      teamUnassignedSelect.innerHTML = '<option value="" selected>— Laden… —</option>';
      teamUnassignedAddBtn.disabled = true;
    };

    const renderUnassigned = (participants) => {
      if (!Array.isArray(participants) || participants.length === 0) {
        teamUnassignedSelect.disabled = true;
        teamUnassignedSelect.innerHTML = '<option value="" selected>— Keine Teilnehmer ohne Team —</option>';
        teamUnassignedAddBtn.disabled = true;
        return;
      }

      const options = [
        `<option value="" selected disabled hidden>— auswählen (${participants.length}) —</option>`,
      ];
      participants.forEach((p) => {
        const name = `${p.nachname || ''} ${p.vorname || ''}`.trim();
        const code = p.code ? ` (${p.code})` : '';
        options.push(`<option value="${escapeHtml(p.id)}">${escapeHtml(name || '—')}${escapeHtml(code)}</option>`);
      });
      teamUnassignedSelect.innerHTML = options.join('');
      teamUnassignedSelect.disabled = false;
      teamUnassignedAddBtn.disabled = true;
    };

    const renderMembers = (members) => {
      if (!Array.isArray(members) || members.length === 0) {
        teamMembersList.innerHTML = '—';
        return;
      }
      teamMembersList.innerHTML = members
        .map((m) => {
          const name = `${m.nachname || ''} ${m.vorname || ''}`.trim();
          const code = m.code ? `(${m.code})` : '';
          return `
            <div class="team-member-row">
              <div class="team-member-main">
                <div class="team-member-name">${escapeHtml(name || '—')}</div>
                <div class="hint u-ellipsis">${escapeHtml(code)}</div>
              </div>
              <button type="button" class="btn btn-secondary team-member-remove u-nowrap" data-id="${escapeHtml(m.id)}">Entfernen</button>
            </div>
          `;
        })
        .join('');
    };

    const renderSearchResults = (results) => {
      if (!Array.isArray(results) || results.length === 0) {
        teamSearchList.innerHTML = '—';
        return;
      }
      teamSearchList.innerHTML = results
        .map((p) => {
          const name = `${p.nachname || ''} ${p.vorname || ''}`.trim();
          const team = p.teamname ? String(p.teamname) : '';
          const disabled = team === activeTeam ? 'disabled' : '';
          const badge = team === '' ? '' : `<span class="badge badge-yellow u-ml-8">${escapeHtml(team)}</span>`;
          return `
            <div class="team-member-row">
              <div class="team-member-main">
                <div class="team-member-name">${escapeHtml(name || '—')}${badge}</div>
                <div class="hint u-ellipsis">${escapeHtml(p.code || '')}</div>
              </div>
              <button type="button" class="btn btn-primary team-member-add u-nowrap" data-id="${escapeHtml(p.id)}" ${disabled}>Hinzufügen</button>
            </div>
          `;
        })
        .join('');
    };

    const loadMembers = async () => {
      if (!activeTeam) return;
      setMsg('');
      try {
        const { ok, data } = await appFetchJson(`admin.php?ajax_action=team_members&team=${encodeURIComponent(activeTeam)}`);
        if (!ok || !data || !data.success) {
          setMsg(data?.error || 'Teammitglieder konnten nicht geladen werden.');
          return;
        }
        renderMembers(data.data || []);
      } catch {
        setMsg('Teammitglieder konnten nicht geladen werden.');
      }
    };

    const loadUnassigned = async () => {
      setUnassignedLoading();
      try {
        const { ok, data } = await appFetchJson('admin.php?ajax_action=unassigned_participants');
        if (!ok || !data || !data.success) {
          renderUnassigned([]);
          setMsg(data?.error || 'Teilnehmer ohne Team konnten nicht geladen werden.');
          return;
        }
        renderUnassigned(data.data || []);
      } catch {
        renderUnassigned([]);
        setMsg('Teilnehmer ohne Team konnten nicht geladen werden.');
      }
    };

    const doSearch = async (q) => {
      const trimmed = String(q || '').trim();
      if (trimmed === '') {
        teamSearchList.innerHTML = '—';
        return;
      }
      lastSearch = trimmed;
      try {
        const { ok, data } = await appFetchJson(`admin.php?ajax_action=participant_search&q=${encodeURIComponent(trimmed)}`);
        if (!ok || !data || !data.success) {
          renderSearchResults([]);
          return;
        }
        if (lastSearch !== trimmed) return;
        renderSearchResults(data.data || []);
      } catch {
        renderSearchResults([]);
      }
    };

    const setMemberTeam = async (participantId, teamname) => {
      setMsg('');
      const body = new URLSearchParams();
      body.set('ajax_action', 'team_set_member');
      body.set('csrf_token', csrfToken);
      body.set('participant_id', String(participantId));
      body.set('teamname', teamname || '');
      try {
        const { ok, data } = await appFetchJson('admin.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
          body: body.toString(),
        });
        if (!ok || !data || !data.success) {
          setMsg(data?.error || 'Änderung konnte nicht gespeichert werden.');
          return;
        }
        await loadMembers();
        await loadUnassigned();
        await doSearch(teamSearchInput.value);
      } catch {
        setMsg('Änderung konnte nicht gespeichert werden.');
      }
    };

    const renameTeam = async (oldTeam) => {
      if (!oldTeam) return;
      const next = prompt('Neuer Teamname:', oldTeam);
      if (next === null) return;
      const newTeam = String(next).trim();
      if (newTeam === '' || newTeam === oldTeam) return;
      const body = new URLSearchParams();
      body.set('ajax_action', 'team_rename');
      body.set('csrf_token', csrfToken);
      body.set('old_teamname', oldTeam);
      body.set('new_teamname', newTeam);
      try {
        const { ok, data } = await appFetchJson('admin.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
          body: body.toString(),
        });
        if (!ok || !data || !data.success) {
          alert(data?.error || 'Team konnte nicht umbenannt werden.');
          return;
        }
        location.reload();
      } catch {
        alert('Team konnte nicht umbenannt werden.');
      }
    };

    const deleteTeam = async (team) => {
      if (!team) return;
      const ok = confirm(`Team "${team}" wirklich löschen?\n\nAlle Mitglieder werden aus dem Team entfernt.`);
      if (!ok) return;
      const body = new URLSearchParams();
      body.set('ajax_action', 'team_delete');
      body.set('csrf_token', csrfToken);
      body.set('teamname', team);
      try {
        const { ok, data } = await appFetchJson('admin.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
          body: body.toString(),
        });
        if (!ok || !data || !data.success) {
          alert(data?.error || 'Team konnte nicht gelöscht werden.');
          return;
        }
        location.reload();
      } catch {
        alert('Team konnte nicht gelöscht werden.');
      }
    };

    document.addEventListener('click', (e) => {
      const btn = e.target.closest('.btn-team-manage');
      if (!btn) return;
      const team = btn.getAttribute('data-team') || '';
      if (!team) return;
      activeTeam = team;
      teamManageNameEl.textContent = team;
      setUnassignedLoading();
      teamSearchInput.value = '';
      teamSearchList.innerHTML = '—';
      teamMembersList.innerHTML = '—';
      setMsg('');
      openModal(teamManageOverlay);
      teamSearchInput.focus();
      loadMembers();
      loadUnassigned();
    });

    teamManageRenameBtn.addEventListener('click', async () => {
      await renameTeam(activeTeam);
    });

    teamManageDeleteBtn.addEventListener('click', async () => {
      await deleteTeam(activeTeam);
    });

    teamMembersList.addEventListener('click', (e) => {
      const btn = e.target.closest('.team-member-remove');
      if (!btn) return;
      const id = parseInt(btn.getAttribute('data-id') || '0', 10);
      if (!id) return;
      setMemberTeam(id, '');
    });

    teamUnassignedSelect.addEventListener('change', () => {
      const id = parseInt(teamUnassignedSelect.value || '0', 10);
      teamUnassignedAddBtn.disabled = !id;
    });

    teamUnassignedAddBtn.addEventListener('click', () => {
      const id = parseInt(teamUnassignedSelect.value || '0', 10);
      if (!id) return;
      setMemberTeam(id, activeTeam);
    });

    teamSearchList.addEventListener('click', (e) => {
      const btn = e.target.closest('.team-member-add');
      if (!btn) return;
      const id = parseInt(btn.getAttribute('data-id') || '0', 10);
      if (!id) return;
      setMemberTeam(id, activeTeam);
    });

    teamSearchInput.addEventListener('input', () => {
      if (searchTimer) clearTimeout(searchTimer);
      searchTimer = setTimeout(() => doSearch(teamSearchInput.value), 250);
    });
  }

  const auditTbody = document.getElementById('audit_tbody');
  const auditReloadBtn = document.getElementById('audit_reload');
  const auditMoreBtn = document.getElementById('audit_more');
  const auditClearTableBtn = document.getElementById('audit_clear_table');
  const auditClearAllBtn = document.getElementById('audit_clear_all');
  const auditStatus = document.getElementById('audit_status');
  const auditTableSel = document.getElementById('audit_table');
  const auditActionSel = document.getElementById('audit_action');
  const auditUserInput = document.getElementById('audit_user');
  const auditQInput = document.getElementById('audit_q');
  const auditFromInput = document.getElementById('audit_from');
  const auditToInput = document.getElementById('audit_to');
  const auditAuto = document.getElementById('audit_auto');

  const auditModalTitle = document.getElementById('modal_audit_title');
  const auditMeta = document.getElementById('audit_meta');
  const auditChanged = document.getElementById('audit_changed');
  const auditOld = document.getElementById('audit_old');
  const auditNew = document.getElementById('audit_new');
  const auditModalOpenBtn = document.getElementById('audit_modal_open');

  if (auditTbody && auditReloadBtn && auditMoreBtn) {
    // @doc-section audit-log
    // @doc-purpose Laedt, filtert, erweitert und loescht Audit-Eintraege in der Admin-Oberflaeche.
    // @doc-ui-flow audit-inspection
    // @doc-ui-step 1 Nutzer setzt Filter oder klickt auf Neu laden.
    // @doc-ui-step 2 Das Skript holt Auditdaten als JSON und rendert Tabellen- sowie Detailansicht.
    // @doc-ui-result Aenderungen an Datensaetzen koennen nachvollzogen und bei Bedarf bereinigt werden.
    const AUDIT_COLS = 8;
    let loading = false;
    let beforeId = null;
    let loadedCount = 0;
    let autoTimer = null;

    const setStatus = (text) => {
      if (!auditStatus) return;
      auditStatus.textContent = text;
    };

    const parseJsonMaybe = (val) => {
      if (val === null || val === undefined) return null;
      const s = String(val).trim();
      if (s === '' || s === 'null') return null;
      try {
        return JSON.parse(s);
      } catch {
        return null;
      }
    };

    const prettyJson = (objOrString) => {
      const obj = typeof objOrString === 'string' ? parseJsonMaybe(objOrString) : objOrString;
      if (obj === null) return '—';
      try {
        return JSON.stringify(obj, null, 2);
      } catch {
        return String(objOrString ?? '—');
      }
    };

    const formatTime = (occurredAt) => {
      if (!occurredAt) return '—';
      const d = new Date(String(occurredAt).replace(' ', 'T'));
      if (Number.isNaN(d.getTime())) return String(occurredAt);
      return d.toLocaleString('de-DE', {
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
      });
    };

    const shallowDiffKeys = (oldObj, newObj) => {
      const o = oldObj && typeof oldObj === 'object' ? oldObj : null;
      const n = newObj && typeof newObj === 'object' ? newObj : null;
      if (!o && !n) return [];
      const keys = new Set([...(o ? Object.keys(o) : []), ...(n ? Object.keys(n) : [])]);
      const changed = [];
      for (const k of keys) {
        const ov = o ? o[k] : undefined;
        const nv = n ? n[k] : undefined;
        if (JSON.stringify(ov) !== JSON.stringify(nv)) changed.push(k);
      }
      changed.sort((a, b) => a.localeCompare(b, 'de'));
      return changed;
    };

    const valuePreview = (val, maxLen = 180) => {
      if (val === undefined) return { text: '—', title: '' };
      if (val === null) return { text: 'null', title: '' };
      if (typeof val === 'string') {
        const t = val;
        if (t.length <= maxLen) return { text: t === '' ? '""' : t, title: '' };
        return { text: t.slice(0, maxLen) + '…', title: t };
      }
      if (typeof val === 'number' || typeof val === 'boolean') {
        return { text: String(val), title: '' };
      }
      try {
        const t = JSON.stringify(val);
        if (t.length <= maxLen) return { text: t, title: '' };
        return { text: t.slice(0, maxLen) + '…', title: t };
      } catch {
        const t = String(val);
        if (t.length <= maxLen) return { text: t, title: '' };
        return { text: t.slice(0, maxLen) + '…', title: t };
      }
    };

    const renderDiffTable = (action, oldObj, newObj) => {
      const a = String(action || '').toUpperCase();
      const o = oldObj && typeof oldObj === 'object' ? oldObj : null;
      const n = newObj && typeof newObj === 'object' ? newObj : null;

      let keys = [];
      if (a === 'UPDATE') {
        keys = shallowDiffKeys(o, n);
      } else if (a === 'INSERT') {
        keys = n ? Object.keys(n) : [];
      } else if (a === 'DELETE') {
        keys = o ? Object.keys(o) : [];
      }
      keys = Array.from(new Set(keys)).sort((x, y) => String(x).localeCompare(String(y), 'de'));

      if (keys.length === 0) {
        return '<div>—</div>';
      }

      const headOld = a === 'INSERT' ? 'Alt' : 'Alt';
      const headNew = a === 'DELETE' ? 'Neu' : 'Neu';

      const rowsHtml = keys
        .map((k) => {
          const ov = o ? o[k] : undefined;
          const nv = n ? n[k] : undefined;
          const same = JSON.stringify(ov) === JSON.stringify(nv);
          const oldP = valuePreview(ov);
          const newP = valuePreview(nv);

          const oldTitle = oldP.title ? ` title="${escapeHtml(oldP.title)}"` : '';
          const newTitle = newP.title ? ` title="${escapeHtml(newP.title)}"` : '';

          const oldClass = `audit-diff-val audit-diff-old${a === 'INSERT' ? ' audit-diff-empty' : ''}${!same && a === 'UPDATE' ? ' audit-diff-changed' : ''}`;
          const newClass = `audit-diff-val audit-diff-new${a === 'DELETE' ? ' audit-diff-empty' : ''}${!same && a === 'UPDATE' ? ' audit-diff-changed' : ''}`;

          return `
            <tr>
              <td class="audit-diff-key"><strong>${escapeHtml(k)}</strong></td>
              <td class="${oldClass}"${oldTitle}>${escapeHtml(oldP.text)}</td>
              <td class="${newClass}"${newTitle}>${escapeHtml(newP.text)}</td>
            </tr>
          `;
        })
        .join('');

      return `
        <div class="table-wrap audit-diff-wrap">
          <table class="audit-diff">
            <thead>
              <tr>
                <th>Feld</th>
                <th>${headOld}</th>
                <th>${headNew}</th>
              </tr>
            </thead>
            <tbody>
              ${rowsHtml}
            </tbody>
          </table>
        </div>
      `;
    };

    const actionBadge = (action) => {
      const a = String(action || '').toUpperCase();
      if (a === 'INSERT') return '<span class="badge badge-green">INSERT</span>';
      if (a === 'UPDATE') return '<span class="badge badge-yellow">UPDATE</span>';
      if (a === 'DELETE') return '<span class="badge badge-red">DELETE</span>';
      return `<span class="badge">${escapeHtml(a || '—')}</span>`;
    };

    const buildParams = () => {
      const p = new URLSearchParams();
      p.set('ajax_action', 'audit_log');
      p.set('limit', '50');
      if (auditTableSel && auditTableSel.value) p.set('table', auditTableSel.value);
      if (auditActionSel && auditActionSel.value) p.set('action', auditActionSel.value);
      if (auditUserInput && auditUserInput.value.trim() !== '') p.set('user', auditUserInput.value.trim());
      if (auditQInput && auditQInput.value.trim() !== '') p.set('q', auditQInput.value.trim());
      if (auditFromInput && auditFromInput.value) p.set('from', auditFromInput.value);
      if (auditToInput && auditToInput.value) p.set('to', auditToInput.value);
      if (beforeId !== null) p.set('before_id', String(beforeId));
      return p;
    };

    const clearTable = () => {
      auditTbody.innerHTML = '';
      loadedCount = 0;
    };

    const renderPlaceholder = (text) => {
      auditTbody.innerHTML = `<tr><td colspan="${AUDIT_COLS}" class="muted">${escapeHtml(text)}</td></tr>`;
    };

    const renderRows = (rows, mode) => {
      const fragment = document.createDocumentFragment();
      rows.forEach((row) => {
        const oldObj = parseJsonMaybe(row.old_data);
        const newObj = parseJsonMaybe(row.new_data);
        const changed = row.action === 'UPDATE' ? shallowDiffKeys(oldObj, newObj) : [];
        const changedPreview =
          row.action === 'UPDATE'
            ? (changed.length ? `${changed.slice(0, 6).join(', ')}${changed.length > 6 ? ` (+${changed.length - 6})` : ''}` : '—')
            : row.action === 'INSERT'
              ? 'neu'
              : row.action === 'DELETE'
                ? 'gelöscht'
                : '—';

        const tr = document.createElement('tr');
        tr.innerHTML = `
          <td>${escapeHtml(formatTime(row.occurred_at))}</td>
          <td>${escapeHtml(row.table_name || '—')}</td>
          <td>${actionBadge(row.action)}</td>
          <td>${escapeHtml(row.row_pk || '—')}</td>
          <td>${escapeHtml(row.username || '—')}${row.role ? ` <span class="muted">(${escapeHtml(row.role)})</span>` : ''}</td>
          <td>${escapeHtml(changedPreview)}</td>
          <td><button type="button" class="link-btn audit-details" data-audit-id="${escapeHtml(row.id)}">Details</button></td>
          <td><button type="button" class="link-btn audit-delete" data-audit-id="${escapeHtml(row.id)}">Löschen</button></td>
        `;
        tr.dataset.auditRow = JSON.stringify({
          id: row.id,
          occurred_at: row.occurred_at,
          table_name: row.table_name,
          action: row.action,
          row_pk: row.row_pk,
          username: row.username,
          role: row.role,
          old_data: row.old_data,
          new_data: row.new_data,
        });
        fragment.appendChild(tr);
      });

      if (mode === 'replace') {
        auditTbody.innerHTML = '';
      }
      auditTbody.appendChild(fragment);
      loadedCount += rows.length;
    };

    const deleteAuditEntry = async (id, tr, rowObj) => {
      if (!csrfToken) {
        setStatus('Sicherheitsprüfung fehlgeschlagen.');
        return;
      }
      const info = `${rowObj?.action || '—'} · ${rowObj?.table_name || '—'} · PK ${rowObj?.row_pk || '—'}`;
      if (!window.confirm(`Audit-Eintrag wirklich löschen?\n${info}`)) return;

      try {
        setStatus('Lösche …');
        const body = new URLSearchParams();
        body.set('ajax_action', 'audit_delete');
        body.set('id', String(id));
        body.set('csrf_token', csrfToken);

        const { ok, data } = await appFetchJson('admin.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
          body,
        });
        if (!ok || !data || !data.success) {
          setStatus(data?.error || 'Eintrag konnte nicht gelöscht werden.');
          return;
        }

        tr.remove();
        loadedCount = Math.max(0, loadedCount - 1);
        if (loadedCount === 0) {
          renderPlaceholder('Keine Einträge gefunden.');
          setStatus('0 Einträge');
          return;
        }
        const refreshed = new Date().toLocaleTimeString('de-DE');
        setStatus(`${loadedCount} Einträge · aktualisiert ${refreshed}`);
      } catch {
        setStatus('Eintrag konnte nicht gelöscht werden (Netzwerkfehler).');
      }
    };

    const openDetails = (rowObj) => {
      if (!auditModalOpenBtn) return;
      if (auditModalTitle) {
        auditModalTitle.textContent = `${rowObj.action || '—'} · ${rowObj.table_name || '—'} · PK ${rowObj.row_pk || '—'}`;
      }

      const oldObj = parseJsonMaybe(rowObj.old_data);
      const newObj = parseJsonMaybe(rowObj.new_data);

      if (auditMeta) {
        const metaItems = [
          { k: 'Zeit', v: formatTime(rowObj.occurred_at) },
          { k: 'User', v: `${rowObj.username || '—'}${rowObj.role ? ` (${rowObj.role})` : ''}` },
          { k: 'Tabelle', v: rowObj.table_name || '—' },
          { k: 'PK', v: rowObj.row_pk || '—' },
        ];
        auditMeta.innerHTML = metaItems
          .map((it) => `<div><strong>${escapeHtml(it.k)}:</strong> ${escapeHtml(it.v)}</div>`)
          .join('');
      }

      if (auditChanged) {
        auditChanged.innerHTML = renderDiffTable(rowObj.action, oldObj, newObj);
      }

      if (auditOld) auditOld.textContent = prettyJson(rowObj.old_data);
      if (auditNew) auditNew.textContent = prettyJson(rowObj.new_data);

      auditModalOpenBtn.click();
    };

    const loadAudit = async ({ reset }) => {
      if (loading) return;
      loading = true;
      auditReloadBtn.disabled = true;
      auditMoreBtn.disabled = true;

      if (reset) {
        beforeId = null;
        clearTable();
        renderPlaceholder('Lade …');
      } else if (!beforeId) {
        loading = false;
        auditReloadBtn.disabled = false;
        auditMoreBtn.disabled = false;
        return;
      }

      try {
        setStatus('Lade …');
        const p = buildParams();
        const { ok, data } = await appFetchJson(`admin.php?${p.toString()}`, {
          headers: { Accept: 'application/json' },
        });
        if (!ok || !data || !data.success) {
          renderPlaceholder(data && data.error ? data.error : 'Audit Log konnte nicht geladen werden.');
          setStatus('');
          return;
        }

        const rows = Array.isArray(data.rows) ? data.rows : [];
        if (reset) {
          auditTbody.innerHTML = '';
        }

        if (rows.length === 0 && loadedCount === 0) {
          renderPlaceholder('Keine Einträge gefunden.');
          setStatus('0 Einträge');
          return;
        }

        renderRows(rows, reset ? 'replace' : 'append');

        const lastRow = rows.length ? rows[rows.length - 1] : null;
        if (lastRow && lastRow.id) {
          beforeId = String(lastRow.id);
        }

        auditMoreBtn.disabled = !data.has_more;
        auditReloadBtn.disabled = false;
        const refreshed = data.server_time ? new Date(data.server_time).toLocaleTimeString('de-DE') : '';
        setStatus(`${loadedCount} Einträge · aktualisiert ${refreshed}`);
      } catch {
        renderPlaceholder('Audit Log konnte nicht geladen werden (Netzwerkfehler).');
        setStatus('');
      } finally {
        loading = false;
        auditReloadBtn.disabled = false;
        if (!auditMoreBtn.disabled) auditMoreBtn.disabled = false;
      }
    };

    const debounce = (fn, ms) => {
      let t = null;
      return (...args) => {
        if (t) window.clearTimeout(t);
        t = window.setTimeout(() => fn(...args), ms);
      };
    };

    auditTbody.addEventListener('click', (e) => {
      const delBtn = e.target.closest('.audit-delete');
      if (delBtn) {
        const tr = delBtn.closest('tr');
        if (!tr) return;
        const raw = tr.dataset.auditRow;
        if (!raw) return;
        try {
          const obj = JSON.parse(raw);
          const id = parseInt(String(obj.id || '0'), 10);
          if (!id) return;
          deleteAuditEntry(id, tr, obj);
        } catch {
        }
        return;
      }

      const btn = e.target.closest('.audit-details');
      if (!btn) return;
      const tr = btn.closest('tr');
      if (!tr) return;
      const raw = tr.dataset.auditRow;
      if (!raw) return;
      try {
        const obj = JSON.parse(raw);
        openDetails(obj);
      } catch {
      }
    });

    auditReloadBtn.addEventListener('click', () => loadAudit({ reset: true }));
    auditMoreBtn.addEventListener('click', () => loadAudit({ reset: false }));

    const updateClearButtons = () => {
      if (auditClearTableBtn) {
        auditClearTableBtn.disabled = !auditTableSel || auditTableSel.value === 'all';
      }
    };

    if (auditClearTableBtn) {
      auditClearTableBtn.addEventListener('click', async () => {
        if (!auditTableSel || auditTableSel.value === 'all') return;
        if (!csrfToken) {
          setStatus('Sicherheitsprüfung fehlgeschlagen.');
          return;
        }
        const tableName = auditTableSel.value;
        if (!window.confirm(`Audit-Logs für Tabelle "${tableName}" wirklich leeren?`)) return;
        try {
          setStatus('Lösche …');
          const body = new URLSearchParams();
          body.set('ajax_action', 'audit_clear_table');
          body.set('table_name', tableName);
          body.set('csrf_token', csrfToken);
          const { ok, data } = await appFetchJson('admin.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
            body,
          });
          if (!ok || !data || !data.success) {
            setStatus(data?.error || 'Logs konnten nicht gelöscht werden.');
            return;
          }
          await loadAudit({ reset: true });
        } catch {
          setStatus('Logs konnten nicht gelöscht werden (Netzwerkfehler).');
        }
      });
    }

    if (auditClearAllBtn) {
      auditClearAllBtn.addEventListener('click', async () => {
        if (!csrfToken) {
          setStatus('Sicherheitsprüfung fehlgeschlagen.');
          return;
        }
        if (!window.confirm('Wirklich alle Audit-Logs global löschen?')) return;
        try {
          setStatus('Lösche …');
          const body = new URLSearchParams();
          body.set('ajax_action', 'audit_clear_all');
          body.set('csrf_token', csrfToken);
          const { ok, data } = await appFetchJson('admin.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'application/json' },
            body,
          });
          if (!ok || !data || !data.success) {
            setStatus(data?.error || 'Logs konnten nicht gelöscht werden.');
            return;
          }
          await loadAudit({ reset: true });
        } catch {
          setStatus('Logs konnten nicht gelöscht werden (Netzwerkfehler).');
        }
      });
    }

    const onFilterChanged = debounce(() => loadAudit({ reset: true }), 250);
    [auditTableSel, auditActionSel, auditFromInput, auditToInput].forEach((el) => {
      if (!el) return;
      el.addEventListener('change', () => loadAudit({ reset: true }));
    });
    [auditUserInput, auditQInput].forEach((el) => {
      if (!el) return;
      el.addEventListener('input', onFilterChanged);
    });

    if (auditTableSel) {
      auditTableSel.addEventListener('change', updateClearButtons);
    }
    updateClearButtons();

    if (auditAuto) {
      const stopAuto = () => {
        if (autoTimer) window.clearInterval(autoTimer);
        autoTimer = null;
      };
      const startAuto = () => {
        stopAuto();
        autoTimer = window.setInterval(() => loadAudit({ reset: true }), 8000);
      };
      auditAuto.addEventListener('change', () => {
        if (auditAuto.checked) startAuto();
        else stopAuto();
      });
      window.addEventListener('beforeunload', stopAuto);
    }

    loadAudit({ reset: true });
  }
});
