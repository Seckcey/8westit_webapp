<#
  MilepostSigningPolicy.Tests.ps1 - focused, deterministic unit tests for the signing-policy module. They
  import the SAME MilepostSigningPolicy.psm1 that Invoke-MilepostAuthenticode.ps1 uses, so a green test
  proves the real production parser/classifier - not a copy.

  No certificate, no signtool, no network, no filesystem artifact: every input is synthetic text or an
  in-memory manifest object. Exit code 0 = all pass; non-zero = at least one failure.

  ASCII only; runs under Windows PowerShell 5.1 and PowerShell 7+.
#>
[CmdletBinding()]
param()

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

Import-Module (Join-Path $PSScriptRoot 'MilepostSigningPolicy.psm1') -Force

$script:Failures = 0
$script:Count = 0
function Check($name, [scriptblock]$test) {
  $script:Count++
  try {
    $ok = & $test
    if ($ok) { Write-Host "  ok   $name" -ForegroundColor Green }
    else { Write-Host "  FAIL $name" -ForegroundColor Red; $script:Failures++ }
  } catch {
    Write-Host "  FAIL $name  [threw: $($_.Exception.Message)]" -ForegroundColor Red; $script:Failures++
  }
}
# Assert a scriptblock throws (used for the fail-closed gates).
function Throws([scriptblock]$b) {
  try { & $b | Out-Null; return $false } catch { return $true }
}

# Real SignTool /v excerpts (the exact forms SignTool emits). The digest PARSER only reads the algorithm
# name inside "(sha256)"/"(sha1)"; the hash value itself is irrelevant, so a short placeholder is used.
$OUT_SHA256 = @'
Verifying: C:\x\EightWestAgent.exe
Signature Index: 0 (Primary Signature)
Hash of file (sha256): <hash>
Signing Certificate Chain:
    Issued to: Milepost TEST
File is not timestamped.
Successfully verified: C:\x\EightWestAgent.exe
Number of warnings: 0
Number of errors: 0
'@
$OUT_SHA1 = @'
Verifying: C:\x\legacy.exe
Hash of file (sha1): <hash>
Number of errors: 0
'@
$OUT_MIXEDCASE = "Verifying: x`nDigest Algorithm: Sha256`nNumber of errors: 0"
$OUT_NODIGEST  = "Verifying: x`nSuccessfully verified: x`nNumber of warnings: 0`nNumber of errors: 0"
$OUT_TS = @'
Verifying: C:\x\rel.msi
Hash of file (sha256): AAAA
The signature is timestamped: Fri Jul 10 12:34:56 2026
Timestamp Verified by:
    Issued to: Some TSA
Successfully verified: C:\x\rel.msi
Number of errors: 0
'@

Write-Host '== M1 digest evidence =='
Check 'SHA-256 output parses as SHA256'              { (Get-SignatureDigest $OUT_SHA256) -eq 'SHA256' }
Check 'SHA-1 output parses as SHA1 (raw)'            { (Get-SignatureDigest $OUT_SHA1) -eq 'SHA1' }
Check 'mixed-case sha256 normalizes to SHA256'       { (Get-SignatureDigest $OUT_MIXEDCASE) -eq 'SHA256' }
Check 'missing digest returns $null (no default)'    { $null -eq (Get-SignatureDigest $OUT_NODIGEST) }
Check 'empty output returns $null (no default)'      { $null -eq (Get-SignatureDigest '') }
Check 'Assert-Sha256Digest accepts SHA-256'          { (Assert-Sha256Digest $OUT_SHA256 'exe') -eq 'SHA256' }
Check 'Assert-Sha256Digest REJECTS SHA-1'            { Throws { Assert-Sha256Digest $OUT_SHA1 'exe' } }
Check 'Assert-Sha256Digest REJECTS missing digest'   { Throws { Assert-Sha256Digest $OUT_NODIGEST 'exe' } }
# The old decorative behavior would have returned SHA256 for the no-digest output. It must not.
Check 'no unconditional SHA256 default survives'     { $null -eq (Get-SignatureDigest $OUT_NODIGEST) }

Write-Host '== M4 timestamp evidence =='
Check 'not-timestamped output -> Timestamped:$false' { -not (Get-TimestampEvidence $OUT_SHA256).Timestamped }
Check 'not-timestamped output -> null time'          { $null -eq (Get-TimestampEvidence $OUT_SHA256).TimestampTimeUtc }
Check 'timestamped output -> Timestamped:$true'      { (Get-TimestampEvidence $OUT_TS).Timestamped }
Check 'timestamped output -> parsed UTC time'        { -not [string]::IsNullOrEmpty((Get-TimestampEvidence $OUT_TS).TimestampTimeUtc) }

