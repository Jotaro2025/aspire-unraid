<#
.SYNOPSIS
    Packages the Aspire Unraid plugin into a Slackware-compatible .txz archive
    and updates version + MD5 in aspire-unraid.plg (works natively on Windows).
#>
param(
    [string]$Version = (Get-Date -Format "yyyy.MM.dd"),
    [int]$KeepArchives = 10
)

$ErrorActionPreference = "Stop"
$PluginName = "aspire-unraid"
$PkgName = "$PluginName-$Version-x86_64-1.txz"
$RootDir = $PSScriptRoot
$StageDir = Join-Path $RootDir ".build_stage"
$ArchiveDir = Join-Path $RootDir "archive"
$PkgPath = Join-Path $ArchiveDir $PkgName

if (Test-Path $StageDir) { Remove-Item -Recurse -Force $StageDir }
New-Item -ItemType Directory -Force -Path $StageDir | Out-Null
New-Item -ItemType Directory -Force -Path $ArchiveDir | Out-Null

Copy-Item -Path (Join-Path $RootDir "source\*") -Destination $StageDir -Recurse -Force

# Stamp installed package version file for upgradepkg-only installs without .plg
$VerFile = Join-Path $StageDir "usr\local\emhttp\plugins\$PluginName\VERSION"
[System.IO.File]::WriteAllText($VerFile, "$Version`n", (New-Object System.Text.UTF8Encoding($false)))

# Convert shell scripts and Unraid event hooks to Unix LF endings
Get-ChildItem -Path $StageDir -Recurse -File | Where-Object {
    $_.Extension -in @(".sh", ".page", ".php") -or $_.Directory.Name -eq "event"
} | ForEach-Object {
    $bytes = [System.IO.File]::ReadAllBytes($_.FullName)
    $text = [System.Text.Encoding]::UTF8.GetString($bytes).Replace("`r`n", "`n")
    [System.IO.File]::WriteAllText($_.FullName, $text, (New-Object System.Text.UTF8Encoding($false)))
}

# Use tar with xz compression (built into modern Windows 10/11 tar.exe / bsdtar)
Push-Location $StageDir
try {
    & tar -cJf $PkgPath usr
    if ($LASTEXITCODE -ne 0) {
        throw "tar -cJf failed with exit code $LASTEXITCODE"
    }
} finally {
    Pop-Location
}

$Md5 = (Get-FileHash -Path $PkgPath -Algorithm MD5).Hash.ToLowerInvariant()
Write-Host "Built: archive/$PkgName"
Write-Host "MD5:   $Md5"

$PlgPath = Join-Path $RootDir "$PluginName.plg"
$PlgText = [System.IO.File]::ReadAllText($PlgPath, [System.Text.Encoding]::UTF8)
$PlgText = [regex]::Replace($PlgText, '(<!ENTITY version\s+")[^"]+(")', "`${1}$Version`${2}")
$PlgText = [regex]::Replace($PlgText, '(<!ENTITY pkgMD5\s+")[^"]+(")', "`${1}$Md5`${2}")
[System.IO.File]::WriteAllText($PlgPath, $PlgText.Replace("`r`n", "`n"), (New-Object System.Text.UTF8Encoding($false)))

# Strict XML validation of .plg so Unraid plugin manager never fails to parse it
$xmlSettings = New-Object System.Xml.XmlReaderSettings
$xmlSettings.DtdProcessing = [System.Xml.DtdProcessing]::Parse
$reader = [System.Xml.XmlReader]::Create($PlgPath, $xmlSettings)
try {
    while ($reader.Read()) {}
} finally {
    $reader.Close()
}

Remove-Item -Recurse -Force $StageDir
if ($KeepArchives -gt 0) {
    $oldPkgs = Get-ChildItem -Path $ArchiveDir -Filter "$PluginName-*-x86_64-1.txz" |
        Sort-Object LastWriteTime -Descending |
        Select-Object -Skip $KeepArchives
    foreach ($op in $oldPkgs) {
        if ($op.FullName -ne $PkgPath) { Remove-Item -Force $op.FullName }
    }
}
Write-Host "Updated $PluginName.plg with version=$Version and pkgMD5=$Md5 (XML validated)"
