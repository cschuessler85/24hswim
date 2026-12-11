/**
 * @doc-file
 * @doc-id live_web.assets.admin
 * @doc-kind frontend-controller
 * @doc-purpose Steuert Kasseninteraktion, QR-Scan, Suchtrefferaufbau und Zahlungsaktionen der Admin-Oberflaeche.
 * @doc-entry Browser laedt das Skript aus live_app/admin.php (nach assets/app.js).
 * @doc-input DOM-Elemente, data-Attribute (can-pay/can-change-num), meta[name=csrf-token] und window.appFetchJson.
 * @doc-output Interaktive Kassen-, Tabellen- und Modal-Ablaeufe.
 * @doc-side-effects Sendet HTTP-Requests an AJAX-Endpunkte und aktualisiert DOM-Bereiche.
 */

// @doc-section cashier-client
// @doc-purpose Steuert Kasseninteraktion, QR-Scan, Suchtrefferaufbau und Zahlungsaktionen im eingebetteten Admin-Skript.
document.addEventListener('DOMContentLoaded', () => {
  // @doc-note Alle Theme-Toggle-Buttons (Login-Panel und eingeloggter Bereich) werden ueber ein
  //           Datenattribut gebündelt, damit keine doppelte ID mehr noetig ist und alle Buttons synchron bleiben.
  const themeToggleBtns = Array.from(document.querySelectorAll('[data-theme-toggle]'));
  const themeKey = 'admin_theme';
  const adminShell = document.getElementById('admin_page_shell');
  const adminSidebar = document.getElementById('admin_page_sidebar');
  const adminMobileMenuToggle = document.getElementById('admin_mobile_menu_toggle');
  const adminMobileMenuToggleLabel = adminMobileMenuToggle ? adminMobileMenuToggle.querySelector('.admin-mobile-menu-toggle-label') : null;
  const adminMobileMenuClose = document.getElementById('admin_mobile_menu_close');

  // @doc-section settings-prefs-sync-client
  // @doc-purpose Spiegelt Theme, Akzentfarbe und Sprache zusaetzlich in die serverseitigen Benutzereinstellungen
  //             (user_preferences), damit die Auswahl geraeteuebergreifend erhalten bleibt. Ausgangswerte und
  //             Sync-Version liefert die Dateninsel #user_prefs.
  // @doc-ui-flow settings-prefs-sync
  // @doc-ui-step 1 Der Nutzer aendert Theme, Akzentfarbe oder Sprache in den Einstellungen.
  // @doc-ui-step 2 Die Auswahl wirkt sofort lokal und wird per AJAX an prefs_save uebermittelt.
  // @doc-ui-step 3 Bei einem Versionskonflikt (Aenderung auf einem anderen Geraet) wird der Serverstand
  //               uebernommen und die eigene Aenderung einmalig erneut gespeichert.
  // @doc-ui-result Die persoenliche Auswahl ist serverseitig gespeichert und gilt auch auf anderen Geraeten.
  const prefsState = (() => {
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
  })();
  const readServerPref = (key, storageKey) => {
    if (prefsState && typeof prefsState.prefs[key] === 'string' && prefsState.prefs[key] !== '') {
      return prefsState.prefs[key];
    }
    try {
      return localStorage.getItem(storageKey);
    } catch (e) {
      return null;
    }
  };
  let prefsSaveRetried = false;
  const saveServerPrefs = (patch) => {
    if (!prefsState) {
      return;
    }
    Object.assign(prefsState.prefs, patch);
    const fetchJson = window.appFetchJson;
    if (typeof fetchJson !== 'function') {
      return;
    }
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
    fetchJson('admin.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({
        ajax_action: 'prefs_save',
        prefs: JSON.stringify(prefsState.prefs),
        base_version: String(prefsState.version),
        csrf_token: csrf
      })
    }, 8000)
      .then(({ ok, data }) => {
        if (data && typeof data.version === 'number') {
          prefsState.version = data.version;
        }
        if (ok && data && data.success) {
          if (data.prefs) {
            prefsState.prefs = Object.assign(prefsState.prefs, data.prefs);
          }
          return;
        }
        // @doc-note Konflikt: Serverstand uebernehmen und eigene Aenderung einmalig erneut senden.
        if (data && data.conflict && !prefsSaveRetried) {
          prefsSaveRetried = true;
          if (data.prefs) {
            prefsState.prefs = Object.assign({}, data.prefs);
          }
          saveServerPrefs(patch);
        }
      })
      .catch(() => {});
  };

  const setTheme = (theme, persist) => {
    const next = theme === 'dark' ? 'dark' : 'light';
    document.documentElement.setAttribute('data-theme', next);
    if (persist) {
      try {
        localStorage.setItem(themeKey, next);
      } catch (e) {}
      saveServerPrefs({ theme: next });
    }
    // @doc-note Alle vorhandenen Theme-Toggle-Buttons werden synchron aktualisiert.
    themeToggleBtns.forEach((btn) => {
      btn.setAttribute('aria-pressed', next === 'dark' ? 'true' : 'false');
      // @doc-note Das Button-Label zeigt bewusst den jeweils verfuegbaren Wechsel an, nicht das aktuelle Theme.
      const label = btn.querySelector('.admin-session-action-label');
      if (label) {
        label.textContent = next === 'dark' ? 'Hellmodus' : 'Dunkelmodus';
      } else {
        btn.textContent = next === 'dark' ? 'Hellmodus' : 'Dunkelmodus';
      }
      const icon = btn.querySelector('.admin-session-action-icon');
      if (icon) {
        icon.innerHTML = next === 'dark' ? '&#9728;' : '&#9790;';
      }
    });
    window.dispatchEvent(new CustomEvent('admin-theme-changed', { detail: { theme: next } }));
  };
  if (themeToggleBtns.length > 0) {
    themeToggleBtns.forEach((btn) => {
      btn.addEventListener('click', () => {
        const current = document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
        setTheme(current === 'dark' ? 'light' : 'dark', true);
      });
    });
    const initial = document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
    setTheme(initial, false);
  }

  // @doc-section settings-client
  // @doc-purpose Verwaltet Designeinstellungen, Sprache, Veranstaltungsart und App-Reset.
  const settingsTheme = document.getElementById('settings_theme');
  const settingsAccent = document.getElementById('settings_accent');
  const settingsLanguage = document.getElementById('settings_language');
  const settingsEventType = document.getElementById('settings_event_type');
  const settingsResetBtn = document.getElementById('settings_reset_btn');
  const accentColors = {
    rot: '#E30613',
    blau: '#0569b4',
    gelb: '#FFED00'
  };
  const applyAccent = (accent, persist) => {
    const color = accentColors[accent] || accentColors.rot;
    document.documentElement.style.setProperty('--dlrg-rot', color);
    try { localStorage.setItem('admin_accent', accent); } catch (e) {}
    if (persist) {
      saveServerPrefs({ accent: accent });
    }
  };
  const applyLanguage = (lang, persist) => {
    document.documentElement.setAttribute('lang', lang);
    try { localStorage.setItem('admin_language', lang); } catch (e) {}
    if (persist) {
      saveServerPrefs({ language: lang });
    }
  };
  const applyEventType = (type) => {
    try { localStorage.setItem('admin_event_type', type); } catch (e) {}
  };
  if (settingsTheme) {
    const syncSettingsTheme = () => {
      const current = document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
      settingsTheme.value = current;
    };
    syncSettingsTheme();
    settingsTheme.addEventListener('change', () => {
      setTheme(settingsTheme.value, true);
    });
    window.addEventListener('admin-theme-changed', syncSettingsTheme);
  }
  if (settingsAccent) {
    const savedAccent = readServerPref('accent', 'admin_accent');
    if (savedAccent && accentColors[savedAccent]) {
      settingsAccent.value = savedAccent;
      applyAccent(savedAccent, false);
    }
    settingsAccent.addEventListener('change', () => applyAccent(settingsAccent.value, true));
  }
  if (settingsLanguage) {
    const savedLang = readServerPref('language', 'admin_language');
    if (savedLang) {
      settingsLanguage.value = savedLang;
      applyLanguage(savedLang, false);
    }
    settingsLanguage.addEventListener('change', () => applyLanguage(settingsLanguage.value, true));
  }
  if (settingsEventType) {
    const savedType = (() => { try { return localStorage.getItem('admin_event_type'); } catch (e) { return null; } })();
    if (savedType) {
      settingsEventType.value = savedType;
    }
    settingsEventType.addEventListener('change', () => applyEventType(settingsEventType.value));
  }
  // @doc-section settings-open-mode-client
  // @doc-purpose Steuert das benutzerbezogene Oeffnungsverhalten fuer Unterseiten (Block 4) inklusive
  //             sofortiger Anwendung und serverseitiger Speicherung.
  // @doc-ui-flow settings-open-mode
  // @doc-ui-step 1 Der Nutzer waehlt in den Einstellungen eine der drei Optionen (aktuelles Fenster, neuer Tab, neues Fenster).
  // @doc-ui-step 2 Die Auswahl wird sofort am body-Datenattribut gesetzt und damit auf alle Unterseiten-Links angewandt.
  // @doc-ui-step 3 Die Auswahl wird per AJAX benutzerbezogen gespeichert; eine Statuszeile informiert ueber das Ergebnis.
  // @doc-ui-result Unterseiten oeffnen ab sofort im gewaehlten Ziel, auch nach einem Reload.
  const settingsOpenMode = document.getElementById('settings_open_mode_select');
  const settingsOpenModeStatus = document.getElementById('settings_open_mode_status');
  if (settingsOpenMode) {
    settingsOpenMode.addEventListener('change', () => {
      const mode = settingsOpenMode.value;
      // @doc-note Sofortige Anwendung: Der Klick-Handler der Unterseiten-Links liest den Modus bei jedem Klick neu.
      document.body.setAttribute('data-admin-open-mode', mode);
      if (!settingsOpenModeStatus) {
        return;
      }
      settingsOpenModeStatus.hidden = false;
      settingsOpenModeStatus.textContent = 'Wird gespeichert …';
      const fetchJson = window.appFetchJson;
      if (typeof fetchJson !== 'function') {
        settingsOpenModeStatus.textContent = 'Speichern ist derzeit nicht möglich.';
        return;
      }
      const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
      fetchJson('admin.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({ ajax_action: 'settings_save_open_mode', open_mode: mode, csrf_token: csrf })
      }, 8000)
        .then(({ ok, data }) => {
          if (ok && data && data.success) {
            settingsOpenModeStatus.textContent = 'Öffnungsverhalten gespeichert.';
          } else {
            settingsOpenModeStatus.textContent = (data && data.error) || 'Öffnungsverhalten konnte nicht gespeichert werden.';
          }
        })
        .catch(() => {
          settingsOpenModeStatus.textContent = 'Öffnungsverhalten konnte nicht gespeichert werden (Netzwerkfehler).';
        });
    });
  }

  // @doc-section settings-bug-report-client
  // @doc-purpose Schaltet app-weit den schwebenden Melde-Button (Fehlerbericht an den Entwickler) ein oder aus.
  //             Nur Administratoren sehen diesen Schalter.
  // @doc-ui-flow settings-bug-report
  // @doc-ui-step 1 Der Administrator waehlt im Bereich Fehlermeldungen Aktiviert oder Deaktiviert.
  // @doc-ui-step 2 Die Auswahl wird per AJAX global in app_settings gespeichert.
  // @doc-ui-step 3 Eine Statuszeile informiert ueber das Ergebnis.
  // @doc-ui-result Der Melde-Button ist app-weit fuer angemeldete Benutzer aktiv oder inaktiv.
  const settingsBugReport = document.getElementById('settings_bug_report_toggle');
  const settingsBugReportStatus = document.getElementById('settings_bug_report_status');
  if (settingsBugReport) {
    settingsBugReport.addEventListener('change', () => {
      const enabled = settingsBugReport.value === '1' ? '1' : '0';
      if (!settingsBugReportStatus) {
        return;
      }
      settingsBugReportStatus.hidden = false;
      settingsBugReportStatus.textContent = 'Wird gespeichert …';
      const fetchJson = window.appFetchJson;
      if (typeof fetchJson !== 'function') {
        settingsBugReportStatus.textContent = 'Speichern ist derzeit nicht möglich.';
        return;
      }
      const csrf = document.querySelector('meta[name="csrf-token"]')?.content || '';
      fetchJson('admin.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: new URLSearchParams({ ajax_action: 'bug_report_toggle', enabled: enabled, csrf_token: csrf })
      }, 8000)
        .then(({ ok, data }) => {
          if (ok && data && data.success) {
            settingsBugReportStatus.textContent = data.enabled ? 'Melde-Button aktiviert.' : 'Melde-Button deaktiviert.';
          } else {
            settingsBugReportStatus.textContent = (data && data.error) || 'Einstellung konnte nicht gespeichert werden.';
          }
        })
        .catch(() => {
          settingsBugReportStatus.textContent = 'Einstellung konnte nicht gespeichert werden (Netzwerkfehler).';
        });
    });
  }

  if (settingsResetBtn) {
    settingsResetBtn.addEventListener('click', () => {
      if (confirm('Möchten Sie wirklich alle lokal im Browser gespeicherten Daten löschen? Die Anmeldung bleibt bestehen. Die Seite wird danach neu geladen.')) {
        try {
          localStorage.clear();
          sessionStorage.clear();
        } catch (e) {}
        document.cookie.split(';').forEach((c) => {
          const eqPos = c.indexOf('=');
          const name = eqPos > -1 ? c.substr(0, eqPos).trim() : c.trim();
          document.cookie = name + '=;expires=Thu, 01 Jan 1970 00:00:00 GMT;path=/';
        });
        location.reload();
      }
    });
  }

  const adminShellResizer = document.getElementById('admin_page_shell_resizer');
  // @doc-note Die Top-Level-Adminseite scrollt beim Laden bis zur Shell-Oberkante, damit Branding erhalten bleibt und die Navigation sofort sichtbar startet.
  const scrollAdminShellIntoView = () => {
    if (!adminShell || document.documentElement.hasAttribute('data-admin-embedded-frame')) {
      return;
    }
    const shellTop = Math.max(0, Math.round(adminShell.getBoundingClientRect().top + window.scrollY));
    window.requestAnimationFrame(() => {
      window.scrollTo({ top: shellTop, behavior: 'auto' });
    });
  };

  // @doc-section viewframe-scroll-top
  // @doc-purpose Positioniert den Viewframe (Inhaltsbereich) nach jedem Laden und Navigationsschritt exakt am oberen Viewport-Rand. Sticky-Logo-Höhe wird berücksichtigt.
  const scrollViewframeToTop = (smooth) => {
    const frame = document.getElementById('admin_content_scroll');
    if (!frame) {
      return;
    }
    // Der Inhalt scrollt innerhalb von #admin_content_scroll (overflow-y: auto), nicht über window.
    frame.scrollTo({ top: 0, behavior: smooth ? 'smooth' : 'auto' });
    // Falls die Seite insgesamt scrollbar ist, den Frame an den oberen Viewport-Rand positionieren.
    const frameTop = Math.max(0, Math.round(frame.getBoundingClientRect().top + window.scrollY));
    if (document.documentElement.scrollHeight > window.innerHeight) {
      window.requestAnimationFrame(() => {
        window.scrollTo({ top: frameTop, behavior: smooth ? 'smooth' : 'auto' });
      });
    }
    // Iframe-Inhalt ebenfalls nach oben scrollen.
    const iframe = document.getElementById('admin_content_iframe');
    if (iframe && iframe.contentWindow) {
      try {
        iframe.contentWindow.scrollTo({ top: 0, behavior: smooth ? 'smooth' : 'auto' });
      } catch (e) {}
    }
  };
  const shellBreakpoint = adminShell ? parseInt(adminShell.getAttribute('data-admin-shell-breakpoint') || '1280', 10) || 1280 : 1280;
  const desktopQuery = typeof window.matchMedia === 'function' ? window.matchMedia(`(min-width: ${shellBreakpoint}px)`) : null;

  /* @doc-note Der Breakpoint der Shell entscheidet, ob die Desktop-Shell aktiv ist. */
  const isDesktopShellActive = () => {
    return desktopQuery ? desktopQuery.matches : true;
  };

  const setAdminMobileMenuOpen = (open) => {
    if (!adminShell || !adminSidebar || !adminMobileMenuToggle) {
      return;
    }
    const isDesktopShell = isDesktopShellActive();
    const nextOpen = !isDesktopShell && open;
    adminShell.classList.toggle('is-mobile-menu-open', nextOpen);
    adminMobileMenuToggle.setAttribute('aria-expanded', nextOpen ? 'true' : 'false');
    if (adminMobileMenuToggleLabel) {
      adminMobileMenuToggleLabel.textContent = nextOpen ? 'Admin-Menü schließen' : 'Admin-Menü öffnen';
    }
    adminMobileMenuToggle.setAttribute('aria-label', nextOpen ? 'Admin-Menü schließen' : 'Admin-Menü öffnen');
    adminSidebar.hidden = isDesktopShell ? false : !nextOpen;
  };

  if (adminShell && adminShellResizer && typeof window.matchMedia === 'function') {
    const sidebarStorageKey = 'admin_sidebar_ratio_v1';
    const defaultSidebarWidth = 320;
    const minSidebarWidth = 260;
    const maxSidebarWidth = 520;
    const minMainWidth = 720;
    let resizeState = null;

    const getStoredSidebarRatio = () => {
      try {
        const value = parseFloat(localStorage.getItem(sidebarStorageKey) || '');
        return Number.isFinite(value) && value > 0 ? value : null;
      } catch (e) {
        return null;
      }
    };

    const getShellGapWidth = () => {
      const styles = window.getComputedStyle(adminShell);
      return parseFloat(styles.columnGap || styles.gap || '0') || 0;
    };

    const getAvailableShellWidth = () => {
      const shellWidth = Math.round(adminShell.getBoundingClientRect().width || 0);
      const handleWidth = Math.round(adminShellResizer.getBoundingClientRect().width || 14);
      return Math.max(0, shellWidth - handleWidth - (getShellGapWidth() * 2));
    };

    const clampSidebarWidth = (rawWidth) => {
      const availableShellWidth = getAvailableShellWidth();
      const maxByShell = availableShellWidth > 0
        ? availableShellWidth - minMainWidth
        : maxSidebarWidth;
      const dynamicMax = Math.min(maxSidebarWidth, Math.max(minSidebarWidth, Math.round(maxByShell)));
      const numericWidth = Number(rawWidth);
      const safeWidth = Number.isFinite(numericWidth) ? numericWidth : defaultSidebarWidth;
      return Math.max(minSidebarWidth, Math.min(dynamicMax, Math.round(safeWidth)));
    };

    const getDefaultSidebarRatio = () => {
      const availableShellWidth = getAvailableShellWidth();
      if (availableShellWidth <= 0) {
        return 0.28;
      }
      return clampSidebarWidth(defaultSidebarWidth) / availableShellWidth;
    };

    const getCurrentSidebarRatio = () => {
      const inlineValue = parseFloat(adminShell.style.getPropertyValue('--admin-shell-ratio') || '');
      if (Number.isFinite(inlineValue) && inlineValue > 0) {
        return inlineValue;
      }
      return getStoredSidebarRatio() || getDefaultSidebarRatio();
    };

    const applySidebarWidth = (rawWidth, persist) => {
      const nextWidth = clampSidebarWidth(rawWidth);
      const availableShellWidth = getAvailableShellWidth();
      const nextRatio = availableShellWidth > 0 ? nextWidth / availableShellWidth : getCurrentSidebarRatio();
      adminShell.style.setProperty('--admin-sidebar-width', `${nextWidth}px`);
      adminShell.style.setProperty('--admin-shell-ratio', String(nextRatio));
      if (persist) {
        try {
          localStorage.setItem(sidebarStorageKey, String(nextRatio));
        } catch (e) {}
      }
    };

    const getCurrentSidebarWidth = () => {
      const inlineValue = parseInt(adminShell.style.getPropertyValue('--admin-sidebar-width') || '', 10);
      if (Number.isFinite(inlineValue)) {
        return inlineValue;
      }
      return clampSidebarWidth(getCurrentSidebarRatio() * getAvailableShellWidth());
    };

    const stopShellResize = () => {
      if (!resizeState) {
        return;
      }
      resizeState = null;
      adminShellResizer.classList.remove('is-dragging');
      document.body.classList.remove('admin-shell-resizing');
      applySidebarWidth(getCurrentSidebarWidth(), true);
    };

    const syncShellLayout = () => {
      const isDesktop = isDesktopShellActive();
      adminShell.classList.toggle('is-desktop-shell', isDesktop);
      adminShell.classList.toggle('is-mobile-shell', !isDesktop);
      if (!isDesktop) {
        stopShellResize();
        adminShell.style.removeProperty('--admin-sidebar-width');
        adminShell.style.removeProperty('--admin-shell-ratio');
        setAdminMobileMenuOpen(false);
        return;
      }
      setAdminMobileMenuOpen(false);
      applySidebarWidth((getStoredSidebarRatio() || getDefaultSidebarRatio()) * getAvailableShellWidth(), false);
    };

    if (adminMobileMenuToggle) {
      adminMobileMenuToggle.addEventListener('click', () => {
        const isOpen = adminShell.classList.contains('is-mobile-menu-open');
        setAdminMobileMenuOpen(!isOpen);
      });
    }

    if (adminMobileMenuClose) {
      adminMobileMenuClose.addEventListener('click', () => {
        setAdminMobileMenuOpen(false);
      });
    }

    document.addEventListener('keydown', (event) => {
      if (event.key === 'Escape') {
        setAdminMobileMenuOpen(false);
      }
    });

    adminShellResizer.addEventListener('pointerdown', (event) => {
      if (!isDesktopShellActive()) {
        return;
      }
      resizeState = {
        startX: event.clientX,
        startWidth: getCurrentSidebarWidth(),
      };
      adminShellResizer.classList.add('is-dragging');
      document.body.classList.add('admin-shell-resizing');
      if (typeof adminShellResizer.setPointerCapture === 'function') {
        adminShellResizer.setPointerCapture(event.pointerId);
      }
      event.preventDefault();
    });

    adminShellResizer.addEventListener('dblclick', () => {
      if (!isDesktopShellActive()) {
        return;
      }
      applySidebarWidth(defaultSidebarWidth, true);
    });

    window.addEventListener('pointermove', (event) => {
      if (!resizeState) {
        return;
      }
      applySidebarWidth(resizeState.startWidth + (event.clientX - resizeState.startX), false);
    });

    window.addEventListener('pointerup', () => {
      stopShellResize();
    });

    window.addEventListener('resize', () => {
      if (!isDesktopShellActive()) {
        return;
      }
      applySidebarWidth(getCurrentSidebarWidth(), false);
    });

    if (typeof desktopQuery.addEventListener === 'function') {
      desktopQuery.addEventListener('change', syncShellLayout);
    } else if (typeof desktopQuery.addListener === 'function') {
      desktopQuery.addListener(syncShellLayout);
    }

    /* @doc-note Auf die Modusermittlung von app.js (automatische Anzeige) reagiert die Shell sofort. */
    window.addEventListener('app:display-mode-change', syncShellLayout);

    syncShellLayout();
  }

  /* Responsive Button-Schriftgroesse: proportional zur Panel-Breite.
   * Berechnet die Schriftgroesse anhand der Containerbreite und synchronisiert
   * sie sowohl fuer die Inline-Bereiche als auch fuer den eingebetteten Frame. */
  const adminBtnFontMin = 12;
  const adminBtnFontMax = 17;
  const adminBtnFontFactor = 0.026; /* Entspricht 2.6cqw in den Container-Queries. */
  const adminBtnReferenceWidth = adminBtnFontMax / adminBtnFontFactor; /* ca. 654px */

  const calcAdminBtnFontSize = (containerWidth) => {
    const numericWidth = Number(containerWidth);
    if (!Number.isFinite(numericWidth) || numericWidth <= 0) {
      return adminBtnFontMax;
    }
    const raw = numericWidth * adminBtnFontFactor;
    return Math.max(adminBtnFontMin, Math.min(adminBtnFontMax, raw));
  };

  const syncAdminBtnFontSize = () => {
    const mainPanel = document.querySelector('.admin-page-main');
    const sidebarPanel = document.querySelector('.admin-page-sidebar');
    const iframe = document.getElementById('admin_content_iframe');

    const setFontVar = (element, width) => {
      if (!element) {
        return;
      }
      const px = calcAdminBtnFontSize(width);
      element.style.setProperty('--admin-btn-font-size', `${px}px`);
    };

    if (mainPanel) {
      setFontVar(mainPanel, mainPanel.getBoundingClientRect().width);
    }
    if (sidebarPanel) {
      setFontVar(sidebarPanel, sidebarPanel.getBoundingClientRect().width);
    }

    /* In den eingebetteten Frame synchronisieren (Container-Queries wirken
     * nicht ueber Iframe-Grenzen hinweg). */
    if (iframe && iframe.contentDocument && iframe.contentDocument.documentElement) {
      const frameRoot = iframe.contentDocument.documentElement;
      const frameWidth = iframe.getBoundingClientRect().width;
      const px = calcAdminBtnFontSize(frameWidth);
      frameRoot.style.setProperty('--admin-btn-font-size', `${px}px`);
    }
  };

  let adminBtnFontRafId = null;
  const scheduleAdminBtnFontSync = () => {
    if (adminBtnFontRafId !== null) {
      return;
    }
    adminBtnFontRafId = window.requestAnimationFrame(() => {
      adminBtnFontRafId = null;
      syncAdminBtnFontSize();
    });
  };

  if (typeof ResizeObserver === 'function') {
    const adminBtnFontObserver = new ResizeObserver(() => {
      scheduleAdminBtnFontSync();
    });
    const mainPanel = document.querySelector('.admin-page-main');
    const sidebarPanel = document.querySelector('.admin-page-sidebar');
    if (mainPanel) {
      adminBtnFontObserver.observe(mainPanel);
    }
    if (sidebarPanel) {
      adminBtnFontObserver.observe(sidebarPanel);
    }
  }

  window.addEventListener('resize', scheduleAdminBtnFontSync);
  window.addEventListener('admin-theme-changed', scheduleAdminBtnFontSync);

  /* Bei Drag des Shell-Resizers sofort (ohne Ruckler) aktualisieren. */
  window.addEventListener('pointermove', () => {
    if (document.body.classList.contains('admin-shell-resizing')) {
      scheduleAdminBtnFontSync();
    }
  });

  scheduleAdminBtnFontSync();

  /* @doc-section admin-sidebar-collapse */
  /* @doc-purpose Merkt sich das Ein-/Ausklappen der Navigationsspalte, damit der Inhalt die volle Breite nutzen kann. */
  /* @doc-ui-flow admin-sidebar-collapse */
  /* @doc-ui-step 1 Der Zustand liegt als Klasse am html-Element und wird in localStorage gespeichert. */
  /* @doc-ui-step 2 Nur die Desktop-Shell reagiert auf die Klasse; die Mobilansicht bleibt unveraendert. */
  /* @doc-ui-result Der Nutzer behaelt seine Breitenwahl ueber Sitzungen hinweg. */
  const sidebarCollapseBtn = document.getElementById('admin_sidebar_collapse');
  const sidebarReopenBtn = document.getElementById('admin_sidebar_reopen');
  const sidebarCollapsedKey = 'admin_sidebar_collapsed_v1';
  const adminRootElement = document.documentElement;

  const readSidebarCollapsed = () => {
    try {
      return localStorage.getItem(sidebarCollapsedKey) === '1';
    } catch (e) {
      return false;
    }
  };

  const setSidebarCollapsed = (collapsed, persist) => {
    adminRootElement.classList.toggle('admin-sidebar-collapsed', collapsed);
    if (sidebarCollapseBtn) {
      sidebarCollapseBtn.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
    }
    if (sidebarReopenBtn) {
      sidebarReopenBtn.setAttribute('aria-expanded', collapsed ? 'true' : 'false');
    }
    if (persist) {
      try {
        localStorage.setItem(sidebarCollapsedKey, collapsed ? '1' : '0');
      } catch (e) {}
    }
    scheduleAdminBtnFontSync();
  };

  setSidebarCollapsed(readSidebarCollapsed(), false);

  if (sidebarCollapseBtn) {
    sidebarCollapseBtn.addEventListener('click', () => setSidebarCollapsed(true, true));
  }
  if (sidebarReopenBtn) {
    sidebarReopenBtn.addEventListener('click', () => setSidebarCollapsed(false, true));
  }

  const adminSections = Array.from(document.querySelectorAll('.admin-section'));
  const adminNavButtons = Array.from(document.querySelectorAll('.admin-nav-btn[data-admin-target]'));
  const adminFrameLinks = Array.from(document.querySelectorAll('.admin-link-btn[data-admin-frame-url]'));
  const adminAnchorNav = document.getElementById('admin_anchor_nav');
  const adminAnchorEmpty = document.getElementById('admin_anchor_empty');
  const adminAnchorCopy = document.getElementById('admin_anchor_copy');
  const adminContentScroll = document.getElementById('admin_content_scroll');
  const adminInternalFrame = document.getElementById('admin_internal_frame');
  const adminContentIframe = document.getElementById('admin_content_iframe');

  if (adminSections.length > 0 && adminNavButtons.length > 0 && adminContentScroll && adminInternalFrame && adminContentIframe) {
    const defaultAdminSectionId = adminNavButtons[0].getAttribute('data-admin-target') || adminSections[0].id;
    let activeAdminSectionId = '';
    // @doc-note Navigationsstack: aktuelle In-Page-Ansicht (Sektion + Sprungmarke) bzw. im Frame geladene Unterseite.
    let activeAdminView = { sectionId: '', anchorId: '' };
    let activeAdminFrameUrl = '';

    const getAdminSectionById = (sectionId) => adminSections.find((section) => section.id === sectionId) || null;

    const getSectionAnchors = (section) => {
      if (!section) {
        return [];
      }
      return Array.from(section.querySelectorAll('[data-admin-anchor-label][id]'));
    };

    const setActiveNavigationState = (sectionId) => {
      adminNavButtons.forEach((button) => {
        const isActive = button.getAttribute('data-admin-target') === sectionId;
        button.classList.toggle('btn-secondary', !isActive);
        button.setAttribute('aria-pressed', isActive ? 'true' : 'false');
      });
    };

    const setActiveFrameLinkState = (activeUrl) => {
      adminFrameLinks.forEach((link) => {
        const isActive = activeUrl !== '' && link.getAttribute('data-admin-frame-url') === activeUrl;
        link.classList.toggle('is-active-link', isActive);
        link.setAttribute('aria-current', isActive ? 'page' : 'false');
      });
    };

    const buildAdminFrameUrl = (url) => {
      if (!url) {
        return '';
      }
      try {
        const nextUrl = new URL(url, window.location.href);
        nextUrl.searchParams.set('embedded_frame', 'admin');
        nextUrl.searchParams.set('embedded_theme', 'legacy');
        return nextUrl.toString();
      } catch (error) {
        return url;
      }
    };

    const syncEmbeddedAdminFrame = () => {
      try {
        const frameDoc = adminContentIframe.contentDocument;
        const frameRoot = frameDoc && frameDoc.documentElement ? frameDoc.documentElement : null;
        const frameBody = frameDoc && frameDoc.body ? frameDoc.body : null;
        const currentTheme = document.documentElement.getAttribute('data-theme') === 'dark' ? 'dark' : 'light';
        if (!frameDoc || !frameRoot || !frameBody) {
          return;
        }

        frameRoot.setAttribute('data-admin-embedded-frame', 'true');
        frameRoot.setAttribute('data-theme', currentTheme);
        frameRoot.style.colorScheme = currentTheme;
        frameBody.setAttribute('data-admin-embedded-frame', 'true');
        if (adminShell) {
          const parentShellStyles = window.getComputedStyle(adminShell);
          const parentSidebarWidth = parentShellStyles.getPropertyValue('--admin-sidebar-width').trim();
          const parentShellRatio = parentShellStyles.getPropertyValue('--admin-shell-ratio').trim();
          if (parentSidebarWidth !== '') {
            frameRoot.style.setProperty('--admin-sidebar-width', parentSidebarWidth);
          }
          if (parentShellRatio !== '') {
            frameRoot.style.setProperty('--admin-shell-ratio', parentShellRatio);
          }
        }

        /* Responsive Button-Schriftgroesse in den Frame uebernehmen. */
        const mainPanel = document.querySelector('.admin-page-main');
        if (mainPanel) {
          const panelWidth = mainPanel.getBoundingClientRect().width;
          const btnFontSize = calcAdminBtnFontSize(panelWidth);
          frameRoot.style.setProperty('--admin-btn-font-size', `${btnFontSize}px`);
        }

        // @doc-note Theme-Toggle im eingebetteten Frame ausblenden; die Steuerung uebernimmt der Rahmen.
        frameDoc.querySelectorAll('#theme_toggle, [data-theme-toggle]').forEach((el) => {
          el.hidden = true;
        });

        if (!frameDoc.getElementById('admin_embedded_frame_style')) {
          const frameStyle = frameDoc.createElement('style');
          frameStyle.id = 'admin_embedded_frame_style';
          frameStyle.textContent = `
html[data-admin-embedded-frame="true"] {
  --text: #222222;
  --bg: #ffffff;
  --panel: #ffffff;
  --border: #d7dbe0;
  --muted: #5a6570;
  --focus: rgba(227, 6, 19, 0.25);
  --dlrg-schwarz: #575756;
}
html[data-admin-embedded-frame="true"],
html[data-admin-embedded-frame="true"] body {
  background: #ffffff !important;
  color: #222222 !important;
}
html[data-admin-embedded-frame="true"] .page {
  padding: 0 !important;
}
html[data-admin-embedded-frame="true"] .admin-page-shell {
  width: 100% !important;
}
html[data-admin-embedded-frame="true"] .btn,
html[data-admin-embedded-frame="true"] .admin-link-btn,
html[data-admin-embedded-frame="true"] .admin-nav-btn,
html[data-admin-embedded-frame="true"] .admin-anchor-btn,
html[data-admin-embedded-frame="true"] .link-btn,
html[data-admin-embedded-frame="true"] .icon-btn,
html[data-admin-embedded-frame="true"] .modal-close {
  font-size: var(--admin-btn-font-size, 17px) !important;
  transition: font-size 140ms ease;
}
html[data-admin-embedded-frame="true"] .container {
  max-width: none !important;
  width: 100% !important;
  margin: 0 !important;
  padding: 0 !important;
  border: 0 !important;
  border-radius: 0 !important;
  background: transparent !important;
  box-shadow: none !important;
}
html[data-admin-embedded-frame="true"] .panel,
html[data-admin-embedded-frame="true"] .alert,
html[data-admin-embedded-frame="true"] .modal-panel,
html[data-admin-embedded-frame="true"] .table-wrap,
html[data-admin-embedded-frame="true"] fieldset,
html[data-admin-embedded-frame="true"] .selected-item,
html[data-admin-embedded-frame="true"] .schedule-card,
html[data-admin-embedded-frame="true"] .admin-session-info,
html[data-admin-embedded-frame="true"] .table-summary,
html[data-admin-embedded-frame="true"] .table-column-options {
  background: #ffffff !important;
  color: #222222 !important;
  border-color: #d7dbe0 !important;
  box-shadow: none !important;
}
html[data-admin-embedded-frame="true"] input[type="text"],
html[data-admin-embedded-frame="true"] input[type="password"],
html[data-admin-embedded-frame="true"] input[type="number"],
html[data-admin-embedded-frame="true"] input[type="datetime-local"],
html[data-admin-embedded-frame="true"] input[type="email"],
html[data-admin-embedded-frame="true"] input[type="date"],
html[data-admin-embedded-frame="true"] input[type="time"],
html[data-admin-embedded-frame="true"] select,
html[data-admin-embedded-frame="true"] .icon-btn {
  background: #ffffff !important;
  color: #222222 !important;
  border-color: #d7dbe0 !important;
}
html[data-admin-embedded-frame="true"] .muted,
html[data-admin-embedded-frame="true"] .hint {
  color: #5a6570 !important;
}
html[data-admin-embedded-frame="true"] tr:nth-child(even) td {
  background: #fafbfc !important;
}
html[data-admin-embedded-frame="true"] .participant-actions-cell {
  background: linear-gradient(180deg, #ffffff 0%, #f7f9fc 100%) !important;
}
html[data-admin-embedded-frame="true"] tr:nth-child(even) .participant-actions-cell {
  background: linear-gradient(180deg, #fafcff 0%, #f3f7fb 100%) !important;
}
@media (min-width: 1280px) {
  html[data-admin-embedded-frame="true"] .admin-page-shell.is-desktop-shell {
    grid-template-columns: minmax(var(--admin-sidebar-min, 280px), var(--admin-sidebar-width, 336px)) 14px minmax(0, 1fr) !important;
    gap: 20px !important;
  }
}
html[data-admin-embedded-frame="true"][data-theme="dark"] {
  color-scheme: dark;
  --text: #e6e9ef;
  --bg: #141a24;
  --panel: #141a24;
  --border: rgba(255, 255, 255, 0.08);
  --muted: #a9b3c3;
  --focus: rgba(255, 237, 0, 0.18);
  --dlrg-schwarz: #2f3845;
}
html[data-admin-embedded-frame="true"][data-theme="dark"],
html[data-admin-embedded-frame="true"][data-theme="dark"] body {
  background: #141a24 !important;
  color: #e6e9ef !important;
}
html[data-admin-embedded-frame="true"][data-theme="dark"] .panel,
html[data-admin-embedded-frame="true"][data-theme="dark"] .alert,
html[data-admin-embedded-frame="true"][data-theme="dark"] .modal-panel,
html[data-admin-embedded-frame="true"][data-theme="dark"] .table-wrap,
html[data-admin-embedded-frame="true"][data-theme="dark"] fieldset,
html[data-admin-embedded-frame="true"][data-theme="dark"] .selected-item,
html[data-admin-embedded-frame="true"][data-theme="dark"] .schedule-card,
html[data-admin-embedded-frame="true"][data-theme="dark"] .admin-session-info,
html[data-admin-embedded-frame="true"][data-theme="dark"] .table-summary,
html[data-admin-embedded-frame="true"][data-theme="dark"] .table-column-options {
  background: #141a24 !important;
  color: #e6e9ef !important;
  border-color: rgba(255, 255, 255, 0.08) !important;
}
html[data-admin-embedded-frame="true"][data-theme="dark"] input[type="text"],
html[data-admin-embedded-frame="true"][data-theme="dark"] input[type="password"],
html[data-admin-embedded-frame="true"][data-theme="dark"] input[type="number"],
html[data-admin-embedded-frame="true"][data-theme="dark"] input[type="datetime-local"],
html[data-admin-embedded-frame="true"][data-theme="dark"] input[type="email"],
html[data-admin-embedded-frame="true"][data-theme="dark"] input[type="date"],
html[data-admin-embedded-frame="true"][data-theme="dark"] input[type="time"],
html[data-admin-embedded-frame="true"][data-theme="dark"] select,
html[data-admin-embedded-frame="true"][data-theme="dark"] .icon-btn {
  background: #0f131a !important;
  color: #e6e9ef !important;
  border-color: rgba(255, 255, 255, 0.08) !important;
}
html[data-admin-embedded-frame="true"][data-theme="dark"] .muted,
html[data-admin-embedded-frame="true"][data-theme="dark"] .hint {
  color: #a9b3c3 !important;
}
html[data-admin-embedded-frame="true"][data-theme="dark"] tr:nth-child(even) td {
  background: rgba(255, 255, 255, 0.03) !important;
}
html[data-admin-embedded-frame="true"][data-theme="dark"] .participant-actions-cell {
  background: linear-gradient(180deg, #141a24 0%, #111720 100%) !important;
}
html[data-admin-embedded-frame="true"][data-theme="dark"] tr:nth-child(even) .participant-actions-cell {
  background: linear-gradient(180deg, #18212d 0%, #121a24 100%) !important;
}
html[data-admin-embedded-frame="true"][data-theme="dark"] .participant-actions-wrap .btn.btn-secondary {
  background: #243447 !important;
  border-color: rgba(255, 255, 255, 0.08) !important;
  color: #e6e9ef !important;
}
          `;
          if (frameDoc.head) {
            frameDoc.head.appendChild(frameStyle);
          }
        }
        // @doc-note Block 2: Frame exakt an die Inhaltshoehe anpassen, damit im Inline-Modus die ganze
        //           Seite scrollt und der Frame keine eigene Scrollleiste zeigt.
        sizeEmbeddedAdminFrame();
        observeEmbeddedAdminFrame();
      } catch (error) {
        // Same-origin Unterseiten werden gestylt; bei Ausnahmen bleibt die Seite funktionsfaehig.
      }
    };

    // @doc-section admin-embedded-frame-height
    // @doc-purpose Passt die Hoehe des eingebetteten Frames an die Inhaltshoehe an, damit ausschliesslich
    //             die Seite (und nicht der Frame) scrollt.
    // @doc-note Same-origin Frame-Dokumente erlauben das direkte Messen der Inhaltshoehe. Ein ResizeObserver
    //           haelt die Hoehe auch bei internen Aenderungen (z. B. aufgeklappte Listen) aktuell.
    let embeddedFrameResizeObserver = null;
    const sizeEmbeddedAdminFrame = () => {
      try {
        const frameDoc = adminContentIframe.contentDocument;
        if (!frameDoc || !frameDoc.documentElement) {
          return;
        }
        const docEl = frameDoc.documentElement;
        const bodyEl = frameDoc.body;
        const contentHeight = Math.max(docEl.scrollHeight, bodyEl ? bodyEl.scrollHeight : 0);
        const currentHeight = parseFloat(adminContentIframe.style.height) || 0;
        // @doc-note 1px-Hysterese verhindert eine ResizeObserver-Rueckkopplung bei stabiler Inhaltshoehe.
        if (contentHeight > 0 && Math.abs(contentHeight - currentHeight) > 1) {
          adminContentIframe.style.height = `${contentHeight}px`;
        }
      } catch (error) {
        // Fremde oder noch leere Dokumente: Standardhoehe aus dem Stylesheet bleibt erhalten.
      }
    };
    const observeEmbeddedAdminFrame = () => {
      try {
        const frameDoc = adminContentIframe.contentDocument;
        if (!frameDoc || typeof ResizeObserver !== 'function') {
          return;
        }
        if (embeddedFrameResizeObserver) {
          embeddedFrameResizeObserver.disconnect();
        }
        embeddedFrameResizeObserver = new ResizeObserver(() => {
          sizeEmbeddedAdminFrame();
        });
        embeddedFrameResizeObserver.observe(frameDoc.documentElement);
        if (frameDoc.body) {
          embeddedFrameResizeObserver.observe(frameDoc.body);
        }
      } catch (error) {
        // Ohne ResizeObserver bleibt die einmalige Hoehenanpassung aktiv.
      }
    };

    adminContentIframe.addEventListener('load', syncEmbeddedAdminFrame);
    window.addEventListener('resize', sizeEmbeddedAdminFrame);
    // @doc-note Iframe-Inhalt nach jedem Laden an den oberen Rand des Viewframes setzen.
    adminContentIframe.addEventListener('load', () => {
      try {
        if (adminContentIframe.contentWindow) {
          adminContentIframe.contentWindow.scrollTo({ top: 0, behavior: 'auto' });
        }
      } catch (e) {}
      scrollViewframeToTop(false);
    });
    window.addEventListener('admin-theme-changed', syncEmbeddedAdminFrame);
    syncEmbeddedAdminFrame();

    const scrollAdminTargetIntoView = (targetId, smooth) => {
      if (!targetId) {
        return;
      }
      const target = document.getElementById(targetId);
      if (!target) {
        return;
      }
      window.requestAnimationFrame(() => {
        target.scrollIntoView({ behavior: smooth ? 'smooth' : 'auto', block: 'start', inline: 'nearest' });
      });
    };

    const setActiveAnchorState = (targetId) => {
      if (!adminAnchorNav) {
        return;
      }
      Array.from(adminAnchorNav.querySelectorAll('.admin-anchor-btn')).forEach((button) => {
        const isActive = button.getAttribute('data-admin-anchor-id') === targetId;
        button.classList.toggle('is-active-anchor', isActive);
        button.setAttribute('aria-current', isActive ? 'location' : 'false');
      });
    };

    const renderAdminAnchors = (section, activeTargetId) => {
      if (!adminAnchorNav || !adminAnchorEmpty || !adminAnchorCopy) {
        return;
      }
      adminAnchorNav.replaceChildren();
      const anchors = getSectionAnchors(section);

      if (anchors.length === 0) {
        adminAnchorCopy.textContent = 'Für diesen Bereich gibt es aktuell keine weiteren Sprungmarken. Die Ansicht bleibt direkt im rechten Frame geöffnet.';
        adminAnchorEmpty.hidden = false;
        return;
      }

      adminAnchorCopy.textContent = 'Sprünge innerhalb des aktuell geöffneten Bereichs landen direkt im rechten Inhalts-Frame.';
      adminAnchorEmpty.hidden = true;

      const topButton = document.createElement('button');
      topButton.type = 'button';
      topButton.className = 'btn btn-secondary admin-anchor-btn';
      topButton.textContent = 'Anfang';
      topButton.setAttribute('data-admin-anchor-id', section.id);
      adminAnchorNav.appendChild(topButton);

      anchors.forEach((anchor) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-secondary admin-anchor-btn';
        button.textContent = String(anchor.getAttribute('data-admin-anchor-label') || anchor.id);
        button.setAttribute('data-admin-anchor-id', anchor.id);
        adminAnchorNav.appendChild(button);
      });

      setActiveAnchorState(activeTargetId || section.id);
    };

    const showInternalAdminFrame = () => {
      adminInternalFrame.hidden = false;
      adminContentScroll.hidden = false;
      adminContentIframe.hidden = true;
      setActiveFrameLinkState('');
    };

    const activateAdminSection = (sectionId, options = {}) => {
      const nextSection = getAdminSectionById(sectionId) || getAdminSectionById(defaultAdminSectionId);
      if (!nextSection) {
        return;
      }

      const previousView = activeAdminView;
      const anchorId = options.anchorId && document.getElementById(options.anchorId) ? options.anchorId : '';
      const activeTargetId = anchorId || nextSection.id;
      activeAdminSectionId = nextSection.id;
      activeAdminFrameUrl = '';
      activeAdminView = { sectionId: nextSection.id, anchorId: anchorId || '' };

      showInternalAdminFrame();
      adminSections.forEach((section) => {
        section.hidden = section !== nextSection;
      });

      setActiveNavigationState(nextSection.id);
      renderAdminAnchors(nextSection, activeTargetId);

      // @doc-note Tabellenfilter und Token-Eingabe nur anzeigen, wenn die Teilnehmer-Tabelle sichtbar ist.
      const tableControls = document.getElementById('admin_table_controls');
      if (tableControls) {
        tableControls.hidden = nextSection.id !== 'participants_list';
      }

      // @doc-note Navigationsstack: Jeder Sektions- oder Sprungmarkenwechsel erzeugt einen History-Eintrag,
      //           damit die System-Zurueck-Geste zur vorherigen Ansicht fuehrt statt die App zu verlassen.
      const viewChanged = previousView.sectionId !== nextSection.id || previousView.anchorId !== (anchorId || '');
      if (options.updateHistory === true && viewChanged && window.appNav) {
        window.appNav.push({ adminSection: nextSection.id, adminAnchor: anchorId || '' }, `#${activeTargetId}`);
      }

      if (options.scroll !== false) {
        scrollAdminTargetIntoView(activeTargetId, options.smooth === true);
      } else {
        setActiveAnchorState(activeTargetId);
      }
    };

    const loadAdminSubpageInFrame = (url, title, options = {}) => {
      if (!url) {
        return;
      }
      const frameUrl = buildAdminFrameUrl(url);
      const previousFrameUrl = activeAdminFrameUrl;
      activeAdminSectionId = '';
      activeAdminView = { sectionId: '', anchorId: '' };
      adminSections.forEach((section) => {
        section.hidden = true;
      });
      setActiveNavigationState('');
      setActiveFrameLinkState(url);
      // @doc-note Tabellenfilter auch bei geladenen Unterseiten ausblenden.
      const tableControlsSub = document.getElementById('admin_table_controls');
      if (tableControlsSub) {
        tableControlsSub.hidden = true;
      }
      if (adminAnchorNav) {
        adminAnchorNav.replaceChildren();
      }
      if (adminAnchorEmpty) {
        adminAnchorEmpty.hidden = false;
      }
      if (adminAnchorCopy) {
        adminAnchorCopy.textContent = 'Diese Unterseite wird direkt im rechten Frame geladen. Interne Sprungmarken stehen hier nicht zentral zur Verfügung.';
      }
      adminInternalFrame.hidden = true;
      adminContentScroll.hidden = true;
      adminContentIframe.hidden = false;
      if (adminContentIframe.getAttribute('src') !== frameUrl) {
        adminContentIframe.setAttribute('src', frameUrl);
      } else {
        syncEmbeddedAdminFrame();
      }
      activeAdminFrameUrl = url;
      // @doc-note Navigationsstack: Auch im Frame geladene Unterseiten werden als Eintrag protokolliert,
      //           damit die System-Zurueck-Geste zur vorherigen Ansicht fuehrt.
      if (options.updateHistory === true && previousFrameUrl !== url && window.appNav) {
        window.appNav.push({ adminFrame: url });
      }
    };

    const resolveInitialAdminView = () => {
      const rawHash = String(window.location.hash || '').replace(/^#/, '').trim();
      if (rawHash !== '') {
        const section = getAdminSectionById(rawHash);
        if (section) {
          return { sectionId: section.id, anchorId: '' };
        }
        const anchor = document.getElementById(rawHash);
        const sectionFromAnchor = anchor ? anchor.closest('.admin-section') : null;
        if (sectionFromAnchor && sectionFromAnchor.id) {
          return { sectionId: sectionFromAnchor.id, anchorId: rawHash };
        }
      }
      return { sectionId: defaultAdminSectionId, anchorId: '' };
    };

    adminNavButtons.forEach((button) => {
      button.addEventListener('click', () => {
        const targetId = button.getAttribute('data-admin-target') || defaultAdminSectionId;
        activateAdminSection(targetId, { updateHistory: true, scroll: true });
        scrollViewframeToTop(true);
        setAdminMobileMenuOpen(false);
      });
    });

    if (adminAnchorNav) {
      adminAnchorNav.addEventListener('click', (event) => {
        const button = event.target.closest('.admin-anchor-btn[data-admin-anchor-id]');
        if (!button || !activeAdminSectionId) {
          return;
        }
        const anchorId = button.getAttribute('data-admin-anchor-id') || activeAdminSectionId;
        activateAdminSection(activeAdminSectionId, { anchorId, updateHistory: true, scroll: true, smooth: true });
        scrollViewframeToTop(true);
      });
    }

    // @doc-section admin-open-target
    // @doc-purpose Bestimmt und realisiert das Oeffnungsziel fuer Unterseiten-Links (Block 3/4).
    // @doc-note Dashboard und Event-Kiosk tragen data-admin-open-target="tab" und oeffnen damit immer in
    //           einem neuen Tab. Alle anderen Unterseiten folgen dem benutzerbezogenen body-Attribut
    //           data-admin-open-mode (inline, tab oder window).
    const getAdminOpenTarget = (link) => {
      const fixed = link.getAttribute('data-admin-open-target');
      if (fixed === 'inline' || fixed === 'tab' || fixed === 'window') {
        return fixed;
      }
      const mode = document.body ? document.body.getAttribute('data-admin-open-mode') : 'inline';
      return mode === 'tab' || mode === 'window' ? mode : 'inline';
    };

    // @doc-note F2: Feste Fenstergroesse, auf den sichtbaren Bildschirm gedeckelt und zentriert.
    const openAdminSubpageInWindow = (url) => {
      const availWidth = window.screen && window.screen.availWidth ? window.screen.availWidth : 1360;
      const availHeight = window.screen && window.screen.availHeight ? window.screen.availHeight : 900;
      const width = Math.min(1360, availWidth);
      const height = Math.min(900, availHeight);
      const left = Math.max(0, Math.round((availWidth - width) / 2));
      const top = Math.max(0, Math.round((availHeight - height) / 2));
      const features = `popup=yes,width=${width},height=${height},left=${left},top=${top}`;
      const win = window.open(url, '_blank', features);
      if (win) {
        win.focus();
      }
    };

    adminFrameLinks.forEach((link) => {
      link.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
          return;
        }
        const target = getAdminOpenTarget(link);
        // @doc-note Fuer Tab/Fenster die eigenstaendige Adresse (href, inkl. standalone) verwenden.
        const standaloneUrl = String(link.getAttribute('href') || link.getAttribute('data-admin-frame-url') || '');
        if (target === 'tab') {
          setAdminMobileMenuOpen(false);
          if (link.getAttribute('target') === '_blank') {
            // @doc-note Target="_blank" des Links nativ nutzen: kein Popup-Blocker, neue Tab-Zuordnung.
            return;
          }
          event.preventDefault();
          window.open(standaloneUrl, '_blank', 'noopener');
          return;
        }
        if (target === 'window') {
          event.preventDefault();
          openAdminSubpageInWindow(standaloneUrl);
          setAdminMobileMenuOpen(false);
          return;
        }
        event.preventDefault();
        loadAdminSubpageInFrame(
          String(link.getAttribute('data-admin-frame-url') || link.getAttribute('href') || ''),
          String(link.getAttribute('data-admin-frame-title') || link.textContent || 'Unterseite').trim(),
          { updateHistory: true }
        );
        scrollViewframeToTop(true);
        setAdminMobileMenuOpen(false);
      });
    });

    // @doc-section admin-back-navigation
    // @doc-purpose Stellt bei der System-Zurueck-Geste die vorherige Admin-Ansicht (Sektion, Sprungmarke
    //             oder im Frame geladene Unterseite) aus dem History-Zustand wieder her.
    // @doc-note Ersetzt den frueheren hashchange-Handler: popstate ist nun die einzige Quelle, damit jeder
    //           Rueckschritt genau einmal ausgewertet wird (Back = vorherige Ansicht, kein App-Beenden).
    const restoreAdminViewFromHistory = (state) => {
      if (state && typeof state.adminFrame === 'string' && state.adminFrame !== '') {
        loadAdminSubpageInFrame(state.adminFrame, '', { updateHistory: false });
        scrollViewframeToTop(true);
        return true;
      }
      if (state && typeof state.adminSection === 'string' && state.adminSection !== '') {
        activateAdminSection(state.adminSection, { anchorId: state.adminAnchor || '', updateHistory: false, scroll: false });
        scrollViewframeToTop(true);
        return true;
      }
      // @doc-note Eintraege ohne eigenen Zustand (z. B. externe Deep-Links) aus dem Hash ableiten.
      const fallbackView = resolveInitialAdminView();
      activateAdminSection(fallbackView.sectionId, { anchorId: fallbackView.anchorId, updateHistory: false, scroll: false });
      scrollViewframeToTop(true);
      return true;
    };
    if (window.appNav) {
      window.appNav.registerViewRestorer(restoreAdminViewFromHistory);
    }

    const initialAdminView = resolveInitialAdminView();
    activateAdminSection(initialAdminView.sectionId, { anchorId: initialAdminView.anchorId, updateHistory: false, scroll: false });
    // @doc-note Basiseintrag mit Zustand markieren (URL unveraendert), damit der Rueckschritt auf die
    //           Startansicht diese korrekt wiederherstellt und erst danach die App verlassen wird.
    if (window.appNav) {
      window.appNav.replace(
        { adminSection: initialAdminView.sectionId, adminAnchor: initialAdminView.anchorId || '' },
        String(window.location.hash || '') || undefined
      );
    }
    scrollAdminShellIntoView();
    scrollViewframeToTop(false);

    // @doc-note ARCH-04: Der frueherer MutationObserver wurde entfernt. Das Scrollen nach oben
    //           erfolgt bereits gezielt beim Sektionswechsel (scrollViewframeToTop), nicht bei
    //           jeder DOM-Aenderung im Viewframe (z. B. Audit-Nachladen).
  }

  // @doc-note ARCH-17: Die spaltenweise Groessenanpassung liegt zentral in window.appSetupResizableTable
  //           (live_web/assets/app.js). Hier werden nur noch die Tabellen dieser Seite registriert, damit
  //           es keine zweite Implementierung im Projekt gibt.
  if (typeof window.appSetupResizableTable === 'function') {
    window.appSetupResizableTable(document.getElementById('participants_table'), { storageKey: 'participants_table_widths_v2', minWidth: 90 });
    window.appSetupResizableTable(document.getElementById('audit_table_view'), { storageKey: 'audit_table_widths', minWidth: 90 });
    window.appSetupResizableTable(document.getElementById('users_table'), { storageKey: 'users_table_widths', minWidth: 90 });
    window.appSetupResizableTable(document.getElementById('teams_table'), { storageKey: 'teams_table_widths', minWidth: 100 });
  }

  // @doc-section participant-view-toggle
  // @doc-purpose Ermoeglicht das Umschalten der Teilnehmerliste zwischen Kachel- und Listenansicht.
  // @doc-ui-flow participant-view-toggle
  // @doc-ui-step 1 Der Nutzer klickt den Piktogramm-Button "Kacheln" oder "Liste" ueber der Teilnehmerliste.
  // @doc-ui-step 2 admin.js setzt data-participant-view am Container und synchronisiert aria-pressed.
  // @doc-ui-step 3 Die Auswahl wird im Browser gespeichert und beim naechsten Laden wieder angewandt.
  // @doc-ui-result Die Liste zeigt dauerhaft die gewaehlte Ansicht, ohne die Seite neu zu laden.
  const participantListView = document.getElementById('participants_list');
  if (participantListView) {
    const participantViewKey = 'admin_participants_view';
    const participantViewButtons = Array.from(participantListView.querySelectorAll('[data-participant-view-btn]'));
    const readStoredParticipantView = () => {
      let stored = null;
      try { stored = localStorage.getItem(participantViewKey); } catch (e) {}
      return stored === 'cards' || stored === 'list' ? stored : null;
    };
    const applyParticipantView = (view, persist) => {
      const next = view === 'cards' ? 'cards' : 'list';
      participantListView.setAttribute('data-participant-view', next);
      participantViewButtons.forEach((btn) => {
        btn.setAttribute('aria-pressed', btn.getAttribute('data-participant-view-btn') === next ? 'true' : 'false');
      });
      if (persist) {
        try { localStorage.setItem(participantViewKey, next); } catch (e) {}
      }
    };
    // @doc-note Ohne gespeicherte Auswahl startet die Mobilansicht mit Kacheln, der Desktop mit der Liste.
    const defaultParticipantView = document.documentElement.getAttribute('data-display-mode') === 'mobile' ? 'cards' : 'list';
    applyParticipantView(readStoredParticipantView() || defaultParticipantView, false);
    participantViewButtons.forEach((btn) => {
      btn.addEventListener('click', () => {
        applyParticipantView(btn.getAttribute('data-participant-view-btn'), true);
      });
    });
    // @doc-note Nur ohne gespeicherte Auswahl folgt die Ansicht der Anzeigebreite (z. B. bei Geraetedrehung).
    window.addEventListener('app:display-mode-change', (event) => {
      if (readStoredParticipantView()) {
        return;
      }
      applyParticipantView(event.detail && event.detail.mode === 'mobile' ? 'cards' : 'list', false);
    });
  }

  // @doc-note In der Kachelansicht stellt style.css jede Teilnehmerzeile als Karte dar. Ein Tipp auf die Karte
  // ausserhalb der Bedienelemente oeffnet denselben Bearbeiten-Dialog wie der vorhandene Bearbeiten-Button.
  // @doc-purpose Macht die gesamte Karte zur Trefferflaeche fuer die Bearbeitung eines Teilnehmers.
  // @doc-side-effects Loest einen Klick auf den Bearbeiten-Button der angetippten Zeile aus.
  document.addEventListener('click', (event) => {
    const listEl = document.getElementById('participants_list');
    if (!listEl || listEl.getAttribute('data-participant-view') !== 'cards') {
      return;
    }
    const target = event.target;
    if (!target || typeof target.closest !== 'function') {
      return;
    }
    if (target.closest('button, a, input, select, textarea, label, summary, .participant-actions-wrap, .participant-paid-cell')) {
      return;
    }
    const row = target.closest('#participants_table tbody tr[data-participant-id]');
    if (!row) {
      return;
    }
    const editBtn = row.querySelector('.btn-participant-edit');
    if (editBtn) {
      editBtn.click();
    }
  });

  const cashCodeInput = document.getElementById('cash_code');
  const ajaxResult = document.getElementById('ajax_kasse_result');
  const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content;
  // @doc-note ARCH-01: Berechtigungen kommen ueber data-Attribute am <body>, damit kein Inline-Script noetig ist.
  const canPay = document.body.getAttribute('data-can-pay') === '1';
  const canChangeNum = document.body.getAttribute('data-can-change-num') === '1';
  
  // @doc-note Reagiert zentral auf Buttons, die Teilnehmer als bezahlt markieren sollen.
  document.addEventListener('click', (e) => {
    const btn = e.target.closest('.btn-ajax-mark-paid');
    if (btn) {
      if (!canPay) {
        return;
      }
      const code = btn.getAttribute('data-code');
      const name = btn.getAttribute('data-name');
      let suggested = btn.getAttribute('data-suggested');
      
      if (!suggested && btn.closest('.data-table')) {
        // Wenn aus der Tabelle, holen wir die vorgeschlagene Nummer per AJAX
        if (btn.dataset.inflight === 'true') {
          return;
        }
        btn.dataset.inflight = 'true';
        appFetchJson(`admin.php?ajax_action=search&code=${encodeURIComponent(code)}`)
          .then(({ ok, data }) => {
            const rows = ok && data && data.success && Array.isArray(data.data) ? data.data : [];
            if (rows.length > 0) {
              openAssignModal(code, name, rows[0].suggested_startnummer, false);
            } else {
              openAssignModal(code, name, '', false);
            }
          })
          .catch(() => {
            setAjaxAlert('error', 'Kasse', 'Netzwerkfehler.');
          })
          .finally(() => {
            btn.dataset.inflight = 'false';
          });
      } else {
        openAssignModal(code, name, suggested || '', false);
      }
    }
  });
  
  let html5QrcodeScanner = null;
  let qrScannerActive = false;
  const btnScanQr = document.getElementById('btn_scan_qr');
  const btnStopScan = document.getElementById('btn_stop_scan');
  const btnCloseScan = document.getElementById('btn_close_scan');
  const qrContainer = document.getElementById('qr_scanner_container');
  
  // @doc-note Normalisiert Codes fuer Eingabe, Suche und QR-Scan auf einen robusten Vergleichswert.
  function normalizeCode(code) {
    return code.toUpperCase().replace(/[^A-Z0-9]/g, '');
  }

  function setAjaxAlert(type, title, message, extraLines = []) {
    const wrap = document.createElement('div');
    wrap.className = type === 'success' ? 'alert alert-success' : 'alert alert-error';
    const strong = document.createElement('strong');
    strong.textContent = `${title}:`;
    wrap.appendChild(strong);
    wrap.appendChild(document.createTextNode(` ${message}`));
    extraLines.forEach((line) => {
      wrap.appendChild(document.createElement('br'));
      wrap.appendChild(document.createTextNode(String(line || '')));
    });
    ajaxResult.replaceChildren(wrap);
  }

  function appendCashField(grid, label, value) {
    const item = document.createElement('div');
    const strong = document.createElement('strong');
    strong.textContent = `${label}:`;
    item.appendChild(strong);
    item.appendChild(document.createTextNode(` ${value}`));
    grid.appendChild(item);
  }

  // @doc-note Baut Suchtreffer bewusst per DOM-API auf, damit keine HTML-Fragmente aus Nutzdaten entstehen.
  function renderCashResult(dataInput) {
    const dataList = Array.isArray(dataInput) ? dataInput : [dataInput];
    const fragment = document.createDocumentFragment();

    dataList.forEach(data => {
      const panel = document.createElement('div');
      panel.className = 'panel';
      panel.style.marginBottom = '12px';

      const heading = document.createElement('h2');
      heading.style.margin = '0 0 10px 0';
      heading.textContent = `Gefunden: ${(data.vorname || '').trim()} ${(data.nachname || '').trim()}`.trim();
      panel.appendChild(heading);

      const grid = document.createElement('div');
      grid.className = 'grid';
      appendCashField(grid, 'Code', String(data.code || ''));
      appendCashField(grid, 'Status', parseInt(data.bezahlt, 10) === 1 ? 'Bezahlt' : 'Offen');
      appendCashField(grid, 'Vorname', String(data.vorname || ''));
      appendCashField(grid, 'Nachname', String(data.nachname || ''));
      appendCashField(grid, 'Team', data.teamname ? String(data.teamname) : '—');
      appendCashField(grid, 'Startnummer', data.startnummer ? String(data.startnummer).padStart(3, '0') : 'Keine');
      appendCashField(grid, 'Anmeldung', String(data.registriert_am || ''));
      panel.appendChild(grid);

      if (parseInt(data.bezahlt) !== 1) {
        if (canPay) {
          const actionWrap = document.createElement('div');
          actionWrap.style.marginTop = '12px';
          const button = document.createElement('button');
          button.className = 'btn btn-wide btn-ajax-mark-paid';
          button.type = 'button';
          button.setAttribute('data-code', String(data.code || ''));
          button.setAttribute('data-name', `${String(data.vorname || '').trim()} ${String(data.nachname || '').trim()}`.trim());
          button.setAttribute('data-suggested', data.suggested_startnummer ? String(data.suggested_startnummer) : '');
          button.textContent = 'Als bezahlt markieren & Nr. zuweisen';
          actionWrap.appendChild(button);
          panel.appendChild(actionWrap);
        } else {
          const hint = document.createElement('div');
          hint.className = 'hint';
          hint.style.marginTop = '12px';
          hint.textContent = 'Keine Berechtigung zum Kassieren.';
          panel.appendChild(hint);
        }
      } else {
        const hint = document.createElement('div');
        hint.className = 'hint';
        hint.style.marginTop = '12px';
        hint.textContent = `Bezahlt am: ${data.bezahlt_am || '—'}`;
        panel.appendChild(hint);
        if (canChangeNum) {
          const actionWrap = document.createElement('div');
          actionWrap.style.marginTop = '12px';
          actionWrap.style.display = 'flex';
          actionWrap.style.gap = '10px';

          const input = document.createElement('input');
          input.type = 'number';
          input.className = 'field';
          input.setAttribute('data-code-input', String(data.code || ''));
          input.min = '1';
          input.max = '999';
          input.placeholder = 'Neue Nr.';
          input.style.width = '100px';

          const button = document.createElement('button');
          button.type = 'button';
          button.className = 'btn btn-secondary btn-ajax-change-num';
          button.setAttribute('data-code', String(data.code || ''));
          button.textContent = 'Nummer ändern';

          actionWrap.appendChild(input);
          actionWrap.appendChild(button);
          panel.appendChild(actionWrap);
        }
      }
      fragment.appendChild(panel);
    });

    ajaxResult.replaceChildren(fragment);

    if (canChangeNum) {
      const btnsChangeNum = ajaxResult.querySelectorAll('.btn-ajax-change-num');
      btnsChangeNum.forEach(btn => {
        btn.addEventListener('click', () => {
          const code = btn.getAttribute('data-code');
          const numInput = ajaxResult.querySelector(`[data-code-input="${CSS.escape(code || '')}"]`);
          if (numInput && numInput.value) {
            changeStartnummer(code, numInput.value);
          }
        });
      });
    }
  }

  // @doc-note Sendet die gewuenschte Startnummeraenderung an den Server und aktualisiert danach die Ansicht.
  // @doc-note ARCH-14: In-Flight-Guard verhindert parallele oder doppelte Nummernwechsel-Anfragen.
  let changeStartnummerInFlight = false;
  function changeStartnummer(code, neueNummer) {
    if (changeStartnummerInFlight) {
      return;
    }
    changeStartnummerInFlight = true;
    appFetchJson('admin.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({
        ajax_action: 'change_startnummer',
        code: code,
        neue_nummer: neueNummer,
        csrf_token: csrfToken
      })
    })
    .then(({ ok, data }) => {
      if (ok && data && data.success) {
        setAjaxAlert('success', 'Kasse', String(data.message || 'Startnummer geändert.'));
        setTimeout(() => window.location.reload(), 1500);
      } else {
        setAjaxAlert('error', 'Kasse Fehler', String((data && data.error) || 'Unbekannter Fehler.'));
      }
    })
    .catch(err => {
      setAjaxAlert('error', 'Kasse Fehler', 'Netzwerkfehler.');
    })
    .finally(() => {
      changeStartnummerInFlight = false;
    });
  }

  // @doc-note Oeffnet das Bestaetigungsmodal vor dem Bezahlen und uebergibt Vorschlags- oder Wunschdaten.
  function openAssignModal(code, name, suggested, isAutoScan) {
    document.getElementById('assign_name').innerText = name;
    document.getElementById('assign_num_input').value = suggested || '';
    document.getElementById('assign_code_input').value = code;
    document.getElementById('assign_is_auto_scan').value = isAutoScan ? '1' : '0';
    // @doc-note Navigationsstack: Dialog ueber die zentrale Modal-Steuerung oeffnen, damit die
    //           System-Zurueck-Geste diesen Dialog zuerst schliesst statt die App zu beenden.
    window.appOpenModal(document.getElementById('modalAssignNum'));
  }

  document.getElementById('btn_confirm_assign')?.addEventListener('click', () => {
    const code = document.getElementById('assign_code_input').value;
    const num = document.getElementById('assign_num_input').value;
    const isAutoScan = document.getElementById('assign_is_auto_scan').value === '1';
    window.appCloseModal(document.getElementById('modalAssignNum'));
    executeMarkAsPaid(code, num, isAutoScan);
  });

  // @doc-note Fuehrt die Zahlungsbuchung aus und gibt Zeitstempel sowie Nummernzuweisung an das UI zurueck.
  // @doc-note ARCH-14: In-Flight-Guard verhindert doppelte Zahlungsbuchungen.
  let markAsPaidInFlight = false;
  function executeMarkAsPaid(code, wunschnummer, isAutoScan) {
    if (markAsPaidInFlight) {
      return;
    }
    markAsPaidInFlight = true;
    appFetchJson('admin.php', {
      method: 'POST',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded',
      },
      body: new URLSearchParams({
        ajax_action: 'mark_paid',
        code: code,
        wunschnummer: wunschnummer,
        csrf_token: csrfToken
      })
    })
    .then(({ ok, data }) => {
      if (ok && data && data.success) {
        setAjaxAlert('success', 'Kasse', String(data.message || 'Als bezahlt markiert.'), [
          `Zeitstempel: ${String(data.bezahlt_am || '—')}`
        ]);
        if (isAutoScan) {
          cashCodeInput.value = '';
        }
        setTimeout(() => window.location.reload(), 1500);
      } else {
        setAjaxAlert('error', 'Kasse Fehler', String((data && data.error) || 'Unbekannter Fehler.'));
      }
    })
    .catch(err => {
      setAjaxAlert('error', 'Kasse Fehler', 'Netzwerkfehler.');
    })
    .finally(() => {
      markAsPaidInFlight = false;
    });
  }

  // @doc-note ARCH-03: Kassensuche mit 200 ms Debounce und Abbruch laufender Requests,
  //           damit langsamere alte Antworten keine neueren Treffer ueberschreiben.
  if (cashCodeInput) {
    let cashSearchTimer = null;
    let cashSearchController = null;

    cashCodeInput.addEventListener('input', (e) => {
      const val = e.target.value;
      const norm = normalizeCode(val);

      if (cashSearchTimer !== null) {
        window.clearTimeout(cashSearchTimer);
        cashSearchTimer = null;
      }
      if (cashSearchController) {
        cashSearchController.abort();
        cashSearchController = null;
      }

      if (norm.length < 1) {
        ajaxResult.replaceChildren();
        return;
      }

      cashSearchTimer = window.setTimeout(() => {
        cashSearchTimer = null;
        cashSearchController = new AbortController();
        const controller = cashSearchController;
        appFetchJson(`admin.php?ajax_action=search&code=${encodeURIComponent(val)}`, { signal: controller.signal })
          .then(({ ok, data }) => {
            if (cashSearchController !== controller) return;
            if (ok && data && data.success) {
              renderCashResult(data.data);
            } else {
              setAjaxAlert('error', 'Kasse', String((data && data.error) || 'Kein Ergebnis.'));
            }
          })
          .catch((err) => {
            if (err && err.name === 'AbortError') return;
            if (cashSearchController !== controller) return;
            setAjaxAlert('error', 'Kasse', 'Netzwerkfehler.');
          })
          .finally(() => {
            if (cashSearchController === controller) {
              cashSearchController = null;
            }
          });
      }, 200);
    });

    // @doc-note Ein eigener Enter-Handler kann hier spaeter ergaenzt werden; derzeit bleibt der Fallback bewusst unveraendert.
  }

  // @doc-ui-flow cashier-qr-scan
  // @doc-ui-step 1 Kassenpersonal startet den QR-Scanner.
  // @doc-ui-step 2 Ein erkannter Code wird normalisiert, gesucht und bei gueltigem Treffer in den Zahlungsdialog uebernommen.
  // @doc-ui-result Der Bezahlvorgang kann direkt aus einem Scan heraus fortgesetzt werden.
  if (btnScanQr && qrContainer && btnStopScan) {
    const setQrContainerVisible = (visible) => {
      // @doc-note Navigationsstack: Sichtbarkeit ueber die zentrale Modal-Steuerung schalten, damit
      //           die System-Zurueck-Geste den Scanner-Dialog schliesst statt die App zu beenden.
      if (visible) {
        window.appOpenModal(qrContainer);
      } else {
        window.appCloseModal(qrContainer);
      }
    };

    const ensureQrScanner = () => {
      if (!html5QrcodeScanner) {
        html5QrcodeScanner = new Html5Qrcode('qr_reader');
      }
      return html5QrcodeScanner;
    };

    const getQrBoxSize = () => {
      const maxWidth = Math.min(window.innerWidth || 360, 360);
      const size = Math.max(180, Math.min(280, maxWidth - 80));
      return { width: size, height: size };
    };

    const findBackCameraId = async () => {
      if (typeof Html5Qrcode.getCameras !== 'function') {
        return null;
      }
      try {
        const cameras = await Html5Qrcode.getCameras();
        if (!Array.isArray(cameras) || cameras.length === 0) {
          return null;
        }
        const preferredCamera = cameras.find((camera) => /back|rear|environment/i.test(String(camera.label || '')));
        return String((preferredCamera || cameras[0]).id || '');
      } catch {
        return null;
      }
    };

    const startQrScanner = async () => {
      if (qrScannerActive) {
        return;
      }
      if (typeof Html5Qrcode !== 'function') {
        setQrContainerVisible(false);
        alert('QR-Scanner konnte nicht geladen werden.');
        return;
      }

      const scanner = ensureQrScanner();
      const config = { fps: 10, qrbox: getQrBoxSize() };
      const cameraCandidates = [
        { facingMode: { exact: 'environment' } },
        { facingMode: 'environment' },
      ];
      const backCameraId = await findBackCameraId();
      if (backCameraId) {
        cameraCandidates.unshift(backCameraId);
      }

      let lastError = null;
      for (const cameraConfig of cameraCandidates) {
        try {
          await scanner.start(
            cameraConfig,
            config,
            (decodedText) => {
              // @doc-note Nach erfolgreichem Scan wird die Kamera sofort gestoppt, um Doppeltrigger zu vermeiden.
              stopQrScanner({ hide: true }).then(() => {
                const norm = normalizeCode(decodedText);
                if (norm.length < 10) {
                  setAjaxAlert('error', 'Kasse', 'Gescannter Code ungültig.');
                  return;
                }
                cashCodeInput.value = decodedText;

                // @doc-note Bei gueltigem Code wird der Teilnehmer geladen und direkt fuer den Zahlungsdialog vorbereitet.
                appFetchJson(`admin.php?ajax_action=search&code=${encodeURIComponent(decodedText)}`)
                  .then(({ ok, data }) => {
                    const rows = ok && data && data.success && Array.isArray(data.data) ? data.data : [];
                    if (rows.length > 0) {
                      const match = rows[0];
                      if (parseInt(match.bezahlt) === 1) {
                        setAjaxAlert('error', 'Kasse', `Teilnehmer bereits bezahlt am ${String(match.bezahlt_am || '—')}`);
                      } else {
                        openAssignModal(match.code, `${match.vorname} ${match.nachname}`, match.suggested_startnummer, true);
                      }
                    } else {
                      setAjaxAlert('error', 'Kasse', 'Code nicht in Teilnehmerliste gefunden.');
                    }
                  })
                  .catch(() => {
                    setAjaxAlert('error', 'Kasse', 'Netzwerkfehler beim Scannen.');
                  });
              }).catch(err => {
                console.error('Failed to stop scanning', err);
              });
            },
            () => {
              // @doc-note Laufende Parse-Fehler werden waehrend des Scanvorgangs bewusst ignoriert.
            }
          );
          qrScannerActive = true;
          return;
        } catch (err) {
          lastError = err;
        }
      }

      setQrContainerVisible(false);
      console.error('QR scanner start failed', lastError);
      alert('Kamera konnte nicht gestartet werden. Bitte Berechtigungen prüfen.');
    };

    const stopQrScanner = async ({ hide = true } = {}) => {
      if (!html5QrcodeScanner || !qrScannerActive) {
        if (hide) {
          setQrContainerVisible(false);
        }
        return;
      }
      try {
        await html5QrcodeScanner.stop();
      } catch (err) {
        console.error('Failed to stop scanning', err);
      } finally {
        qrScannerActive = false;
        try {
          await html5QrcodeScanner.clear();
        } catch {
        }
        html5QrcodeScanner = null;
        if (hide) {
          setQrContainerVisible(false);
        }
      }
    };

    btnScanQr.addEventListener('click', async () => {
      ajaxResult.replaceChildren();
      setQrContainerVisible(true);
      try {
        await startQrScanner();
      } catch (err) {
        console.error('QR scanner setup failed', err);
        await stopQrScanner({ hide: true });
      }
    });

    btnStopScan.addEventListener('click', async () => {
      await stopQrScanner({ hide: true });
    });

    if (btnCloseScan) {
      btnCloseScan.addEventListener('click', async () => {
        await stopQrScanner({ hide: true });
      });
    }

    qrContainer.addEventListener('click', async (e) => {
      if (e.target === qrContainer) {
        await stopQrScanner({ hide: true });
      }
    });

    // @doc-note Escape prueft den Scanner-Status (nicht aria-hidden), weil die zentrale Modal-Steuerung
    //           das Overlay bereits zuvor ausblenden kann; so wird die Kamera in jedem Fall sauber gestoppt.
    document.addEventListener('keydown', async (e) => {
      if (e.key === 'Escape' && qrScannerActive) {
        await stopQrScanner({ hide: true });
      }
    });
  }

});

