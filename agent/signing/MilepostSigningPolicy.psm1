<#
  MilepostSigningPolicy.psm1 - import-safe, side-effect-free signing-policy helpers shared by
  Invoke-MilepostAuthenticode.ps1 (the production/test signing code) and MilepostSigningPolicy.Tests.ps1
  (the focused policy unit test).

  Importing this module only DEFINES functions. It performs no signing, no network access, no certificate-
  store mutation, and no file I/O beyond reading a caller-supplied manifest OBJECT (never a path).

  There is exactly ONE implementation of each policy decision here. Both the signing script and the tests
  call these same functions, so the tests can never pass against a different parser than production uses.

  ASCII only; parses under Windows PowerShell 5.1 and PowerShell 7+. No ternaries.
#>

Set-StrictMode -Version Latest

# -- M1: signature digest evidence -----------------------------------------------------------------
function Get-SignatureDigest {
  <#
    Parse the ACTUAL signature digest algorithm out of 'signtool verify /v' output. Returns the algorithm
    name in UPPERCASE (e.g. 'SHA256', 'SHA1', 'SHA384'), or $null when no digest evidence is present.

    It NEVER defaults to a value: an absent or unrecognized digest returns $null so the caller can fail
    closed. This is the correction for the old decorative "else { 'SHA256' }" that reported SHA256 whether
    or not the output actually contained SHA256 evidence.
  #>
  param([Parameter(Mandatory = $true)][AllowEmptyString()][string]$VerifyOutput)
  $patterns = @(
    'Hash of file\s*\(\s*([A-Za-z0-9]+)\s*\)',   # "Hash of file (sha256): ABCD..."
    'Digest Algorithm\s*:\s*([A-Za-z0-9]+)'      # "Digest Algorithm: sha256"
  )
  foreach ($p in $patterns) {
    $m = [regex]::Match($VerifyOutput, $p, [System.Text.RegularExpressions.RegexOptions]::IgnoreCase)
    if ($m.Success) { return $m.Groups[1].Value.ToUpperInvariant() }
  }
  return $null
}

function Assert-Sha256Digest {
  <#
    Fail-closed digest gate. Returns the normalized 'SHA256' on success. Throws when the digest cannot be
    determined, is SHA1, or is anything other than SHA256. The caller records the RETURNED value in the
    verification evidence, so the receipt reflects what was actually parsed.
  #>
  param(
    [Parameter(Mandatory = $true)][AllowEmptyString()][string]$VerifyOutput,
    [string]$Artifact = '(artifact)'
  )
  $alg = Get-SignatureDigest $VerifyOutput
  if ([string]::IsNullOrEmpty($alg)) {
    throw "Could not determine the signature digest for ${Artifact}: no 'Hash of file (<alg>)' or 'Digest Algorithm: <alg>' evidence in the verification output."
  }
  if ($alg -eq 'SHA1') { throw "SHA-1 signature digest on ${Artifact} is prohibited." }
  if ($alg -ne 'SHA256') { throw "Unexpected signature digest '$alg' on ${Artifact}; only SHA256 is accepted." }
  return $alg
}

