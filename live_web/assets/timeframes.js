/**
 * @doc-file
 * @doc-id live_web.assets.timeframes
 * @doc-kind frontend-controller
 * @doc-purpose Steuert die Zeitfenster-Tabelle (Textfilter, Spaltensichtbarkeit, Spaltenbreiten-Resize) ohne
 *             Inline-JavaScript, damit eine strikte CSP ohne 'unsafe-inline' greift.
 * @doc-entry Wird am Ende von timeframes.php per <script src=".../timeframes.js"> geladen.
 * @doc-input Tabellenmarkup mit data-col-key/data-column-toggle/data-resize-col sowie die Felder
 *            #timeframes_filter, #timeframes_table, #timeframes_table_empty, #timeframes_visible_count.
 * @doc-output Blendet Zeilen/Spalten ein oder aus und aktualisiert den Sichtbarkeitszaehler.
 * @doc-side-effects Liest/schreibt die Spaltenkonfiguration im LocalStorage.
 */
(function () {
  'use strict';

  var filterInput = document.getElementById('timeframes_filter');
  var table = document.getElementById('timeframes_table');
  var emptyState = document.getElementById('timeframes_table_empty');
  var visibleCount = document.getElementById('timeframes_visible_count');
  var columnToggles = Array.prototype.slice.call(document.querySelectorAll('[data-column-toggle]'));
  var resizeHandles = Array.prototype.slice.call(document.querySelectorAll('[data-resize-col]'));

  if (!table) {
    return;
  }

  var storageKey = 'timeframes_table_columns';
  var widthStorageKey = 'timeframes_table_column_widths';
  var headerMap = {};
  var colMap = {};
  var minColumnWidths = {
    name: 160,
    start: 140,
    end: 140,
    status: 110,
    sort: 90,
    actions: 220
  };
  var resizeState = null;
  Array.prototype.forEach.call(table.querySelectorAll('thead th[data-col-key]'), function (th, index) {
    headerMap[th.getAttribute('data-col-key')] = index;
  });
  Array.prototype.forEach.call(table.querySelectorAll('col[data-col-key]'), function (col) {
    colMap[col.getAttribute('data-col-key')] = col;
  });

  /**
   * @doc-function live_web.assets.timeframes.getColumnWidth
   * @doc-purpose Ermittelt die aktuelle Breite einer Tabellenspalte in Pixeln.
   * @param {string} key Spalten-Schluessel.
   * @returns {number} Breite in Pixeln (Fallback: Mindestbreite).
   */
  function getColumnWidth(key) {
    var col = colMap[key];
    if (col) {
      var colWidth = Math.round(col.getBoundingClientRect().width);
      if (colWidth > 0) {
        return colWidth;
      }
    }
    var th = table.querySelector('thead th[data-col-key="' + key + '"]');
    return th ? Math.round(th.getBoundingClientRect().width) : (minColumnWidths[key] || 120);
  }

  /**
   * @doc-function live_web.assets.timeframes.setColumnWidth
   * @doc-purpose Setzt die Breite einer Spalte unter Beachtung der Mindestbreite.
   * @param {string} key Spalten-Schluessel.
   * @param {number} width Gewuenschte Breite in Pixeln.
   * @returns {void}
   */
  function setColumnWidth(key, width) {
    if (!colMap[key]) {
      return;
    }
    var safeWidth = Math.max(minColumnWidths[key] || 120, Math.round(width));
    colMap[key].style.width = safeWidth + 'px';
  }

  /**
   * @doc-function live_web.assets.timeframes.persistColumnWidths
   * @doc-purpose Speichert die aktuellen Spaltenbreiten im LocalStorage.
   * @returns {void}
   */
  function persistColumnWidths() {
    var state = {};
    Object.keys(colMap).forEach(function (key) {
      state[key] = getColumnWidth(key);
    });
    try {
      localStorage.setItem(widthStorageKey, JSON.stringify(state));
    } catch (e) {}
  }

  /**
   * @doc-function live_web.assets.timeframes.updateVisibleCount
   * @doc-purpose Aktualisiert den Zaehler sichtbarer Zeilen und den Leerzustand.
   * @returns {void}
   */
  function updateVisibleCount() {
    if (!visibleCount) {
      return;
    }
    var rows = Array.prototype.slice.call(table.querySelectorAll('tbody tr'));
    var visibleRows = rows.filter(function (row) {
      return !row.hidden;
    }).length;
    visibleCount.textContent = visibleRows + ' / ' + rows.length + ' sichtbar';
    if (emptyState) {
      emptyState.hidden = visibleRows !== 0;
    }
  }

  /**
   * @doc-function live_web.assets.timeframes.applyFilter
   * @doc-purpose Filtert die Tabellenzeilen anhand des Suchfelds.
   * @returns {void}
   */
  function applyFilter() {
    var query = filterInput ? String(filterInput.value || '').toLowerCase().trim() : '';
    Array.prototype.forEach.call(table.querySelectorAll('tbody tr'), function (row) {
      var haystack = String(row.textContent || '').toLowerCase();
      row.hidden = query !== '' && haystack.indexOf(query) === -1;
    });
    updateVisibleCount();
  }

  /**
   * @doc-function live_web.assets.timeframes.applyColumnVisibility
   * @doc-purpose Blendet Spalten anhand der Umschalter ein/aus und speichert optional den Zustand.
   * @param {boolean} save Ob die Sichtbarkeit im LocalStorage gespeichert werden soll.
   * @returns {void}
   */
  function applyColumnVisibility(save) {
    var state = {};
    columnToggles.forEach(function (toggle) {
      var key = toggle.getAttribute('data-column-toggle');
      var index = headerMap[key];
      var isVisible = !!toggle.checked;
      state[key] = isVisible;
      if (typeof index !== 'number') {
        return;
      }
      if (colMap[key]) {
        colMap[key].hidden = !isVisible;
      }
      Array.prototype.forEach.call(table.querySelectorAll('tr'), function (row) {
        if (row.children[index]) {
          row.children[index].hidden = !isVisible;
        }
      });
    });
    if (save) {
      try {
        localStorage.setItem(storageKey, JSON.stringify(state));
      } catch (e) {}
    }
  }

  try {
    var savedState = JSON.parse(localStorage.getItem(storageKey) || '{}');
    columnToggles.forEach(function (toggle) {
      var key = toggle.getAttribute('data-column-toggle');
      if (Object.prototype.hasOwnProperty.call(savedState, key)) {
        toggle.checked = !!savedState[key];
      }
    });
  } catch (e) {}

  try {
    var savedWidths = JSON.parse(localStorage.getItem(widthStorageKey) || '{}');
    Object.keys(savedWidths).forEach(function (key) {
      if (Object.prototype.hasOwnProperty.call(colMap, key) && Number(savedWidths[key]) > 0) {
        setColumnWidth(key, Number(savedWidths[key]));
      }
    });
  } catch (e) {}

  if (filterInput) {
    filterInput.addEventListener('input', applyFilter);
  }
  columnToggles.forEach(function (toggle) {
    toggle.addEventListener('change', function () {
      applyColumnVisibility(true);
    });
  });
  resizeHandles.forEach(function (handle) {
    handle.addEventListener('pointerdown', function (event) {
      var key = handle.getAttribute('data-resize-col');
      if (!key || !colMap[key] || colMap[key].hidden) {
        return;
      }
      resizeState = {
        key: key,
        startX: event.clientX,
        startWidth: getColumnWidth(key),
        handle: handle
      };
      handle.classList.add('is-active');
      document.body.style.cursor = 'col-resize';
      document.body.style.userSelect = 'none';
      event.preventDefault();
    });
  });
  window.addEventListener('pointermove', function (event) {
    if (!resizeState) {
      return;
    }
    setColumnWidth(resizeState.key, resizeState.startWidth + (event.clientX - resizeState.startX));
  });
  window.addEventListener('pointerup', function () {
    if (!resizeState) {
      return;
    }
    resizeState.handle.classList.remove('is-active');
    resizeState = null;
    document.body.style.cursor = '';
    document.body.style.userSelect = '';
    persistColumnWidths();
  });

  applyColumnVisibility(false);
  applyFilter();
})();
