<#
.SYNOPSIS
    Exportiert den Check-Deck-Code (live_app, live_web, docs, .trae) inkl. AUDIT-TODO-PLAN.md
    bereinigt und aufgeteilt in max. 140-KB-Textpakete inkl. Zeilennummern und Datei-Index.
    Generierte Doku-Artefakte werden automatisch übersprungen.
#>

$ErrorActionPreference = 'Stop'

# --- Konfiguration ---
$RootDir       = (Get-Location).Path
$OutDir        = Join-Path $RootDir '_audit_export'
$TargetDirs    = @('live_app', 'live_web', 'docs', '.trae')
$RootFiles     = @('.gitignore', '.traecontext', 'AUDIT-TODO-PLAN.md')
$MaxChunkBytes = 140000  # ~140 KB Sicherheitsgrenze gegen Upload-Truncation

# Ausgeschlossene Verzeichnisse (Segmentnamen)
$ExcludeDirs = @(
    'vendor', 'node_modules', '.git', 'storage',
    '__pycache__', '.venv', 'venv', '_audit_export', 'tmp', 'cache'
)

# Generierte Doku-Dateien automatisch ausschließen (spart Upload-Pakete)
$GeneratedDocFiles = @(
    'dokumentation.html',
    'software-doku.md',
    'bedienungsanleitung.md',
    'funktionsdiagramm.html'
)

# Erlaubte Text-/Code-Dateiendungen (inkl. punktloser Spezialdateien weiter unten)
$AllowedExts = @(
    '.php', '.js', '.mjs', '.css', '.html', '.htm', '.sql', '.py',
    '.json', '.md', '.txt', '.yml', '.yaml', '.xml', '.sh', '.ps1', '.ini', '.example'
)
$AllowedExactNames = @(
    '.htaccess', '.gitignore', '.traecontext', '.env.example', 'Dockerfile', 'Makefile'
)

$utf8NoBom = New-Object System.Text.UTF8Encoding($false)
$sep       = '=' * 80

# Ausgabeordner neu anlegen
if (Test-Path $OutDir) {
    Remove-Item -Path $OutDir -Recurse -Force
}
New-Item -ItemType Directory -Path $OutDir | Out-Null

