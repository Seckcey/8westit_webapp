<#
  immutable_installer_bootstrap.ps1 - Milepost immutable enrollment bootstrap (Phase 1D).

  Downloads the EXACT, UNMODIFIED agent MSI over ticket-authenticated portal endpoints, verifies it
  (size + SHA-256, and Authenticode when policy requires), then installs it with the real enrollment
  key passed as an msiexec property. No MSI byte is changed; the key lives only in process memory and
  transiently as the msiexec property.

  It NEVER prints the enrollment key, the ticket, the Authorization header, the manifest body, or a
  secret-bearing command line. Windows PowerShell 5.1 compatible; ASCII only; no ternaries.

  Testability: every network, hashing, signature, process-launch, and cleanup operation is a named
  function (Invoke-Mp*/Get-Mp*/Remove-Mp*) so Pester can mock and verify it. When dot-sourced the file
  only DEFINES functions; the main flow runs only when the script is executed directly.
#>
[CmdletBinding()]
param(
    [string]$PortalBaseUrl,
    [string]$Ticket
)

Set-StrictMode -Version Latest

$Script:AUTH_SCHEME = 'Milepost-Install'
$Script:MANIFEST_PATH = '/installer_manifest.php'

function Assert-MpHttpsUrl([string]$Url) {
    if ([string]::IsNullOrWhiteSpace($Url)) { throw 'URL is empty.' }
    $u = $null
    if (-not [System.Uri]::TryCreate($Url, [System.UriKind]::Absolute, [ref]$u)) { throw 'URL is not absolute.' }
    if ($u.Scheme -ne 'https') { throw 'URL is not HTTPS.' }
    return $u
}

function Test-MpTicketShape([string]$Ticket) {
    return [bool]($Ticket -match '^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$')
}

function Get-MpAuthHeaders([string]$Ticket) {
    return @{ Authorization = "$Script:AUTH_SCHEME $Ticket" }
}

# --- Network seams (mocked by Pester) ---------------------------------------------------------------
function Invoke-MpManifestRequest {
    param([Parameter(Mandatory)][string]$Url, [Parameter(Mandatory)][string]$Ticket)
    # No redirects, no credentials in the URL, Authorization header only.
    return Invoke-RestMethod -Method Get -Uri $Url -Headers (Get-MpAuthHeaders $Ticket) `
        -MaximumRedirection 0 -TimeoutSec 60 -ErrorAction Stop
}

function Invoke-MpArtifactDownload {
    param([Parameter(Mandatory)][string]$Url, [Parameter(Mandatory)][string]$Ticket, [Parameter(Mandatory)][string]$OutFile)
    Invoke-WebRequest -Method Get -Uri $Url -Headers (Get-MpAuthHeaders $Ticket) `
        -MaximumRedirection 0 -OutFile $OutFile -UseBasicParsing -TimeoutSec 600 -ErrorAction Stop
}

# --- Verification seams (mocked by Pester) ----------------------------------------------------------
function Get-MpFileSha256 {
    param([Parameter(Mandatory)][string]$Path)
    return (Get-FileHash -Path $Path -Algorithm SHA256).Hash.ToLowerInvariant()
}

function Get-MpFileLength {
    param([Parameter(Mandatory)][string]$Path)
    return [int64](Get-Item -LiteralPath $Path).Length
}

function Get-MpAuthenticode {
    param([Parameter(Mandatory)][string]$Path)
    return Get-AuthenticodeSignature -LiteralPath $Path
}

# --- Install + cleanup seams (mocked by Pester) -----------------------------------------------------
function Invoke-MpInstaller {
    param(
        [Parameter(Mandatory)][string]$MsiPath,
        [Parameter(Mandatory)][string]$EnrollKey,
        [Parameter(Mandatory)][string]$PortalUrl
    )
    # Exact immutable install. The MSI path is QUOTED (it may contain spaces, e.g. a temp path under a
    # user profile with spaces); ENROLLKEY (64-hex) and PORTAL (validated URL) contain no spaces. The key
    # is an msiexec property - not written to disk, not echoed. A single argument STRING is used so the
    # quoting is explicit and Start-Process cannot re-quote array elements.
    $argString = '/i "' + $MsiPath + '" ENROLLKEY=' + $EnrollKey + ' PORTAL=' + $PortalUrl + ' /qn /norestart'
    $p = Start-Process -FilePath 'msiexec.exe' -ArgumentList $argString -Wait -PassThru
    return [int]$p.ExitCode
}