# -- M4: timestamp evidence ------------------------------------------------------------------------
function Get-TimestampEvidence {
  <#
    Parse timestamp evidence from 'signtool verify /v' output. Returns:
      Timestamped      [bool]   - whether the signature carries an RFC 3161 timestamp
      TimestampTimeUtc [string] - the parsed TSA time as ISO-8601 UTC, or $null if absent/unparseable
      TimestampTimeRaw [string] - the raw time text signtool printed, or $null

    It never fabricates a time (no Get-Date substitution). "File is not timestamped." yields Timestamped
    = $false. The bare word "timestamped" is deliberately NOT treated as positive evidence because it is a
    substring of "not timestamped".
  #>
  param([Parameter(Mandatory = $true)][AllowEmptyString()][string]$VerifyOutput)
  if ($VerifyOutput -match '(?im)file is not timestamped') {
    return [pscustomobject]@{ Timestamped = $false; TimestampTimeUtc = $null; TimestampTimeRaw = $null }
  }
  $raw = $null
  $m = [regex]::Match($VerifyOutput, '(?im)The signature is timestamped:\s*(.+?)\s*$')
  if ($m.Success) { $raw = $m.Groups[1].Value.Trim() }
  $hasTs = ($null -ne $raw) -or [bool]($VerifyOutput -match '(?im)Timestamp Verified')
  $utc = $null
  if ($raw) {
    # signtool prints the TSA time in C ctime style, e.g. "Fri Jul 10 12:34:56 2026". Strip the (redundant,
    # error-prone) leading weekday and parse the remainder exactly; fall back to a general parse. All times
    # are treated as UTC. Never substitute the current time.
    $clean = ($raw -replace '^(Mon|Tue|Wed|Thu|Fri|Sat|Sun)\s+', '').Trim()
    $ci = [System.Globalization.CultureInfo]::InvariantCulture
    $styles = [System.Globalization.DateTimeStyles]::AssumeUniversal -bor [System.Globalization.DateTimeStyles]::AdjustToUniversal
    $formats = @('MMM d HH:mm:ss yyyy', 'MMM dd HH:mm:ss yyyy')
    $dt = [datetime]::MinValue
    $parsed = $false
    foreach ($f in $formats) { if ([datetime]::TryParseExact($clean, $f, $ci, $styles, [ref]$dt)) { $parsed = $true; break } }
    if (-not $parsed) { $parsed = [datetime]::TryParse($clean, $ci, $styles, [ref]$dt) }
    if ($parsed) { $utc = $dt.ToString('o') }
  }
  return [pscustomobject]@{ Timestamped = $hasTs; TimestampTimeUtc = $utc; TimestampTimeRaw = $raw }
}

# -- M2: certificate-store signing arguments -------------------------------------------------------
function Get-CertStoreSignArgs {
  <#
    Build the signtool 'sign' argument ARRAY for a certificate selected by exact thumbprint from a Windows
    certificate store. Adds /sm when the certificate lives in the LocalMachine store - signtool searches
    the CurrentUser store by default, so a LocalMachine\My certificate is invisible without /sm.

    No PFX path, no password, no key export. '/sha1 <thumbprint>' SELECTS the certificate; it is not a
    digest (the file digest is '/fd').
  #>
  param(
    [Parameter(Mandatory = $true)][string]$Thumbprint,
    [Parameter(Mandatory = $true)][ValidateSet('CurrentUser', 'LocalMachine')][string]$StoreLocation,
    [string]$TimestampUrl,
    [Parameter(Mandatory = $true)][string]$Artifact,
    [string]$FileDigest = 'SHA256',
    [string]$TimestampDigest = 'SHA256'
  )
  $signArgs = [System.Collections.Generic.List[string]]::new()
  $signArgs.Add('sign'); $signArgs.Add('/v')
  if ($StoreLocation -eq 'LocalMachine') { $signArgs.Add('/sm') }   # search the Local Machine store
  $signArgs.Add('/fd');   $signArgs.Add($FileDigest)
  $signArgs.Add('/sha1'); $signArgs.Add($Thumbprint)               # cert selector, NOT a digest
  if (-not [string]::IsNullOrWhiteSpace($TimestampUrl)) {
    $signArgs.Add('/tr'); $signArgs.Add($TimestampUrl)
    $signArgs.Add('/td'); $signArgs.Add($TimestampDigest)
  }
  $signArgs.Add($Artifact)
  return , $signArgs.ToArray()
}

