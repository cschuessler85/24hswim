"""
@doc-file
@doc-id tools.doc_parser
@doc-kind shared-library
@doc-purpose Zentraler Parser fuer @doc-Marker; liest den Quellcode einmalig und liefert eine einheitliche Modulstruktur fuer alle Renderer.
@doc-entry Import durch doku/docs.py (HTML-Renderer), doku/gem.py (Markdown-Renderer) und doku/build.py.
@doc-input Quellcodedateien (.php, .js, .py, .css, .html) mit @doc-Kommentarbloecken.
@doc-output Liste normalisierter Modul-Dictionaries inklusive eingeklappter Proxy-Routen.
@doc-side-effects Liest Projektdateien rekursiv vom Dateisystem.
"""

import re
from pathlib import Path
from typing import Any, Dict, List

# @doc-section config
# @doc-purpose Definiert Ausschlussregeln, erlaubte Dateiendungen und Listen-Marker gemaess Standard.
EXCLUDED_DIRS = {"vendor", ".git", "node_modules", "__pycache__", "logs", "dumps", "dist", "build"}
ALLOWED_EXTENSIONS = {".php", ".js", ".py", ".css", ".html"}

# @doc-note Generierte Doku-Artefakte werden ausgeschlossen, damit der Generator seine eigene Ausgabe nicht erneut einliest (Rueckkopplung).
EXCLUDED_FILES = {"DOKUMENTATION.html", "SOFTWARE-DOKU.md", "BEDIENUNGSANLEITUNG.md"}

LIST_TAGS = {
    "doc-step",
    "doc-ui-step",
    "doc-ui-target",
    "doc-ui-result",
    "doc-param",
    "doc-throws",
    "doc-note",
    "doc-see",
}


def is_excluded(file_path: Path) -> bool:
    """
    @doc-function tools.doc_parser.is_excluded
    @doc-purpose Prueft, ob eine Datei laut Kommentarstandard von der Extraktion ausgeschlossen ist.
    @doc-param Path file_path Zu pruefender Dateipfad.
    @doc-return bool True bei Ausschluss (vendor, generierte Doku-Artefakte, *.min.js oder nicht unterstuetzte Dateiendung).

    @param Path file_path Zu pruefender Dateipfad.
    @return bool True bei Ausschluss.
    """
    if any(part in EXCLUDED_DIRS for part in file_path.parts):
        return True
    if file_path.name in EXCLUDED_FILES:
        return True
    if file_path.name.endswith(".min.js") or file_path.name.endswith(".min.css"):
        return True
    if file_path.suffix.lower() not in ALLOWED_EXTENSIONS:
        return True
    return False


def extract_doc_blocks(file_path: Path) -> List[Dict[str, Any]]:
    """
    @doc-function tools.doc_parser.extract_doc_blocks
    @doc-purpose Liest eine Quellcodedatei und fasst zusammenhaengende @doc-Zeilen zu Doku-Objekten zusammen.
    @doc-param Path file_path Pfad zur Quellcodedatei.
    @doc-return list Liste der extrahierten Doku-Bloecke als Dictionaries.

    @param Path file_path Pfad zur Quellcodedatei.
    @return list Liste der extrahierten Doku-Bloecke.
    """
    blocks: List[Dict[str, Any]] = []
    current_block: Dict[str, Any] = {}
    in_comment_group = False

    tag_pattern = re.compile(r"@(doc-[a-zA-Z0-9_-]+)(?:\s+(.*))?$")

    try:
        lines = file_path.read_text(encoding="utf-8", errors="ignore").splitlines()
    except Exception:
        return blocks

    for line in lines:
        stripped = line.strip()
        is_comment_line = (
            stripped.startswith("*")
            or stripped.startswith("//")
            or stripped.startswith("#")
            or stripped.startswith("/*")
            or stripped.startswith("<!--")
            or stripped.startswith('"""')
            or stripped.startswith("'''")
            or "@doc-" in stripped
        )

        match = tag_pattern.search(stripped)
        if match:
            in_comment_group = True
            tag_name = match.group(1)
            tag_value = (match.group(2) or "").strip()

            if tag_name in LIST_TAGS:
                current_block.setdefault(tag_name, []).append(tag_value)
            else:
                current_block[tag_name] = tag_value if tag_value else True
        else:
            if in_comment_group and not is_comment_line:
                if current_block:
                    blocks.append(current_block)
                    current_block = {}
                in_comment_group = False
            elif in_comment_group and stripped in {"*/", '"""', "'''"}:
                if current_block:
                    blocks.append(current_block)
                    current_block = {}
                in_comment_group = False

    if current_block:
        blocks.append(current_block)

    return blocks


def attach_proxies(modules: List[Dict[str, Any]]) -> List[Dict[str, Any]]:
    """
    @doc-function tools.doc_parser.attach_proxies
    @doc-purpose Klappt Proxy-Module unter ihr Zielmodul, damit oeffentliche Routen nicht doppelt als eigenes Modul erscheinen.
    @doc-param list modules Liste der geparsten Modul-Dictionaries.
    @doc-return list Sichtbare Module; aufgeloeste Proxy-Module haengen als Liste "proxies" am Zielmodul.
    @doc-note Ein Modul gilt als Proxy, wenn sein @doc-source auf den Dateipfad eines anderen Moduls zeigt.

    @param list modules Liste der geparsten Modul-Dictionaries.
    @return list Sichtbare Module mit angehaengten Proxy-Listen.
    """
    by_path = {mod["file_path"]: mod for mod in modules}
    visible: List[Dict[str, Any]] = []

    for mod in modules:
        source = str(mod.get("meta", {}).get("doc-source", "")).strip()
        target = by_path.get(source)

        # Nur echte Verweise: Primaerdatei bleibt sichtbar, Proxy wandert zum Zielmodul.
        if source and target is not None and target is not mod:
            target.setdefault("proxies", []).append(mod)
            continue

        visible.append(mod)

    return visible


def parse_project(root_dir: Path) -> List[Dict[str, Any]]:
    """
    @doc-function tools.doc_parser.parse_project
    @doc-purpose Durchsucht das Projektverzeichnis rekursiv und gruppiert Doku-Bloecke nach Modulen.
    @doc-param Path root_dir Wurzelverzeichnis des zu dokumentierenden Projekts.
    @doc-return list Strukturierte, normalisierte Liste aller sichtbaren Module inklusive Sektionen, Funktionen und UI-Flows.

    @param Path root_dir Wurzelverzeichnis des Projekts.
    @return list Strukturierte Liste aller sichtbaren Module.
    """
    modules: List[Dict[str, Any]] = []

    for path in sorted(root_dir.rglob("*")):
        if not path.is_file() or is_excluded(path):
            continue

        blocks = extract_doc_blocks(path)
        if not blocks:
            continue

        current_module: Dict[str, Any] = {
            "file_path": str(path.relative_to(root_dir)).replace("\\", "/"),
            "meta": {},
            "sections": [],
            "functions": [],
            "ui_flows": [],
            "proxies": [],
        }

        for block in blocks:
            if "doc-file" in block:
                current_module["meta"] = block
            elif "doc-section" in block:
                current_module["sections"].append(block)
            elif "doc-function" in block:
                current_module["functions"].append(block)
            elif "doc-ui-flow" in block:
                current_module["ui_flows"].append(block)

        if (
            current_module["meta"]
            or current_module["sections"]
            or current_module["functions"]
            or current_module["ui_flows"]
        ):
            modules.append(current_module)

    return attach_proxies(modules)
