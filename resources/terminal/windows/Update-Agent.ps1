[CmdletBinding()]
param()
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'AgentPackage.psm1') -Force
Assert-Administrator
$base = Assert-SafeDirectory (Join-Path $env:ProgramFiles 'Duplikat\Agent')
$trust = Get-Content -LiteralPath (Join-Path $base 'installed.json') -Raw | ConvertFrom-Json
$origin = Assert-AgentOrigin $trust.origin
$dataRoot = Protect-AgentDirectory (Join-Path $env:ProgramData 'Duplikat') -ServiceRead
$stagingRoot = Protect-AgentDirectory (Join-Path $dataRoot 'AgentUpdates')
$lock = [IO.File]::Open((Join-Path $stagingRoot 'update.lock'), [IO.FileMode]::OpenOrCreate, [IO.FileAccess]::ReadWrite, [IO.FileShare]::None)
try {
    $directory = Join-Path $stagingRoot ([Guid]::NewGuid().ToString('N'))
    [void][IO.Directory]::CreateDirectory($directory)
    foreach ($name in @('manifest.json','manifest.sig','publisher.cer')) { Receive-AgentFile ($origin + '/downloads/agent/windows/' + $name) (Join-Path $directory $name) 65536 }
    $manifest = Read-AgentPackage $directory $trust.publisher
    if ([version]$manifest.version -eq [version]$trust.version -and $manifest.sha256 -ceq $trust.sha256) { Write-Output 'Agent already current.'; return }
    if ([version]$manifest.version -le [version]$trust.version) { throw 'Release downgrade or version reuse rejected.' }
    Receive-AgentFile ($origin + '/downloads/agent/windows/' + $manifest.archive) (Join-Path $directory $manifest.archive) 104857600
    # Execute only the already-installed administrator-protected installer.
    & (Join-Path $PSScriptRoot 'Install-Agent.ps1') -PackageDirectory $directory -PublisherThumbprint $trust.publisher -Upstream $trust.upstream -UpdateOrigin $origin
} finally { $lock.Dispose() }