# -- M3: manifest enforcement (Production signing boundary) ----------------------------------------
function ConvertTo-CanonicalRepoPath {
  <#
    Normalize an artifact path to a repository-relative POSIX path. Returns $null when the path escapes the
    repository root: an absolute path outside the repo, or a '..' traversal above the root. Pure string
    logic - it does NOT touch the filesystem, so rejection is testable without the files existing.
  #>
  param(
    [Parameter(Mandatory = $true)][string]$RepoRoot,
    [Parameter(Mandatory = $true)][AllowEmptyString()][string]$Path
  )
  if ([string]::IsNullOrWhiteSpace($Path)) { return $null }
  $p = ($Path -replace '\\', '/').Trim()
  $root = (($RepoRoot -replace '\\', '/').TrimEnd('/'))
  $isAbs = ($p -match '^[A-Za-z]:/') -or ($p.StartsWith('/'))
  if ($isAbs) {
    $pl = $p.ToLowerInvariant(); $rl = $root.ToLowerInvariant()
    if ($pl.StartsWith($rl + '/')) { $p = $p.Substring($root.Length + 1) }
    else { return $null }   # absolute path outside the repository
  }
  $segs = [System.Collections.Generic.List[string]]::new()
  foreach ($s in ($p -split '/')) {
    if ($s -eq '' -or $s -eq '.') { continue }
    if ($s -eq '..') {
      if ($segs.Count -eq 0) { return $null }   # escapes above the repository root
      $segs.RemoveAt($segs.Count - 1); continue
    }
    $segs.Add($s)
  }
  if ($segs.Count -eq 0) { return $null }
  return ($segs -join '/')
}

function ConvertFrom-ManifestPathTemplate {
  <# Turn a manifest pathTemplate into an anchored regex, expanding {Configuration} and {Version}. Pure. #>
  param([Parameter(Mandatory = $true)][string]$Template)
  $esc = [regex]::Escape(($Template -replace '\\', '/'))
  $esc = $esc.Replace('\{Configuration}', '[^/]+').Replace('\{Version}', '[0-9][0-9A-Za-z._-]*')
  return '^' + $esc + '$'
}

function Get-ManifestSigningDecision {
  <#
    Decide whether Production may sign the artifact at $ArtifactPath, using the committed manifest as the
    enforcement boundary. The decision is driven ENTIRELY by the artifact's canonical path matched against
    manifest entries - never by a caller-supplied logical role. Returns:
      Allowed [bool], Reason [string], LogicalName [string|null], CanonicalPath [string|null]

    Production may sign ONLY a first-party entry marked for a signing phase (signBeforePackaging or
    signAfterPackaging). Everything else is rejected: third-party artifacts, neverResign entries, versioned
    copies, unknown/unclassified paths, ambiguous matches, and paths outside the repo / traversal.
  #>
  param(
    [Parameter(Mandatory = $true)][object]$Manifest,
    [Parameter(Mandatory = $true)][string]$RepoRoot,
    [Parameter(Mandatory = $true)][AllowEmptyString()][string]$ArtifactPath
  )
  $canonical = ConvertTo-CanonicalRepoPath -RepoRoot $RepoRoot -Path $ArtifactPath
  if ($null -eq $canonical) {
    return [pscustomobject]@{ Allowed = $false; LogicalName = $null; CanonicalPath = $null
      Reason = "path is outside the repository / controlled signing area, or uses '..' traversal: $ArtifactPath" }
  }

  $artifacts = @()
  if (($Manifest.PSObject.Properties.Name -contains 'artifacts') -and $Manifest.artifacts) { $artifacts = @($Manifest.artifacts) }
  $matched = @()
  foreach ($entry in $artifacts) {
    $tpl = [string]$entry.pathTemplate
    if ([string]::IsNullOrWhiteSpace($tpl)) { continue }
    if ([regex]::IsMatch($canonical, (ConvertFrom-ManifestPathTemplate $tpl))) { $matched += $entry }
  }
  if ($matched.Count -eq 0) {
    return [pscustomobject]@{ Allowed = $false; LogicalName = $null; CanonicalPath = $canonical
      Reason = "no manifest entry classifies '$canonical' (unknown / unclassified artifact)" }
  }
  if ($matched.Count -gt 1) {
    return [pscustomobject]@{ Allowed = $false; LogicalName = $null; CanonicalPath = $canonical
      Reason = "ambiguous: '$canonical' matches $($matched.Count) manifest entries" }
  }

  $e = $matched[0]
  $name  = [string]$e.logicalName
  $party = [string]$e.party
  $type  = [string]$e.type
  $neverResign = (($e.PSObject.Properties.Name -contains 'neverResign') -and [bool]$e.neverResign)
  $signBefore  = (($e.PSObject.Properties.Name -contains 'signBeforePackaging') -and [bool]$e.signBeforePackaging)
  $signAfter   = (($e.PSObject.Properties.Name -contains 'signAfterPackaging') -and [bool]$e.signAfterPackaging)

  if ($e.PSObject.Properties['retired'] -and $e.retired) {
    return [pscustomobject]@{ Allowed = $false; LogicalName = $name; CanonicalPath = $canonical
      Reason = "artifact '$name' is retired from signing" }
  }
  if ([IO.Path]::GetFileName($canonical) -ieq 'SharpSnmpLib.dll') {
    return [pscustomobject]@{ Allowed = $false; LogicalName = $name; CanonicalPath = $canonical
      Reason = 'SharpSnmpLib.dll must retain its upstream publisher signature' }
  }
  if ($party -ne 'first-party') {
    return [pscustomobject]@{ Allowed = $false; LogicalName = $name; CanonicalPath = $canonical
      Reason = "third-party artifact '$name' must never be re-signed by 8 West IT" }
  }
  if ($neverResign) {
    return [pscustomobject]@{ Allowed = $false; LogicalName = $name; CanonicalPath = $canonical
      Reason = "artifact '$name' is marked neverResign" }
  }
  if ($type -eq 'msi-versioned-copy') {
    return [pscustomobject]@{ Allowed = $false; LogicalName = $name; CanonicalPath = $canonical
      Reason = "artifact '$name' is a versioned copy that preserves an existing signature; it must not be re-signed" }
  }
  if (-not ($signBefore -or $signAfter)) {
    return [pscustomobject]@{ Allowed = $false; LogicalName = $name; CanonicalPath = $canonical
      Reason = "artifact '$name' is not marked for any signing phase" }
  }

  return [pscustomobject]@{ Allowed = $true; LogicalName = $name; CanonicalPath = $canonical
    Reason = "first-party, signable ($name)" }
}