// @doc-section webauthn-client
// @doc-purpose Steuert die biometrische Anmeldung und Registrierung per WebAuthn.
const waB64urlEncode = (bytes) => {
  const chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
  let s = '';
  const len = bytes.length;
  for (let i = 0; i < len; i += 3) {
    const b1 = bytes[i], b2 = i + 1 < len ? bytes[i + 1] : 0, b3 = i + 2 < len ? bytes[i + 2] : 0;
    s += chars[b1 >> 2];
    s += chars[((b1 & 3) << 4) | (b2 >> 4)];
    s += i + 1 < len ? chars[((b2 & 15) << 2) | (b3 >> 6)] : '=';
    s += i + 2 < len ? chars[b3 & 63] : '=';
  }
  return s.replace(/=+$/g, '');
};
const waB64urlDecode = (s) => {
  const chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
  const pad = s.length % 4;
  if (pad) s += '='.repeat(4 - pad);
  const out = [];
  for (let i = 0; i < s.length; i += 4) {
    const e1 = chars.indexOf(s[i]), e2 = chars.indexOf(s[i + 1]);
    const e3 = s[i + 2] === '=' ? 0 : chars.indexOf(s[i + 2]);
    const e4 = s[i + 3] === '=' ? 0 : chars.indexOf(s[i + 3]);
    out.push((e1 << 2) | (e2 >> 4));
    if (s[i + 2] !== '=') out.push(((e2 & 15) << 4) | (e3 >> 2));
    if (s[i + 3] !== '=') out.push(((e3 & 3) << 6) | e4);
  }
  return new Uint8Array(out);
};
const waStrToBytes = (s) => new TextEncoder().encode(s);

