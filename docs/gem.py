"""
@doc-file
@doc-id tools.build_docs_md
@doc-kind cli-script
@doc-purpose Rendert die vom gemeinsamen Parser gelieferten @doc-Marker als Markdown-Softwaredokumentation und Click-to-Click-Bedienungsanleitung.
@doc-entry CLI-Aufruf ueber Python (python gem.py <projekt_pfad>)
@doc-input Quellcodedateien im Projektverzeichnis mit @doc-Kommentarbloecken
@doc-output SOFTWARE-DOKU.md und BEDIENUNGSANLEITUNG.md
@doc-side-effects Liest Projektdateien rekursiv und schreibt zwei Markdown-Dateien ins Arbeitsverzeichnis
@doc-see tools.doc_parser
"""

import sys
from pathlib import Path
from typing import Any, Dict, List

from doc_parser import parse_project


def generate_software_docs(modules: List[Dict[str, Any]]) -> str:
    """
    @doc-function tools.build_docs_md.generate_software_docs
    @doc-purpose Erzeugt den Markdown-Inhalt fuer die technische Softwaredokumentation.
    @doc-param list modules Liste der geparsten Modul-Dictionaries.
    @doc-return str Fertig formatierter Markdown-String fuer SOFTWARE-DOKU.md.

    @param list modules Liste der geparsten Modul-Dictionaries.
    @return str Fertig formatierter Markdown-String.
    """
    md = ["# Technische Softwaredokumentation\n"]

    for mod in modules:
        meta = mod["meta"]
        mod_id = meta.get("doc-id", mod["file_path"])
        kind = meta.get("doc-kind", "unbekannt")
        purpose = meta.get("doc-purpose", "-")

        md.append(f"## Modul: `{mod_id}` ({kind})")
        md.append(f"**Datei:** `{mod['file_path']}`  ")
        md.append(f"**Zweck:** {purpose}\n")

        if meta:
            md.append("| Eigenschaft | Beschreibung |")
            md.append("| :--- | :--- |")
            md.append(f"| **Einstieg (`@doc-entry`)** | {meta.get('doc-entry', '-')} |")
            md.append(f"| **Eingaben (`@doc-input`)** | {meta.get('doc-input', '-')} |")
            md.append(f"| **Ausgaben (`@doc-output`)** | {meta.get('doc-output', '-')} |")
            md.append(f"| **Seiteneffekte (`@doc-side-effects`)** | {meta.get('doc-side-effects', '-')} |")
            md.append("")

        # Ablauf-Sektionen
        if mod["sections"]:
            md.append("### Logikabschnitte & Abläufe")
            for sec in mod["sections"]:
                sec_id = sec.get("doc-section", "Abschnitt")
                md.append(f"#### Abschnitt `{sec_id}`")
                if "doc-purpose" in sec:
                    md.append(f"- **Zweck:** {sec['doc-purpose']}")
                if "doc-trigger" in sec:
                    md.append(f"- **Auslöser:** {sec['doc-trigger']}")
                if "doc-input" in sec:
                    md.append(f"- **Eingabe:** {sec['doc-input']}")
                if "doc-output" in sec:
                    md.append(f"- **Ausgabe:** {sec['doc-output']}")
                if "doc-side-effects" in sec:
                    md.append(f"- **Seiteneffekte:** {sec['doc-side-effects']}")
                if "doc-step" in sec:
                    md.append("\n**Ablaufschritte:**")
                    for step in sec["doc-step"]:
                        md.append(f"1. {step}")
                md.append("")

        # Funktionen
        if mod["functions"]:
            md.append("### Funktionen")
            for fn in mod["functions"]:
                fn_id = fn.get("doc-function", "Unbenannt")
                md.append(f"#### `{fn_id}`")
                md.append(f"{fn.get('doc-purpose', '')}\n")
                if "doc-param" in fn:
                    md.append("**Parameter:**")
                    for param in fn["doc-param"]:
                        md.append(f"- `{param}`")
                if "doc-return" in fn:
                    md.append(f"\n**Rückgabe:** `{fn['doc-return']}`")
                if "doc-throws" in fn:
                    md.append("\n**Exceptions:**")
                    for exc in fn["doc-throws"]:
                        md.append(f"- `{exc}`")
                if "doc-note" in fn:
                    for note in fn["doc-note"]:
                        md.append(f"\n> **Hinweis:** {note}")
                md.append("")

        # Oeffentliche Routen (Proxies) unter dem Zielmodul
        proxies = mod.get("proxies", [])
        if proxies:
            md.append("### Oeffentliche Routen (Proxies)")
            for px in proxies:
                pm = px.get("meta", {})
                md.append(f"- **`{pm.get('doc-id', px['file_path'])}`** – `{px['file_path']}`")
                if pm.get("doc-purpose"):
                    md.append(f"  - Zweck: {pm['doc-purpose']}")
            md.append("")

        md.append("---\n")

    return "\n".join(md)


