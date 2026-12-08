# Bedienungsanleitung (Click-to-Click)

## Ablauf: docs.interaktive_suche_und_tabs
*Modul: `tools.build_docs`*

Steuert Volltextsuche und Tab-Filterung im generierten Offline-HTML-Handbuch.

### Schritt-für-Schritt-Anleitung
- **Schritt:** 1 Suchbegriff im Suchfeld eingeben *(Element: `#search-input`)* → **Ergebnis:** Nur passende Module und Click-to-Click-Anleitungen bleiben sichtbar
- **Schritt:** 2 Ansicht ueber die Tab-Buttons wechseln *(Element: `#tab-controls`)* → **Ergebnis:** Schaltet zwischen Gesamtschau, Bedienungsanleitung und Softwaredoku um

---

## Ablauf: cashier-qr-scan
*Modul: `live_web.assets.admin`*

### Schritt-für-Schritt-Anleitung
- **Schritt:** 1 Kassenpersonal startet den QR-Scanner. → **Ergebnis:** Der Bezahlvorgang kann direkt aus einem Scan heraus fortgesetzt werden.
- **Schritt:** 2 Ein erkannter Code wird normalisiert, gesucht und bei gueltigem Treffer in den Zahlungsdialog uebernommen.

---

## Ablauf: confirm-delegation
*Modul: `live_web.assets.app`*

### Schritt-für-Schritt-Anleitung
- **Schritt:** 1 Der Nutzer klickt ein Element mit data-confirm. → **Ergebnis:** CSP-konforme Bestaetigungen ohne Inline-JavaScript.
- **Schritt:** 2 Bei Abbruch wird die Standardaktion unterdrueckt, sonst laeuft sie unveraendert weiter.

---

## Ablauf: number-step-delegation
*Modul: `live_web.assets.app`*

### Schritt-für-Schritt-Anleitung
- **Schritt:** 1 Der Nutzer klickt eine Schaltflaeche mit data-num-step. → **Ergebnis:** CSP-konforme Zahlenschritte ohne Inline-JavaScript.
- **Schritt:** 2 Der Wert im Zielfeld wird um den Schritt erhoeht bzw. verringert und auf min/max begrenzt.

---

## Ablauf: devops-killswitch
*Modul: `live_web.assets.devops`*

Kill-Switch-Ablauf der Dev-Ops-Konsole (Sichern -> optional Leeren -> optional Admin-Reset).

### Schritt-für-Schritt-Anleitung
- **Schritt:** 1 "Datenbank sichern" ausloesen (devops_backup, bevorzugt als Hintergrundjob). *(Element: `#devops_backup, #devops_wipe, #devops_reset, #devops_joblog`)* → **Ergebnis:** Aktualisierter Status, Hinweisbox und laufende Job-Ausgabe.
- **Schritt:** 2 "Sichern & leeren" mit Bestaetigung (devops_wipe); Fail-Closed: Backup immer vor Wipe.
- **Schritt:** 3 Optional Standard-Admin anlegen (then_reset_users) bzw. "Benutzer zuruecksetzen".
- **Schritt:** 4 Status neu laden und Job-Ausgabe ueber devops_job_tail beobachten.

---