Write-Host '== M2 certificate-store /sm selection =='
$cuArgs = Get-CertStoreSignArgs -Thumbprint ('A'*40) -StoreLocation CurrentUser  -TimestampUrl '' -Artifact 'x.exe'
$lmArgs = Get-CertStoreSignArgs -Thumbprint ('B'*40) -StoreLocation LocalMachine -TimestampUrl '' -Artifact 'x.exe'
Check 'CurrentUser args do NOT include /sm'          { -not ($cuArgs -contains '/sm') }
Check 'CurrentUser args use /sha1 <thumbprint>'      { ($cuArgs -contains '/sha1') -and ($cuArgs -contains ('A'*40)) }
Check 'CurrentUser args use /fd SHA256'              { ($cuArgs -join ' ') -match '/fd SHA256' }
Check 'LocalMachine args INCLUDE /sm'                { $lmArgs -contains '/sm' }
Check 'LocalMachine args use /sha1 <thumbprint>'     { ($lmArgs -contains '/sha1') -and ($lmArgs -contains ('B'*40)) }
Check 'no SHA-1 file digest is ever emitted'         { -not (($cuArgs + $lmArgs) -join ' ' -match '/fd SHA1') }
$tsArgs = Get-CertStoreSignArgs -Thumbprint ('C'*40) -StoreLocation LocalMachine -TimestampUrl 'http://ts.example/rfc3161' -Artifact 'x.msi'
Check 'timestamp URL adds /tr + /td'                 { ($tsArgs -contains '/tr') -and ($tsArgs -contains '/td') }

Write-Host '== M3 manifest enforcement =='
# The committed manifest is the enforcement boundary.
$manifest = Get-Content (Join-Path $PSScriptRoot 'signing-manifest.json') -Raw | ConvertFrom-Json
# A synthetic repo root; classification is pure string logic (files need not exist).
$root = 'D:/repo'
function Allowed($path) { (Get-ManifestSigningDecision -Manifest $manifest -RepoRoot $root -ArtifactPath $path).Allowed }

Check 'first-party EXE (pre-package) is ALLOWED'     { Allowed 'D:/repo/agent/EightWestAgent/bin/Release/net48/EightWestAgent.exe' }
Check 'Lite MSI (post-package) is ALLOWED'           { Allowed 'D:/repo/agent/dist/templates/agent-template-lite.msi' }
Check 'Full MSI (post-package) is ALLOWED'           { Allowed 'D:/repo/agent/dist/templates/agent-template-full.msi' }
Check 'relative first-party EXE path is ALLOWED'     { Allowed 'agent/EightWestAgent/bin/Release/net48/EightWestAgent.exe' }
Check 'RustDesk (third-party) is REJECTED'           { -not (Allowed 'D:/repo/agent/installer/rustdesk-setup.exe') }
Check 'unknown EXE is REJECTED'                      { -not (Allowed 'D:/repo/agent/EightWestAgent/bin/Release/net48/mystery.exe') }
Check 'unknown DLL is REJECTED'                      { -not (Allowed 'D:/repo/agent/EightWestAgent/bin/Release/net48/helper.dll') }
Check 'versioned Lite MSI copy is REJECTED'          { -not (Allowed 'D:/repo/agent/dist/templates/agent-template-lite-v1.4.8.msi') }
Check 'versioned Full MSI copy is REJECTED'          { -not (Allowed 'D:/repo/agent/dist/templates/agent-template-full-v2.0.0.msi') }
Check 'absolute path OUTSIDE the repo is REJECTED'   { -not (Allowed 'C:/Windows/System32/EightWestAgent.exe') }
Check 'path traversal is REJECTED'                   { -not (Allowed 'agent/dist/templates/../../../evil.msi') }
Check 'byte-patched portal installers path REJECTED' { -not (Allowed 'portal/installers/agent-template-lite.msi') }

# Ambiguity: two entries whose templates both match the same canonical path.
$ambig = [pscustomobject]@{ artifacts = @(
  [pscustomobject]@{ logicalName = 'a'; pathTemplate = 'agent/x/thing.msi'; type = 'msi'; party = 'first-party'; signBeforePackaging = $false; signAfterPackaging = $true },
  [pscustomobject]@{ logicalName = 'b'; pathTemplate = 'agent/{Configuration}/thing.msi'; type = 'msi'; party = 'first-party'; signBeforePackaging = $false; signAfterPackaging = $true }
) }
Check 'artifact matching TWO entries is REJECTED'    {
  -not (Get-ManifestSigningDecision -Manifest $ambig -RepoRoot $root -ArtifactPath 'agent/x/thing.msi').Allowed
}
# The rejection reason must name the ambiguity, not silently pick one.
Check 'ambiguous rejection reason mentions ambiguity' {
  (Get-ManifestSigningDecision -Manifest $ambig -RepoRoot $root -ArtifactPath 'agent/x/thing.msi').Reason -match 'ambiguous'
}

Write-Host ''
if ($script:Failures -gt 0) {
  Write-Host "SIGNING-POLICY TESTS FAILED: $script:Failures of $script:Count checks failed." -ForegroundColor Red
  exit 1
}
Write-Host "SIGNING-POLICY TESTS PASSED: all $script:Count checks passed." -ForegroundColor Green
exit 0
