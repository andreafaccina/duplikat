Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot '../../resources/terminal/windows/AgentPackage.psm1') -Force
foreach ($file in Get-ChildItem -LiteralPath (Join-Path $PSScriptRoot '../../resources/terminal/windows') -File | Where-Object {$_.Extension -in '.ps1','.psm1'}) {
    $tokens=$null; $errors=$null
    [void][Management.Automation.Language.Parser]::ParseFile($file.FullName,[ref]$tokens,[ref]$errors)
    if ($errors.Count) { throw ('PowerShell parse error: '+$file.Name) }
}
foreach ($origin in @('http://duplikat.trade','https://user:pass@duplikat.trade','https://duplikat.trade/private','https://duplikat.trade?secret=1')) {
    $rejected=$false
    try { [void](Assert-AgentOrigin $origin) } catch { $rejected=$true }
    if (-not $rejected) { throw 'Unsafe origin accepted.' }
}
if ((Assert-AgentOrigin 'https://duplikat.trade/') -cne 'https://duplikat.trade') {throw 'Origin normalization failed.'}
$security = New-AgentDirectorySecurity -ServiceRead
if ($security.GetOwner([Security.Principal.SecurityIdentifier]).Value -ne 'S-1-5-32-544' -or -not $security.AreAccessRulesProtected) { throw 'Private directories must have a protected administrator owner.' }
$rules = @($security.GetAccessRules($true,$false,[Security.Principal.SecurityIdentifier]))
if ($rules.Count -ne 3) { throw 'Unexpected private directory principals.' }
$serviceRule = @($rules | Where-Object { $_.IdentityReference.Value -eq 'S-1-5-19' })
$writeRights = [Security.AccessControl.FileSystemRights]::Write -bor [Security.AccessControl.FileSystemRights]::ChangePermissions -bor [Security.AccessControl.FileSystemRights]::TakeOwnership -bor [Security.AccessControl.FileSystemRights]::Delete
if ($serviceRule.Count -ne 1 -or ($serviceRule[0].FileSystemRights -band $writeRights) -ne 0 -or ($serviceRule[0].FileSystemRights -band [Security.AccessControl.FileSystemRights]::ReadAndExecute) -ne [Security.AccessControl.FileSystemRights]::ReadAndExecute) { throw 'LocalService must have read-only access.' }
$module = Get-Module AgentPackage
& $module {
    $script:restoreCalls = New-Object 'Collections.Generic.List[string]'
    $script:restoreReturnValue = 0
    function script:Stop-Service { param($Name,$ErrorAction) $script:restoreCalls.Add('stop') }
    function script:Start-Service { param($Name) $script:restoreCalls.Add('start') }
    function script:Get-Service {
        param($Name,$ErrorAction)
        $controller = New-Object PSObject
        $controller | Add-Member ScriptMethod WaitForStatus { param($Status,$Timeout) $script:restoreCalls.Add('wait:'+$Status) }
        return $controller
    }
    function script:Get-CimInstance { param($ClassName,$Filter) return [pscustomobject]@{Name='DuplikatAgent'} }
    function script:Invoke-CimMethod {
        param($InputObject,$MethodName,$Arguments)
        $script:restoreCalls.Add($MethodName)
        if ($MethodName -eq 'Change') { $script:restoreCalls.Add($Arguments.PathName); $script:restoreCalls.Add($Arguments.StartMode) }
        return [pscustomobject]@{ReturnValue=$script:restoreReturnValue}
    }
    function script:Register-ScheduledTask { param($TaskName,$Xml,[switch]$Force) $script:restoreCalls.Add('restore-task:'+$Xml) }
    function script:Unregister-ScheduledTask { param($TaskName,$Confirm,$ErrorAction) $script:restoreCalls.Add('remove-task') }
    Restore-AgentInstallation $null $true $true $null
    if (-not $script:restoreCalls.Contains('Delete') -or -not $script:restoreCalls.Contains('remove-task') -or $script:restoreCalls.Contains('start')) { throw 'Failed first install did not remove only its new registration/task.' }
    $script:restoreCalls.Clear()
    $previous = [pscustomobject]@{PathName='previous-signed-binary';StartMode='Manual';State='Stopped'}
    Restore-AgentInstallation $previous $false $true '<previous-task/>'
    foreach ($expected in @('Change','previous-signed-binary','Manual','restore-task:<previous-task/>')) { if (-not $script:restoreCalls.Contains($expected)) { throw 'Rollback did not restore the previous service/task configuration.' } }
    if ($script:restoreCalls.Contains('start')) { throw 'Rollback started a previously stopped service.' }
    $script:restoreCalls.Clear()
    $previous.StartMode='Auto'; $previous.State='Running'
    Restore-AgentInstallation $previous $false $false $null
    if (-not $script:restoreCalls.Contains('Automatic') -or -not $script:restoreCalls.Contains('start') -or -not $script:restoreCalls.Contains('wait:Running')) { throw 'Rollback did not restore a running service.' }
    $script:restoreCalls.Clear(); $script:restoreReturnValue=1
    $failed=$false
    try { Restore-AgentInstallation $previous $false $true '<previous-task/>' } catch { $failed=$true }
    if (-not $failed -or -not $script:restoreCalls.Contains('restore-task:<previous-task/>')) { throw 'Task rollback was skipped when service rollback failed.' }
}
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem
$directory = Join-Path ([IO.Path]::GetTempPath()) ('duplikat-windows-test-'+[Guid]::NewGuid().ToString('N'))
[void][IO.Directory]::CreateDirectory($directory)
$output = Join-Path $directory 'output'
[void][IO.Directory]::CreateDirectory($output)
try {
    $archive = Join-Path $directory 'fixture.zip'
    $zip = [IO.Compression.ZipFile]::Open($archive,[IO.Compression.ZipArchiveMode]::Create)
    try {
        $entry=$zip.CreateEntry('../escape.exe')
        $writer=New-Object IO.StreamWriter($entry.Open());try {$writer.Write('harmless fixture')} finally {$writer.Dispose()}
    } finally {$zip.Dispose()}
    $manifest=@{archive='fixture.zip';size=(Get-Item -LiteralPath $archive).Length;sha256=(Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash.ToLowerInvariant();files=@(@{path='../escape.exe';sha256=('a'*64)})}
    $rejected=$false
    try {Expand-AgentPackage $directory $manifest ('a'*40) $output} catch {$rejected=$_.Exception.Message -eq 'Unsafe archive path.'}
    if (-not $rejected -or (Test-Path -LiteralPath (Join-Path $directory 'escape.exe'))) {throw 'Archive traversal protection failed.'}
    $manifest.sha256='b'*64
    $rejected=$false
    try {Expand-AgentPackage $directory $manifest ('a'*40) $output} catch {$rejected=$_.Exception.Message -eq 'Archive checksum or size mismatch.'}
    if (-not $rejected) {throw 'Archive checksum protection failed.'}
    Write-Output 'Windows package parser, origin, checksum and traversal checks passed. No service installed.'
} finally {
    $resolved = [IO.Path]::GetFullPath($directory)
    $expectedRoot = [IO.Path]::GetFullPath([IO.Path]::GetTempPath()).TrimEnd('\')+'\'
    if (-not $resolved.StartsWith($expectedRoot,[StringComparison]::OrdinalIgnoreCase) -or (Split-Path -Leaf $resolved) -notmatch '^duplikat-windows-test-[a-f0-9]{32}$') {throw 'Unexpected cleanup target.'}
    Remove-Item -LiteralPath $resolved -Recurse -Force
}
