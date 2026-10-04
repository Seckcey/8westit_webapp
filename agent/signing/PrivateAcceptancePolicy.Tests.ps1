# Hermetic refusal tests: no login, certificate, signing, build, network or install.
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'Test-PrivateAcceptanceCandidate.ps1')
. (Join-Path $PSScriptRoot 'New-PrivateAcceptanceReceipt.ps1')
$script:Count = 0
function Check([string]$Name, [scriptblock]$Body) {
    & $Body
    $script:Count++
    Write-Host "PASS $Name"
}
function Refuses([scriptblock]$Body) {
    $refused = $false
    try { & $Body | Out-Null } catch { $refused = $true }
    if (!$refused) { throw 'Expected refusal did not occur.' }
}
function Policy {
    $p = Get-Content (Join-Path $PSScriptRoot 'private-acceptance-allowlist.json') -Raw | ConvertFrom-Json
    $p.signingAuthorized = $true
    $p.executionApproval = [pscustomobject]@{approvedBy='synthetic reviewer';approvedAtUtc='2026-10-04T00:00:00Z';reference='synthetic exact review'}
    $p.backendReadyReceipt = 'synthetic backend receipt'
    $p.expiresAtUtc = '2026-10-04T02:00:00Z'
    return $p
}
function Context {
    return @{CandidateSha='a0b53d50bee6450daa2bfcff7fd6652f7114b202';ExpectedMainSha=('1'*40);
        RunSha=('1'*40);CurrentMainSha=('1'*40);EventName='workflow_dispatch';Ref='refs/heads/main';
        Repository='Seckcey/8westit_webapp';Confirmation='SIGN PRIVATE 8WV-FRANKIE ONLY';Now=[DateTimeOffset]'2026-10-04T01:00:00Z'}
}
Check 'synthetic exact reviewed policy passes' { $c=Context; Assert-PrivateAcceptancePolicy (Policy) @c }
Check 'committed policy starts disabled' {
    $p=Get-Content (Join-Path $PSScriptRoot 'private-acceptance-allowlist.json') -Raw | ConvertFrom-Json
    if ($p.signingAuthorized -isnot [bool] -or $p.signingAuthorized) { throw 'Committed gate was enabled.' }
    $c=Context; Refuses { Assert-PrivateAcceptancePolicy $p @c }
}
foreach ($case in @(
    @('CandidateSha',('2'*40)),@('ExpectedMainSha',('2'*40)),@('RunSha',('2'*40)),@('CurrentMainSha',('2'*40)),
    @('EventName','push'),@('Ref','refs/heads/private'),@('Repository','foreign/repo'),@('Confirmation','SIGN MILEPOST RELEASE')
)) {
    Check "invocation refuses changed $($case[0])" { $c=Context; $c[$case[0]]=$case[1]; Refuses { Assert-PrivateAcceptancePolicy (Policy) @c } }
}
foreach ($case in @(
    @('targetComputer','OTHER-PC'),@('variant','Both'),@('agentVersion','1.25.2'),@('baseCommit',('2'*40)),
    @('signingAuthorized','true'),@('expiresAtUtc','2026-10-03T00:00:00Z'),@('expiresAtUtc','2026-10-06T00:00:00Z'),
    @('backendReadyReceipt',''),@('executionApproval',$null)
)) {
    Check "policy refuses changed $($case[0])/$($case[1])" { $p=Policy; $p.($case[0])=$case[1]; $c=Context; Refuses { Assert-PrivateAcceptancePolicy $p @c } }
}
Check 'unknown policy field refused' {
    $p=Policy; $p | Add-Member NoteProperty allowAnything $true; $c=Context; Refuses { Assert-PrivateAcceptancePolicy $p @c }
}
function RawDelta($p) {
    return @($p.files | ForEach-Object { ":$($_.oldMode) $($_.newMode) $($_.oldBlob) $($_.newBlob) $($_.status)`t$($_.path)" })
}
$parent='a0b53d50bee6450daa2bfcff7fd6652f7114b202 e68b28abfd0214a70d356af0dd9f1d43c1a7f427'
Check 'exact fourteen reviewed blobs pass' { $p=Policy; Assert-PrivateDelta $p (RawDelta $p) $parent }
Check 'extra path refused' { $p=Policy; Refuses { Assert-PrivateDelta $p (@(RawDelta $p)+':extra') $parent } }
Check 'missing path refused' { $p=Policy; Refuses { Assert-PrivateDelta $p @((RawDelta $p)[0..12]) $parent } }
Check 'changed blob refused' { $p=Policy; $d=RawDelta $p; $d[0]=$d[0].Replace($p.files[0].newBlob,('2'*40)); Refuses { Assert-PrivateDelta $p $d $parent } }
Check 'executable mode refused' { $p=Policy; $d=RawDelta $p; $d[0]=$d[0].Replace(':100644 100644',':100644 100755'); Refuses { Assert-PrivateDelta $p $d $parent } }
Check 'symlink mode refused' { $p=Policy; $p.files[0].newMode='120000'; Refuses { Assert-PrivateDelta $p (RawDelta $p) $parent } }
Check 'traversal refused' { $p=Policy; $p.files[0].path='agent/../injected'; Refuses { Assert-PrivateDelta $p (RawDelta $p) $parent } }
Check 'duplicate approved path refused' { $p=Policy; $p.files[0].path=$p.files[1].path; Refuses { Assert-PrivateDelta $p (RawDelta $p) $parent } }
Check 'merge parent refused' { $p=Policy; Refuses { Assert-PrivateDelta $p (RawDelta $p) ($parent+' '+('2'*40)) } }
Check 'rename refused' { $p=Policy; $p.files[0].status='R'; Refuses { Assert-PrivateDelta $p (RawDelta $p) $parent } }
function Proof {
    return [pscustomobject]@{mode='Production';signingProvider='ArtifactSigning';allVerified=$true;
        buildCommitSha='a0b53d50bee6450daa2bfcff7fd6652f7114b202';artifacts=@([pscustomobject]@{
            filename='EightWestAgent.exe';sha256=('a'*64);fileSizeBytes=123;certificateThumbprint=('A'*40);
            signingProvider='ArtifactSigning';signatureDigestAlgorithm='SHA256';verificationResult='verified';
            timestampTimeUtc='2026-10-04T01:00:00Z';timestampAuthority='http://timestamp.acs.microsoft.com'})}
}
function Signature { return [pscustomobject]@{Status='Valid';TimestampPresent=$true;Publisher='8 West Ventures, LLC';Thumbprint=('A'*40)} }
function ValidateProof($p,$s) { Assert-PrivateArtifactProof $p $s ('a'*64) 123 'a0b53d50bee6450daa2bfcff7fd6652f7114b202' 'EightWestAgent.exe' }
Check 'synthetic actual signature and receipt agree' { ValidateProof (Proof) (Signature) }
foreach ($case in @(@('sha256',('b'*64)),@('fileSizeBytes',124),@('certificateThumbprint',('B'*40)),@('signatureDigestAlgorithm','SHA1'),@('timestampTimeUtc',''),@('verificationResult','unknown'))) {
    Check "artifact refuses changed $($case[0])" { $p=Proof; $p.artifacts[0].($case[0])=$case[1]; Refuses { ValidateProof $p (Signature) } }
}
Check 'test signing receipt refused' { $p=Proof; $p.mode='Test'; Refuses { ValidateProof $p (Signature) } }
Check 'missing actual timestamp refused' { $s=Signature; $s.TimestampPresent=$false; Refuses { ValidateProof (Proof) $s } }
Check 'invalid actual trust refused' { $s=Signature; $s.Status='UnknownError'; Refuses { ValidateProof (Proof) $s } }
Check 'wrong actual publisher refused' { $s=Signature; $s.Publisher='Other'; Refuses { ValidateProof (Proof) $s } }
Check 'different native peers refused' { Refuses { Assert-PrivatePeerSigners ('A'*40) ('B'*40) } }
Check 'matching native peers accepted' { Assert-PrivatePeerSigners ('A'*40) ('A'*40) }
Write-Host "$script:Count private acceptance policy checks passed. No signing or trust changes."
