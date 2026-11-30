#!/usr/bin/env bash
# @doc-file
# @doc-id tests.run-all.sh
# @doc-kind test-runner
# @doc-purpose Bash-Wrapper fuer den Suite-Runner (VPS/Linux). Reicht alle Argumente an run-all.php weiter.
# @doc-entry ./tests/run-all.sh [--category=...] [--only=...] [--list] [--strict]
set -euo pipefail
DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
exec php "$DIR/run-all.php" "$@"
