<#
.SYNOPSIS
    Builds a Linux/WordPress-compatible plugin ZIP (POSIX forward slashes) and/or publishes a new GitHub Release tag.
.EXAMPLE
    .\scripts\publish-release.ps1 -BuildOnly
    .\scripts\publish-release.ps1 -Version "0.5.2" -Message "Mejora en generador de cursos"
#>
param(
    [string]$Version = "",
    [string]$Message = "",
    [switch]$BuildOnly
)

$ErrorActionPreference = "Stop"
$RepoRoot = Split-Path -Parent $PSScriptRoot
$PluginFile = Join-Path $RepoRoot "capacitamente-ia-cursos.php"
$DistDir = Join-Path $RepoRoot "dist"
$ZipPath = Join-Path $DistDir "capacitamente-ia-cursos.zip"

function Build-PluginZip {
    if (-not (Test-Path $DistDir)) {
        New-Item -ItemType Directory -Force -Path $DistDir | Out-Null
    }
    if (Test-Path $ZipPath) {
        Remove-Item -Force $ZipPath
    }

    Add-Type -AssemblyName System.IO.Compression
    Add-Type -AssemblyName System.IO.Compression.FileSystem

    $ExcludeTop = @(".git", ".github", ".gitignore", "dist", "scripts", "tests", "README.md")
    $Zip = [System.IO.Compression.ZipFile]::Open($ZipPath, [System.IO.Compression.ZipArchiveMode]::Create)
    try {
        $Files = Get-ChildItem -Path $RepoRoot -Recurse -File | Where-Object {
            $rel = $_.FullName.Substring($RepoRoot.Length).TrimStart('\', '/')
            $top = ($rel -split '[\\/]')[0]
            ($ExcludeTop -notcontains $top) -and ($_.Extension -ne ".zip")
        }

        foreach ($File in $Files) {
            $rel = $File.FullName.Substring($RepoRoot.Length).TrimStart('\', '/').Replace('\', '/')
            $entryName = "capacitamente-ia-cursos/$rel"
            [System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile(
                $Zip,
                $File.FullName,
                $entryName,
                [System.IO.Compression.CompressionLevel]::Optimal
            ) | Out-Null
        }
    } finally {
        $Zip.Dispose()
    }

    Write-Host "ZIP listo en: $ZipPath" -ForegroundColor Green
}

if ($BuildOnly) {
    Build-PluginZip
    exit 0
}

if ([string]::IsNullOrWhiteSpace($Version)) {
    Write-Error "Debes indicar -Version (por ejemplo: .\scripts\publish-release.ps1 -Version 0.5.2 -Message 'Cambios')"
    exit 1
}

$CleanVersion = $Version.TrimStart('v', 'V')
$Tag = "v$CleanVersion"
if ([string]::IsNullOrWhiteSpace($Message)) {
    $Message = "Release $Tag"
}

$Content = Get-Content -Path $PluginFile -Raw -Encoding UTF8
$Content = [regex]::Replace($Content, '(\*\s+Version:\s+)[\d\.]+', "`${1}$CleanVersion")
$Content = [regex]::Replace($Content, "(define\(\s*'CAP_IA_VERSION',\s*')[\d\.]+('\s*\);)", "`${1}$CleanVersion`${2}")
Set-Content -Path $PluginFile -Value $Content -Encoding UTF8 -NoNewline

Build-PluginZip

Push-Location $RepoRoot
try {
    git add -A
    git commit -m $Message
    git push origin main
    git tag -a $Tag -m $Message
    git push origin $Tag
    Write-Host "Tag $Tag enviado a GitHub. GitHub Actions publicara el Release en ~20 segundos." -ForegroundColor Cyan
} finally {
    Pop-Location
}