function Get-LeafSignerEvidence {
  <#
    Extract the LEAF (end-entity) signer's Subject/Issuer/Thumbprint from 'signtool verify /v' output.

    signtool prints the signing certificate chain ROOT-FIRST (increasing indentation), then the
    timestamp chain - which contains its own 'Issued to:' lines. A naive first-match therefore reads
    the chain ROOT: the first real-chain artifact signed via Azure Artifact Signing was reported as
    'Microsoft Identity Verification Root Certificate Authority 2020' instead of the leaf, and the
    fail-closed publisher enforcement (correctly) refused a genuinely well-signed exe (2026-07-19).
    Phase 1C's ephemeral self-signed proof never exposed this: a one-element chain has leaf == first.

    Rule: consider ONLY the text BEFORE the timestamp section ('The signature is timestamped:' /
    'Timestamp Verified by:'), then take the LAST 'Issued to:' / 'Issued by:' / 'SHA1 hash:' in it -
    the deepest chain entry printed, i.e. the leaf. Absent fields return $null; nothing is guessed.
  #>
  param([Parameter(Mandatory = $true)][AllowEmptyString()][string]$VerifyOutput)
  $cut = [regex]::Split($VerifyOutput, '(?im)^\s*(?:The signature is timestamped:|Timestamp Verified by:)')[0]
  $subj  = [regex]::Matches($cut, '(?im)^\s*Issued to:\s*(.+?)\s*$')
  $issu  = [regex]::Matches($cut, '(?im)^\s*Issued by:\s*(.+?)\s*$')
  $thumb = [regex]::Matches($cut, '(?im)^\s*SHA1 hash:\s*([0-9A-Fa-f]{40})\s*$')
  $pickLast = {
    param($mc)
    if ($mc.Count -gt 0) { $mc[$mc.Count - 1].Groups[1].Value.Trim() } else { $null }
  }
  return [pscustomobject]@{
    Subject    = (& $pickLast $subj)
    Issuer     = (& $pickLast $issu)
    Thumbprint = (& $pickLast $thumb)
  }
}

Export-ModuleMember -Function `
  Get-SignatureDigest, Assert-Sha256Digest, Get-TimestampEvidence, Get-CertStoreSignArgs, `
  ConvertTo-CanonicalRepoPath, ConvertFrom-ManifestPathTemplate, Get-ManifestSigningDecision, `
  Get-LeafSignerEvidence
