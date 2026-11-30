/**
 * @doc-file
 * @doc-id live_web.assets.json_live
 * @doc-kind frontend-controller
 * @doc-purpose Laedt und rendert die animierte Live-Uebersicht der JSON-Daten mit Auto-Refresh.
 * @doc-entry Browser laedt das Skript aus live_app/dashboard/json_live.php.
 * @doc-input DOM-Elemente, data-Attribut data-initial und die Live-JSON-Schnittstelle.
 * @doc-output Fortlaufend aktualisierte Kennzahlen- und Listenansicht.
 * @doc-side-effects Schreibt LocalStorage-Schluessel json_live_refresh und laedt Daten per HTTP nach.
 */

(function () {
    var endpoint = 'json_live.php?format=json';
    // @doc-note ARCH-01: Erstdaten kommen ueber das data-Attribut am Wurzelelement, damit kein Inline-Script noetig ist.
    var root = document.getElementById('jsonLiveRoot');
    var initialData = {};
    if (root) {
        try {
            initialData = JSON.parse(root.getAttribute('data-initial') || '{}');
        } catch (e) {
            initialData = {};
        }
    }
    var refreshEnabled = localStorage.getItem('json_live_refresh') !== '0';
    var refreshTimer = null;
    var refreshInFlight = false;
    var refreshMs = 15000;
    var liveDot = document.getElementById('liveDot');
    var toggleRefreshBtn = document.getElementById('toggleRefresh');
    var reloadNowBtn = document.getElementById('reloadNow');
    var errorBox = document.getElementById('errorBox');
    var numberFormatter = new Intl.NumberFormat('de-DE');
    var decimalFormatter = new Intl.NumberFormat('de-DE', { minimumFractionDigits: 1, maximumFractionDigits: 1 });

    var previousValues = Object.create(null);
    var animatedFrames = Object.create(null);

    function formatDateTime(value) {
        if (!value) return '—';
        var date = new Date(value);
        if (Number.isNaN(date.getTime())) return String(value);
        return date.toLocaleString('de-DE');
    }

    function escapeHtml(value) {
        return String(value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function showError(message) {
        errorBox.hidden = false;
        errorBox.textContent = message;
    }

    function clearError() {
        errorBox.hidden = true;
        errorBox.textContent = '';
    }

    function setRefreshUi() {
        toggleRefreshBtn.textContent = refreshEnabled ? 'Auto-Refresh: an' : 'Auto-Refresh: aus';
        liveDot.classList.toggle('paused', !refreshEnabled);
    }

    function scheduleRefresh() {
        if (refreshTimer) {
            window.clearInterval(refreshTimer);
            refreshTimer = null;
        }
        if (!refreshEnabled) {
            return;
        }
        refreshTimer = window.setInterval(fetchLatest, refreshMs);
    }

    function animateValue(element, nextValue, formatter) {
        if (!element) return;
        var key = element.getAttribute('data-kpi') || element.id || 'value';
        var previousValue = previousValues[key];
        if (typeof previousValue !== 'number') {
            previousValues[key] = nextValue;
            element.textContent = formatter(nextValue);
            return;
        }

        if (previousValue === nextValue) {
            element.textContent = formatter(nextValue);
            return;
        }

        if (animatedFrames[key]) {
            cancelAnimationFrame(animatedFrames[key]);
        }

        var start = performance.now();
        var duration = 450;

        element.classList.remove('changed');
        void element.offsetWidth;
        element.classList.add('changed');

        function step(now) {
            var progress = Math.min((now - start) / duration, 1);
            var eased = 1 - Math.pow(1 - progress, 3);
            var currentValue = previousValue + ((nextValue - previousValue) * eased);
            var rounded = Math.abs(nextValue % 1) > 0 ? Math.round(currentValue * 10) / 10 : Math.round(currentValue);
            element.textContent = formatter(rounded);

            if (progress < 1) {
                animatedFrames[key] = requestAnimationFrame(step);
            } else {
                element.textContent = formatter(nextValue);
                previousValues[key] = nextValue;
                window.setTimeout(function () {
                    element.classList.remove('changed');
                }, 420);
            }
        }

        animatedFrames[key] = requestAnimationFrame(step);
    }

    function setKpiValue(key, value, isDecimal) {
        var element = document.querySelector('[data-kpi="' + key + '"]');
        if (!element) return;
        animateValue(element, Number(value || 0), function (current) {
            return isDecimal ? decimalFormatter.format(current) : numberFormatter.format(current);
        });
    }

    function renderLeaders(items) {
        var root = document.getElementById('leadersList');
        if (!root) return;
        if (!Array.isArray(items) || items.length === 0) {
            root.innerHTML = '<div class="empty">Noch keine Schwimmerdaten vorhanden.</div>';
            return;
        }

        root.innerHTML = items.map(function (item, index) {
            var groupText = item.gruppe ? ' | ' + escapeHtml(item.gruppe) : ' | Ohne Gruppe';
            return '' +
                '<div class="leader-row">' +
                    '<div class="rank">' + (index + 1) + '</div>' +
                    '<div>' +
                        '<div class="name">' + escapeHtml(item.name || '—') + '</div>' +
                        '<div class="sub">Nr. ' + escapeHtml(item.nummer || '—') + groupText + '</div>' +
                    '</div>' +
                    '<div class="metric">' +
                        '<strong>' + numberFormatter.format(Number(item.bahnen || 0)) + '</strong>' +
                        '<span>Bahnen</span>' +
                    '</div>' +
                '</div>';
        }).join('');
    }

    function renderActive(items) {
        var root = document.getElementById('activeList');
        if (!root) return;
        if (!Array.isArray(items) || items.length === 0) {
            root.innerHTML = '<div class="empty">Aktuell ist kein Schwimmer auf einer Bahn gemeldet.</div>';
            return;
        }

        root.innerHTML = items.map(function (item) {
            var tags = [];
            tags.push('<span class="tag">' + numberFormatter.format(Number(item.bahnen || 0)) + ' Bahnen</span>');
            if (item.gruppe) {
                tags.push('<span class="tag">' + escapeHtml(item.gruppe) + '</span>');
            }
            tags.push('<span class="tag">' + ((item.ist_kind === true) ? 'Kind/Jugend' : 'Erwachsen') + '</span>');

            return '' +
                '<div class="active-card">' +
                    '<div class="active-top">' +
                        '<div>' +
                            '<div class="name">' + escapeHtml(item.name || '—') + '</div>' +
                            '<div class="sub">Startnummer ' + escapeHtml(item.nummer || '—') + '</div>' +
                        '</div>' +
                        '<div class="lane-badge">Bahn ' + numberFormatter.format(Number(item.auf_bahn || 0)) + '</div>' +
                    '</div>' +
                    '<div class="tags">' + tags.join('') + '</div>' +
                '</div>';
        }).join('');
    }

    function renderHighlights(data) {
        var root = document.getElementById('highlights');
        if (!root) return;

        var topSwimmer = data.highlights && data.highlights.top_swimmer ? data.highlights.top_swimmer : null;
        var topGroup = data.highlights && data.highlights.top_group ? data.highlights.top_group : null;
        var busiestLane = data.highlights && data.highlights.busiest_lane ? data.highlights.busiest_lane : null;
        var totals = data.totals || {};

        var cards = [];
        cards.push(
            '<div class="highlight-card">' +
                '<div class="label">Spitzenreiter</div>' +
                '<strong>' + escapeHtml(topSwimmer ? topSwimmer.name : '—') + '</strong>' +
                '<p>' + (topSwimmer ? (numberFormatter.format(Number(topSwimmer.bahnen || 0)) + ' Bahnen insgesamt') : 'Noch keine Daten verfügbar.') + '</p>' +
            '</div>'
        );
        cards.push(
            '<div class="highlight-card">' +
                '<div class="label">Stärkste Gruppe</div>' +
                '<strong>' + escapeHtml(topGroup ? topGroup.name : '—') + '</strong>' +
                '<p>' + (topGroup ? (numberFormatter.format(Number(topGroup.members || 0)) + ' Mitglieder | ' + numberFormatter.format(Number(topGroup.laps || 0)) + ' Bahnen') : 'Derzeit keine Gruppen eingetragen.') + '</p>' +
            '</div>'
        );
        cards.push(
            '<div class="highlight-card">' +
                '<div class="label">Meistgenutzte Bahn</div>' +
                '<strong>' + escapeHtml(busiestLane ? ('Bahn ' + busiestLane.lane) : '—') + '</strong>' +
                '<p>' + (busiestLane ? (numberFormatter.format(Number(busiestLane.count || 0)) + ' Schwimmer gleichzeitig auf dieser Bahn') : 'Aktuell keine belegte Bahn vorhanden.') + '</p>' +
            '</div>'
        );
        cards.push(
            '<div class="highlight-card">' +
                '<div class="label">Weitere Werte</div>' +
                '<strong>' + decimalFormatter.format(Number(totals.avg_laps || 0)) + ' Ø Bahnen</strong>' +
                '<p>' + numberFormatter.format(Number(totals.actions || 0)) + ' Actions | ' + numberFormatter.format(Number(totals.stat_messages || 0)) + ' Statusmeldungen</p>' +
            '</div>'
        );

        root.innerHTML = cards.join('');
    }

    function renderLanes(items) {
        var root = document.getElementById('laneBars');
        if (!root) return;
        if (!Array.isArray(items) || items.length === 0) {
            root.innerHTML = '<div class="empty">Zurzeit liegen keine aktiven Bahnbelegungen vor.</div>';
            return;
        }

        var maxCount = items.reduce(function (max, item) {
            return Math.max(max, Number(item.count || 0));
        }, 1);

        root.innerHTML = items.map(function (item) {
            var width = Math.max(8, Math.round((Number(item.count || 0) / maxCount) * 100));
            return '' +
                '<div class="bar-row">' +
                    '<div class="name">Bahn ' + escapeHtml(item.lane || '—') + '</div>' +
                    '<div class="bar-track"><div class="bar-fill" data-width="' + width + '"></div></div>' +
                    '<div class="bar-value">' + numberFormatter.format(Number(item.count || 0)) + ' aktiv</div>' +
                '</div>';
        }).join('');

        // @doc-note DA-SEC-01: Balkenbreiten CSP-konform ueber die CSSOM-API setzen (kein style-Attribut).
        Array.prototype.forEach.call(root.querySelectorAll('.bar-fill[data-width]'), function (el) {
            el.style.width = el.getAttribute('data-width') + '%';
        });
    }

    function renderGroups(items) {
        var root = document.getElementById('groupList');
        if (!root) return;
        if (!Array.isArray(items) || items.length === 0) {
            root.innerHTML = '<div class="empty">Es sind noch keine Gruppen in den JSON-Daten enthalten.</div>';
            return;
        }

        root.innerHTML = items.map(function (item, index) {
            return '' +
                '<div class="group-row">' +
                    '<div class="rank">' + (index + 1) + '</div>' +
                    '<div>' +
                        '<div class="name">' + escapeHtml(item.name || '—') + '</div>' +
                        '<div class="sub">' + numberFormatter.format(Number(item.members || 0)) + ' Mitglieder | ' + numberFormatter.format(Number(item.active_members || 0)) + ' aktiv</div>' +
                    '</div>' +
                    '<div class="metric">' +
                        '<strong>' + numberFormatter.format(Number(item.laps || 0)) + '</strong>' +
                        '<span>Bahnen</span>' +
                    '</div>' +
                '</div>';
        }).join('');
    }

    function render(data) {
        if (!data || data.ok !== true) {
            showError((data && data.error) ? data.error : 'Die JSON-Daten konnten nicht geladen werden.');
            return;
        }

        clearError();

        var totals = data.totals || {};
        setKpiValue('registered', totals.registered || 0, false);
        setKpiValue('active', totals.active || 0, false);
        setKpiValue('in_water', totals.in_water || 0, false);
        setKpiValue('laps_total', totals.laps_total || 0, false);
        setKpiValue('groups', totals.groups || 0, false);
        setKpiValue('kids', totals.kids || 0, false);

        document.getElementById('kpiRegisteredNote').textContent =
            numberFormatter.format(Number(totals.adults || 0)) + ' Erwachsene';
        document.getElementById('kpiActiveNote').textContent =
            numberFormatter.format(Number(totals.grouped || 0)) + ' mit Gruppe';
        document.getElementById('kpiInWaterNote').textContent =
            numberFormatter.format(Number((data.lane_stats || []).length)) + ' Bahnen belegt';
        document.getElementById('kpiLapsNote').textContent =
            decimalFormatter.format(Number(totals.avg_laps || 0)) + ' im Durchschnitt';
        document.getElementById('kpiGroupsNote').textContent =
            numberFormatter.format(Number(totals.ungrouped || 0)) + ' ohne Gruppe';
        document.getElementById('kpiKidsNote').textContent =
            numberFormatter.format(Number(totals.actions || 0)) + ' Actions im Feed';

        document.getElementById('metaSource').textContent =
            numberFormatter.format(Number(totals.stat_messages || 0)) + ' Statusmeldungen';
        document.getElementById('metaFileUpdated').textContent = formatDateTime(data.file_updated_at);
        document.getElementById('metaLoadedAt').textContent = formatDateTime(data.loaded_at);
        document.getElementById('metaPath').textContent = data.file_path || '—';

        renderLeaders(data.leaders || []);
        renderActive(data.active_swimmers || []);
        renderHighlights(data);
        renderLanes(data.lane_stats || []);
        renderGroups(data.groups || []);
    }

    async function fetchLatest() {
        // @doc-note ARCH-03: In-Flight-Guard - verhindert parallele 15s-Polls bei langsamer Antwort.
        if (refreshInFlight) {
            return;
        }
        refreshInFlight = true;
        reloadNowBtn.disabled = true;
        // @doc-note N-02: Lokaler AbortController mit 10s-Timeout. Haengt das WLAN, wird der Request
        //           abgebrochen und refreshInFlight im finally freigegeben, statt dauerhaft zu blockieren.
        var controller = new AbortController();
        var timeoutId = window.setTimeout(function () { controller.abort(); }, 10000);
        try {
            var response = await fetch(endpoint + '&_ts=' + Date.now(), {
                cache: 'no-store',
                credentials: 'same-origin',
                signal: controller.signal
            });
            var nextData = await response.json();
            render(nextData);
        } catch (error) {
            showError('Auto-Refresh fehlgeschlagen. Bitte JSON-Datei oder Server prüfen.');
        } finally {
            window.clearTimeout(timeoutId);
            refreshInFlight = false;
            reloadNowBtn.disabled = false;
        }
    }

    toggleRefreshBtn.addEventListener('click', function () {
        refreshEnabled = !refreshEnabled;
        localStorage.setItem('json_live_refresh', refreshEnabled ? '1' : '0');
        setRefreshUi();
        scheduleRefresh();
    });

    reloadNowBtn.addEventListener('click', function () {
        fetchLatest();
    });

    // @doc-note ARCH-16: Dauerbetrieb - Refresh-Timer beim Verlassen der Seite freigeben und
    //           im Hintergrundtab pausieren, damit keine verwaisten Intervalle weiterlaufen.
    window.addEventListener('beforeunload', function () {
        if (refreshTimer) {
            window.clearInterval(refreshTimer);
            refreshTimer = null;
        }
    });

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            if (refreshTimer) {
                window.clearInterval(refreshTimer);
                refreshTimer = null;
            }
        } else {
            scheduleRefresh();
        }
    });

    setRefreshUi();
    scheduleRefresh();
    render(initialData);
})();