def generate_user_manual(modules: List[Dict[str, Any]]) -> str:
    """
    @doc-function tools.build_docs_md.generate_user_manual
    @doc-purpose Erzeugt eine Click-to-Click-Bedienungsanleitung aus allen @doc-ui-flow-Bloecken.
    @doc-param list modules Liste der geparsten Modul-Dictionaries.
    @doc-return str Fertig formatierter Markdown-String fuer BEDIENUNGSANLEITUNG.md.

    @param list modules Liste der geparsten Modul-Dictionaries.
    @return str Fertig formatierter Markdown-String.
    """
    md = ["# Bedienungsanleitung (Click-to-Click)\n"]
    has_flows = False

    for mod in modules:
        if not mod["ui_flows"]:
            continue
        has_flows = True
        mod_id = mod["meta"].get("doc-id", mod["file_path"])

        for flow in mod["ui_flows"]:
            flow_id = flow.get("doc-ui-flow", "Bedienablauf")
            purpose = flow.get("doc-purpose", "")
            md.append(f"## Ablauf: {flow_id}")
            md.append(f"*Modul: `{mod_id}`*\n")
            if purpose:
                md.append(f"{purpose}\n")

            steps = flow.get("doc-ui-step", [])
            targets = flow.get("doc-ui-target", [])
            results = flow.get("doc-ui-result", [])

            if steps:
                md.append("### Schritt-für-Schritt-Anleitung")
                for idx, step in enumerate(steps):
                    target_info = f" *(Element: `{targets[idx]}`)*" if idx < len(targets) else ""
                    result_info = f" → **Ergebnis:** {results[idx]}" if idx < len(results) else ""
                    md.append(f"- **Schritt:** {step}{target_info}{result_info}")
                md.append("")

            # Falls nur ein einzelnes Ziel/Ergebnis fuer den gesamten Flow angegeben wurde
            if not steps and (targets or results):
                if targets:
                    md.append(f"- **Betroffenes Element:** `{', '.join(targets)}`")
                if results:
                    md.append(f"- **Erwartetes Ergebnis:** {', '.join(results)}")
                md.append("")

            md.append("---\n")

    if not has_flows:
        md.append("*Noch keine `@doc-ui-flow`-Marker im Projekt vorhanden.*")

    return "\n".join(md)


if __name__ == "__main__":
    target_dir = Path(sys.argv[1]) if len(sys.argv) > 1 else Path(".")
    parsed_modules = parse_project(target_dir)

    Path("SOFTWARE-DOKU.md").write_text(generate_software_docs(parsed_modules), encoding="utf-8")
    Path("BEDIENUNGSANLEITUNG.md").write_text(generate_user_manual(parsed_modules), encoding="utf-8")
    print(f"Doku erfolgreich fuer {len(parsed_modules)} Module generiert.")