// @doc-note CSRF-Token fuer alle WebAuthn-fetch()-Requests aus dem Meta-Tag lesen.
const waCsrfToken = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

const waLoginBtn = document.getElementById('webauthn_login_btn');
const waLoginStatus = document.getElementById('webauthn_login_status');
// @doc-note ARCH-14: In-Flight-Guard gegen mehrfaches Ausloesen der biometrischen Anmeldung.
let waLoginInFlight = false;
if (waLoginBtn) {
  waLoginBtn.addEventListener('click', async () => {
    if (waLoginInFlight) {
      return;
    }
    if (!window.PublicKeyCredential) {
      if (waLoginStatus) waLoginStatus.textContent = 'Biometrische Anmeldung wird in diesem Browser nicht unterstützt.';
      return;
    }
    const username = (document.getElementById('login_username') || {}).value || '';
    if (!username) {
      if (waLoginStatus) waLoginStatus.textContent = 'Bitte zuerst den Benutzernamen eingeben.';
      return;
    }
    waLoginInFlight = true;
    try {
      const fd = new FormData();
      fd.append('webauthn_action', 'login_challenge');
      fd.append('username', username);
      fd.append('csrf_token', waCsrfToken);
      const { ok, data } = await appFetchJson('admin.php', { method: 'POST', body: fd });
      if (!ok || !data || !data.success) {
        if (waLoginStatus) waLoginStatus.textContent = (data && data.error) || 'Fehler.';
        return;
      }
      const challenge = waB64urlDecode(data.challenge);
      const allow = data.allowCredentials.map(c => ({ type: c.type, id: waB64urlDecode(c.id) }));
      const assertion = await navigator.credentials.get({
        publicKey: {
          challenge,
          rpId: data.rpId,
          allowCredentials: allow,
          userVerification: data.userVerification,
          timeout: data.timeout || 60000,
        }
      });
      const fd2 = new FormData();
      fd2.append('webauthn_action', 'login');
      fd2.append('csrf_token', waCsrfToken);
      fd2.append('credential_id', waB64urlEncode(new Uint8Array(assertion.rawId)));
      fd2.append('client_data_json', waB64urlEncode(new Uint8Array(assertion.response.clientDataJSON)));
      fd2.append('authenticator_data', waB64urlEncode(new Uint8Array(assertion.response.authenticatorData)));
      fd2.append('signature', waB64urlEncode(new Uint8Array(assertion.response.signature)));
      const { data: data2 } = await appFetchJson('admin.php', { method: 'POST', body: fd2 });
      if (data2 && data2.success) {
        if (waLoginStatus) waLoginStatus.textContent = 'Anmeldung erfolgreich. Leite weiter…';
        setTimeout(() => { location.href = data2.redirect || 'admin.php'; }, 300);
      } else {
        if (waLoginStatus) waLoginStatus.textContent = (data2 && data2.error) || 'Anmeldung fehlgeschlagen.';
      }
    } catch (e) {
      if (waLoginStatus) waLoginStatus.textContent = 'Biometrische Anmeldung abgebrochen oder fehlgeschlagen.';
    } finally {
      waLoginInFlight = false;
    }
  });
}

