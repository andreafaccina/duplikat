[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][string]$PackageDirectory,
    [Parameter(Mandatory=$true)][string]$PublisherThumbprint,
    [string]$Upstream = 'https://duplikat.trade',
    [string]$UpdateOrigin = 'https://duplikat.trade',
    [switch]$EnableAutomaticUpdates
)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'AgentPackage.psm1') -Force
Assert-Administrator
$Upstream = Assert-AgentOrigin $Upstream
$UpdateOrigin = Assert-AgentOrigin $UpdateOrigin
$manifest = Read-AgentPackage $PackageDirectory $PublisherThumbprint
$programRoot = Protect-AgentDirectory (Join-Path $env:ProgramFiles 'Duplikat') -ServiceRead
$dataRoot = Protect-AgentDirectory (Join-Path $env:ProgramData 'Duplikat') -ServiceRead
$base = Protect-AgentDirectory (Join-Path $programRoot 'Agent') -ServiceRead
$data = Protect-AgentDirectory (Join-Path $dataRoot 'Agent') -ServiceRead
$installLock = [IO.File]::Open((Join-Path $base 'install.lock'), [IO.FileMode]::OpenOrCreate, [IO.FileAccess]::ReadWrite, [IO.FileShare]::None)
try {
$trustPath = Join-Path $base 'installed.json'
$previous = $null
if (Test-Path -LiteralPath $trustPath) {
    Protect-AgentFile $trustPath -ServiceRead
    $previous = Get-Content -LiteralPath $trustPath -Raw | ConvertFrom-Json
    if ($previous.publisher -ne $PublisherThumbprint.Replace(' ', '').ToUpperInvariant() -or [version]$manifest.version -le [version]$previous.version) { throw 'Publisher changes and downgrades require a separate reviewed migration.' }
    if ($previous.upstream -cne $Upstream -or $previous.origin -cne $UpdateOrigin) { throw 'Origin changes require a separate reviewed migration.' }
}
$destination = Join-Path $base $manifest.version
if (Test-Path -LiteralPath $destination) { throw 'Version directory already exists. Inspect the previous incomplete attempt.' }
[void][IO.Directory]::CreateDirectory($destination)
Expand-AgentPackage $PackageDirectory $manifest $PublisherThumbprint $destination
$configPath = Join-Path $data 'agent.json'
$encoding = New-Object Text.UTF8Encoding($false)
if (-not (Test-Path -LiteralPath $configPath)) {
    [IO.File]::WriteAllText($configPath, (@{listen='127.0.0.1:8091';upstream=$Upstream} | ConvertTo-Json -Compress), $encoding)
} else {
    Protect-AgentFile $configPath -ServiceRead
    $existingConfig = Get-Content -LiteralPath $configPath -Raw | ConvertFrom-Json
    if ($existingConfig.listen -cne '127.0.0.1:8091' -or $existingConfig.upstream -cne $Upstream) { throw 'Existing service configuration does not match the approved origin.' }
}
Protect-AgentFile $configPath -ServiceRead
$binary = '"' + (Join-Path $destination 'duplikat-agent.exe') + '" --service --config="' + $configPath + '"'
$oldService = Get-CimInstance Win32_Service -Filter "Name='DuplikatAgent'"
$oldBinary = if ($oldService) { $oldService.PathName } else { $null }
if ($oldService -and $oldService.StartName -notin @('NT AUTHORITY\LocalService','LocalService')) { throw 'Existing service uses an unexpected identity.' }
if ($oldService -and -not $previous) { throw 'Existing service has no trusted installation record.' }
$createdService = $false
$taskChanged = $false
$previousTaskXml = $null
try {
    if ($oldService) {
        Stop-Service -Name DuplikatAgent -ErrorAction Stop
        (Get-Service DuplikatAgent).WaitForStatus('Stopped', [TimeSpan]::FromSeconds(20))
        $result = Invoke-CimMethod -InputObject $oldService -MethodName Change -Arguments @{PathName=$binary;StartMode='Automatic'}
        if ($result.ReturnValue -ne 0) { throw 'Could not change the service binary.' }
    } else {
        $createdService = $true
        New-Service -Name DuplikatAgent -DisplayName 'Duplikat terminal agent' -BinaryPathName $binary -StartupType Automatic -Credential (New-Object Management.Automation.PSCredential('NT AUTHORITY\LocalService', (New-Object Security.SecureString))) | Out-Null
    }
    if (-not $oldService) {
        & sc.exe failure DuplikatAgent reset= 86400 actions= restart/5000/restart/15000/restart/60000 | Out-Null
        if ($LASTEXITCODE -ne 0) { throw 'Could not configure service recovery.' }
    }
    Start-Service DuplikatAgent
    (Get-Service DuplikatAgent).WaitForStatus('Running', [TimeSpan]::FromSeconds(20))
    $healthy = $false
    for ($attempt=0; $attempt -lt 10; $attempt++) {
        try { $probe = Invoke-WebRequest -UseBasicParsing -Uri 'http://127.0.0.1:8091/healthz' -TimeoutSec 2; $healthy = $probe.StatusCode -eq 200 } catch { $healthy = $false }
        if ($healthy) { break }
        Start-Sleep -Milliseconds 500
    }
    if (-not $healthy) { throw 'Agent readiness failed.' }
    $trust = @{version=$manifest.version;publisher=$PublisherThumbprint.Replace(' ','').ToUpperInvariant();origin=$UpdateOrigin;upstream=$Upstream;sha256=$manifest.sha256;automatic_updates=($EnableAutomaticUpdates.IsPresent -or ($previous -and $previous.automatic_updates))}
    if ($trust.automatic_updates) {
        $oldTask = Get-ScheduledTask -TaskName 'Duplikat Agent Update' -ErrorAction SilentlyContinue
        if ($oldTask) { $previousTaskXml = Export-ScheduledTask -TaskName 'Duplikat Agent Update' }
        $action = New-ScheduledTaskAction -Execute 'powershell.exe' -Argument ('-NoProfile -NonInteractive -File "' + (Join-Path $destination 'Update-Agent.ps1') + '"')
        $trigger = New-ScheduledTaskTrigger -Daily -At '03:30'
        $settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -ExecutionTimeLimit (New-TimeSpan -Minutes 15) -MultipleInstances IgnoreNew
        $taskChanged = $true
        Register-ScheduledTask -TaskName 'Duplikat Agent Update' -Action $action -Trigger $trigger -Settings $settings -User 'SYSTEM' -RunLevel Highest -Force | Out-Null
    }
    $temporaryTrust = Join-Path $base 'installed.pending.json'
    [IO.File]::WriteAllText($temporaryTrust, ($trust | ConvertTo-Json -Compress), $encoding)
    if (Test-Path -LiteralPath $trustPath) { [IO.File]::Replace($temporaryTrust,$trustPath,$null) } else { [IO.File]::Move($temporaryTrust,$trustPath) }
    Write-Output ('Duplikat agent ' + $manifest.version + ' installed. No terminal was launched and no trading credentials were stored.')
} catch {
    $failure = $_
    try { Restore-AgentInstallation $oldService $createdService $taskChanged $previousTaskXml } catch { Write-Warning 'Agent rollback requires administrator inspection; the original installation failure is preserved.' }
    throw $failure
}
} finally { $installLock.Dispose() }
