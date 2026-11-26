/**
 * @doc-file
 * @doc-id live_web.assets.registration_qr
 * @doc-kind frontend-controller
 * @doc-purpose Erzeugt auf der Anmelde-Erfolgsseite den QR-Code des Bezahl-Codes - ohne Inline-JavaScript
 *             (CSP ohne 'unsafe-inline').
 * @doc-entry Wird von live_app/index.php nach qrcode.min.js geladen, wenn die Anmeldung erfolgreich war.
 * @doc-input Element #qr mit dem Bezahl-Code im Attribut data-code.
 * @doc-output Rendert den QR-Code in #qr oder zeigt einen Hinweistext, falls die Bibliothek fehlt.
 * @doc-side-effects Ersetzt den Inhalt des #qr-Containers.
 */
(function () {
  'use strict';

  var qrEl = document.getElementById('qr');
  if (!qrEl) {
    return;
  }

  var code = qrEl.getAttribute('data-code') || '';
  qrEl.classList.add('qr-loading');
  qrEl.setAttribute('aria-busy', 'true');

  var finish = function () {
    qrEl.classList.remove('qr-loading');
    qrEl.setAttribute('aria-busy', 'false');
  };

  if (typeof QRCode === 'undefined') {
    if (!qrEl.textContent || qrEl.textContent.trim() === '') {
      qrEl.textContent = 'QR-Code konnte nicht erzeugt werden. Bitte den Bezahl-Code oben an der Kasse vorzeigen oder abtippen.';
    }
    finish();
    return;
  }

  qrEl.replaceChildren();
  try {
    new QRCode(qrEl, { text: code, width: 180, height: 180, correctLevel: QRCode.CorrectLevel.M });
  } catch (e) {
    qrEl.textContent = 'QR-Code konnte nicht erzeugt werden. Bitte den Bezahl-Code oben an der Kasse vorzeigen oder abtippen.';
  }

  finish();
})();
