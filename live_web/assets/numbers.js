/**
 * @doc-file
 * @doc-id live_web.assets.numbers
 * @doc-kind frontend-controller
 * @doc-purpose Steuert die Startnummernverwaltung (Tab-Umschaltung, Statusfilter, Freigabe-/Zuweisungsdialog)
 *             vollstaendig ohne Inline-JavaScript, damit eine strikte CSP ohne 'unsafe-inline' greift.
 * @doc-entry Wird am Ende von numbers.php per <script src=".../numbers.js"> geladen.
 * @doc-input data-Attribute am <body> (data-can-assign, data-can-unassign), an den Nummernfeldern
 *            (data-status/data-info/data-info-raw/data-num) sowie Tab-Marker data-tab. Die Dialogsteuerung
 *            ([data-modal-open]/[data-modal-close]) erfolgt zentral in app.js.
 * @doc-output Aktualisiert DOM-Zustand (Tabs, Filter, Dialoge) und setzt Formularaktionen.
 * @doc-side-effects Liest/schreibt sessionStorage (Filter-/Tab-Zustand) und localStorage (Theme).
 */
(function () {
  'use strict';

  var body = document.body;
  var CAN_ASSIGN = !!body && body.getAttribute('data-can-assign') === '1';
  var CAN_UNASSIGN = !!body && body.getAttribute('data-can-unassign') === '1';

  var currentTab = 0;

  /**
   * @doc-function live_web.assets.numbers.switchTab
   * @doc-purpose Wechselt den sichtbaren Nummernbereich und markiert den aktiven Tab.
   * @param {number} index Tab-Index (0-4).
   * @returns {void}
   */
  function switchTab(index) {
    currentTab = index;
    sessionStorage.setItem('num_currentTab', String(currentTab));
    document.querySelectorAll('.tab-btn').forEach(function (btn, i) {
      if (i === currentTab) {
        btn.classList.remove('btn-secondary');
        btn.classList.add('btn-primary');
      } else {
        btn.classList.remove('btn-primary');
        btn.classList.add('btn-secondary');
      }
    });
    applyFilter();
  }

  /**
   * @doc-function live_web.assets.numbers.applyFilter
   * @doc-purpose Filtert die Nummernfelder nach Status, Suchtext und aktivem Tab.
   * @returns {void}
   */
  function applyFilter() {
    var statusEl = document.getElementById('statusFilter');
    var searchEl = document.getElementById('searchFilter');
    var status = statusEl ? statusEl.value : 'all';
    var search = searchEl ? searchEl.value.toLowerCase() : '';

    sessionStorage.setItem('num_statusFilter', status);
    sessionStorage.setItem('num_searchFilter', search);

    var boxes = document.querySelectorAll('.num-box');

    var tabRanges = [
      { min: 1, max: 200 },
      { min: 201, max: 400 },
      { min: 401, max: 600 },
      { min: 601, max: 800 },
      { min: 801, max: 999 }
    ];
    var range = tabRanges[currentTab] || tabRanges[0];

    boxes.forEach(function (box) {
      var bStatus = box.getAttribute('data-status');
      var bInfo = box.getAttribute('data-info');
      var bNumStr = box.getAttribute('data-num');
      var bNum = parseInt(bNumStr, 10);

      var matchStatus = (status === 'all' || status === bStatus);
      var matchSearch = (search === '' || bInfo.indexOf(search) !== -1 || bNumStr.indexOf(search) !== -1);
      var matchTab = (bNum >= range.min && bNum <= range.max);

      // @doc-note Bei aktiver Suche wird der Tab-Filter bewusst aufgehoben, damit Treffer global sichtbar bleiben.
      if (search !== '') {
        matchTab = true;
      }

      if (matchStatus && matchSearch && matchTab) {
        box.style.display = 'block';
      } else {
        box.style.display = 'none';
      }
    });
  }

  /**
   * @doc-function live_web.assets.numbers.openNumModal
   * @doc-purpose Oeffnet den Dialog fuer eine einzelne Startnummer und blendet je Status die passenden Aktionen ein.
   * @param {number} num Startnummer.
   * @param {string} status Status der Nummer ("frei", "reserviert", "vergeben").
   * @param {string} info Zusatzinfo (Team/Person).
   * @returns {void}
   */
  function openNumModal(num, status, info) {
    document.getElementById('m_num').innerText = String(num).padStart(3, '0');
    document.getElementById('m_num_input').value = num;

    var infoBox = document.getElementById('m_info_box');
    var actionsBox = document.getElementById('m_actions');
    var assignBox = document.getElementById('m_assign_box');
    var btnFree = document.getElementById('btn_free');
    var btnAssign = document.getElementById('btn_assign');
    var actionInput = document.getElementById('m_action_input');
    var tSelect = document.getElementById('t_select');

    // Zuruecksetzen
    tSelect.value = '';
    tSelect.required = false;
    document.getElementById('t_search').value = '';
    filterTeilnehmer();

    btnFree.onclick = null;
    btnAssign.onclick = null;
    btnFree.style.display = 'none';
    btnAssign.style.display = 'none';
    assignBox.style.display = 'none';
    actionsBox.style.display = 'none';

    function renderInfo(lines) {
      infoBox.replaceChildren();
      lines.forEach(function (line, index) {
        var strong = document.createElement('strong');
        strong.textContent = line.label + ':';
        infoBox.appendChild(strong);
        infoBox.appendChild(document.createTextNode(' ' + line.value));
        if (index < lines.length - 1) {
          infoBox.appendChild(document.createElement('br'));
        }
      });
    }

    if (status === 'frei') {
      renderInfo([{ label: 'Status', value: 'Frei' }]);
      if (CAN_ASSIGN) {
        actionsBox.style.display = 'block';
        assignBox.style.display = 'block';
        btnAssign.style.display = 'block';
        actionInput.value = 'assign';
        tSelect.required = true;
        btnAssign.onclick = function () {
          actionInput.value = 'assign';
          tSelect.required = true;
        };
      }
    } else if (status === 'reserviert') {
      renderInfo([
        { label: 'Status', value: 'Reserviert' },
        { label: 'Für', value: String(info || '') }
      ]);
      if (CAN_ASSIGN) {
        actionsBox.style.display = 'block';
        assignBox.style.display = 'block';
        btnAssign.style.display = 'inline-block';
        actionInput.value = 'assign';
        tSelect.required = true;
        btnAssign.onclick = function () {
          actionInput.value = 'assign';
          tSelect.required = true;
        };
      }
      if (CAN_UNASSIGN) {
        actionsBox.style.display = 'block';
        btnFree.style.display = 'inline-block';
        btnFree.onclick = function () {
          actionInput.value = 'free';
          tSelect.required = false;
          return confirm('Wirklich freigeben?');
        };
      }
    } else if (status === 'vergeben') {
      renderInfo([
        { label: 'Status', value: 'Vergeben' },
        { label: 'An', value: String(info || '') }
      ]);
      if (CAN_UNASSIGN) {
        actionsBox.style.display = 'block';
        btnFree.style.display = 'block';
        actionInput.value = 'free';
        btnFree.onclick = function () {
          actionInput.value = 'free';
          return confirm('Wirklich freigeben? Wenn diese Nummer einem Teilnehmer zugeordnet war, verliert er sie.');
        };
      }
    }

    // @doc-note Navigationsstack: Dialog ueber die zentrale Modal-Steuerung (app.js) oeffnen, damit die
    //           System-Zurueck-Geste den Startnummerndialog zuerst schliesst statt die App zu beenden.
    window.appOpenModal(document.getElementById('modalNum'));
  }

  /**
   * @doc-function live_web.assets.numbers.filterTeilnehmer
   * @doc-purpose Filtert die Auswahlliste der Teilnehmer im Zuweisungsdialog nach Suchtext.
   * @returns {void}
   */
  function filterTeilnehmer() {
    var searchInput = document.getElementById('t_search');
    var select = document.getElementById('t_select');
    if (!searchInput || !select) {
      return;
    }
    var search = searchInput.value.toLowerCase();
    var options = select.options;
    for (var i = 1; i < options.length; i++) { // Platzhalter (Index 0) ueberspringen
      var text = options[i].text.toLowerCase();
      options[i].style.display = text.indexOf(search) !== -1 ? '' : 'none';
    }
  }

  /**
   * @doc-function live_web.assets.numbers.init
   * @doc-purpose Verdrahtet nach dem Laden alle Interaktionen (Tabs, Filter, Dialoge, Theme) per Event-Delegation.
   * @returns {void}
   */
  function init() {
    var savedStatus = sessionStorage.getItem('num_statusFilter');
    var savedSearch = sessionStorage.getItem('num_searchFilter');
    var savedTab = sessionStorage.getItem('num_currentTab');

    var statusEl = document.getElementById('statusFilter');
    var searchEl = document.getElementById('searchFilter');
    if (savedStatus && statusEl) {
      statusEl.value = savedStatus;
    }
    if (savedSearch && searchEl) {
      searchEl.value = savedSearch;
    }

    if (savedTab !== null) {
      switchTab(parseInt(savedTab, 10));
    } else {
      switchTab(0);
    }

    if (statusEl) {
      statusEl.addEventListener('change', applyFilter);
    }
    if (searchEl) {
      searchEl.addEventListener('input', applyFilter);
    }

    var tabs = document.querySelectorAll('.tab-btn');
    tabs.forEach(function (btn, i) {
      btn.addEventListener('click', function () {
        switchTab(i);
      });
    });

    var tSearch = document.getElementById('t_search');
    if (tSearch) {
      tSearch.addEventListener('input', filterTeilnehmer);
    }

    // @doc-note Ein Doppelklick auf den Teilnehmer-Select uebernimmt die Auswahl direkt in die Zuweisung.
    var tSelect = document.getElementById('t_select');
    if (tSelect) {
      tSelect.addEventListener('dblclick', function () {
        if (this.value) {
          document.getElementById('btn_assign').click();
        }
      });
    }

    // @doc-note SEC-08: Klick auf eine Startnummer per Event-Delegation statt Inline-onclick.
    var numbersGrid = document.getElementById('numbersGrid');
    if (numbersGrid) {
      numbersGrid.addEventListener('click', function (ev) {
        var box = ev.target.closest('.num-box');
        if (!box || box.classList.contains('readonly')) {
          return;
        }
        var num = parseInt(box.getAttribute('data-num') || '0', 10) || 0;
        var status = box.getAttribute('data-status') || 'frei';
        var info = box.getAttribute('data-info-raw') || '';
        openNumModal(num, status, info);
      });
    }

    // @doc-note Das Oeffnen/Schliessen aller Dialoge ([data-modal-open]/[data-modal-close], Backdrop,
    //           Escape) erfolgt zentral in app.js (window.appOpenModal/appCloseModal) und integriert
    //           den Navigationsstack. Hier bewusst keine eigene Verdrahtung, um Doppel-Handler zu vermeiden.
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
