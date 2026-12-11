/**
 * @doc-file
 * @doc-id live_web.assets.bug_report
 * @doc-kind frontend-controller
 * @doc-purpose Steuert den schwebenden "Bug melden"-Dialog: Oeffnen/Schliessen, Screenshot-Erfassung
 *             (Bildschirmaufnahme, Datei-Upload oder Einfuegen) und den serverseitigen Versand.
 * @doc-entry Wird von live_app/includes/functions.php (bug_report_fab) per <script defer> geladen.
 * @doc-input DOM (data-bug-report-*), CSRF-Token und window.appFetchJson (Fallback: fetch).
 * @doc-output Interaktiver Melde-Dialog mit Statusmeldungen.
 * @doc-side-effects Sendet einen POST an live_app/bug_report.php und veraendert das DOM.
 * @doc-note Kein Inline-JS: alle Ereignisse werden hier gebunden. Nutzerdaten gelangen ausschliesslich
 *           per POST-Body (nie per URL) an den Server.
 */
document.addEventListener('DOMContentLoaded', () => {
  const openBtn = document.querySelector('[data-bug-report-open]');
  const dialog = document.getElementById('bug_report_dialog');
  if (!openBtn || !dialog) {
    return;
  }
  const form = document.getElementById('bug_report_form');
  const textarea = document.getElementById('bug_report_description');
  const fileInput = document.getElementById('bug_report_screenshot');
  const captureBtn = dialog.querySelector('[data-bug-report-capture]');
  const captureHint = dialog.querySelector('[data-bug-report-capture-hint]');
  const preview = dialog.querySelector('[data-bug-report-preview]');
  const sendEmailInput = form ? form.querySelector('input[name="send_email"]') : null;
  const submitBtn = dialog.querySelector('[data-bug-report-submit]');
  const statusEl = dialog.querySelector('[data-bug-report-status]');
  const csrfInput = form ? form.querySelector('input[name="csrf_token"]') : null;
  const endpoint = openBtn.getAttribute('data-bug-report-endpoint') || 'bug_report.php';
  const pagePath = openBtn.getAttribute('data-bug-report-page') || window.location.pathname;

  let screenshotDataUrl = '';
  let inFlight = false;
  let lastFocused = null;

  const setStatus = (message, isError) => {
    if (!statusEl) {
      return;
    }
    statusEl.textContent = message || '';
    statusEl.classList.toggle('is-error', isError === true);
  };

  const setHint = (message) => {
    if (captureHint) {
      captureHint.textContent = message || '';
    }
  };

  const showPreview = (dataUrl, label) => {
    if (!preview) {
      return;
    }
    preview.replaceChildren();
    if (!dataUrl) {
      preview.hidden = true;
      return;
    }
    const img = document.createElement('img');
    img.src = dataUrl;
    img.alt = 'Vorschau des Screenshots';
    const caption = document.createElement('span');
    caption.className = 'muted';
    caption.textContent = label || '';
    preview.append(img, caption);
    preview.hidden = false;
  };

  const setScreenshot = (dataUrl, label) => {
    screenshotDataUrl = dataUrl || '';
    showPreview(screenshotDataUrl, label);
  };

  const readFileAsScreenshot = (file) => {
    if (!file || !file.type || file.type.indexOf('image/') !== 0) {
      setHint('Bitte eine Bilddatei wählen.');
      return;
    }
    if (file.size > 3000000) {
      setHint('Das Bild ist zu groß (max. 3 MB).');
      return;
    }
    const reader = new FileReader();
    reader.onload = () => setScreenshot(String(reader.result), 'Datei: ' + file.name);
    reader.onerror = () => setHint('Die Datei konnte nicht gelesen werden.');
    reader.readAsDataURL(file);
  };

  const openDialog = () => {
    lastFocused = document.activeElement;
    dialog.hidden = false;
    document.documentElement.classList.add('bug-report-open');
    setStatus('', false);
    setHint('');
    if (textarea) {
      textarea.focus();
    }
  };

  const closeDialog = () => {
    if (inFlight) {
      return;
    }
    dialog.hidden = true;
    document.documentElement.classList.remove('bug-report-open');
    if (lastFocused && typeof lastFocused.focus === 'function') {
      lastFocused.focus();
    }
  };

  openBtn.addEventListener('click', openDialog);
  dialog.querySelectorAll('[data-bug-report-close]').forEach((el) => {
    el.addEventListener('click', closeDialog);
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && !dialog.hidden) {
      closeDialog();
    }
  });

  if (fileInput) {
    fileInput.addEventListener('change', () => {
      const file = fileInput.files && fileInput.files[0];
      if (file) {
        readFileAsScreenshot(file);
      }
    });
  }

  if (textarea) {
    textarea.addEventListener('paste', (event) => {
      const items = event.clipboardData && event.clipboardData.items;
      if (!items) {
        return;
      }
      for (const item of items) {
        if (item.type && item.type.indexOf('image/') === 0) {
          event.preventDefault();
          readFileAsScreenshot(item.getAsFile());
          break;
        }
      }
    });
  }

  if (captureBtn) {
    captureBtn.addEventListener('click', async () => {
      setHint('');
      if (!navigator.mediaDevices || typeof navigator.mediaDevices.getDisplayMedia !== 'function') {
        setHint('Auf diesem Gerät nicht verfügbar. Bitte Datei wählen oder einfügen.');
        return;
      }
      let stream = null;
      try {
        stream = await navigator.mediaDevices.getDisplayMedia({ video: true, audio: false });
        const video = document.createElement('video');
        video.muted = true;
        video.playsInline = true;
        video.srcObject = stream;
        await video.play();
        if (!video.videoWidth) {
          await new Promise((resolve) => {
            video.onloadedmetadata = resolve;
          });
        }
        const canvas = document.createElement('canvas');
        canvas.width = video.videoWidth;
        canvas.height = video.videoHeight;
        canvas.getContext('2d').drawImage(video, 0, 0, canvas.width, canvas.height);
        setScreenshot(canvas.toDataURL('image/png'), 'Bildschirmaufnahme');
      } catch (error) {
        setHint('Aufnahme abgebrochen oder nicht möglich.');
      } finally {
        if (stream) {
          stream.getTracks().forEach((track) => track.stop());
        }
      }
    });
  }

  const fallbackFetch = (url, body, timeoutMs) => {
    const controller = new AbortController();
    const timer = window.setTimeout(() => controller.abort(), timeoutMs);
    return fetch(url, { method: 'POST', body, credentials: 'same-origin', signal: controller.signal })
      .then(async (res) => ({ ok: res.ok, status: res.status, data: await res.json().catch(() => null) }))
      .finally(() => window.clearTimeout(timer));
  };

  if (form) {
    form.addEventListener('submit', (event) => {
      event.preventDefault();
      if (inFlight) {
        return;
      }
      const description = textarea ? textarea.value.trim() : '';
      if (description === '') {
        setStatus('Bitte eine Beschreibung angeben.', true);
        if (textarea) {
          textarea.focus();
        }
        return;
      }

      const payload = new FormData();
      payload.append('ajax_action', 'bug_report_send');
      payload.append('csrf_token', csrfInput ? csrfInput.value : '');
      payload.append('description', description);
      payload.append('page', pagePath);
      payload.append('send_email', sendEmailInput && sendEmailInput.checked ? '1' : '0');
      if (screenshotDataUrl) {
        payload.append('screenshot', screenshotDataUrl);
      }

      inFlight = true;
      if (submitBtn) {
        submitBtn.disabled = true;
      }
      setStatus('Wird gesendet …', false);

      const fetcher = window.appFetchJson;
      const request = typeof fetcher === 'function'
        ? fetcher(endpoint, { method: 'POST', body: payload }, 30000)
        : fallbackFetch(endpoint, payload, 30000);

      request
        .then(({ ok, data }) => {
          if (ok && data && data.success) {
            setStatus(data.message || 'Danke! Dein Bericht wurde übermittelt.', false);
            window.setTimeout(() => {
              inFlight = false;
              setScreenshot('', '');
              if (fileInput) {
                fileInput.value = '';
              }
              if (textarea) {
                textarea.value = '';
              }
              closeDialog();
            }, 1200);
          } else {
            setStatus((data && data.error) || 'Der Bericht konnte nicht gesendet werden.', true);
          }
        })
        .catch(() => setStatus('Der Bericht konnte nicht gesendet werden (Netzwerkfehler).', true))
        .finally(() => {
          inFlight = false;
          if (submitBtn) {
            submitBtn.disabled = false;
          }
        });
    });
  }
});
