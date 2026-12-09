/**
 * @doc-file
 * @doc-id live_web.assets.devops
 * @doc-kind frontend-controller
 * @doc-purpose Steuert die Dev-Ops-Konsole (Kill-Switch): Status laden, Datenbank sichern/leeren, Benutzer
 *             zuruecksetzen, Uebungsdaten erzeugen, 24h-Event simulieren und Bericht/Job-Log anzeigen.
 * @doc-entry Wird von live_app/devops.php eingebunden (Zero-CDN, Vanilla JS).
 * @doc-input CSRF-Token aus #devops_csrf, Formularwerte der Dev-Ops-Konsole.
 * @doc-output Dynamische Aktualisierung von Status, Hinweisen und Job-Ausgabe.
 * @doc-side-effects Sendet AJAX-Requests an devops.php und aktualisiert das DOM.
 */

/**
 * @doc-ui-flow devops-killswitch
 * @doc-purpose Kill-Switch-Ablauf der Dev-Ops-Konsole (Sichern -> optional Leeren -> optional Admin-Reset).
 * @doc-ui-step 1 "Datenbank sichern" ausloesen (devops_backup, bevorzugt als Hintergrundjob).
 * @doc-ui-step 2 "Sichern & leeren" mit Bestaetigung (devops_wipe); Fail-Closed: Backup immer vor Wipe.
 * @doc-ui-step 3 Optional Standard-Admin anlegen (then_reset_users) bzw. "Benutzer zuruecksetzen".
 * @doc-ui-step 4 Status neu laden und Job-Ausgabe ueber devops_job_tail beobachten.
 * @doc-ui-target #devops_backup, #devops_wipe, #devops_reset, #devops_joblog
 * @doc-ui-result Aktualisierter Status, Hinweisbox und laufende Job-Ausgabe.
 */
'use strict';