function Get-RelativePath([string]$FullPath, [string]$BasePath) {
    return $FullPath.Substring($BasePath.Length).TrimStart('\', '/').Replace('\', '/')
}

function Test-ExcludedDir([string]$RelPath) {
    $segments = $RelPath.Split('/')
    # Letztes Segment ist der Dateiname, nur Ordner prüfen
    for ($i = 0; $i -lt ($segments.Length - 1); $i++) {
        if ($ExcludeDirs -contains $segments[$i].ToLowerInvariant()) {
            return $true
        }
    }
    return $false
}

# --- Dateien einsammeln ---
$candidates = New-Object System.Collections.Generic.List[System.IO.FileInfo]

foreach ($rf in $RootFiles) {
    $full = Join-Path $RootDir $rf
    if (Test-Path -LiteralPath $full -PathType Leaf) {
        $candidates.Add((Get-Item -LiteralPath $full -Force))
    }
}

foreach ($dir in $TargetDirs) {
    $fullDir = Join-Path $RootDir $dir
    if (Test-Path -LiteralPath $fullDir -PathType Container) {
        Get-ChildItem -LiteralPath $fullDir -Recurse -File -Force | ForEach-Object {
            $candidates.Add($_)
        }
    }
}

# Deduplizieren und alphabetisch nach relativem Pfad sortieren
$sortedFiles = $candidates |
    Sort-Object { Get-RelativePath $_.FullName $RootDir } -Unique

$indexIncluded = New-Object System.Collections.Generic.List[string]
$indexMinified = New-Object System.Collections.Generic.List[string]
$indexSkipped  = New-Object System.Collections.Generic.List[string]

$chunkIndex   = 1
$chunkBuilder = New-Object System.Text.StringBuilder
$chunkBytes   = 0

function Flush-Chunk {
    if ($script:chunkBuilder.Length -eq 0) { return }
    $fileName = ("export_{0:D2}.txt" -f $script:chunkIndex)
    $outPath  = Join-Path $OutDir $fileName
    [System.IO.File]::WriteAllText($outPath, $script:chunkBuilder.ToString(), $utf8NoBom)
    $script:chunkIndex++
    $script:chunkBuilder.Clear() | Out-Null
    $script:chunkBytes = 0
}

foreach ($file in $sortedFiles) {
    $relPath = Get-RelativePath $file.FullName $RootDir
    $name    = $file.Name
    $nameLow = $name.ToLowerInvariant()
    $extLow  = $file.Extension.ToLowerInvariant()

    if (Test-ExcludedDir $relPath) {
        continue
    }

    # Strikter Secret-, Log-, Backup- & Audit-Ausschluss
    if (
        ($nameLow -match '^\.env($|\.(?!example$))') -or
        ($nameLow -eq '.htpasswd') -or
        ($nameLow -eq 'login_attempts.json') -or
        ($nameLow -like '*_audit.md') -or
        ($extLow -in @('.log', '.bak', '.sqlite', '.sqlite3', '.db', '.zip', '.gz', '.tar')) -or
        ($extLow -eq '.sql' -and $nameLow -ne 'setup.sql' -and $nameLow -notlike '*schema*' -and $nameLow -notlike '*migrate*')
    ) {
        $indexSkipped.Add("$relPath  [Grund: Sensibel/Log/Backup]")
        continue
    }

    # Generierte Doku-Dateien überspringen
    if ($GeneratedDocFiles -contains $nameLow) {
        $indexSkipped.Add("$relPath  [Grund: Generierte Doku]")
        continue
    }

    # Minified Third-Party-Assets nur im Index (inkl. Header-Zeile für Versionscheck)
    if ($nameLow -match '\.min\.(js|css)$') {
        $preview = ''
        try {
            $raw = [System.IO.File]::ReadAllText($file.FullName, [System.Text.Encoding]::UTF8)
            $preview = ($raw.Substring(0, [Math]::Min(180, $raw.Length)) -replace "[\r\n]+", ' ').Trim()
        } catch {
            $preview = '(nicht lesbar)'
        }
        $indexMinified.Add("$relPath  ($($file.Length) Bytes) | Kopf: $preview")
        continue
    }

    # Nur erlaubte Text-/Code-Dateien exportieren
    if (($AllowedExactNames -notcontains $name) -and ($AllowedExts -notcontains $extLow)) {
        $indexSkipped.Add("$relPath  [Grund: Binär/Sonstiges, $($file.Length) Bytes]")
        continue
    }

    # Zeilen UTF-8-sicher einlesen
    $lines = [System.IO.File]::ReadAllLines($file.FullName, [System.Text.Encoding]::UTF8)
    $totalLines = $lines.Length

    # Formatierte Datei komplett aufbauen, um Größe zu bestimmen
    $fileHeader  = "$sep`nFILE: $relPath ($totalLines Zeilen)`n$sep`n"
    $fileBuilder = New-Object System.Text.StringBuilder
    $fileBuilder.Append($fileHeader) | Out-Null
    for ($i = 0; $i -lt $totalLines; $i++) {
        $fileBuilder.Append(("{0,4} | {1}`n" -f ($i + 1), $lines[$i])) | Out-Null
    }
    $fileBuilder.Append("`n") | Out-Null

    $fileText  = $fileBuilder.ToString()
    $fileBytes = $utf8NoBom.GetByteCount($fileText)

    # Fall 1: Einzeldatei passt in ein reguläres Paket
    if ($fileBytes -le $MaxChunkBytes) {
        if ($chunkBuilder.Length -gt 0 -and ($chunkBytes + $fileBytes) -gt $MaxChunkBytes) {
            Flush-Chunk
        }
        $targetFile = ("export_{0:D2}.txt" -f $chunkIndex)
        $chunkBuilder.Append($fileText) | Out-Null
        $chunkBytes += $fileBytes
        $indexIncluded.Add(("{0,-55} | {1,5} Zeilen | {2}" -f $relPath, $totalLines, $targetFile))
        continue
    }

    # Fall 2: Sehr große Einzeldatei (> 140 KB) sauber an Zeilengrenzen splitten
    Flush-Chunk
    $partIndex     = 1
    $partStartLine = 1
    $partBuilder   = New-Object System.Text.StringBuilder
    $partBytes     = 0
    $partsSummary  = New-Object System.Collections.Generic.List[string]

    for ($i = 0; $i -lt $totalLines; $i++) {
        $lineNo        = $i + 1
        $formattedLine = ("{0,4} | {1}`n" -f $lineNo, $lines[$i])
        $lineBytes     = $utf8NoBom.GetByteCount($formattedLine)

        if ($partBuilder.Length -gt 0 -and ($partBytes + $lineBytes + 260) -gt $MaxChunkBytes) {
            $partFile   = ("export_{0:D2}.txt" -f $chunkIndex)
            $partHeader = "$sep`nFILE: $relPath [TEIL $partIndex | Zeilen $partStartLine-$($lineNo - 1) von $totalLines]`n$sep`n"
            [System.IO.File]::WriteAllText((Join-Path $OutDir $partFile), ($partHeader + $partBuilder.ToString()), $utf8NoBom)
            $partsSummary.Add("$partFile (T$partIndex`: Z.$partStartLine-$($lineNo - 1))")
            $chunkIndex++
            $partIndex++
            $partStartLine = $lineNo
            $partBuilder.Clear() | Out-Null
            $partBytes = 0
        }

        $partBuilder.Append($formattedLine) | Out-Null
        $partBytes += $lineBytes
    }

    if ($partBuilder.Length -gt 0) {
        $partFile   = ("export_{0:D2}.txt" -f $chunkIndex)
        $partHeader = "$sep`nFILE: $relPath [TEIL $partIndex | Zeilen $partStartLine-$totalLines von $totalLines]`n$sep`n"
        [System.IO.File]::WriteAllText((Join-Path $OutDir $partFile), ($partHeader + $partBuilder.ToString()), $utf8NoBom)
        $partsSummary.Add("$partFile (T$partIndex`: Z.$partStartLine-$totalLines)")
        $chunkIndex++
    }

    $indexIncluded.Add(("{0,-55} | {1,5} Zeilen | {2}" -f $relPath, $totalLines, ($partsSummary -join ', ')))
}

# Restliches Paket schreiben
Flush-Chunk

# --- Index-Datei erzeugen ---
$indexOut = New-Object System.Text.StringBuilder
$indexOut.AppendLine("CHECK DECK - AUDIT EXPORT INDEX") | Out-Null
$indexOut.AppendLine("Erstellt am: $(Get-Date -Format 'yyyy-MM-dd HH:mm:ss')") | Out-Null
$indexOut.AppendLine("Pakete gesamt: $($chunkIndex - 1) (max. $([Math]::Round($MaxChunkBytes / 1024)) KB pro Datei)") | Out-Null
$indexOut.AppendLine("") | Out-Null
$indexOut.AppendLine("## EXPORTIERTE DATEIEN ($($indexIncluded.Count))") | Out-Null
foreach ($row in $indexIncluded) { $indexOut.AppendLine($row) | Out-Null }
$indexOut.AppendLine("") | Out-Null
$indexOut.AppendLine("## MINIFIED / THIRD-PARTY ASSETS ($($indexMinified.Count))") | Out-Null
foreach ($row in $indexMinified) { $indexOut.AppendLine($row) | Out-Null }
$indexOut.AppendLine("") | Out-Null
$indexOut.AppendLine("## UEBERSPRUNGENE DATEIEN ($($indexSkipped.Count))") | Out-Null
foreach ($row in $indexSkipped) { $indexOut.AppendLine($row) | Out-Null }

[System.IO.File]::WriteAllText((Join-Path $OutDir 'export_00_index.txt'), $indexOut.ToString(), $utf8NoBom)

Write-Host "Fertig! Ausgabe in: $OutDir" -ForegroundColor Green
Get-ChildItem -LiteralPath $OutDir | Sort-Object Name | Format-Table Name, @{Label='KB';Expression={[Math]::Round($_.Length / 1KB, 1)}} -AutoSize