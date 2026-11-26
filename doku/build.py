"""
@doc-file
@doc-id tools.build_all
@doc-kind cli-script
@doc-purpose Erzeugt mit einem einzigen Aufruf alle Doku-Artefakte (HTML plus beide Markdown-Dateien).
@doc-entry CLI-Aufruf ueber Python (python build.py [projekt_pfad])
@doc-input Quellcodedateien mit @doc-Kommentarbloecken
@doc-output DOKUMENTATION.html, SOFTWARE-DOKU.md und BEDIENUNGSANLEITUNG.md im Ordner doku
@doc-side-effects Liest Projektdateien rekursiv und schreibt drei Dateien ins Dateisystem
@doc-see tools.doc_parser
"""

import sys
from pathlib import Path

import docs
import gem
from doc_parser import parse_project


def main() -> None:
    """
    @doc-function tools.build_all.main
    @doc-purpose Parst das Projekt einmalig und schreibt HTML- sowie Markdown-Dokumentation in den doku-Ordner.
    @doc-param Keine.
    @doc-return None
    @doc-side-effects Schreibt die generierten Doku-Dateien ins Dateisystem.
    @doc-note Ohne Argument wird der Projektordner (Elternverzeichnis von doku) als Wurzel verwendet.
    """
    out_dir = Path(__file__).resolve().parent
    root_dir = Path(sys.argv[1]) if len(sys.argv) > 1 else out_dir.parent

    modules = parse_project(root_dir)

    (out_dir / "DOKUMENTATION.html").write_text(docs.render_html(modules), encoding="utf-8")
    (out_dir / "SOFTWARE-DOKU.md").write_text(gem.generate_software_docs(modules), encoding="utf-8")
    (out_dir / "BEDIENUNGSANLEITUNG.md").write_text(gem.generate_user_manual(modules), encoding="utf-8")

    print(
        f"Doku erfolgreich erstellt: {len(modules)} Module "
        f"(DOKUMENTATION.html, SOFTWARE-DOKU.md, BEDIENUNGSANLEITUNG.md)"
    )


if __name__ == "__main__":
    main()