function Remove-MpPath {
    param([Parameter(Mandatory)][string]$Path)
    Remove-Item -LiteralPath $Path -Recurse -Force -ErrorAction SilentlyContinue
}

# --- Manifest validation (pure) ---------------------------------------------------------------------
function Test-MpManifest {
    param([Parameter(Mandatory)]$Manifest, [Parameter(Mandatory)][string]$PortalBaseUrl)
    # Returns $true only when every field is well-formed AND the manifest URLs are bound to the ORIGINAL
    # trusted portal base supplied by the generated CMD - portal_url must equal that base and artifact_url
    # must equal exactly <base>/installer_artifact.php. Strict JSON types. Prints no field.
    foreach ($f in @('enrollment_key', 'artifact_url', 'sha256', 'bytes', 'variant', 'portal_url', 'authenticode')) {
        if (-not ($Manifest.PSObject.Properties.Name -contains $f)) { return $false }
    }
    if ([string]$Manifest.enrollment_key -notmatch '^[a-f0-9]{64}$') { return $false }
    if ([string]$Manifest.sha256 -notmatch '^[a-f0-9]{64}$') { return $false }
    if (-not ($Manifest.bytes -is [int] -or $Manifest.bytes -is [long])) { return $false }  # strict integer type
    if ([int64]$Manifest.bytes -le 0) { return $false }
    if (@('lite', 'full') -notcontains [string]$Manifest.variant) { return $false }

    # Trust anchor: the base the CMD supplied. The manifest cannot redirect us to another origin/path.
    $trustedBase = ([string]$PortalBaseUrl).TrimEnd('/')
    $baseUri = $null
    try { $baseUri = Assert-MpHttpsUrl $trustedBase } catch { return $false }
    $expectedArtifactUrl = $trustedBase + '/installer_artifact.php'
    if (([string]$Manifest.portal_url) -ne $trustedBase) { return $false }
    if (([string]$Manifest.artifact_url) -ne $expectedArtifactUrl) { return $false }
    # Defensive re-parse of the artifact URL: https, no userinfo/query/fragment, exact host/port.
    $au = $null
    try { $au = Assert-MpHttpsUrl ([string]$Manifest.artifact_url) } catch { return $false }
    if (($au.UserInfo) -ne '') { return $false }
    if (($au.Query) -ne '') { return $false }
    if (($au.Fragment) -ne '') { return $false }
    if (($au.Host) -ne ($baseUri.Host)) { return $false }
    if (($au.Port) -ne ($baseUri.Port)) { return $false }

    # Strict JSON types for the Authenticode policy (do NOT accept a "false" string as truthy).
    $ac = $Manifest.authenticode
    foreach ($f in @('required', 'expected_publisher', 'allowed_thumbprints')) {
        if (-not ($ac.PSObject.Properties.Name -contains $f)) { return $false }
    }
    if ($ac.required -isnot [bool]) { return $false }
    if ($ac.expected_publisher -isnot [string]) { return $false }
    if ($ac.allowed_thumbprints -is [string]) { return $false }  # must be a JSON array, not a string
    if ($ac.required) {
        # Required policy must be COMPLETE: non-blank publisher + at least one valid 40-hex thumbprint.
        if ([string]::IsNullOrWhiteSpace([string]$ac.expected_publisher)) { return $false }
        $valid = @($ac.allowed_thumbprints | Where-Object { (ConvertTo-MpThumb ([string]$_)) -match '^[0-9A-F]{40}$' })
        if ($valid.Count -lt 1) { return $false }
    }
    return $true
}

function ConvertTo-MpThumb([string]$Value) {
    return ((($Value -replace '[^0-9A-Fa-f]', '')).ToUpperInvariant())
}

