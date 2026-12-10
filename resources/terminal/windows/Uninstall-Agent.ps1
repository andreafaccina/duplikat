[CmdletBinding(SupportsShouldProcess=$true)]
param()
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'AgentPackage.psm1') -Force
Assert-Administrator
if ($PSCmdlet.ShouldProcess('DuplikatAgent', 'Stop and remove service and updater task; retain files for recovery')) {
    $service = Get-Service DuplikatAgent -ErrorAction SilentlyContinue
    if ($service) {
        Stop-Service DuplikatAgent
        $service.WaitForStatus('Stopped',[TimeSpan]::FromSeconds(20))
        & sc.exe delete DuplikatAgent | Out-Null
        if ($LASTEXITCODE -ne 0) { throw 'Service removal failed.' }
    }
    Unregister-ScheduledTask -TaskName 'Duplikat Agent Update' -Confirm:$false -ErrorAction SilentlyContinue
    Write-Output 'Service removed. Program files, settings and terminal journals were retained.'
}
