[CmdletBinding()]
param(
    [Parameter(Mandatory=$true)][ValidatePattern('^\d{1,5}\.\d{1,5}\.\d{1,5}$')][string]$Version,
    [Parameter(Mandatory=$true)][string]$CertificatePath,
    [Parameter(Mandatory=$true)][string]$CertificatePasswordFile,
    [Parameter(Mandatory=$true)][string]$OutputDirectory,
    [string]$TimestampServer = 'http://timestamp.digicert.com'
)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
Import-Module (Join-Path $PSScriptRoot 'AgentPackage.psm1') -Force
$OutputDirectory = Assert-SafeDirectory $OutputDirectory
if (Test-Path -LiteralPath $OutputDirectory) { throw 'Use a new empty release output directory.' }
[void][IO.Directory]::CreateDirectory($OutputDirectory)
$payload = Join-Path $OutputDirectory 'payload'
[void][IO.Directory]::CreateDirectory($payload)
$password = [IO.File]::ReadAllText($CertificatePasswordFile).TrimEnd("`r","`n")
try {
    $certificate = New-Object Security.Cryptography.X509Certificates.X509Certificate2($CertificatePath,$password,[Security.Cryptography.X509Certificates.X509KeyStorageFlags]::EphemeralKeySet)
} finally { $password = $null }
if (-not $certificate.HasPrivateKey) { throw 'A private code signing key is required.' }
$rsa = [Security.Cryptography.X509Certificates.RSACertificateExtensions]::GetRSAPrivateKey($certificate)
if (-not $rsa -or $rsa.KeySize -lt 3072) { throw 'An RSA code signing certificate with at least 3072 bits is required.' }
$originalDirectory = Get-Location
$originalGOOS = $env:GOOS
$originalGOARCH = $env:GOARCH
try {
    Set-Location (Join-Path $PSScriptRoot '..\relay')
    $env:GOOS = 'windows'; $env:GOARCH = 'amd64'
    & go build -trimpath '-ldflags=-s -w' -o (Join-Path $payload 'duplikat-agent.exe') ./cmd/agent
    if ($LASTEXITCODE -ne 0) { throw 'Agent build failed.' }
} finally { Set-Location $originalDirectory; $env:GOOS=$originalGOOS; $env:GOARCH=$originalGOARCH }
foreach ($name in @('AgentPackage.psm1','Install-Agent.ps1','Update-Agent.ps1','Uninstall-Agent.ps1')) { Copy-Item -LiteralPath (Join-Path $PSScriptRoot $name) -Destination $payload }
foreach ($directory in @('common','mt4','mt5')) {
    foreach ($file in Get-ChildItem -LiteralPath (Join-Path $PSScriptRoot ('..\'+$directory)) -File) {
        if ($file.Extension -in @('.mq4','.mq5','.mqh')) { Copy-Item -LiteralPath $file.FullName -Destination $payload }
    }
}
foreach ($file in Get-ChildItem -LiteralPath $payload -File | Where-Object { $_.Extension -in @('.exe','.ps1','.psm1') }) {
    $signature = Set-AuthenticodeSignature -LiteralPath $file.FullName -Certificate $certificate -HashAlgorithm SHA256 -TimestampServer $TimestampServer
    if ($signature.Status -ne 'Valid') { throw 'Authenticode signing failed.' }
}
$archiveName = 'duplikat-agent-windows-amd64-' + $Version + '.zip'
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem
[IO.Compression.ZipFile]::CreateFromDirectory($payload, (Join-Path $OutputDirectory $archiveName), [IO.Compression.CompressionLevel]::Optimal, $false)
$files = @(Get-ChildItem -LiteralPath $payload -File | Sort-Object Name | ForEach-Object { @{path=$_.Name;sha256=(Get-FileHash -LiteralPath $_.FullName -Algorithm SHA256).Hash.ToLowerInvariant()} })
$now = [DateTimeOffset]::UtcNow
$manifest = @{schema=1;version=$Version;published_at=$now.ToString('o');expires_at=$now.AddDays(14).ToString('o');archive=$archiveName;size=(Get-Item -LiteralPath (Join-Path $OutputDirectory $archiveName)).Length;sha256=(Get-FileHash -LiteralPath (Join-Path $OutputDirectory $archiveName) -Algorithm SHA256).Hash.ToLowerInvariant();files=$files}
$manifestBytes = (New-Object Text.UTF8Encoding($false)).GetBytes(($manifest | ConvertTo-Json -Depth 5 -Compress))
[IO.File]::WriteAllBytes((Join-Path $OutputDirectory 'manifest.json'), $manifestBytes)
try {
    [IO.File]::WriteAllBytes((Join-Path $OutputDirectory 'manifest.sig'), $rsa.SignData($manifestBytes,[Security.Cryptography.HashAlgorithmName]::SHA256,[Security.Cryptography.RSASignaturePadding]::Pkcs1))
} finally { $rsa.Dispose() }
[IO.File]::WriteAllBytes((Join-Path $OutputDirectory 'publisher.cer'), $certificate.Export([Security.Cryptography.X509Certificates.X509ContentType]::Cert))
[void](Read-AgentPackage $OutputDirectory $certificate.Thumbprint)
Write-Output ('Signed release ready: ' + $Version + '. Verify publisher fingerprint independently: ' + $certificate.Thumbprint)