# --- Authenticode policy check (pure over a signature object) ---------------------------------------
function Test-MpSignaturePolicy {
    param([AllowNull()]$Signature, [Parameter(Mandatory)]$Authenticode)
    # Genuinely fail closed: this is only reached when Authenticode is REQUIRED, so it demands a Valid
    # status, a certificate, a non-blank matching publisher, AND membership in a non-empty allow-list.
    if ($null -eq $Signature) { return $false }
    if ([string]$Signature.Status -ne 'Valid') { return $false }
    $cert = $Signature.SignerCertificate
    if ($null -eq $cert) { return $false }
    $pub = [string]$Authenticode.expected_publisher
    if ([string]::IsNullOrWhiteSpace($pub)) { return $false }                # required policy must name a publisher
    $subject = [string]$cert.Subject
    if ($subject.ToLowerInvariant().IndexOf($pub.ToLowerInvariant()) -lt 0) { return $false }
    $allowed = @()
    foreach ($t in @($Authenticode.allowed_thumbprints)) {
        $n = ConvertTo-MpThumb ([string]$t)
        if ($n -match '^[0-9A-F]{40}$') { $allowed += $n }
    }
    if ($allowed.Count -lt 1) { return $false }                             # empty / all-malformed allow-list
    $thumb = ConvertTo-MpThumb ([string]$cert.Thumbprint)
    if ($allowed -notcontains $thumb) { return $false }
    return $true
}

# --- Main flow --------------------------------------------------------------------------------------
function Invoke-MilepostImmutableInstall {
    [CmdletBinding()]
    param([Parameter(Mandatory)][string]$PortalBaseUrl, [Parameter(Mandatory)][string]$Ticket)

    $null = Assert-MpHttpsUrl $PortalBaseUrl                 # validate (throws on non-https)
    if (-not (Test-MpTicketShape $Ticket)) { throw 'Install ticket is malformed.' }

    $base = ($PortalBaseUrl.TrimEnd('/'))
    $manifestUrl = $base + $Script:MANIFEST_PATH

    Write-Host 'Milepost: requesting installation manifest...'
    $manifest = Invoke-MpManifestRequest -Url $manifestUrl -Ticket $Ticket
    if (-not (Test-MpManifest -Manifest $manifest -PortalBaseUrl $base)) {
        throw 'Installation manifest failed validation.'
    }

    $work = Join-Path ([System.IO.Path]::GetTempPath()) ('mp-install-' + [guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Force -Path $work | Out-Null
    $msi = Join-Path $work ('agent-template-' + [string]$manifest.variant + '.msi')

    try {
        Write-Host 'Milepost: downloading the signed installer...'
        Invoke-MpArtifactDownload -Url ([string]$manifest.artifact_url) -Ticket $Ticket -OutFile $msi

        # Verify EXACT size and SHA-256 before doing anything with the file.
        $len = Get-MpFileLength -Path $msi
        if ($len -ne [int64]$manifest.bytes) { throw 'Downloaded installer size does not match the manifest.' }
        $sha = Get-MpFileSha256 -Path $msi
        if ($sha -ne ([string]$manifest.sha256).ToLowerInvariant()) { throw 'Downloaded installer SHA-256 does not match the manifest.' }

        # 'required' is a validated [bool] (Test-MpManifest rejects a "false" string), so no coercion.
        if ($manifest.authenticode.required) {
            $sig = Get-MpAuthenticode -Path $msi
            if (-not (Test-MpSignaturePolicy -Signature $sig -Authenticode $manifest.authenticode)) {
                throw 'Installer failed the required Authenticode policy check.'
            }
        }

        Write-Host 'Milepost: installing the agent...'
        $code = Invoke-MpInstaller -MsiPath $msi -EnrollKey ([string]$manifest.enrollment_key) -PortalUrl ([string]$manifest.portal_url)
        if ($code -eq 0) {
            Write-Host 'Milepost: installation completed.'
        } elseif ($code -eq 3010) {
            Write-Host 'Milepost: installation completed; a restart is required to finish.'
        } else {
            throw ('Windows Installer returned exit code ' + $code + '.')
        }
    }
    finally {
        # Remove the MSI and the whole temp directory on success AND every failure path.
        Remove-MpPath -Path $work
    }
}

# Run the main flow only when executed directly (dot-sourcing, e.g. by Pester, just defines functions).
if ($MyInvocation.InvocationName -ne '.') {
    Invoke-MilepostImmutableInstall -PortalBaseUrl $PortalBaseUrl -Ticket $Ticket
}