(function () {
  var csrfInput = document.getElementById('devops_csrf');
  var csrfToken = csrfInput ? csrfInput.value : '';

  /**
   * Sendet eine JSON-Anfrage an den Dev-Ops-Endpunkt.
   *
   * @doc-function live_web.assets.devops.devopsRequest
   * @doc-purpose Einheitlicher Aufruf ueber window.appFetchJson() mit CSRF und Timeout.
   * @param {string} action AJAX-Aktion (z. B. devops_wipe).
   * @param {Object} [params] Zusaetzliche Parameter.
   * @param {boolean} [isGet] True fuer GET, sonst POST.
   * @returns {Promise<{ok:boolean,status:number,data:any}>} Antwort.
   */
  function devopsRequest(action, params, isGet) {
    params = params || {};
    var qs = new URLSearchParams();
    qs.set('ajax_action', action);
    Object.keys(params).forEach(function (key) {
      qs.set(key, params[key]);
    });
    if (isGet) {
      return window.appFetchJson('devops.php?' + qs.toString(), { method: 'GET' }, 30000);
    }
    qs.set('csrf_token', csrfToken);
    return window.appFetchJson('devops.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded;charset=UTF-8' },
      body: qs.toString()
    }, 30000);
  }

  /**
   * Zeigt eine Hinweis-/Fehlerbox oberhalb der Konsole an.
   *
   * @doc-function live_web.assets.devops.devopsAlert
   * @doc-purpose Gibt Nutzer-Feedback zu Aktionen aus (kein innerHTML mit Serverdaten).
   * @param {string} type 'success' | 'error' | 'warn' | 'info'.
   * @param {string} message Text der Meldung.
   * @returns {void}
   */
  function devopsAlert(type, message) {
    var slot = document.getElementById('devops_alert_slot');
    if (!slot) {
      return;
    }
    var cls = type === 'error' ? 'alert alert-error' : (type === 'warn' ? 'alert alert-warn' : (type === 'success' ? 'alert alert-success' : 'alert'));
    var box = document.createElement('div');
    box.className = cls;
    box.textContent = message;
    slot.replaceChildren(box);
  }

  /**
   * Setzt einen Button waehrend einer laufenden Aktion auf "beschaeftigt".
   *
   * @doc-function live_web.assets.devops.devopsBusy
   * @doc-purpose Verhindert Doppel-Submits bei kritischen Aktionen.
   * @param {HTMLElement} el Button.
   * @param {boolean} busy Zustand.
   * @returns {void}
   */
  function devopsBusy(el, busy) {
    if (!el) {
      return;
    }
    el.disabled = !!busy;
    el.setAttribute('aria-busy', busy ? 'true' : 'false');
  }

  /**
   * Aktualisiert Kennzahlen, Konsistenz und Ergebnis aus einer Status-Antwort.
   *
   * @doc-function live_web.assets.devops.devopsRenderStatus
   * @doc-purpose Uebertraegt die Server-Kennzahlen in die Konsole.
   * @param {Object} data Antwortdaten von devops_status.
   * @returns {void}
   */
  function devopsRenderStatus(data) {
    if (!data) {
      return;
    }
    var stats = data.stats || {};
    var statsWrap = document.getElementById('devops_stats');
    if (statsWrap) {
      statsWrap.replaceChildren();
      Object.keys(stats).forEach(function (key) {
        var row = document.createElement('div');
        row.className = 'devops-stat';
        var label = document.createElement('span');
        label.className = 'devops-stat-label';
        label.textContent = key;
        var value = document.createElement('span');
        value.className = 'devops-stat-value';
        value.textContent = String(stats[key]);
        row.append(label, value);
        statsWrap.appendChild(row);
      });
    }

    var consistency = data.consistency || {};
    var critical = data.critical || [];
    var consWrap = document.getElementById('devops_consistency');
    if (consWrap) {
      consWrap.replaceChildren();
      Object.keys(consistency).forEach(function (key) {
        var isCritical = critical.indexOf(key) !== -1 && Number(consistency[key]) > 0;
        var li = document.createElement('li');
        if (isCritical) {
          li.className = 'is-critical';
        }
        var k = document.createElement('span');
        k.className = 'devops-cons-key';
        k.textContent = key;
        var v = document.createElement('span');
        v.className = 'devops-cons-value';
        v.textContent = String(consistency[key]);
        li.append(k, v);
        consWrap.appendChild(li);
      });
    }

    var result = document.getElementById('devops_result');
    if (result) {
      if (critical.length === 0) {
        result.textContent = 'Ergebnis: OK';
        result.className = 'devops-result is-ok';
      } else {
        result.textContent = 'Ergebnis: ' + critical.length + ' kritische Inkonsistenz(en)';
        result.className = 'devops-result is-bad';
      }
    }
  }

  /**
   * Laedt den aktuellen Status und aktualisiert die Konsole.
   *
   * @doc-function live_web.assets.devops.refreshStatus
   * @doc-purpose Aktualisiert Kennzahlen ohne Seiten-Reload.
   * @returns {Promise<void>}
   */
  function refreshStatus() {
    var btn = document.getElementById('devops_refresh');
    devopsBusy(btn, true);
    return devopsRequest('devops_status', {}, true).then(function (res) {
      devopsBusy(btn, false);
      if (res.ok && res.data && res.data.success) {
        devopsRenderStatus(res.data);
      } else {
        devopsAlert('error', (res.data && res.data.error) || 'Status konnte nicht geladen werden.');
      }
    }).catch(function () {
      devopsBusy(btn, false);
      devopsAlert('error', 'Netzwerkfehler beim Laden des Status.');
    });
  }

  /**
   * Erstellt eine SQL-Sicherung.
   *
   * @doc-function live_web.assets.devops.runBackup
   * @doc-purpose Kill-Switch Schritt 1: Datenbank sichern.
   * @returns {void}
   */
  function runBackup() {
    var btn = document.getElementById('devops_backup');
    devopsBusy(btn, true);
    devopsRequest('devops_backup', {}).then(function (res) {
      devopsBusy(btn, false);
      if (res.ok && res.data && res.data.success) {
        if (res.data.job) {
          // @doc-note PERF-18: Backup laeuft als Hintergrundjob (kein Request-Timeout); Ausgabe im Job-Log.
          devopsAlert('success', 'Backup gestartet (PID ' + res.data.pid + '). Log: ' + res.data.log);
          watchJob(res.data.log);
        } else {
          devopsAlert('success', 'Backup erstellt: ' + res.data.file + ' (' + res.data.bytes + ' Byte)');
        }
      } else {
        devopsAlert('error', (res.data && res.data.error) || 'Backup fehlgeschlagen.');
      }
    }).catch(function () {
      devopsBusy(btn, false);
      devopsAlert('error', 'Netzwerkfehler beim Backup.');
    });
  }

  /**
   * Fuehrt den Kill-Switch aus: sichern und anschliessend leeren.
   *
   * @doc-function live_web.assets.devops.runWipe
   * @doc-purpose Destruktive Aktion mit expliziter Bestaetigung.
   * @returns {void}
   */
  function runWipe() {
    if (!window.confirm('Datenbank sichern UND danach leeren? Diese Aktion loescht alle Fachdaten.')) {
      return;
    }
    var withUsers = document.getElementById('devops_wipe_users');
    var thenReset = document.getElementById('devops_wipe_then_reset');
    var btn = document.getElementById('devops_wipe');
    devopsBusy(btn, true);
    devopsRequest('devops_wipe', {
      with_users: withUsers && withUsers.checked ? '1' : '0',
      then_reset_users: thenReset && thenReset.checked ? '1' : '0'
    }).then(function (res) {
      devopsBusy(btn, false);
      if (res.ok && res.data && res.data.success) {
        if (res.data.job) {
          // @doc-note PERF-18: Kill-Switch (Backup + Leeren + optional Reset) laeuft als Hintergrundjob.
          devopsAlert('success', 'Sichern & Leeren gestartet (PID ' + res.data.pid + '). Log: ' + res.data.log);
          watchJob(res.data.log);
          return;
        }
        var msg = 'Geleert: ' + (res.data.cleared || []).join(', ') + ' | Backup: ' + res.data.backup_file;
        if (res.data.reset_ok) {
          msg += ' | Admin: ' + res.data.reset_user;
        }
        devopsAlert('success', msg);
        refreshStatus();
      } else {
        devopsAlert('error', (res.data && res.data.error) || 'Leeren fehlgeschlagen.');
      }
    }).catch(function () {
      devopsBusy(btn, false);
      devopsAlert('error', 'Netzwerkfehler beim Leeren.');
    });
  }

  /**
   * Setzt alle Benutzer zurueck und legt einen neuen Admin an.
   *
   * @doc-function live_web.assets.devops.runReset
   * @doc-purpose Stellt den Zugang wieder her.
   * @returns {void}
   */
  function runReset() {
    if (!window.confirm('Alle Benutzer zuruecksetzen und einen neuen Admin anlegen?')) {
      return;
    }
    var user = document.getElementById('devops_reset_user');
    var pass = document.getElementById('devops_reset_pass');
    var role = document.getElementById('devops_reset_role');
    var btn = document.getElementById('devops_reset');
    devopsBusy(btn, true);
    devopsRequest('devops_reset_users', {
      username: user ? user.value : 'admin',
      password: pass ? pass.value : '',
      role: role ? role.value : 'admin'
    }).then(function (res) {
      devopsBusy(btn, false);
      if (res.ok && res.data && res.data.success) {
        devopsAlert('success', 'Benutzer zurueckgesetzt. Neuer Admin: ' + res.data.user + ' (' + res.data.role + ')');
        if (pass) {
          pass.value = '';
        }
        refreshStatus();
      } else {
        devopsAlert('error', (res.data && res.data.error) || 'Zuruecksetzen fehlgeschlagen.');
      }
    }).catch(function () {
      devopsBusy(btn, false);
      devopsAlert('error', 'Netzwerkfehler beim Zuruecksetzen.');
    });
  }

  /**
   * Startet die Uebungsdaten-Erzeugung als Hintergrundjob.
   *
   * @doc-function live_web.assets.devops.runSeed
   * @doc-purpose Seed-Job mit anschliessender Log-Beobachtung.
   * @returns {void}
   */
  function runSeed() {
    var participants = document.getElementById('devops_seed_participants');
    var teams = document.getElementById('devops_seed_teams');
    var ratio = document.getElementById('devops_seed_ratio');
    var truncate = document.getElementById('devops_seed_truncate');
    var btn = document.getElementById('devops_seed');
    devopsBusy(btn, true);
    devopsRequest('devops_seed', {
      participants: participants ? participants.value : '300',
      teams: teams ? teams.value : '20',
      paid_ratio: ratio ? ratio.value : '0.8',
      truncate: truncate && truncate.checked ? '1' : '0'
    }).then(function (res) {
      devopsBusy(btn, false);
      if (res.ok && res.data && res.data.success) {
        devopsAlert('success', 'Seed gestartet (PID ' + res.data.pid + '). Log: ' + res.data.log);
        watchJob(res.data.log);
      } else {
        var msg = (res.data && res.data.error) || 'Seed konnte nicht gestartet werden.';
        if (res.data && res.data.cli_hint) {
          msg += ' CLI: ' + res.data.cli_hint;
        }
        devopsAlert('error', msg);
      }
    }).catch(function () {
      devopsBusy(btn, false);
      devopsAlert('error', 'Netzwerkfehler beim Starten des Seeds.');
    });
  }

  /**
   * Startet die 24h-Event-Simulation als Hintergrundjob.
   *
   * @doc-function live_web.assets.devops.runSimulate
   * @doc-purpose Simulation in Echtzeit oder zeitgerafft (speed).
   * @returns {void}
   */
  function runSimulate() {
    var lanes = document.getElementById('devops_sim_lanes');
    var cpm = document.getElementById('devops_sim_cpm');
    var duration = document.getElementById('devops_sim_duration');
    var speed = document.getElementById('devops_sim_speed');
    var participants = document.getElementById('devops_sim_participants');
    var btn = document.getElementById('devops_simulate');
    devopsBusy(btn, true);
    devopsRequest('devops_simulate', {
      lanes: lanes ? lanes.value : '16',
      clicks_per_min: cpm ? cpm.value : '1',
      duration_h: duration ? duration.value : '24',
      speed: speed ? speed.value : '1',
      participants: participants ? participants.value : '0'
    }).then(function (res) {
      devopsBusy(btn, false);
      if (res.ok && res.data && res.data.success) {
        devopsAlert('success', 'Simulation gestartet (PID ' + res.data.pid + '). Log: ' + res.data.log);
        watchJob(res.data.log);
      } else {
        var msg = (res.data && res.data.error) || 'Simulation konnte nicht gestartet werden.';
        if (res.data && res.data.cli_hint) {
          msg += ' CLI: ' + res.data.cli_hint;
        }
        devopsAlert('error', msg);
      }
    }).catch(function () {
      devopsBusy(btn, false);
      devopsAlert('error', 'Netzwerkfehler beim Starten der Simulation.');
    });
  }

  /**
   * Beobachtet die Logdatei eines Hintergrundjobs und zeigt die Ausgabe an.
   *
   * @doc-function live_web.assets.devops.watchJob
   * @doc-purpose Pollt devops_job_tail, bis der Job beendet wirkt oder das Limit erreicht ist.
   * @param {string} log Basisname der Logdatei.
   * @returns {void}
   */
  function watchJob(log) {
    if (!log) {
      return;
    }
    var wrap = document.getElementById('devops_joblog');
    var polls = 0;
    var maxPolls = 120;
    var unchanged = 0;
    var lastCount = -1;

    var tick = function () {
      polls += 1;
      // @doc-note SEC-04: Job-Log wird per POST mit CSRF-Token abgerufen (kein GET-Lesezugriff auf Logs).
      devopsRequest('devops_job_tail', { log: log }).then(function (res) {
        if (!res.ok || !res.data || !res.data.success) {
          return;
        }
        var lines = res.data.lines || [];
        if (wrap) {
          wrap.textContent = lines.join('\n');
          wrap.scrollTop = wrap.scrollHeight;
        }
        if (lines.length === lastCount) {
          unchanged += 1;
        } else {
          unchanged = 0;
        }
        lastCount = lines.length;
        // @doc-note Nach laengerem unveraendertem Zustand wird das Polling beendet (Job beendet).
        if (polls < maxPolls && unchanged < 2) {
          window.setTimeout(tick, 3000);
        } else {
          refreshStatus();
        }
      }).catch(function () {
        if (polls < maxPolls) {
          window.setTimeout(tick, 3000);
        }
      });
    };

    tick();
  }

  /**
   * Laedt den vollstaendigen Auswertungsbericht.
   *
   * @doc-function live_web.assets.devops.loadReport
   * @doc-purpose Zeigt den aggregierten Bericht als JSON.
   * @returns {void}
   */
  function loadReport() {
    var btn = document.getElementById('devops_report_load');
    var out = document.getElementById('devops_json_output');
    devopsBusy(btn, true);
    devopsRequest('devops_report', {}, true).then(function (res) {
      devopsBusy(btn, false);
      if (res.ok && res.data && res.data.success) {
        var report = res.data.report || {};
        var journal = report.journal || {};
        var dl = document.getElementById('devops_journal');
        if (dl) {
          dl.replaceChildren();
          var addPair = function (term, value) {
            var dt = document.createElement('dt');
            dt.textContent = term;
            var dd = document.createElement('dd');
            dd.textContent = String(value);
            dl.append(dt, dd);
          };
          addPair('Einträge', journal.total || 0);
          addPair('Fehler', journal.errors || 0);
          addPair('Kritisch', (report.critical || []).length);
        }
        if (out) {
          out.textContent = JSON.stringify(report, null, 2);
          out.hidden = false;
        }
      } else {
        devopsAlert('error', (res.data && res.data.error) || 'Bericht konnte nicht geladen werden.');
      }
    }).catch(function () {
      devopsBusy(btn, false);
      devopsAlert('error', 'Netzwerkfehler beim Laden des Berichts.');
    });
  }

  /**
   * Bindet alle Aktions-Buttons der Konsole.
   *
   * @doc-function live_web.assets.devops.initDevops
   * @doc-purpose Initialisiert Event-Handler nach dem Laden der Seite.
   * @returns {void}
   */
  function initDevops() {
    var bind = function (id, handler) {
      var el = document.getElementById(id);
      if (el) {
        el.addEventListener('click', handler);
      }
    };
    bind('devops_refresh', refreshStatus);
    bind('devops_backup', runBackup);
    bind('devops_wipe', runWipe);
    bind('devops_reset', runReset);
    bind('devops_seed', runSeed);
    bind('devops_simulate', runSimulate);
    bind('devops_report_load', loadReport);

    // @doc-note STAB-20: Enter in einem Formularfeld darf keinen GET-Submit ausloesen
    //           (sonst landen Formularwerte wie das Passwort in der URL/History).
    ['devops_wipe_form', 'devops_reset_form', 'devops_seed_form', 'devops_sim_form'].forEach(function (id) {
      var form = document.getElementById(id);
      if (form) {
        form.addEventListener('submit', function (event) {
          event.preventDefault();
        });
      }
    });

    // @doc-note Simulierte Dauer in echter Laufzeit anzeigen (Orientierung, keine Pflicht).
    var speedEl = document.getElementById('devops_sim_speed');
    var durationEl = document.getElementById('devops_sim_duration');
    var hint = function () {
      var speed = parseFloat(speedEl ? speedEl.value : '1') || 1;
      if (speed > 1 && durationEl) {
        var real = parseFloat(durationEl.value || '24') / speed;
        devopsAlert('info', 'Zeitraffer: ' + durationEl.value + 'h Event laufen in ca. ' + real.toFixed(1) + 'h real ab.');
      }
    };
    if (speedEl) {
      speedEl.addEventListener('change', hint);
    }
    if (durationEl) {
      durationEl.addEventListener('change', hint);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initDevops);
  } else {
    initDevops();
  }
})();
