# @doc-file
# @doc-id tests.run-all.ps1
# @doc-kind test-runner
# @doc-purpose PowerShell-Wrapper fuer den Suite-Runner (Windows). Reicht alle Argumente an run-all.php weiter.
# @doc-entry .\tests\run-all.ps1 [--category=...] [--only=...] [--list] [--strict]
$ErrorActionPreference = 'Stop'
$dir = Split-Path -Parent $MyInvocation.MyCommand.Path
& php "$dir/run-all.php" @args
exit $LASTEXITCODE
