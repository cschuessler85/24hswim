/**
 * @doc-file
 * @doc-id live_web.assets.export
 * @doc-kind frontend-controller
 * @doc-purpose Steuert die Exportseite: Spaltenauswahl, Reihenfolge der Exportspalten, Quellenwechsel
 *             und spaltengenaue Vorschautabelle - ohne Inline-JavaScript (CSP ohne 'unsafe-inline').
 * @doc-entry Wird am Ende von live_app/export.php per <script src=".../export.js"> geladen (nach app.js).
 * @doc-input Formular #export-form mit data-default-columns, Checkboxen input[name="columns[]"],
 *            verstecktes Feld #column_order sowie die Vorschautabelle #export_preview_table.
 * @doc-output Aktualisiert die Spaltenreihenfolge, sendet das Formular bei Quellenwechsel und macht
 *             die Vorschautabelle spaltenverstellbar.
 * @doc-side-effects Liest/schreibt Spaltenbreiten im LocalStorage und sendet Formular-Submits.
 */
(function () {
  'use strict';

  var form = document.getElementById('export-form');
  var list = document.getElementById('selected-columns');
  var hiddenOrder = document.getElementById('column_order');
  var sourceSelect = document.getElementById('source');
  var checkboxSelector = 'input[name="columns[]"]';
  var defaultOrder = String((form && form.getAttribute('data-default-columns')) || '')
    .split(',')
    .filter(function (value) { return value !== ''; });

  // @doc-note ARCH-01: Der Quellenwechsel ersetzt das fruehere Inline-onchange am <select>.
  if (sourceSelect && form) {
    sourceSelect.addEventListener('change', function () {
      form.submit();
    });
  }

  if (!form || !list || !hiddenOrder) {
    return;
  }

  /**
   * @doc-function live_web.assets.export.getCheckboxes
   * @doc-purpose Liefert alle Spalten-Checkboxen als Array.
   * @returns {Array<HTMLInputElement>} Liste der Checkboxen.
   */
  function getCheckboxes() {
    return Array.prototype.slice.call(document.querySelectorAll(checkboxSelector));
  }

  /**
   * @doc-function live_web.assets.export.getSelectedKeys
   * @doc-purpose Ermittelt die Schluessel aller ausgewaehlten Spalten.
   * @returns {Array<string>} Schluessel der ausgewaehlten Spalten.
   */
  function getSelectedKeys() {
    return getCheckboxes()
      .filter(function (checkbox) { return checkbox.checked; })
      .map(function (checkbox) { return checkbox.value; });
  }

  /**
   * @doc-function live_web.assets.export.getColumnLabel
   * @doc-purpose Liest die Beschriftung einer Spalte aus der zugehoerigen Checkbox.
   * @param {string} key Spalten-Schluessel.
   * @returns {string} Beschriftung oder der Schluessel selbst.
   */
  function getColumnLabel(key) {
    var checkbox = document.querySelector(checkboxSelector + '[value="' + CSS.escape(key) + '"]');
    if (!checkbox) {
      return key;
    }
    var label = checkbox.closest('label');
    return label ? label.textContent.trim() : key;
  }

  /**
   * @doc-function live_web.assets.export.renderSelectedColumns
   * @doc-purpose Rendert die Liste der ausgewaehlten Spalten samt Reihenfolge und aktualisiert das
   *             versteckte Reihenfolge-Feld.
   * @returns {void}
   */
  function renderSelectedColumns() {
    var selectedKeys = getSelectedKeys();
    var orderedKeys = hiddenOrder.value
      .split(',')
      .map(function (value) { return value.trim(); })
      .filter(function (value) { return value !== ''; })
      .filter(function (value, index, array) { return array.indexOf(value) === index; })
      .filter(function (value) { return selectedKeys.indexOf(value) !== -1; });

    selectedKeys.forEach(function (key) {
      if (orderedKeys.indexOf(key) === -1) {
        orderedKeys.push(key);
      }
    });

    hiddenOrder.value = orderedKeys.join(',');
    list.innerHTML = '';

    if (orderedKeys.length === 0) {
      list.innerHTML = '<div class="empty-state">Noch keine Spalten ausgewählt.</div>';
      return;
    }

    orderedKeys.forEach(function (key, index) {
      var item = document.createElement('div');
      item.className = 'selected-item';

      var title = document.createElement('strong');
      title.textContent = getColumnLabel(key);

      var actions = document.createElement('div');
      actions.className = 'item-actions';

      var upButton = document.createElement('button');
      upButton.type = 'button';
      upButton.className = 'icon-btn';
      upButton.textContent = '↑';
      upButton.disabled = index === 0;
      upButton.addEventListener('click', function () {
        var swap = orderedKeys[index - 1];
        orderedKeys[index - 1] = orderedKeys[index];
        orderedKeys[index] = swap;
        hiddenOrder.value = orderedKeys.join(',');
        renderSelectedColumns();
      });

      var downButton = document.createElement('button');
      downButton.type = 'button';
      downButton.className = 'icon-btn';
      downButton.textContent = '↓';
      downButton.disabled = index === orderedKeys.length - 1;
      downButton.addEventListener('click', function () {
        var swap = orderedKeys[index + 1];
        orderedKeys[index + 1] = orderedKeys[index];
        orderedKeys[index] = swap;
        hiddenOrder.value = orderedKeys.join(',');
        renderSelectedColumns();
      });

      actions.appendChild(upButton);
      actions.appendChild(downButton);
      item.appendChild(title);
      item.appendChild(actions);
      list.appendChild(item);
    });
  }

  var selectAllButton = document.getElementById('select-all-columns');
  if (selectAllButton) {
    selectAllButton.addEventListener('click', function () {
      getCheckboxes().forEach(function (checkbox) {
        checkbox.checked = true;
      });
      renderSelectedColumns();
    });
  }

  var resetButton = document.getElementById('reset-default-columns');
  if (resetButton) {
    resetButton.addEventListener('click', function () {
      getCheckboxes().forEach(function (checkbox) {
        checkbox.checked = defaultOrder.indexOf(checkbox.value) !== -1;
      });
      hiddenOrder.value = defaultOrder.join(',');
      renderSelectedColumns();
    });
  }

  getCheckboxes().forEach(function (checkbox) {
    checkbox.addEventListener('change', renderSelectedColumns);
  });

  form.addEventListener('submit', function () {
    renderSelectedColumns();
  });

  renderSelectedColumns();
  // @doc-note ARCH-17: geteilter Resize-Helfer aus app.js statt lokaler Doppel-Implementierung.
  if (typeof window.appSetupResizableTable === 'function') {
    window.appSetupResizableTable(document.getElementById('export_preview_table'), {
      storageKey: 'export_preview_table_widths',
      minWidth: 110
    });
  }
})();
