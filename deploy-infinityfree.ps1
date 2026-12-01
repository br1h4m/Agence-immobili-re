<#
.SYNOPSIS
    Prépare automatiquement la configuration BDD InfinityFree (config/local.php),
    génère une archive ZIP propre (sans .git), exporte la base locale (.sql),
    et envoie tout le site automatiquement sur InfinityFree via FTP.
#>
param(
    [switch]$Reconfigure,
    [switch]$ZipOnly,
    [switch]$NonInteractive
)

$ErrorActionPreference = 'Stop'
[Console]::OutputEncoding = [System.Text.Encoding]::UTF8

$ProjectRoot = Split-Path -Parent $MyInvocation.MyCommand.Path
$ConfigFile  = Join-Path $ProjectRoot '.deploy-infinityfree.json'
$DistDir     = Join-Path $ProjectRoot 'dist'
$StageDir    = Join-Path $DistDir 'htdocs_upload'
$ZipPath     = Join-Path $DistDir 'immolode-infinityfree.zip'
$SqlDumpPath = Join-Path $DistDir 'immolode_database.sql'
$Utf8NoBom   = New-Object System.Text.UTF8Encoding($false)

function Read-Default {
    param([string]$Prompt, [string]$Default = '')
    if ($Default -ne '') {
        $v = Read-Host "$Prompt [$Default]"
        if ([string]::IsNullOrWhiteSpace($v)) { return $Default }
        return $v.Trim()
    }
    return (Read-Host $Prompt).Trim()
}

function Read-SecretPrompt {
    param([string]$Prompt, [string]$Existing = '')
    $hint = if ($Existing -ne '') { " (Entrée pour conserver l'actuel)" } else { '' }
    $sec = Read-Host "$Prompt$hint" -AsSecureString
    $ptr = [Runtime.InteropServices.Marshal]::SecureStringToBSTR($sec)
    try {
        $plain = [Runtime.InteropServices.Marshal]::PtrToStringAuto($ptr)
    } finally {
        [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr)
    }
    if ($plain -eq '' -and $Existing -ne '') { return $Existing }
    return $plain
}

