<#
.SYNOPSIS
    Laedt die LaneCounter-Testdateien auf den VPS und startet sie optional.

.DESCRIPTION
    Kopiert gezielt nur die benoetigten Testdateien (tests/run-all.php, tests/lib/, tests/lane_counter/,
    tests/.env.test.example) sowie deploy/vps/run-lc-tests.sh auf den Server. Bewusst NICHT kopiert werden
    tests/.env.test (enthaelt das Passwort) und tests/_results (lokale Laufzeit-Artefakte).

    Es werden ausschliesslich Platzhalter/Parameter verwendet - keine echten Hosts oder Passwoerter im Skript.

.EXAMPLE
    pwsh .\deploy\vps\push-lc-tests.ps1 -Vps root@203.0.113.10 -Run

.EXAMPLE
    pwsh .\deploy\vps\push-lc-tests.ps1 -Vps deploy@vps.example.org -Identity $HOME\.ssh\id_ed25519
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)]
    [string] $Vps,                         # z. B. root@203.0.113.10 oder user@host

    [string] $Remote = '/var/www/checkdeck',

    [string] $Identity = '',               # Pfad zum privaten SSH-Key (optional)

    [switch] $Run                          # Nach dem Upload den Server-Runner direkt starten
)

$ErrorActionPreference = 'Stop'

if (-not (Get-Command scp -ErrorAction SilentlyContinue) -or -not (Get-Command ssh -ErrorAction SilentlyContinue)) {
    throw 'scp/ssh nicht gefunden. OpenSSH-Client installieren (Windows-Feature "OpenSSH Client").'
}

$Repo  = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)   # Repo-Wurzel (…/deploy/vps -> …)
$Tests = Join-Path $Repo 'tests'

$baseArgs = @()
if ($Identity) { $baseArgs += @('-i', $Identity) }

function Invoke-Upload {
    param([string[]] $Sources, [string] $DestDir)
    $cliArgs = @($baseArgs) + $Sources + @($DestDir)
    & scp @cliArgs
    if ($LASTEXITCODE -ne 0) { throw "scp fehlgeschlagen (Exit $LASTEXITCODE)." }
}

# Remote-Verzeichnisse anlegen
$remoteDirs = "mkdir -p '$Remote/tests/lib' '$Remote/tests/lane_counter' '$Remote/tests/_results' '$Remote/deploy/vps'"
& ssh @baseArgs $Vps $remoteDirs
if ($LASTEXITCODE -ne 0) { throw "ssh mkdir fehlgeschlagen (Exit $LASTEXITCODE)." }

Write-Host 'Lade Testdateien hoch ...' -ForegroundColor Cyan

Invoke-Upload -Sources @(
    (Join-Path $Tests 'run-all.php'),
    (Join-Path $Tests '.env.test.example')
) -DestDir "${Vps}:${Remote}/tests/"

Invoke-Upload -Sources (Get-ChildItem (Join-Path $Tests 'lib') -Filter *.php | ForEach-Object { $_.FullName }) `
              -DestDir "${Vps}:${Remote}/tests/lib/"

Invoke-Upload -Sources (Get-ChildItem (Join-Path $Tests 'lane_counter') -File |
        Where-Object { $_.Extension -in '.php', '.json' } | ForEach-Object { $_.FullName }) `
              -DestDir "${Vps}:${Remote}/tests/lane_counter/"

Invoke-Upload -Sources @((Join-Path $Repo 'deploy/vps/run-lc-tests.sh')) `
              -DestDir "${Vps}:${Remote}/deploy/vps/"

Write-Host 'Upload abgeschlossen.' -ForegroundColor Green
Write-Host "Ziel: ${Vps}:${Remote}" -ForegroundColor DarkGray

if ($Run) {
    Write-Host 'Starte Tests auf dem Server (erster Lauf fragt URL/Benutzer/Passwort ab) ...' -ForegroundColor Cyan
    $runArgs = @($baseArgs) + @('-t')
    & ssh @runArgs $Vps "bash '$Remote/deploy/vps/run-lc-tests.sh'"
    exit $LASTEXITCODE
}

Write-Host 'Naechster Schritt:' -ForegroundColor Yellow
Write-Host "  ssh -t $Vps `"bash '$Remote/deploy/vps/run-lc-tests.sh'`""
