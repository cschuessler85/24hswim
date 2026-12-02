<#
.SYNOPSIS
    Laedt die Testdateien auf den VPS und startet sie optional.

.DESCRIPTION
    Kopiert gezielt nur die benoetigten Testdateien auf den Server:
      - Top-Level-Skripte unter tests/*.php (run-all.php, reset_test_data.php),
      - tests/.env.test.example sowie die gemeinsame Bibliothek tests/lib/,
      - die Testkategorien lane_counter, functional, security, infra, load und stress.
    Mit dem Parameter -Category laesst sich auf eine einzelne Kategorie einschraenken.

    Bewusst NICHT kopiert werden:
      - tests/.env.test   (enthaelt das Passwort der Zielumgebung - schuetzt die Server-Konfiguration),
      - tests/_results/   (lokale Laufzeit-Artefakte).
    Es werden ausschliesslich Platzhalter/Parameter verwendet - keine echten Hosts oder Passwoerter im Skript.

.EXAMPLE
    pwsh .\deploy\vps\push-lc-tests.ps1 -Vps root@203.0.113.10 -Run

.EXAMPLE
    pwsh .\deploy\vps\push-lc-tests.ps1 -Vps deploy@vps.example.org -Identity $HOME\.ssh\id_ed25519

.EXAMPLE
    pwsh .\deploy\vps\push-lc-tests.ps1 -Vps root@203.0.113.10 -Category functional
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)]
    [string] $Vps,                         # z. B. root@203.0.113.10 oder user@host

    [string] $Remote = '/var/www/checkdeck',

    [string] $Identity = '',               # Pfad zum privaten SSH-Key (optional)

    [string] $Category = '',               # Nur diese Kategorie uebertragen (leer = alle)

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
    if (-not $Sources -or $Sources.Count -eq 0) { return }
    $cliArgs = @($baseArgs) + $Sources + @($DestDir)
    & scp @cliArgs
    if ($LASTEXITCODE -ne 0) { throw "scp fehlgeschlagen (Exit $LASTEXITCODE)." }
}

# Kategorien: alle oder nur die angeforderte (manuelle Pruefung, um Tippfehler zu vermeiden).
$allCategories = @('lane_counter', 'functional', 'security', 'infra', 'load', 'stress')
if ($Category -and ($allCategories -notcontains $Category)) {
    throw "Unbekannte Kategorie '$Category'. Erlaubt: $($allCategories -join ', ')."
}
$categories = if ($Category) { @($Category) } else { $allCategories }

# Remote-Verzeichnisse anlegen
$dirsToMake = ($categories | ForEach-Object { "'$Remote/tests/$_'" }) -join ' '
$remoteDirs = "mkdir -p '$Remote/tests/lib' '$Remote/tests/_results' '$Remote/deploy/vps' $dirsToMake"
& ssh @baseArgs $Vps $remoteDirs
if ($LASTEXITCODE -ne 0) { throw "ssh mkdir fehlgeschlagen (Exit $LASTEXITCODE)." }

Write-Host 'Lade Testdateien hoch ...' -ForegroundColor Cyan

# Top-Level-Skripte (run-all.php, reset_test_data.php) und Beispiel-Konfiguration.
# tests/.env.test wird bewusst NICHT uebertragen, um die Server-Konfiguration zu schuetzen.
$topLevel = @(Get-ChildItem $Tests -File -Filter *.php | ForEach-Object { $_.FullName })
Invoke-Upload -Sources ($topLevel + @((Join-Path $Tests '.env.test.example'))) -DestDir "${Vps}:${Remote}/tests/"

# Gemeinsame Testbibliothek
Invoke-Upload -Sources (Get-ChildItem (Join-Path $Tests 'lib') -File -Filter *.php | ForEach-Object { $_.FullName }) `
              -DestDir "${Vps}:${Remote}/tests/lib/"

# Testkategorien (lane_counter zusaetzlich mit den .json-Parametrierungen).
foreach ($cat in $categories) {
    $catDir = Join-Path $Tests $cat
    if (-not (Test-Path $catDir)) { continue }
    $files = @(Get-ChildItem $catDir -File |
        Where-Object { $_.Extension -in '.php', '.json' } | ForEach-Object { $_.FullName })
    Invoke-Upload -Sources $files -DestDir "${Vps}:${Remote}/tests/${cat}/"
}

# Server-Runner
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