function Escape-PhpSingleQuote {
    param([string]$Val)
    if ($null -eq $Val) { return '' }
    return $Val.Replace('\', '\\').Replace("'", "\'")
}

Write-Host "==========================================================" -ForegroundColor Cyan
Write-Host "  Déploiement Automatique Imolode -> InfinityFree" -ForegroundColor Cyan
Write-Host "==========================================================" -ForegroundColor Cyan
Write-Host ""

$cfg = $null
if ((Test-Path $ConfigFile) -and -not $Reconfigure) {
    try {
        $cfg = Get-Content $ConfigFile -Raw -Encoding UTF8 | ConvertFrom-Json
    } catch {
        $cfg = $null
    }
}

$needPrompt = ($null -eq $cfg) -or $Reconfigure
if (-not $needPrompt) {
    Write-Host "Configuration InfinityFree enregistrée trouvée :" -ForegroundColor Green
    Write-Host "  MySQL Host : $($cfg.db_host)"
    Write-Host "  MySQL User : $($cfg.db_user)"
    Write-Host "  MySQL DB   : $($cfg.db_name)"
    Write-Host "  FTP        : $($cfg.ftp_enabled) ($($cfg.ftp_host) / $($cfg.ftp_user) -> $($cfg.ftp_remote_dir))"
    if (-not $NonInteractive) {
        $ans = (Read-Host "Voulez-vous modifier ces informations ? (o/N)").Trim().ToLower()
        if ($ans -eq 'o' -or $ans -eq 'oui' -or $ans -eq 'y') {
            $needPrompt = $true
        }
    }
}

if ($needPrompt) {
    Write-Host ""
    Write-Host "--- 1. Paramètres MySQL InfinityFree (Control Panel -> MySQL Databases) ---" -ForegroundColor Yellow
    $defHost = if ($cfg -and $cfg.db_host) { $cfg.db_host } else { 'sqlXXX.infinityfree.com' }
    $defUser = if ($cfg -and $cfg.db_user) { $cfg.db_user } else { 'if0_XXXXXXXX' }
    $defDb   = if ($cfg -and $cfg.db_name) { $cfg.db_name } else { 'if0_XXXXXXXX_immolode' }
    $defPort = if ($cfg -and $cfg.db_port) { [string]$cfg.db_port } else { '3306' }
    $defPass = if ($cfg -and $cfg.db_pass) { [string]$cfg.db_pass } else { '' }

    $dbHost = Read-Default "Hôte MySQL (ex: sql204.infinityfree.com)" $defHost
    $dbUser = Read-Default "Nom d'utilisateur MySQL (ex: if0_12345678)" $defUser
    $dbPass = Read-SecretPrompt "Mot de passe MySQL InfinityFree" $defPass
    $dbName = Read-Default "Nom de la base MySQL (ex: if0_12345678_immolode)" $defDb
    $dbPortStr = Read-Default "Port MySQL" $defPort
    $dbPort = 3306
    if (-not [int]::TryParse($dbPortStr, [ref]$dbPort)) { $dbPort = 3306 }

    Write-Host ""
    Write-Host "--- 2. Upload automatique par FTP InfinityFree ---" -ForegroundColor Yellow
    $useFtpAns = (Read-Default "Envoyer automatiquement les fichiers par FTP ? (O/n)" "O").ToLower()
    $ftpEnabled = ($useFtpAns -ne 'n' -and $useFtpAns -ne 'non')
    $ftpHost = if ($cfg -and $cfg.ftp_host) { $cfg.ftp_host } else { 'ftpupload.net' }
    $ftpUser = if ($cfg -and $cfg.ftp_user) { $cfg.ftp_user } else { $dbUser }
    $ftpPass = if ($cfg -and $cfg.ftp_pass) { [string]$cfg.ftp_pass } else { $dbPass }
    $ftpDir  = if ($cfg -and $cfg.ftp_remote_dir) { $cfg.ftp_remote_dir } else { '/htdocs' }

    if ($ftpEnabled) {
        $ftpHost = Read-Default "Hôte FTP" $ftpHost
        $ftpUser = Read-Default "Utilisateur FTP" $ftpUser
        $ftpPass = Read-SecretPrompt "Mot de passe FTP (souvent identique au mot de passe vPanel/MySQL)" $ftpPass
        $ftpDir  = Read-Default "Dossier racine sur le serveur" $ftpDir
        if (-not $ftpDir.StartsWith('/')) { $ftpDir = '/' + $ftpDir }
        $ftpDir = $ftpDir.TrimEnd('/')
        if ($ftpDir -eq '') { $ftpDir = '/htdocs' }
    }

    $cfg = [PSCustomObject]@{
        db_host        = $dbHost
        db_user        = $dbUser
        db_pass        = $dbPass
        db_name        = $dbName
        db_port        = $dbPort
        ftp_enabled    = $ftpEnabled
        ftp_host       = $ftpHost
        ftp_user       = $ftpUser
        ftp_pass       = $ftpPass
        ftp_remote_dir = $ftpDir
    }
    $json = $cfg | ConvertTo-Json -Depth 3
    [System.IO.File]::WriteAllText($ConfigFile, $json, $Utf8NoBom)
    Write-Host "Configuration sauvegardée localement dans .deploy-infinityfree.json (ignoré par Git)." -ForegroundColor Green
}

# ------------------------------------------------------------------------
# 2. Préparation du dossier de déploiement propre (sans .git ni fichiers locaux)
# ------------------------------------------------------------------------
Write-Host ""
Write-Host "[1/4] Préparation des fichiers de production..." -ForegroundColor Cyan
if (Test-Path $StageDir) { Remove-Item -Recurse -Force $StageDir }
New-Item -ItemType Directory -Force -Path $StageDir | Out-Null

$excludedTop = @('.git', 'dist', '.gitignore', '.deploy-infinityfree.json', 'deploy-infinityfree.ps1', 'deploy-infinityfree.bat')
$allItems = Get-ChildItem -Path $ProjectRoot -Force -Recurse
$copiedCount = 0

foreach ($item in $allItems) {
    $rel = $item.FullName.Substring($ProjectRoot.Length).TrimStart('\', '/')
    $relNorm = $rel -replace '\\', '/'

    $skip = $false
    foreach ($ex in $excludedTop) {
        if ($relNorm -eq $ex -or $relNorm.StartsWith("$ex/")) { $skip = $true; break }
    }
    if ($skip) { continue }
    if ($relNorm -match '(^|/)\.zip$' -or $relNorm -match '\.(zip|log)$' -or $item.Name -eq 'Thumbs.db' -or $item.Name -eq '.DS_Store') { continue }
    if ($relNorm -eq 'config/local.php' -or $relNorm -eq 'config/local.example.php') { continue }

    $dest = Join-Path $StageDir $rel
    if ($item.PSIsContainer) {
        if (-not (Test-Path $dest)) { New-Item -ItemType Directory -Force -Path $dest | Out-Null }
    } else {
        $parent = Split-Path -Parent $dest
        if (-not (Test-Path $parent)) { New-Item -ItemType Directory -Force -Path $parent | Out-Null }
        Copy-Item -LiteralPath $item.FullName -Destination $dest -Force
        $copiedCount++
    }
}

# Génération automatique de config/local.php pour InfinityFree dans le package
$localPhpPath = Join-Path $StageDir 'config\local.php'
$localPhpContent = @"
<?php
/**
 * Configuration générée automatiquement pour InfinityFree
 * (Le fichier config/db.php reste intact et charge automatiquement ces paramètres.)
 */
`$db_host = '$(Escape-PhpSingleQuote $cfg.db_host)';
`$db_user = '$(Escape-PhpSingleQuote $cfg.db_user)';
`$db_pass = '$(Escape-PhpSingleQuote $cfg.db_pass)';
`$db_name = '$(Escape-PhpSingleQuote $cfg.db_name)';
`$db_port = $([int]$cfg.db_port);
"@
[System.IO.File]::WriteAllText($localPhpPath, ($localPhpContent -replace "`r`n", "`n"), $Utf8NoBom)
$copiedCount++
Write-Host "  -> $copiedCount fichiers prêts (dont config/local.php et .htaccess)." -ForegroundColor Green

# ------------------------------------------------------------------------
# 3. Export SQL local (si XAMPP MySQL est démarré)
# ------------------------------------------------------------------------
Write-Host "[2/4] Export SQL de la base locale (si MySQL XAMPP est actif)..." -ForegroundColor Cyan
$mysqldump = 'C:\xampp\mysql\bin\mysqldump.exe'
if (Test-Path $mysqldump) {
    try {
        & $mysqldump --host=127.0.0.1 --user=root --default-character-set=utf8mb4 --routines --single-transaction immolode > $SqlDumpPath 2>$null
        if ($LASTEXITCODE -eq 0 -and (Test-Path $SqlDumpPath) -and (Get-Item $SqlDumpPath).Length -gt 100) {
            Write-Host "  -> Export SQL généré : $SqlDumpPath (à importer dans phpMyAdmin InfinityFree si votre BDD distante est vide)." -ForegroundColor Green
        } else {
            Remove-Item $SqlDumpPath -Force -ErrorAction SilentlyContinue
            Write-Host "  -> MySQL local inactif ou base 'immolode' non trouvée (étape ignorée)." -ForegroundColor DarkYellow
        }
    } catch {
        Write-Host "  -> Export SQL ignoré : $($_.Exception.Message)" -ForegroundColor DarkYellow
    }
} else {
    Write-Host "  -> mysqldump.exe absent (étape ignorée)." -ForegroundColor DarkYellow
}

# ------------------------------------------------------------------------
# 4. Création d'une archive ZIP propre (compatibilité Linux '/' garantie)
# ------------------------------------------------------------------------
Write-Host "[3/4] Création de l'archive ZIP propre..." -ForegroundColor Cyan
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem
if (Test-Path $ZipPath) { Remove-Item -Force $ZipPath }
$zip = [System.IO.Compression.ZipFile]::Open($ZipPath, [System.IO.Compression.ZipArchiveMode]::Create)
try {
    $stageFiles = Get-ChildItem -Path $StageDir -Force -Recurse -File
    foreach ($sf in $stageFiles) {
        $entryName = $sf.FullName.Substring($StageDir.Length).TrimStart('\', '/') -replace '\\', '/'
        [System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile($zip, $sf.FullName, $entryName, [System.IO.Compression.CompressionLevel]::Optimal) | Out-Null
    }
} finally {
    $zip.Dispose()
}
$zipSizeKb = [Math]::Round((Get-Item $ZipPath).Length / 1024, 1)
Write-Host "  -> Archive générée : $ZipPath ($zipSizeKb Ko)" -ForegroundColor Green

# ------------------------------------------------------------------------
# 5. Upload automatique via FTP vers InfinityFree
# ------------------------------------------------------------------------
if (-not $ZipOnly -and $cfg.ftp_enabled) {
    Write-Host "[4/4] Envoi automatique vers InfinityFree ($($cfg.ftp_host)$($cfg.ftp_remote_dir))..." -ForegroundColor Cyan
    [System.Net.ServicePointManager]::ServerCertificateValidationCallback = { $true }

    function New-FtpRequest {
        param([string]$Uri, [string]$Method, [bool]$UseSsl)
        $req = [System.Net.FtpWebRequest]::Create($Uri)
        $req.Credentials = New-Object System.Net.NetworkCredential($cfg.ftp_user, $cfg.ftp_pass)
        $req.Method = $Method
        $req.UsePassive = $true
        $req.UseBinary = $true
        $req.KeepAlive = $false
        $req.EnableSsl = $UseSsl
        $req.Timeout = 20000
        return $req
    }

    $useSsl = $true
    try {
        $probe = New-FtpRequest -Uri "ftp://$($cfg.ftp_host)$($cfg.ftp_remote_dir)/" -Method ([System.Net.WebRequestMethods+Ftp]::ListDirectory) -UseSsl $true
        $resp = $probe.GetResponse()
        $resp.Close()
        Write-Host "  -> Connexion FTPS sécurisée établie." -ForegroundColor Green
    } catch {
        $useSsl = $false
        try {
            $probe = New-FtpRequest -Uri "ftp://$($cfg.ftp_host)$($cfg.ftp_remote_dir)/" -Method ([System.Net.WebRequestMethods+Ftp]::ListDirectory) -UseSsl $false
            $resp = $probe.GetResponse()
            $resp.Close()
            Write-Host "  -> Connexion FTP établie." -ForegroundColor Green
        } catch {
            Write-Host "  [ERREUR] Impossible de se connecter au serveur FTP : $($_.Exception.Message)" -ForegroundColor Red
            Write-Host "  -> Vous pouvez tout de même uploader le fichier ZIP propre : $ZipPath" -ForegroundColor Yellow
            exit 1
        }
    }

    $createdDirs = New-Object 'System.Collections.Generic.HashSet[string]'
    function Ensure-FtpDir {
        param([string]$RemoteRelDir)
        if ([string]::IsNullOrWhiteSpace($RemoteRelDir)) { return }
        $parts = $RemoteRelDir -split '/'
        $acc = ''
        foreach ($part in $parts) {
            if ($part -eq '') { continue }
            $acc += "/$part"
            if ($createdDirs.Contains($acc)) { continue }
            $fullUri = "ftp://$($cfg.ftp_host)$($cfg.ftp_remote_dir)$acc"
            try {
                $mk = New-FtpRequest -Uri $fullUri -Method ([System.Net.WebRequestMethods+Ftp]::MakeDirectory) -UseSsl $useSsl
                $resp = $mk.GetResponse()
                $resp.Close()
            } catch {
                # Ignore si le dossier existe déjà (550)
            }
            $createdDirs.Add($acc) | Out-Null
        }
    }

    $uploadFiles = Get-ChildItem -Path $StageDir -Force -Recurse -File
    $total = $uploadFiles.Count
    $idx = 0
    $failures = @()

    foreach ($uf in $uploadFiles) {
        $idx++
        $relUnix = $uf.FullName.Substring($StageDir.Length).TrimStart('\', '/') -replace '\\', '/'
        $relDir = Split-Path -Parent $relUnix
        if ($relDir) { $relDir = $relDir -replace '\\', '/' }
        Ensure-FtpDir -RemoteRelDir $relDir

        $remoteUri = "ftp://$($cfg.ftp_host)$($cfg.ftp_remote_dir)/$relUnix"
        $ok = $false
        $lastErr = ''
        for ($try = 1; $try -le 3; $try++) {
            try {
                $bytes = [System.IO.File]::ReadAllBytes($uf.FullName)
                $req = New-FtpRequest -Uri $remoteUri -Method ([System.Net.WebRequestMethods+Ftp]::UploadFile) -UseSsl $useSsl
                $req.ContentLength = $bytes.Length
                $stream = $req.GetRequestStream()
                $stream.Write($bytes, 0, $bytes.Length)
                $stream.Close()
                $resp = $req.GetResponse()
                $resp.Close()
                $ok = $true
                break
            } catch {
                $lastErr = $_.Exception.Message
                Start-Sleep -Milliseconds 600
            }
        }
        if ($ok) {
            Write-Host ("  [{0}/{1}] {2}" -f $idx, $total, $relUnix)
        } else {
            Write-Host ("  [{0}/{1}] ECHEC {2} : {3}" -f $idx, $total, $relUnix, $lastErr) -ForegroundColor Red
            $failures += $relUnix
        }
    }

    if ($failures.Count -eq 0) {
        Write-Host ""
        Write-Host "SUCCES TOTAL : Les $total fichiers (avec config/local.php et .htaccess) ont été uploadés sur InfinityFree !" -ForegroundColor Green
    } else {
        Write-Host ""
        Write-Host "ATTENTION : $($failures.Count) fichier(s) en échec. Archive prête en secours : $ZipPath" -ForegroundColor Yellow
    }
} else {
    Write-Host "[4/4] Mode archive locale uniquement." -ForegroundColor Yellow
    Write-Host "  -> Archive prête à uploader dans /htdocs/ sur InfinityFree : $ZipPath" -ForegroundColor Green
}