const waRegisterBtn = document.getElementById('webauthn_register_btn');
const waRegisterStatus = document.getElementById('webauthn_register_status');
// @doc-note ARCH-14: In-Flight-Guard gegen mehrfaches Ausloesen der WebAuthn-Registrierung.
let waRegisterInFlight = false;
if (waRegisterBtn) {
  waRegisterBtn.addEventListener('click', async () => {
    if (waRegisterInFlight) {
      return;
    }
    if (!window.PublicKeyCredential) {
      if (waRegisterStatus) waRegisterStatus.textContent = 'WebAuthn wird in diesem Browser nicht unterstützt.';
      return;
    }
    waRegisterInFlight = true;
    try {
      const fd = new FormData();
      fd.append('webauthn_action', 'register_challenge');
      fd.append('csrf_token', waCsrfToken);
      const { ok, data } = await appFetchJson('admin.php', { method: 'POST', body: fd });
      if (!ok || !data || !data.success) {
        if (waRegisterStatus) waRegisterStatus.textContent = (data && data.error) || 'Fehler.';
        return;
      }
      const challenge = waB64urlDecode(data.challenge);
      const userId = waStrToBytes(data.user.id);
      const cred = await navigator.credentials.create({
        publicKey: {
          challenge,
          rp: data.rp,
          user: { id: userId, name: data.user.name, displayName: data.user.displayName },
          pubKeyCredParams: data.pubKeyCredParams,
          authenticatorSelection: data.authenticatorSelection,
          timeout: data.timeout,
          attestation: data.attestation,
        }
      });
      const credName = (document.getElementById('webauthn_credential_name') || {}).value || '';
      const fd2 = new FormData();
      fd2.append('webauthn_action', 'register');
      fd2.append('csrf_token', waCsrfToken);
      fd2.append('client_data_json', waB64urlEncode(new Uint8Array(cred.response.clientDataJSON)));
      fd2.append('attestation_object', waB64urlEncode(new Uint8Array(cred.response.attestationObject)));
      fd2.append('credential_name', credName);
      const { data: data2 } = await appFetchJson('admin.php', { method: 'POST', body: fd2 });
      if (data2 && data2.success) {
        if (waRegisterStatus) waRegisterStatus.textContent = data2.message || 'Schlüssel registriert.';
        setTimeout(() => location.reload(), 1000);
      } else {
        if (waRegisterStatus) waRegisterStatus.textContent = (data2 && data2.error) || 'Registrierung fehlgeschlagen.';
      }
    } catch (e) {
      if (waRegisterStatus) waRegisterStatus.textContent = 'Registrierung abgebrochen oder fehlgeschlagen.';
    } finally {
      waRegisterInFlight = false;
    }
  });
}
