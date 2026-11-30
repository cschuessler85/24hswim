/**
 * @doc-file
 * @doc-id live_web.assets.dashboard
 * @doc-kind frontend-controller
 * @doc-purpose Steuert Uhrzeit, Auto-Refresh und Online-Status der Dashboard-Uebersicht.
 * @doc-entry Browser laedt das Skript aus live_app/dashboard/dashboard.php (nach assets/app.js).
 * @doc-input DOM-Elemente der Dashboard-Seite, LocalStorage und window.appFetchJson.
 * @doc-output Laufend aktualisierte Uhr- und Statusanzeigen.
 * @doc-side-effects Schreibt LocalStorage-Schluessel dash_auto und laedt die Seite bei Bedarf neu.
 */

(function () {
    var clockLabel = document.getElementById('clockLabel');
    var lastUpdate = document.getElementById('lastUpdate');
    var toggle = document.getElementById('toggleAutoRefresh');
    var liveDot = document.getElementById('liveDot');

    /**
     * @doc-function live_app.dashboard.dashboard.applyProgress
     * @doc-purpose Setzt die Breite des Bezahlstatus-Fortschrittsbalkens CSP-konform per CSSOM.
     * @returns {void}
     * @doc-note DA-SEC-01: Der Prozentwert kommt aus dem data-Attribut; die Breite wird ueber die
     *           CSS-Custom-Property --pct (calc in dashboard.css) gesetzt - kein Inline-style-Attribut.
     */
    function applyProgress() {
        var progress = document.querySelector('.dash-progress[data-pct]');
        if (!progress) {
            return;
        }
        var pctSpan = progress.querySelector('span');
        var pct = Number(progress.getAttribute('data-pct'));
        if (pctSpan && Number.isFinite(pct)) {
            pctSpan.style.setProperty('--pct', String(pct));
        }
    }

    applyProgress();

    function fmt(dt) {
        var dd = String(dt.getDate()).padStart(2, '0');
        var mm = String(dt.getMonth() + 1).padStart(2, '0');
        var hh = String(dt.getHours()).padStart(2, '0');
        var mi = String(dt.getMinutes()).padStart(2, '0');
        var ss = String(dt.getSeconds()).padStart(2, '0');
        return dd + '.' + mm + '.' + dt.getFullYear() + ' ' + hh + ':' + mi + ':' + ss;
    }

    var auto = localStorage.getItem('dash_auto') !== '0';
    // @doc-note ARCH-16: Guards fuer den Dauerbetrieb - kein paralleler Refresh und ein Online/Offline-Status.
    var refreshInFlight = false;
    var isOnline = true;

    function renderToggle() {
        toggle.dataset.enabled = auto ? '1' : '0';
        toggle.textContent = auto ? 'Auto‑Refresh: an' : 'Auto‑Refresh: aus';
        liveDot.dataset.live = (auto && isOnline) ? '1' : '0';
    }

    toggle.addEventListener('click', function () {
        auto = !auto;
        localStorage.setItem('dash_auto', auto ? '1' : '0');
        renderToggle();
    });

    renderToggle();

    var now = new Date();
    clockLabel.textContent = 'Uhr: ' + fmt(now);
    lastUpdate.textContent = fmt(now);

    /**
     * @doc-function live_app.dashboard.dashboard.setOfflineState
     * @doc-purpose Markiert den Dashboard-Status als offline, ohne die Seite hart neu zu laden.
     * @param {boolean} offline True, wenn der Server nicht erreichbar ist.
     * @returns {void}
     */
    function setOfflineState(offline) {
        isOnline = !offline;
        renderToggle();
        if (offline) {
            lastUpdate.textContent = 'Server nicht erreichbar';
        }
    }

    var clockTimer = null;
    var refreshTimer = null;

    /**
     * @doc-function live_app.dashboard.dashboard.autoRefreshTick
     * @doc-purpose Prueft vor dem Neuladen die Erreichbarkeit des Servers und laedt nur dann neu.
     * @returns {Promise<void>}
     * @doc-note ARCH-16: Kein harter location.reload() ohne Erreichbarkeitspruefung; appFetchJson
     *           bricht nach 8s ab, damit ein offline-Server keinen Request-Stau verursacht.
     */
    async function autoRefreshTick() {
        if (!auto || refreshInFlight) {
            return;
        }
        refreshInFlight = true;
        try {
            var result = await window.appFetchJson(
                window.location.pathname + '?_ping=' + Date.now(),
                { cache: 'no-store', credentials: 'same-origin' },
                8000
            );
            if (result.ok) {
                window.location.reload();
                return;
            }
            setOfflineState(true);
        } catch (e) {
            setOfflineState(true);
        } finally {
            refreshInFlight = false;
        }
    }

    function startTimers() {
        if (clockTimer !== null || refreshTimer !== null) {
            return;
        }
        clockTimer = window.setInterval(function () {
            clockLabel.textContent = 'Uhr: ' + fmt(new Date());
        }, 1000);
        refreshTimer = window.setInterval(autoRefreshTick, 30000);
    }

    function stopTimers() {
        if (clockTimer !== null) {
            window.clearInterval(clockTimer);
            clockTimer = null;
        }
        if (refreshTimer !== null) {
            window.clearInterval(refreshTimer);
            refreshTimer = null;
        }
    }

    startTimers();

    // @doc-note ARCH-16: Timer im Hintergrund-Tab pausieren und beim Verlassen sauber freigeben.
    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            stopTimers();
        } else {
            startTimers();
        }
    });

    window.addEventListener('beforeunload', stopTimers);
})();
