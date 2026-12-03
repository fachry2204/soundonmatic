# Uninstalls SoundMatic from C:\soundmatic.
#
# Usage (run PowerShell as Administrator):
#   .\uninstall-soundmatic.ps1                 # remove everything after confirmation
#   .\uninstall-soundmatic.ps1 -KeepData       # keep storage\ (database, logs, uploads)
#   .\uninstall-soundmatic.ps1 -WhatIf         # show what would be removed, change nothing
[CmdletBinding(SupportsShouldProcess = $true)]
param(
    [string]$InstallDirectory = 'C:\soundmatic',
    [switch]$KeepData
)

$ErrorActionPreference = 'Stop'

function Test-Administrator {
    $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
    return (New-Object Security.Principal.WindowsPrincipal $identity).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
}

# Ask Windows for administrator rights when started from a shortcut or a normal window.
if (-not (Test-Administrator)) {
    $arguments = @('-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', "`"$PSCommandPath`"")
    if ($KeepData) { $arguments += '-KeepData' }
    Start-Process -FilePath 'powershell.exe' -ArgumentList $arguments -Verb RunAs
    return
}

$target = [IO.Path]::GetFullPath($InstallDirectory).TrimEnd('\')
if ($target -notmatch '^[A-Za-z]:\\[^\\]+$' -or $target.Length -lt 6) {
    throw "Lokasi instalasi tidak aman untuk dihapus: $target"
}

$shortcuts = @(
    (Join-Path ([Environment]::GetFolderPath('Desktop')) 'SoundMatic.lnk'),
    (Join-Path ([Environment]::GetFolderPath('CommonDesktopDirectory')) 'SoundMatic.lnk'),
    (Join-Path ([Environment]::GetFolderPath('StartMenu')) 'Programs\SoundMatic.lnk'),
    (Join-Path ([Environment]::GetFolderPath('CommonStartMenu')) 'Programs\SoundMatic.lnk')
)

Write-Host "Lokasi instalasi : $target"
Write-Host "Simpan data      : $($KeepData.IsPresent)"
Write-Host ''

if (-not (Test-Path -LiteralPath $target)) {
    Write-Host 'SoundMatic tidak ditemukan di lokasi itu. Hanya shortcut yang akan dibersihkan.'
}

if (-not $WhatIfPreference) {
    $answer = Read-Host 'Lanjutkan menghapus SoundMatic? Ketik Y untuk lanjut'
    if ($answer -notmatch '^[Yy]$') { Write-Host 'Dibatalkan.'; return }
}

# 1. Stop SoundMatic processes that run from the install folder (launcher, PHP, Node workers).
$processes = Get-CimInstance Win32_Process | Where-Object {
    $_.ExecutablePath -and $_.ExecutablePath.StartsWith($target + '\', [StringComparison]::OrdinalIgnoreCase)
}
foreach ($process in $processes) {
    if ($PSCmdlet.ShouldProcess("PID $($process.ProcessId) $($process.Name)", 'Hentikan proses')) {
        Stop-Process -Id $process.ProcessId -Force -ErrorAction SilentlyContinue
    }
}

# 2. Remove shortcuts.
foreach ($shortcut in $shortcuts) {
    if (Test-Path -LiteralPath $shortcut) {
        if ($PSCmdlet.ShouldProcess($shortcut, 'Hapus shortcut')) {
            Remove-Item -LiteralPath $shortcut -Force
        }
    }
}

# 3. Remove the application. With -KeepData, only the application files are removed.
# Leave the install folder first, so the running script does not keep it busy.
Set-Location -LiteralPath ([IO.Path]::GetTempPath())
if (Test-Path -LiteralPath $target) {
    if ($KeepData) {
        $dataDirectory = Join-Path $target 'storage'
        $backup = Join-Path ([IO.Path]::GetTempPath()) ('soundmatic-data-' + [guid]::NewGuid().ToString('N'))
        if (Test-Path -LiteralPath $dataDirectory) {
            if ($PSCmdlet.ShouldProcess($dataDirectory, 'Simpan data ke folder sementara')) {
                Move-Item -LiteralPath $dataDirectory -Destination $backup
                Write-Host "Data disimpan sementara di: $backup"
            }
        }
        if ($PSCmdlet.ShouldProcess($target, 'Hapus aplikasi')) {
            Remove-Item -LiteralPath $target -Recurse -Force
        }
        if ($PSCmdlet.ShouldProcess($target, 'Kembalikan data')) {
            New-Item -ItemType Directory -Path $target -Force | Out-Null
            Move-Item -LiteralPath $backup -Destination $dataDirectory
            Write-Host "Data dikembalikan ke: $dataDirectory"
        }
    }
    elseif ($PSCmdlet.ShouldProcess($target, 'Hapus seluruh folder SoundMatic')) {
        Remove-Item -LiteralPath $target -Recurse -Force
    }
}

Write-Host ''
Write-Host 'SoundMatic sudah dihapus.'
