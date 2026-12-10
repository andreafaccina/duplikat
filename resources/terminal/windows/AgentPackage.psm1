Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

function Assert-Administrator {
    $identity = [Security.Principal.WindowsIdentity]::GetCurrent()
    if (-not ([Security.Principal.WindowsPrincipal]$identity).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) { throw 'Administrator rights required.' }
}

function Assert-SafeDirectory([string]$Path) {
    $resolved = [IO.Path]::GetFullPath($Path)
    $current = $resolved
    while ($current) {
        if (Test-Path -LiteralPath $current) {
            if ((Get-Item -LiteralPath $current -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'Reparse points are not allowed.' }
        }
        $parent = Split-Path -Parent $current
        if ($parent -eq $current) { break }
        $current = $parent
    }
    return $resolved
}

function New-AgentDirectorySecurity([switch]$ServiceRead) {
    $acl = New-Object Security.AccessControl.DirectorySecurity
    $acl.SetOwner((New-Object Security.Principal.SecurityIdentifier('S-1-5-32-544')))
    $acl.SetAccessRuleProtection($true, $false)
    foreach ($sid in @('S-1-5-18', 'S-1-5-32-544')) {
        $rule = New-Object Security.AccessControl.FileSystemAccessRule((New-Object Security.Principal.SecurityIdentifier($sid)), 'FullControl', 'ContainerInherit,ObjectInherit', 'None', 'Allow')
        $acl.AddAccessRule($rule)
    }
    if ($ServiceRead) {
        $rule = New-Object Security.AccessControl.FileSystemAccessRule((New-Object Security.Principal.SecurityIdentifier('S-1-5-19')), 'ReadAndExecute', 'ContainerInherit,ObjectInherit', 'None', 'Allow')
        $acl.AddAccessRule($rule)
    }
    return $acl
}

function Protect-AgentDirectory([string]$Path, [switch]$ServiceRead) {
    $Path = Assert-SafeDirectory $Path
    [void][IO.Directory]::CreateDirectory($Path)
    Set-Acl -LiteralPath $Path -AclObject (New-AgentDirectorySecurity -ServiceRead:$ServiceRead)
    return $Path
}

function Protect-AgentFile([string]$Path, [switch]$ServiceRead) {
    $Path = Assert-SafeDirectory $Path
    $acl = New-Object Security.AccessControl.FileSecurity
    $acl.SetOwner((New-Object Security.Principal.SecurityIdentifier('S-1-5-32-544')))
    $acl.SetAccessRuleProtection($true, $false)
    foreach ($sid in @('S-1-5-18','S-1-5-32-544')) {
        $acl.AddAccessRule((New-Object Security.AccessControl.FileSystemAccessRule((New-Object Security.Principal.SecurityIdentifier($sid)), 'FullControl', 'Allow')))
    }
    if ($ServiceRead) {
        $acl.AddAccessRule((New-Object Security.AccessControl.FileSystemAccessRule((New-Object Security.Principal.SecurityIdentifier('S-1-5-19')), 'ReadAndExecute', 'Allow')))
    }
    Set-Acl -LiteralPath $Path -AclObject $acl
}

function Restore-AgentInstallation($PreviousService, [bool]$CreatedService, [bool]$TaskChanged, [string]$PreviousTaskXml) {
    try {
        Stop-Service -Name DuplikatAgent -ErrorAction SilentlyContinue
        $stopping = Get-Service -Name DuplikatAgent -ErrorAction SilentlyContinue
        if ($stopping) { $stopping.WaitForStatus('Stopped', [TimeSpan]::FromSeconds(20)) }
        $service = Get-CimInstance Win32_Service -Filter "Name='DuplikatAgent'"
        if ($PreviousService) {
            if (-not $service) { throw 'The previous agent service registration is unavailable.' }
            $mode = switch ($PreviousService.StartMode) { 'Auto' {'Automatic'} 'Manual' {'Manual'} 'Disabled' {'Disabled'} default {throw 'Unexpected previous service start mode.'} }
            $result = Invoke-CimMethod -InputObject $service -MethodName Change -Arguments @{PathName=$PreviousService.PathName;StartMode=$mode}
            if ($result.ReturnValue -ne 0) { throw 'Could not restore the previous service configuration.' }
            if ($PreviousService.State -eq 'Running') {
                Start-Service -Name DuplikatAgent
                (Get-Service -Name DuplikatAgent).WaitForStatus('Running', [TimeSpan]::FromSeconds(20))
            }
        } elseif ($CreatedService -and $service) {
            $result = Invoke-CimMethod -InputObject $service -MethodName Delete
            if ($result.ReturnValue -ne 0) { throw 'Could not remove the failed new service registration.' }
        }
    } finally {
        if ($TaskChanged) {
            if ($PreviousTaskXml) {
                Register-ScheduledTask -TaskName 'Duplikat Agent Update' -Xml $PreviousTaskXml -Force | Out-Null
            } else {
                Unregister-ScheduledTask -TaskName 'Duplikat Agent Update' -Confirm:$false -ErrorAction SilentlyContinue
            }
        }
    }
}

function Assert-AgentOrigin([string]$Origin) {
    $uri = $null
    if (-not [Uri]::TryCreate($Origin, [UriKind]::Absolute, [ref]$uri) -or $uri.Scheme -ne 'https' -or $uri.UserInfo -or $uri.Query -or $uri.Fragment -or $uri.AbsolutePath -ne '/') { throw 'A fixed HTTPS origin is required.' }
    return $uri.GetLeftPart([UriPartial]::Authority)
}

function Read-AgentPackage([string]$Directory, [string]$PublisherThumbprint) {
    $Directory = Assert-SafeDirectory $Directory
    $pin = $PublisherThumbprint.Replace(' ', '').ToUpperInvariant()
    if ($pin -notmatch '^[A-F0-9]{40}$') { throw 'The publisher certificate fingerprint must be provided through a trusted channel.' }
    foreach ($name in @('manifest.json', 'manifest.sig', 'publisher.cer')) {
        $path = Join-Path $Directory $name
        if (-not (Test-Path -LiteralPath $path -PathType Leaf) -or (Get-Item -LiteralPath $path).Length -gt 65536) { throw 'Package authentication material is missing or oversized.' }
        [void](Assert-SafeDirectory $path)
    }
    $certificate = New-Object Security.Cryptography.X509Certificates.X509Certificate2((Join-Path $Directory 'publisher.cer'))
    if ($certificate.Thumbprint -ne $pin) { throw 'Publisher fingerprint mismatch.' }
    $chain = New-Object Security.Cryptography.X509Certificates.X509Chain
    $chain.ChainPolicy.RevocationMode = 'Online'
    $chain.ChainPolicy.ApplicationPolicy.Add((New-Object Security.Cryptography.Oid('1.3.6.1.5.5.7.3.3')))
    if (-not $chain.Build($certificate)) { throw 'The code signing certificate chain is not trusted or revocation status is unavailable.' }
    $bytes = [IO.File]::ReadAllBytes((Join-Path $Directory 'manifest.json'))
    $signature = [IO.File]::ReadAllBytes((Join-Path $Directory 'manifest.sig'))
    $rsa = [Security.Cryptography.X509Certificates.RSACertificateExtensions]::GetRSAPublicKey($certificate)
    try {
        if (-not $rsa -or $rsa.KeySize -lt 3072 -or -not $rsa.VerifyData($bytes, $signature, [Security.Cryptography.HashAlgorithmName]::SHA256, [Security.Cryptography.RSASignaturePadding]::Pkcs1)) { throw 'Invalid package signature.' }
    } finally { if ($rsa) { $rsa.Dispose() } }
    $manifest = [Text.Encoding]::UTF8.GetString($bytes) | ConvertFrom-Json
    if ($manifest.schema -ne 1 -or $manifest.version -notmatch '^\d{1,5}\.\d{1,5}\.\d{1,5}$' -or $manifest.archive -cne ('duplikat-agent-windows-amd64-' + $manifest.version + '.zip') -or $manifest.sha256 -notmatch '^[a-f0-9]{64}$' -or $manifest.size -lt 1 -or $manifest.size -gt 104857600) { throw 'Invalid release manifest.' }
    $published = [DateTimeOffset]::Parse($manifest.published_at)
    $expires = [DateTimeOffset]::Parse($manifest.expires_at)
    $now = [DateTimeOffset]::UtcNow
    if ($published -gt $now.AddMinutes(5) -or $expires -le $now -or $expires -le $published -or $expires -gt $published.AddDays(31)) { throw 'Release manifest is expired or has an invalid validity period.' }
    if (@($manifest.files).Count -lt 3 -or @($manifest.files).Count -gt 40) { throw 'Invalid release file list.' }
    $names = @{}
    foreach ($file in $manifest.files) {
        if ($file.path -notmatch '^[A-Za-z0-9_-]+\.(exe|ps1|psm1|mq4|mq5|mqh)$' -or $file.sha256 -notmatch '^[a-f0-9]{64}$' -or $names.ContainsKey($file.path)) { throw 'Invalid or duplicate release path.' }
        $names[$file.path] = $true
    }
    foreach ($required in @('duplikat-agent.exe', 'Install-Agent.ps1', 'Update-Agent.ps1', 'AgentPackage.psm1')) { if (-not $names.ContainsKey($required)) { throw 'Incomplete release package.' } }
    return $manifest
}

function Expand-AgentPackage([string]$Directory, $Manifest, [string]$PublisherThumbprint, [string]$Destination) {
    $archive = Join-Path $Directory $Manifest.archive
    [void](Assert-SafeDirectory $archive)
    if ((Get-Item -LiteralPath $archive).Length -ne $Manifest.size -or (Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash.ToLowerInvariant() -cne $Manifest.sha256) { throw 'Archive checksum or size mismatch.' }
    Add-Type -AssemblyName System.IO.Compression
    Add-Type -AssemblyName System.IO.Compression.FileSystem
    $zip = [IO.Compression.ZipFile]::OpenRead($archive)
    try {
        if ($zip.Entries.Count -ne @($Manifest.files).Count) { throw 'Unexpected archive contents.' }
        $seen = @{}
        $total = 0L
        foreach ($entry in $zip.Entries) {
            if ($entry.FullName -notmatch '^[A-Za-z0-9_-]+\.(exe|ps1|psm1|mq4|mq5|mqh)$' -or $seen.ContainsKey($entry.FullName) -or (($entry.ExternalAttributes -shr 16) -band 0xF000) -eq 0xA000) { throw 'Unsafe archive path.' }
            $expected = @($Manifest.files | Where-Object { $_.path -ceq $entry.FullName })
            $total += $entry.Length
            if ($expected.Count -ne 1 -or $total -gt 209715200 -or $entry.Length -lt 1) { throw 'Unexpected archive entry.' }
            $seen[$entry.FullName] = $true
            $target = Join-Path $Destination $entry.FullName
            [IO.Compression.ZipFileExtensions]::ExtractToFile($entry, $target, $false)
            if ((Get-FileHash -LiteralPath $target -Algorithm SHA256).Hash.ToLowerInvariant() -cne $expected[0].sha256) { throw 'Release file checksum mismatch.' }
        }
    } finally { $zip.Dispose() }
    $signature = Get-AuthenticodeSignature -LiteralPath (Join-Path $Destination 'duplikat-agent.exe')
    if ($signature.Status -ne 'Valid' -or $signature.SignerCertificate.Thumbprint -ne $PublisherThumbprint.Replace(' ', '').ToUpperInvariant()) { throw 'The agent executable has no valid signature from the pinned publisher.' }
}

function Receive-AgentFile([string]$Uri, [string]$Path, [long]$MaximumBytes) {
    Add-Type -AssemblyName System.Net.Http
    $handler = New-Object Net.Http.HttpClientHandler
    $handler.AllowAutoRedirect = $false
    $client = New-Object Net.Http.HttpClient($handler)
    $client.Timeout = [TimeSpan]::FromMinutes(5)
    try {
        $response = $client.GetAsync($Uri, [Net.Http.HttpCompletionOption]::ResponseHeadersRead).GetAwaiter().GetResult()
        if ([int]$response.StatusCode -ne 200) { throw 'Release download failed. Redirects are not allowed.' }
        $stream = $response.Content.ReadAsStreamAsync().GetAwaiter().GetResult()
        $output = [IO.File]::Open($Path, [IO.FileMode]::CreateNew, [IO.FileAccess]::Write, [IO.FileShare]::None)
        try {
            $buffer = New-Object byte[] 65536
            $total = 0L
            while (($read = $stream.Read($buffer, 0, $buffer.Length)) -gt 0) {
                $total += $read
                if ($total -gt $MaximumBytes) { throw 'Release download exceeded the size limit.' }
                $output.Write($buffer, 0, $read)
            }
            $output.Flush($true)
        } finally { $output.Dispose(); $stream.Dispose(); $response.Dispose() }
    } finally { $client.Dispose(); $handler.Dispose() }
}

Export-ModuleMember -Function Assert-Administrator, Assert-SafeDirectory, New-AgentDirectorySecurity, Protect-AgentDirectory, Protect-AgentFile, Restore-AgentInstallation, Assert-AgentOrigin, Read-AgentPackage, Expand-AgentPackage, Receive-AgentFile
