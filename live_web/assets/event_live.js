/**
 * @doc-file
 * @doc-id live_web.assets.event_live
 * @doc-kind frontend-controller
 * @doc-purpose Steuert das automatische Rotieren der Live-Slides, das Nachladen der Eventdaten und die Kiosk-Bedienung.
 * @doc-entry Browser laedt das Skript aus live_app/dashboard/event_live.php.
 * @doc-input DOM-Elemente, data-Attribute (endpoint/initial) und die Live-JSON-Schnittstelle.
 * @doc-output Fortlaufend aktualisierte Live-Slides im Kiosk-Modus.
 * @doc-side-effects Schreibt LocalStorage-Schluessel event_live_rotation und laedt Daten per HTTP nach.
 */

(function () {
    // @doc-note ARCH-01: Server-Werte kommen ueber data-Attribute am Wurzelelement, damit kein Inline-Script noetig ist.
    var root = document.getElementById('eventLiveRoot');
    var endpoint = root ? (root.getAttribute('data-endpoint') || '') : '';
    var initialData = {};
    if (root) {
        try {
            initialData = JSON.parse(root.getAttribute('data-initial') || '{}');
        } catch (e) {
            initialData = {};
        }
    }
    var params = new URLSearchParams(window.location.search);
    var rotationOptions = ['5', '8', '10', '15'];
    var initialRotation = params.get('rotation') || localStorage.getItem('event_live_rotation') || '8';
    if (rotationOptions.indexOf(initialRotation) === -1) {
        initialRotation = '8';
    }

    var numberFormatter = new Intl.NumberFormat('de-DE');
    var decimalFormatter = new Intl.NumberFormat('de-DE', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
    var percentFormatter = new Intl.NumberFormat('de-DE', { minimumFractionDigits: 1, maximumFractionDigits: 1 });
    var liveDot = document.getElementById('liveDot');
    var errorBox = document.getElementById('errorBox');
    var slideSection = document.querySelector('.slide');
    var slideTitle = document.getElementById('slideTitle');
    var slideSubtitle = document.getElementById('slideSubtitle');
    var slideCounter = document.getElementById('slideCounter');
    var slideBody = document.getElementById('slideBody');
    var metaSourceMode = document.getElementById('metaSourceMode');
    var metaPath = document.getElementById('metaPath');
    var metaPool = document.getElementById('metaPool');
    var metaLastAdd = document.getElementById('metaLastAdd');
    var metaLoadedAt = document.getElementById('metaLoadedAt');
    var rotationSelect = document.getElementById('rotationSelect');
    var toggleRotation = document.getElementById('toggleRotation');
    var toggleEndless = document.getElementById('toggleEndless');
    var toggleRefresh = document.getElementById('toggleRefresh');
    var themeToggle = document.getElementById('themeToggle');
    var reloadNow = document.getElementById('reloadNow');
    var fullscreenBtn = document.getElementById('fullscreenBtn');
    var slideOptions = document.getElementById('slideOptions');
    var presetOptions = document.getElementById('presetOptions');
    var swimmerColumnOptions = document.getElementById('swimmerColumnOptions');
    var teamColumnOptions = document.getElementById('teamColumnOptions');
    var timeframeColumnOptions = document.getElementById('timeframeColumnOptions');

    var STORAGE_KEYS = {
        visibleSlides: 'event_live_visible_slides',
        endless: 'event_live_endless_enabled',
        theme: 'event_live_theme',
        columns: {
            swimmer: 'event_live_columns_swimmer',
            team: 'event_live_columns_team',
            lane: 'event_live_columns_lane',
            timeframe: 'event_live_columns_timeframe'
        }
    };

    var rotationEnabled = localStorage.getItem('event_live_rotation_enabled') !== '0';
    var endlessEnabled = localStorage.getItem(STORAGE_KEYS.endless) === '1';
    var refreshEnabled = localStorage.getItem('event_live_refresh_enabled') !== '0';
    var currentTheme = localStorage.getItem(STORAGE_KEYS.theme) === 'light' ? 'light' : 'dark';
    var rotationSeconds = Number(initialRotation);
    var rotationTimer = null;
    var refreshTimer = null;
    var endlessScrollTimer = null;
    var refreshInFlight = false;
    var refreshMs = 15000;
    var currentSlideIndex = 0;
    var currentData = initialData;

    var slideDefinitions = [
        {
            key: 'all10',
            label: 'Top 10 Alle',
            title: 'Top 10 Alle Schwimmer',
            subtitle: 'Mit und ohne Team nach Gesamtbahnen',
            type: 'swimmer',
            emptyMessage: 'Noch keine Schwimmerdaten vorhanden.',
            items: function (data) { return data.toplists && data.toplists.all; }
        },
        {
            key: 'all25',
            label: 'Top 25 Alle',
            title: 'Top 25 Alle Schwimmer',
            subtitle: 'Erweiterte Gesamtwertung nach Gesamtbahnen',
            type: 'swimmer',
            emptyMessage: 'Noch keine Schwimmerdaten vorhanden.',
            items: function (data) { return data.toplists && data.toplists.all_25; }
        },
        {
            key: 'allFull',
            label: 'Alle Schwimmer',
            title: 'Alle Schwimmer',
            subtitle: 'Komplette Liste aller Schwimmer mit Bestenzahlen',
            type: 'swimmer',
            emptyMessage: 'Noch keine Schwimmerdaten vorhanden.',
            items: function (data) { return data.toplists && data.toplists.all_full; }
        },
        {
            key: 'singles10',
            label: 'Top 10 Einzel',
            title: 'Top 10 Einzelkaempfer',
            subtitle: 'Nur Schwimmer ohne Team',
            type: 'swimmer',
            emptyMessage: 'Noch keine Einzelkaempfer vorhanden.',
            items: function (data) { return data.toplists && data.toplists.singles; }
        },
        {
            key: 'singles25',
            label: 'Top 25 Einzel',
            title: 'Top 25 Einzelkaempfer',
            subtitle: 'Einzelwertung in der erweiterten Tabelle',
            type: 'swimmer',
            emptyMessage: 'Noch keine Einzelkaempfer vorhanden.',
            items: function (data) { return data.toplists && data.toplists.singles_25; }
        },
        {
            key: 'kids10',
            label: 'Top 10 Kinder',
            title: 'Top 10 Kinder',
            subtitle: 'Kinderwertung nach Gesamtbahnen',
            type: 'swimmer',
            emptyMessage: 'Noch keine Kinderwertung vorhanden.',
            items: function (data) { return data.toplists && data.toplists.kids; }
        },
        {
            key: 'kids25',
            label: 'Top 25 Kinder',
            title: 'Top 25 Kinder',
            subtitle: 'Erweiterte Kinderwertung',
            type: 'swimmer',
            emptyMessage: 'Noch keine Kinderwertung vorhanden.',
            items: function (data) { return data.toplists && data.toplists.kids_25; }
        },
        {
            key: 'teams10',
            label: 'Top 10 Teams',
            title: 'Top 10 Teams',
            subtitle: 'Gruppenwertung nach Gesamtbahnen',
            type: 'team',
            emptyMessage: 'Noch keine Teams in der Event-SQL gefunden.',
            items: function (data) { return data.toplists && data.toplists.teams; }
        },
        {
            key: 'teams25',
            label: 'Top 25 Teams',
            title: 'Top 25 Teams',
            subtitle: 'Erweiterte Teamwertung nach Gesamtbahnen',
            type: 'team',
            emptyMessage: 'Noch keine Teams in der Event-SQL gefunden.',
            items: function (data) { return data.toplists && data.toplists.teams_25; }
        },
        {
            key: 'teamsFull',
            label: 'Alle Teams',
            title: 'Alle Teams',
            subtitle: 'Komplette Liste aller Teams mit Kennzahlen',
            type: 'team',
            emptyMessage: 'Noch keine Teams in der Event-SQL gefunden.',
            items: function (data) { return data.toplists && data.toplists.teams_full; }
        },
        {
            key: 'timeframes',
            label: 'Zeitfenster',
            title: 'Zeitfenster-Ranking',
            subtitle: 'ADD-Events werden per Timestamp den Zeitfenstern zugeordnet',
            type: 'timeframe',
            emptyMessage: 'Es sind noch keine aktiven Zeitfenster konfiguriert.',
            items: function (data) { return data.timeframes; }
        },
        {
            key: 'highlights',
            label: 'Highlights',
            title: 'Live-Highlights',
            subtitle: 'Was heute im Wasser und am Zählpult passiert',
            render: function (data) { return renderHighlights(data); }
        },
        {
            key: 'funfacts',
            label: 'Funfacts',
            title: 'Funfacts',
            subtitle: 'Schwimmen, DLRG und ein bisschen Event-Charme',
            render: function (data) { return renderFunfacts(data.funfacts || []); }
        }
    ];

    var columnDefinitions = {
        swimmer: [
            { key: 'rank', label: 'Platz', thClass: 'is-rank', tdClass: 'is-rank', render: function (item, index) { return String(index + 1); } },
            { key: 'name', label: 'Name', render: function (item) { return esc(item.name || '—'); } },
            { key: 'nummer', label: 'Nummer', thClass: 'is-number', tdClass: 'is-number', render: function (item) { return numberFormatter.format(Number(item.nummer || 0)); } },
            { key: 'gruppe', label: 'Team', render: function (item) { return esc(item.gruppe || 'Ohne Team'); } },
            { key: 'kind', label: 'Kategorie', render: function (item) { return item.ist_kind ? 'Kind' : 'Offen'; } },
            { key: 'bahn', label: 'Bahn', render: function (item) { return item.auf_bahn > 0 ? ('Bahn ' + esc(item.auf_bahn)) : '—'; } },
            { key: 'bahnen', label: 'Bahnen', thClass: 'is-number', tdClass: 'is-number', render: function (item) { return numberFormatter.format(Number(item.bahnen || 0)); } },
            { key: 'km', label: 'Kilometer', thClass: 'is-number', tdClass: 'is-number', render: function (item) { return decimalFormatter.format(Number(item.km || 0)); } }
        ],
        team: [
            { key: 'rank', label: 'Platz', thClass: 'is-rank', tdClass: 'is-rank', render: function (item, index) { return String(index + 1); } },
            { key: 'name', label: 'Team', render: function (item) { return esc(item.name || '—'); } },
            { key: 'members', label: 'Mitglieder', thClass: 'is-number', tdClass: 'is-number', render: function (item) { return numberFormatter.format(Number(item.members || 0)); } },
            { key: 'active_members', label: 'Aktiv', thClass: 'is-number', tdClass: 'is-number', render: function (item) { return numberFormatter.format(Number(item.active_members || 0)); } },
            { key: 'laps', label: 'Bahnen', thClass: 'is-number', tdClass: 'is-number', render: function (item) { return numberFormatter.format(Number(item.laps || 0)); } },
            { key: 'km', label: 'Kilometer', thClass: 'is-number', tdClass: 'is-number', render: function (item) { return decimalFormatter.format(Number(item.km || 0)); } },
            { key: 'avg_laps_per_member', label: 'Ø Bahnen', thClass: 'is-number', tdClass: 'is-number', render: function (item) { return decimalFormatter.format(Number(item.avg_laps_per_member || 0)); } }
        ],
        timeframe: [
            { key: 'rank', label: 'Platz', thClass: 'is-rank', tdClass: 'is-rank', render: function (item, index) { return String(index + 1); } },
            { key: 'name', label: 'Zeitfenster', render: function (item) { return esc(item.name || '—'); } },
            { key: 'period', label: 'Zeitraum', render: function (item) { return esc((item.start_at || '—') + ' bis ' + (item.end_at || '—')); } },
            { key: 'unique_swimmers', label: 'Schwimmer', thClass: 'is-number', tdClass: 'is-number', render: function (item) { return numberFormatter.format(Number(item.unique_swimmers || 0)); } },
            { key: 'laps', label: 'ADD-Klicks', thClass: 'is-number', tdClass: 'is-number', render: function (item) { return numberFormatter.format(Number(item.laps || 0)); } }
        ]
    };

    var defaultVisibleSlides = slideDefinitions.map(function (slide) { return slide.key; });
    var defaultColumns = {
        swimmer: ['rank', 'name', 'nummer', 'gruppe', 'bahn', 'bahnen', 'km'],
        team: ['rank', 'name', 'members', 'active_members', 'laps', 'km'],
        timeframe: ['rank', 'name', 'period', 'unique_swimmers', 'laps']
    };

    var presetDefinitions = {
        publikum: {
            slides: ['highlights', 'all10', 'teams10', 'kids10', 'funfacts'],
            columns: {
                swimmer: ['rank', 'name', 'gruppe', 'bahnen', 'km'],
                team: ['rank', 'name', 'members', 'laps', 'km'],
                timeframe: defaultColumns.timeframe.slice()
            },
            endless: false
        },
        teams_all: {
            slides: ['teamsFull'],
            columns: {
                swimmer: defaultColumns.swimmer.slice(),
                team: ['rank', 'name', 'members', 'active_members', 'laps', 'km', 'avg_laps_per_member'],
                timeframe: defaultColumns.timeframe.slice()
            },
            endless: true
        },
        swimmers_all: {
            slides: ['allFull'],
            columns: {
                swimmer: ['rank', 'name', 'nummer', 'gruppe', 'bahn', 'bahnen', 'km'],
                team: defaultColumns.team.slice(),
                timeframe: defaultColumns.timeframe.slice()
            },
            endless: true
        },
        kids: {
            slides: ['kids10', 'kids25'],
            columns: {
                swimmer: ['rank', 'name', 'nummer', 'gruppe', 'bahnen', 'km'],
                team: defaultColumns.team.slice(),
                timeframe: defaultColumns.timeframe.slice()
            },
            endless: false
        }
    };

    if (rotationSelect) {
        rotationSelect.value = String(rotationSeconds);
    }

    function esc(value) {
        return String(value == null ? '' : value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function formatDateTime(value) {
        if (!value) return '—';
        var date = new Date(value);
        if (Number.isNaN(date.getTime())) return String(value);
        return date.toLocaleString('de-DE');
    }

    function showError(message) {
        if (!errorBox) {
            return;
        }
        errorBox.hidden = false;
        errorBox.textContent = message;
    }

    function clearError() {
        if (!errorBox) {
            return;
        }
        errorBox.hidden = true;
        errorBox.textContent = '';
    }

    function renderEmpty(message) {
        return '<div class="empty">' + esc(message) + '</div>';
    }

    function storageGetArray(key, defaults, allowedValues, allowEmpty) {
        var raw = localStorage.getItem(key);
        if (!raw) {
            return defaults.slice();
        }
        try {
            var parsed = JSON.parse(raw);
            if (!Array.isArray(parsed)) {
                return defaults.slice();
            }
            var filtered = parsed.filter(function (value, index) {
                return typeof value === 'string'
                    && allowedValues.indexOf(value) !== -1
                    && parsed.indexOf(value) === index;
            });
            if (filtered.length > 0) {
                return filtered;
            }
            return allowEmpty ? [] : defaults.slice();
        } catch (error) {
            return defaults.slice();
        }
    }

    function storageSetArray(key, values) {
        localStorage.setItem(key, JSON.stringify(values));
    }

    function applyPreset(presetKey) {
        var preset = presetDefinitions[presetKey];
        if (!preset) {
            return;
        }

        storageSetArray(STORAGE_KEYS.visibleSlides, preset.slides.slice());
        Object.keys(preset.columns).forEach(function (type) {
            storageSetArray(STORAGE_KEYS.columns[type], preset.columns[type].slice());
        });
        endlessEnabled = preset.endless === true;
        localStorage.setItem(STORAGE_KEYS.endless, endlessEnabled ? '1' : '0');
        currentSlideIndex = 0;
        renderSettings();
        syncButtons();
        renderCurrentSlide();
    }

    function getVisibleSlideKeys() {
        return storageGetArray(
            STORAGE_KEYS.visibleSlides,
            defaultVisibleSlides,
            slideDefinitions.map(function (slide) { return slide.key; }),
            true
        );
    }

    function getVisibleSlides() {
        var keys = getVisibleSlideKeys();
        return slideDefinitions.filter(function (slide) {
            return keys.indexOf(slide.key) !== -1;
        });
    }

    function getSelectedColumns(type) {
        var defs = columnDefinitions[type] || [];
        return storageGetArray(
            STORAGE_KEYS.columns[type],
            defaultColumns[type] || [],
            defs.map(function (column) { return column.key; })
        );
    }

    function renderCheckboxGroup(container, items, selectedKeys, settingsKind) {
        if (!container) {
            return;
        }
        container.innerHTML = items.map(function (item) {
            var checked = selectedKeys.indexOf(item.key) !== -1 ? ' checked' : '';
            return '' +
                '<label class="settings-option">' +
                    '<input type="checkbox" data-settings-kind="' + esc(settingsKind) + '" value="' + esc(item.key) + '"' + checked + '>' +
                    '<span>' + esc(item.label) + '</span>' +
                '</label>';
        }).join('');
    }

    function renderSettings() {
        renderCheckboxGroup(
            slideOptions,
            slideDefinitions.map(function (slide) {
                return { key: slide.key, label: slide.label };
            }),
            getVisibleSlideKeys(),
            'slide'
        );
        renderCheckboxGroup(swimmerColumnOptions, columnDefinitions.swimmer, getSelectedColumns('swimmer'), 'swimmer');
        renderCheckboxGroup(teamColumnOptions, columnDefinitions.team, getSelectedColumns('team'), 'team');
        renderCheckboxGroup(timeframeColumnOptions, columnDefinitions.timeframe, getSelectedColumns('timeframe'), 'timeframe');
    }

    function resolveColumns(type) {
        var definitions = columnDefinitions[type] || [];
        var selected = getSelectedColumns(type);
        var visible = definitions.filter(function (column) {
            return selected.indexOf(column.key) !== -1;
        });
        return visible.length > 0 ? visible : definitions.slice(0, 1);
    }

    function renderTable(items, type, emptyMessage) {
        if (!Array.isArray(items) || items.length === 0) {
            return renderEmpty(emptyMessage);
        }
        var columns = resolveColumns(type);
        var headHtml = columns.map(function (column) {
            var thClass = column.thClass ? (' class="' + esc(column.thClass) + '"') : '';
            return '<th' + thClass + '>' + esc(column.label) + '</th>';
        }).join('');
        var bodyHtml = items.map(function (item, index) {
            var cells = columns.map(function (column) {
                var tdClass = column.tdClass ? (' class="' + esc(column.tdClass) + '"') : '';
                return '<td' + tdClass + '>' + column.render(item, index, currentData || {}) + '</td>';
            }).join('');
            return '<tr>' + cells + '</tr>';
        }).join('');
        return '' +
            '<div class="table-shell">' +
                '<div class="table-wrap-live" data-table-scroll="1">' +
                    '<table class="score-table">' +
                        '<thead><tr>' + headHtml + '</tr></thead>' +
                        '<tbody>' + bodyHtml + '</tbody>' +
                    '</table>' +
                '</div>' +
            '</div>';
    }

    function renderHighlights(data) {
        var totals = data.totals || {};
        var highlights = data.highlights || {};
        var cards = [];
        cards.push(
            '<div class="highlight-card">' +
                '<div class="highlight-label">Gesamtbahnen</div>' +
                '<div class="highlight-value">' + numberFormatter.format(Number(totals.laps_total || 0)) + '</div>' +
                '<div class="highlight-note">' + decimalFormatter.format(Number(totals.km_total || 0)) + ' km bei ' + numberFormatter.format(Number(data.pool_length_m || 100)) + ' m pro Bahn auf insgesamt ' + numberFormatter.format(Number(data.lane_count || 3)) + ' Bahnen</div>' +
            '</div>'
        );
        cards.push(
            '<div class="highlight-card">' +
                '<div class="highlight-label">Live-Takt</div>' +
                '<div class="highlight-value">' + numberFormatter.format(Number(totals.recent_5m || 0)) + '</div>' +
                '<div class="highlight-note">' + numberFormatter.format(Number(totals.recent_15m || 0)) + ' Klicks in 15 Minuten</div>' +
            '</div>'
        );
        cards.push(
            '<div class="highlight-card">' +
                '<div class="highlight-label">Führender Schwimmer</div>' +
                '<div class="highlight-value">' + esc(highlights.top_swimmer ? highlights.top_swimmer.name : '—') + '</div>' +
                '<div class="highlight-note">' + (highlights.top_swimmer ? numberFormatter.format(Number(highlights.top_swimmer.bahnen || 0)) + ' Bahnen' : 'Noch keine Daten') + '</div>' +
            '</div>'
        );
        cards.push(
            '<div class="highlight-card">' +
                '<div class="highlight-label">Führendes Team</div>' +
                '<div class="highlight-value">' + esc(highlights.top_team ? highlights.top_team.name : '—') + '</div>' +
                '<div class="highlight-note">' + (highlights.top_team ? numberFormatter.format(Number(highlights.top_team.laps || 0)) + ' Bahnen | ' + numberFormatter.format(Number(highlights.top_team.members || 0)) + ' Mitglieder' : 'Noch keine Teamdaten') + '</div>' +
            '</div>'
        );
        return '<div class="highlights">' + cards.join('') + '</div>';
    }

    function renderFunfacts(items) {
        if (!Array.isArray(items) || items.length === 0) {
            return renderEmpty('Noch keine Funfacts verfügbar.');
        }
        var visible = items.slice(0, 4);
        return '<div class="facts">' + visible.map(function (item, index) {
            return '' +
                '<div class="fact-card">' +
                    '<div class="highlight-label">Funfact ' + (index + 1) + '</div>' +
                    '<p>' + esc(item) + '</p>' +
                '</div>';
        }).join('') + '</div>';
    }

    function renderMeta(data) {
        if (!metaSourceMode || !metaPath || !metaPool || !metaLastAdd || !metaLoadedAt) {
            return;
        }
        metaSourceMode.textContent = data && data.source_mode ? String(data.source_mode) : '—';
        metaPath.textContent = data && data.source_path ? String(data.source_path) : '—';
        var poolLength = Number(data && data.pool_length_m ? data.pool_length_m : 100);
        var laneCount = Number(data && data.lane_count ? data.lane_count : 3);
        metaPool.textContent = numberFormatter.format(laneCount) + ' Bahnen gesamt | ' + numberFormatter.format(poolLength) + ' m pro Bahn';
        metaLastAdd.textContent = formatDateTime(data && data.highlights ? data.highlights.last_add_at : null);
        metaLoadedAt.textContent = formatDateTime(data ? data.loaded_at : null);
    }

    function applyTheme(theme) {
        currentTheme = theme === 'light' ? 'light' : 'dark';
        document.documentElement.setAttribute('data-theme', currentTheme);
    }

    function stopEndlessScroll() {
        if (endlessScrollTimer) {
            window.clearInterval(endlessScrollTimer);
            endlessScrollTimer = null;
        }
    }

    function isMarqueeSlide(slide) {
        if (!slide || !slide.key) {
            return false;
        }
        return slide.key === 'allFull' || slide.key === 'teamsFull';
    }

    function applySlideMode(slide) {
        if (!slideSection) {
            return;
        }
        slideSection.classList.toggle('is-marquee-table', endlessEnabled && isMarqueeSlide(slide));
    }

    function startEndlessScroll(slide) {
        stopEndlessScroll();
        if (!endlessEnabled || !isMarqueeSlide(slide)) {
            return;
        }
        var scroller = slideBody ? slideBody.querySelector('[data-table-scroll="1"]') : null;
        if (!scroller) {
            return;
        }
        if (scroller.scrollHeight <= scroller.clientHeight + 8) {
            return;
        }
        endlessScrollTimer = window.setInterval(function () {
            var maxScrollTop = scroller.scrollHeight - scroller.clientHeight;
            if (maxScrollTop <= 0) {
                return;
            }
            var nextScrollTop = scroller.scrollTop + 1;
            scroller.scrollTop = nextScrollTop >= maxScrollTop ? 0 : nextScrollTop;
        }, 65);
    }

    function renderCurrentSlide() {
        var visibleSlides = getVisibleSlides();
        stopEndlessScroll();
        // @doc-note ARCH-16: Scrollposition des Endlos-Modus vor dem Neuaufbau sichern,
        //           damit der Kiosk-View nach dem 15s-Refresh nicht an den Tabellenanfang springt.
        var preservedScrollTop = 0;
        var prevScroller = slideBody ? slideBody.querySelector('[data-table-scroll="1"]') : null;
        if (prevScroller) {
            preservedScrollTop = prevScroller.scrollTop;
        }
        applySlideMode(null);
        if (visibleSlides.length === 0) {
            slideTitle.textContent = 'Keine Tabellen ausgewählt';
            slideSubtitle.textContent = 'Im Steuerfenster mindestens einen Slide aktivieren.';
            slideCounter.textContent = '0 / 0';
            slideBody.innerHTML = renderEmpty('Aktuell sind keine Tabellen oder Zusatzslides zur Wiedergabe ausgewählt.');
            return;
        }

        if (currentSlideIndex >= visibleSlides.length) {
            currentSlideIndex = 0;
        }
        if (currentSlideIndex < 0) {
            currentSlideIndex = visibleSlides.length - 1;
        }

        var slide = visibleSlides[currentSlideIndex];
        applySlideMode(slide);
        slideTitle.textContent = slide.title;
        slideSubtitle.textContent = slide.subtitle;
        slideCounter.textContent = (currentSlideIndex + 1) + ' / ' + visibleSlides.length;

        if (typeof slide.render === 'function') {
            slideBody.innerHTML = slide.render(currentData || {});
            return;
        }

        slideBody.innerHTML = renderTable(
            typeof slide.items === 'function' ? slide.items(currentData || {}) : [],
            slide.type,
            slide.emptyMessage || 'Keine Daten verfügbar.'
        );
        var nextScroller = slideBody.querySelector('[data-table-scroll="1"]');
        if (nextScroller && preservedScrollTop > 0) {
            nextScroller.scrollTop = preservedScrollTop;
        }
        startEndlessScroll(slide);
    }

    function nextSlide() {
        var visibleSlides = getVisibleSlides();
        if (visibleSlides.length === 0) {
            renderCurrentSlide();
            return;
        }
        currentSlideIndex = (currentSlideIndex + 1) % visibleSlides.length;
        renderCurrentSlide();
    }

    function previousSlide() {
        var visibleSlides = getVisibleSlides();
        if (visibleSlides.length === 0) {
            renderCurrentSlide();
            return;
        }
        currentSlideIndex = (currentSlideIndex - 1 + visibleSlides.length) % visibleSlides.length;
        renderCurrentSlide();
    }

    function scheduleRotation() {
        if (rotationTimer) {
            window.clearInterval(rotationTimer);
            rotationTimer = null;
        }
        if (!rotationEnabled) {
            return;
        }
        rotationTimer = window.setInterval(nextSlide, rotationSeconds * 1000);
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

    function syncButtons() {
        if (toggleRotation) {
            toggleRotation.textContent = rotationEnabled ? 'Rotation: an' : 'Rotation: aus';
        }
        if (toggleEndless) {
            toggleEndless.textContent = endlessEnabled ? 'Endlos: an' : 'Endlos: aus';
        }
        if (toggleRefresh) {
            toggleRefresh.textContent = refreshEnabled ? 'Auto-Refresh: an' : 'Auto-Refresh: aus';
        }
        if (themeToggle) {
            themeToggle.textContent = currentTheme === 'light' ? 'Dunkelmodus' : 'Hellmodus';
        }
        if (rotationSelect) {
            rotationSelect.value = String(rotationSeconds);
        }
        if (liveDot) {
            liveDot.classList.toggle('paused', !refreshEnabled && !rotationEnabled);
        }
    }

    function render(data) {
        currentData = data || {};
        applyTheme(currentTheme);
        // @doc-note ARCH-16: renderSettings() wird absichtlich NICHT im 15s-Poll aufgerufen,
        //           damit die Steuer-Checkboxen im Kiosk-Dauerbetrieb nicht fortlaufend neu
        //           aufgebaut werden (Flackern/Fokusverlust). Settings rendert nur bei Init,
        //           Preset-, Storage- und Nutzer-Aenderungen.
        if (!data || data.ok !== true) {
            showError((data && data.error) ? data.error : 'Die Event-SQL konnte nicht geladen werden.');
            renderMeta(data || {});
            slideBody.innerHTML = renderEmpty('Keine Daten verfügbar.');
            stopEndlessScroll();
            return;
        }
        clearError();
        renderMeta(data);
        renderCurrentSlide();
    }

    async function fetchLatest() {
        // @doc-note ARCH-03: In-Flight-Guard - bei langsamen Antworten darf der 15s-Poll
        //           keinen zweiten parallelen Request starten (verhindert Request-Stau im 24h-Betrieb).
        if (refreshInFlight) {
            return;
        }
        refreshInFlight = true;
        if (reloadNow) {
            reloadNow.disabled = true;
        }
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
            showError('Aktualisierung fehlgeschlagen. Bitte Event-SQL und Server prüfen.');
        } finally {
            window.clearTimeout(timeoutId);
            refreshInFlight = false;
            if (reloadNow) {
                reloadNow.disabled = false;
            }
        }
    }

    function updateSlideSelection(slideKey, checked) {
        var keys = getVisibleSlideKeys().slice();
        var index = keys.indexOf(slideKey);
        if (checked && index === -1) {
            keys.push(slideKey);
        }
        if (!checked && index !== -1) {
            keys.splice(index, 1);
        }
        storageSetArray(STORAGE_KEYS.visibleSlides, keys);
        renderSettings();
        renderCurrentSlide();
    }

    function updateColumnSelection(type, columnKey, checked, input) {
        var keys = getSelectedColumns(type).slice();
        var index = keys.indexOf(columnKey);
        if (checked && index === -1) {
            keys.push(columnKey);
        }
        if (!checked && index !== -1) {
            keys.splice(index, 1);
        }
        if (keys.length === 0) {
            if (input) {
                input.checked = true;
            }
            return;
        }
        storageSetArray(STORAGE_KEYS.columns[type], keys);
        renderSettings();
        renderCurrentSlide();
    }

    function bindSettingsChange(container) {
        if (!container) {
            return;
        }
        container.addEventListener('change', function (event) {
            var input = event.target;
            if (!(input instanceof HTMLInputElement) || input.type !== 'checkbox') {
                return;
            }
            var kind = String(input.getAttribute('data-settings-kind') || '').trim();
            var value = String(input.value || '').trim();
            if (kind === 'slide') {
                updateSlideSelection(value, input.checked);
                return;
            }
            updateColumnSelection(kind, value, input.checked, input);
        });
    }

    bindSettingsChange(slideOptions);
    bindSettingsChange(swimmerColumnOptions);
    bindSettingsChange(teamColumnOptions);
    bindSettingsChange(timeframeColumnOptions);

    if (presetOptions) {
        presetOptions.addEventListener('click', function (event) {
            var target = event.target;
            if (!(target instanceof HTMLElement)) {
                return;
            }
            var button = target.closest('[data-preset]');
            if (!button) {
                return;
            }
            var presetKey = String(button.getAttribute('data-preset') || '').trim();
            applyPreset(presetKey);
        });
    }

    if (rotationSelect) {
        rotationSelect.addEventListener('change', function () {
            rotationSeconds = Number(rotationSelect.value || '8');
            localStorage.setItem('event_live_rotation', String(rotationSeconds));
            scheduleRotation();
        });
    }

    if (toggleRotation) {
        toggleRotation.addEventListener('click', function () {
            rotationEnabled = !rotationEnabled;
            localStorage.setItem('event_live_rotation_enabled', rotationEnabled ? '1' : '0');
            syncButtons();
            scheduleRotation();
        });
    }

    if (toggleEndless) {
        toggleEndless.addEventListener('click', function () {
            endlessEnabled = !endlessEnabled;
            localStorage.setItem(STORAGE_KEYS.endless, endlessEnabled ? '1' : '0');
            syncButtons();
            renderCurrentSlide();
        });
    }

    if (toggleRefresh) {
        toggleRefresh.addEventListener('click', function () {
            refreshEnabled = !refreshEnabled;
            localStorage.setItem('event_live_refresh_enabled', refreshEnabled ? '1' : '0');
            syncButtons();
            scheduleRefresh();
        });
    }

    if (reloadNow) {
        reloadNow.addEventListener('click', function () {
            fetchLatest();
        });
    }

    if (themeToggle) {
        themeToggle.addEventListener('click', function () {
            currentTheme = currentTheme === 'light' ? 'dark' : 'light';
            localStorage.setItem(STORAGE_KEYS.theme, currentTheme);
            applyTheme(currentTheme);
            syncButtons();
        });
    }

    if (fullscreenBtn) {
        fullscreenBtn.addEventListener('click', function () {
            if (!document.fullscreenElement && document.documentElement.requestFullscreen) {
                document.documentElement.requestFullscreen().catch(function () {});
                return;
            }
            if (document.fullscreenElement && document.exitFullscreen) {
                document.exitFullscreen().catch(function () {});
            }
        });
    }

    window.addEventListener('storage', function (event) {
        var relevantKeys = [
            STORAGE_KEYS.visibleSlides,
            STORAGE_KEYS.columns.swimmer,
            STORAGE_KEYS.columns.team,
            STORAGE_KEYS.columns.lane,
            STORAGE_KEYS.columns.timeframe,
            STORAGE_KEYS.endless,
            STORAGE_KEYS.theme,
            'event_live_rotation',
            'event_live_rotation_enabled',
            'event_live_refresh_enabled'
        ];
        if (event.key && relevantKeys.indexOf(event.key) === -1) {
            return;
        }

        var nextRotation = localStorage.getItem('event_live_rotation') || '8';
        rotationSeconds = rotationOptions.indexOf(nextRotation) !== -1 ? Number(nextRotation) : 8;
        rotationEnabled = localStorage.getItem('event_live_rotation_enabled') !== '0';
        endlessEnabled = localStorage.getItem(STORAGE_KEYS.endless) === '1';
        refreshEnabled = localStorage.getItem('event_live_refresh_enabled') !== '0';
        currentTheme = localStorage.getItem(STORAGE_KEYS.theme) === 'light' ? 'light' : 'dark';
        applyTheme(currentTheme);
        renderSettings();
        syncButtons();
        scheduleRotation();
        scheduleRefresh();
        renderCurrentSlide();
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'ArrowRight' || event.key === 'PageDown') {
            nextSlide();
        } else if (event.key === 'ArrowLeft' || event.key === 'PageUp') {
            previousSlide();
        }
    });

    // @doc-note ARCH-16: Kiosk-Dauerbetrieb - beim Verlassen der Seite alle Timer stoppen und
    //           im Hintergrundtab pausieren, damit ueber 24h keine verwaisten Intervalle laufen.
    window.addEventListener('beforeunload', function () {
        if (rotationTimer) {
            window.clearInterval(rotationTimer);
            rotationTimer = null;
        }
        if (refreshTimer) {
            window.clearInterval(refreshTimer);
            refreshTimer = null;
        }
        stopEndlessScroll();
    });

    document.addEventListener('visibilitychange', function () {
        if (document.hidden) {
            stopEndlessScroll();
        } else {
            renderCurrentSlide();
        }
    });

    renderSettings();
    syncButtons();
    scheduleRotation();
    scheduleRefresh();
    render(initialData);
})();
