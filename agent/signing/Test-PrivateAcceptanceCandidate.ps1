[CmdletBinding()]
param([string]$MainRoot, [string]$CandidateRoot)
Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

function Assert-PrivateKeys($Object, [string[]]$Keys) {
    if ($null -eq $Object -or (Compare-Object @($Object.PSObject.Properties.Name | Sort-Object) @($Keys | Sort-Object))) {
        throw 'Private acceptance record has missing or unknown fields.'
    }
}

function ConvertTo-PrivateUtcTimestamp($Value) {
    # PowerShell 5.1 leaves JSON dates as strings; PowerShell 7 can emit UTC
    # DateTime values. Never stringify a typed date through the local culture.
    if ($Value -is [DateTime] -and $Value.Kind -eq [DateTimeKind]::Utc) {
        return [DateTimeOffset]::new($Value)
    }
    if ($Value -is [DateTimeOffset] -and $Value.Offset -eq [TimeSpan]::Zero) {
        return $Value
    }
    if ($Value -isnot [string] -or $Value -cnotmatch '\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,7})?Z\z') {
        throw 'Authorization timestamps must be explicit ISO UTC instants.'
    }
    return [DateTimeOffset]::ParseExact($Value,
        [string[]]@("yyyy-MM-dd'T'HH:mm:ss'Z'", "yyyy-MM-dd'T'HH:mm:ss.FFFFFFF'Z'"),
        [Globalization.CultureInfo]::InvariantCulture,
        ([Globalization.DateTimeStyles]::AssumeUniversal -bor [Globalization.DateTimeStyles]::AdjustToUniversal))
}

function Get-PrivateLinesSha256([string[]]$Lines) {
    if (!$Lines.Count) { throw 'Empty source evidence.' }
    foreach ($line in $Lines) { if (!$line -or $line.Contains("`r") -or $line.Contains("`n")) { throw 'Ambiguous evidence line.' } }
    $sha = [Security.Cryptography.SHA256]::Create()
    try { return ([BitConverter]::ToString($sha.ComputeHash([Text.Encoding]::UTF8.GetBytes(($Lines -join "`n") + "`n")))).Replace('-','').ToLowerInvariant() }
    finally { $sha.Dispose() }
}

# Independent trusted-main pins prevent a changed policy and changed candidate
# from authenticating each other. Historical acceptance records remain untouched.
function Get-PrivateReviewedSource([string]$Name) {
    if ($Name -ceq 'milepost') {
        return [pscustomobject]@{
            repository='https://github.com/Seckcey/8westit_webapp.git'
            baseCommit='054210ee23b012eebfc807793c1643bba8faf363'
            candidateCommit='359a3a9df9e39bc2483a825d0da0056f8fd8db9c';fileCount=177
            rawDeltaSha256='218e7f7b98c05dd7f2d0a2c60d665c5661e11f04c5ee3259ef7d6e6352f9ffa1'
            ancestrySha256='859de92d8654b9f6dcc0819016e87ed64ae5ae52116f310e802d5164c20ec549'
            sourceArchiveSha256='d8afb59396058dd37b5cdcfe8551ec2d3f39818463fb3548d0a381b922fbfe9b'
            inventorySha256='f16532d340f9981a8f7bda4aa391159bd6306c71456debada0a15fccaeaf0632'
        }
    }
    if ($Name -ceq 'safeharbor') {
        return [pscustomobject]@{
            repository='https://github.com/Seckcey/8_west_helpdesk.git'
            baseCommit='e8009b62e9807296670f38727d4778f9d442bb51'
            candidateCommit='e50ad5198d9267fb1fa469c7a303f365de2b6694';fileCount=48
            rawDeltaSha256='c78ed7d707aa4871816353d860ed49f230703e27047bcc8ab75cb9be28dcd5c3'
            ancestrySha256='50831e756c4e0f718a96e67b2b85cba5aa46462aafcecaf668a6435957a92006'
            sourceArchiveSha256='731b719180a96a0e55e6517c2cf37aa521207bf6290890da1aa729a00b558e99'
            inventorySha256='13f1d9fcfe4393694ca888641b2b77601e7676063587b1b4b344d3c082cfe68e'
        }
    }
    throw 'Unknown source repository.'
}

function Assert-PrivateSourceInventory($Source, [string]$Name) {
    Assert-PrivateKeys $Source @('repository','baseCommit','candidateCommit','fileCount','rawDeltaSha256','ancestrySha256','sourceArchiveSha256','inventorySha256','ancestry','files')
    $trusted = Get-PrivateReviewedSource $Name
    foreach ($key in @('repository','baseCommit','candidateCommit','rawDeltaSha256','ancestrySha256','sourceArchiveSha256','inventorySha256')) {
        if ($Source.$key -isnot [string] -or $Source.$key -cne $trusted.$key) { throw 'Source identity differs from trusted review.' }
    }
    if (($Source.fileCount -isnot [int] -and $Source.fileCount -isnot [long]) -or $Source.fileCount -ne $trusted.fileCount -or
        $Source.files -isnot [array] -or $Source.files.Count -ne $trusted.fileCount) { throw 'Candidate path inventory changed.' }
    $seen = @{}; $inventory = @(); $raw = @()
    foreach ($f in $Source.files) {
        Assert-PrivateKeys $f @('path','status','oldMode','newMode','oldBlob','newBlob','bytes','sha256')
        foreach ($field in @('path','status','oldMode','newMode','oldBlob','newBlob','sha256')) {
            if ($f.$field -isnot [string]) { throw 'Source record fields must be scalar strings.' }
        }
        $regular = ((($f.status -ceq 'M' -and $f.oldMode -cmatch '\A100(?:644|755)\z' -and $f.oldBlob -cne ('0'*40)) -or
                     ($f.status -ceq 'A' -and $f.oldMode -ceq '000000' -and $f.oldBlob -ceq ('0'*40))) -and
                     $f.newMode -cmatch '\A100(?:644|755)\z' -and $f.newBlob -cne ('0'*40))
        # Exactly one base-tracked hook is deleted. No other deletion, rename,
        # symlink or empty destination is admitted by this exception.
        $removed = ($Name -ceq 'milepost' -and $f.path -ceq 'agent/WestyDesktop/UserTakeoverMonitor.cs' -and
                    $f.status -ceq 'D' -and $f.oldMode -ceq '100644' -and
                    $f.oldBlob -ceq '9a068e739238eccf1855a319e0418742967d57ba' -and
                    $f.newMode -ceq '000000' -and $f.newBlob -ceq ('0'*40) -and $f.bytes -eq 0 -and
                    $f.sha256 -ceq 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855')
        if ($f.path -isnot [string] -or $f.path -cnotmatch '\A(?:\.github|agent|app|deploy|docs|portal|tests|tools|web|internal/backlog-board)/[A-Za-z0-9_./-]+\z' -or
            $f.path.Contains('..') -or $f.path.Contains('//') -or $f.path.EndsWith('/') -or $seen.ContainsKey($f.path) -or
            $f.newBlob -cnotmatch '\A[a-f0-9]{40}\z' -or $f.oldBlob -cnotmatch '\A[a-f0-9]{40}\z' -or
            $f.sha256 -cnotmatch '\A[a-f0-9]{64}\z' -or ($f.bytes -isnot [int] -and $f.bytes -isnot [long]) -or $f.bytes -lt 0 -or
            !($regular -or $removed)) { throw 'Unsafe or ambiguous allowed path record.' }
        $seen[$f.path] = $true
        $inventory += "$($f.path)`t$($f.status)`t$($f.oldMode)`t$($f.newMode)`t$($f.oldBlob)`t$($f.newBlob)`t$($f.bytes)`t$($f.sha256)"
        $raw += ":$($f.oldMode) $($f.newMode) $($f.oldBlob) $($f.newBlob) $($f.status)`t$($f.path)"
    }
    if ((Get-PrivateLinesSha256 $inventory) -cne $trusted.inventorySha256 -or
        (Get-PrivateLinesSha256 $raw) -cne $trusted.rawDeltaSha256) { throw 'Inventory differs from the trusted closed blob and mode set.' }
    if ($Source.ancestry -isnot [array] -or $Source.ancestry.Count -gt 512) { throw 'Invalid ancestry evidence.' }
    foreach ($line in $Source.ancestry) {
        if ($line -isnot [string] -or $line -cnotmatch '\A[a-f0-9]{40}(?: [a-f0-9]{40}){1,2}\z') { throw 'Invalid ancestry record.' }
    }
    if ((Get-PrivateLinesSha256 $Source.ancestry) -cne $trusted.ancestrySha256) { throw 'Reviewed ancestry changed.' }
}

function Assert-PrivateAcceptanceScope($Policy, [string]$CandidateSha) {
    Assert-PrivateKeys $Policy @('schemaVersion','kind','targetComputer','variant','signingAuthorized','executionApproval',
        'backendReadyReceipt','expiresAtUtc','baseCommit','candidateCommit','agentVersion','msiVersion','companionVersion',
        'nativeSourceArchiveSha256','milepost','safeharbor')
    if ($Policy.schemaVersion -isnot [int] -and $Policy.schemaVersion -isnot [long]) { throw 'Schema version must be an integer.' }
    foreach ($field in @('kind','targetComputer','variant','baseCommit','candidateCommit','agentVersion','msiVersion','companionVersion','nativeSourceArchiveSha256')) {
        if ($Policy.$field -isnot [string]) { throw 'Scope fields must be scalar strings.' }
    }
    if ($Policy.schemaVersion -ne 2 -or $Policy.kind -cne 'milepost-private-acceptance-authorization' -or
        $Policy.targetComputer -cne '8WV-FRANKIE' -or $Policy.variant -cne 'Full' -or
        $Policy.baseCommit -cne '054210ee23b012eebfc807793c1643bba8faf363' -or
        $Policy.candidateCommit -cne '359a3a9df9e39bc2483a825d0da0056f8fd8db9c' -or $CandidateSha -cne $Policy.candidateCommit -or
        $Policy.agentVersion -cne '1.26.12' -or $Policy.msiVersion -cne '1.26.12.0' -or $Policy.companionVersion -cne '0.1.8' -or
        $Policy.nativeSourceArchiveSha256 -cne 'b2ff34bf26dd0b6b496323eb213bcae4c4a880cd423a918e96e6e76ea5d11aac') { throw 'Candidate is outside the single reviewed acceptance scope.' }
    Assert-PrivateSourceInventory $Policy.milepost 'milepost'
    Assert-PrivateSourceInventory $Policy.safeharbor 'safeharbor'
}

function Assert-PrivateBackendAttestation($Receipt, [DateTimeOffset]$Now) {
    Assert-PrivateKeys $Receipt @('kind','verifiedBy','verifiedAtUtc','evidenceReference','evidenceSha256','milepostSourceCommit','safeharborSourceCommit')
    foreach ($field in @('kind','verifiedBy','evidenceReference','evidenceSha256','milepostSourceCommit','safeharborSourceCommit')) {
        if ($Receipt.$field -isnot [string]) { throw 'Backend attestation fields must be typed strings.' }
    }
    if ($Receipt.kind -cne 'westy-private-backend-readiness' -or
        $Receipt.verifiedBy -cne 'codex:local:01a11ca3-b30d-7890-a5e4-d3d8ec190e1e' -or
        $Receipt.evidenceSha256 -isnot [string] -or $Receipt.evidenceSha256 -cnotmatch '\A[a-f0-9]{64}\z' -or
        $Receipt.evidenceReference -isnot [string] -or $Receipt.evidenceReference -cne ('sha256:' + $Receipt.evidenceSha256) -or
        $Receipt.milepostSourceCommit -cne '359a3a9df9e39bc2483a825d0da0056f8fd8db9c' -or
        $Receipt.safeharborSourceCommit -cne 'e50ad5198d9267fb1fa469c7a303f365de2b6694') { throw 'Backend attestation identity is invalid.' }
    $verified = ConvertTo-PrivateUtcTimestamp $Receipt.verifiedAtUtc
    if ($verified -gt $Now -or ($Now - $verified).TotalHours -ge 24) { throw 'Backend attestation is future-dated or stale.' }
    # Structure/freshness/source pins only: no live backend or cross-repository CI
    # fetch. Root must actually verify its private evidence before enabling.
}

function Assert-PrivateAcceptancePolicy($Policy, [string]$CandidateSha, [string]$ExpectedMainSha,
    [string]$RunSha, [string]$CurrentMainSha, [string]$EventName, [string]$Ref,
    [string]$Repository, [string]$Confirmation, [DateTimeOffset]$Now = [DateTimeOffset]::UtcNow) {
    Assert-PrivateAcceptanceScope $Policy $CandidateSha
    if ($EventName -cne 'workflow_dispatch' -or $Ref -cne 'refs/heads/main' -or
        $Repository -cne 'Seckcey/8westit_webapp' -or $Confirmation -cne 'SIGN PRIVATE 8WV-FRANKIE ONLY') {
        throw 'Private acceptance requires the exact manual main invocation.'
    }
    foreach ($sha in @($CandidateSha,$ExpectedMainSha,$RunSha,$CurrentMainSha)) {
        if ($sha -cnotmatch '^[a-f0-9]{40}$') { throw 'Malformed source SHA.' }
    }
    if ($ExpectedMainSha -cne $RunSha -or $CurrentMainSha -cne $RunSha) { throw 'Signing main moved.' }
    if ($Policy.signingAuthorized -isnot [bool] -or !$Policy.signingAuthorized) {
        throw 'Private acceptance signing is DISABLED.'
    }
    Assert-PrivateKeys $Policy.executionApproval @('approvedBy','approvedAtUtc','reference')
    foreach ($value in @($Policy.executionApproval.approvedBy,$Policy.executionApproval.reference)) {
        if ($value -isnot [string] -or [string]::IsNullOrWhiteSpace($value) -or $value.Length -gt 512) {
            throw 'Exact execution approval and backend readiness receipts are required.'
        }
    }
    $approved = ConvertTo-PrivateUtcTimestamp $Policy.executionApproval.approvedAtUtc
    $expires = ConvertTo-PrivateUtcTimestamp $Policy.expiresAtUtc
    if ($approved -gt $Now -or $expires -le $Now -or $expires -le $approved -or
        ($expires - $approved).TotalHours -gt 24) { throw 'Execution authorization is expired or outside its 24-hour window.' }
    Assert-PrivateBackendAttestation $Policy.backendReadyReceipt $Now
}

function Assert-PrivateDelta($Policy, [string[]]$RawLines, [string[]]$AncestryLines) {
    Assert-PrivateAcceptanceScope $Policy $Policy.candidateCommit
    $expected = @($Policy.milepost.files | ForEach-Object { ":$($_.oldMode) $($_.newMode) $($_.oldBlob) $($_.newBlob) $($_.status)`t$($_.path)" })
    if ($RawLines.Count -ne 177 -or (Compare-Object $expected $RawLines -CaseSensitive) -or
        (Get-PrivateLinesSha256 $RawLines) -cne (Get-PrivateReviewedSource 'milepost').rawDeltaSha256) {
        throw 'Candidate diff differs from the exact reviewed blobs and modes.'
    }
    if ((Get-PrivateLinesSha256 $AncestryLines) -cne (Get-PrivateReviewedSource 'milepost').ancestrySha256) { throw 'Candidate full ancestry changed.' }
}

function Get-PrivateGit([string]$Root, [string[]]$GitArgs) {
    $result = @(& git -C $Root @GitArgs)
    if ($LASTEXITCODE -ne 0) { throw 'Git provenance check failed.' }
    return $result
}

function Assert-PrivateTakeoverAbsence([string]$SourceRoot, [string[]]$TrackedPaths) {
    if ($TrackedPaths.Count) { throw 'Removed passive takeover source is still tracked.' }
    # TakeoverInput was introduced after the original base, so it has no net
    # base-to-candidate deletion record. Require both files absent in the tree
    # and on disk, including ignored files that a compiler glob could consume.
    foreach ($path in @('agent/WestyDesktop/TakeoverInput.cs','agent/WestyDesktop/UserTakeoverMonitor.cs')) {
        if (Test-Path -LiteralPath (Join-Path $SourceRoot $path)) { throw 'Removed passive takeover source remains on disk.' }
    }
}

function Assert-PrivateCandidateSource($Policy, [string]$SourceRoot, [string]$ArchiveRoot) {
    if ([string](Get-PrivateGit $SourceRoot @('rev-parse','HEAD')) -cne $Policy.candidateCommit -or
        @(Get-PrivateGit $SourceRoot @('status','--porcelain','--untracked-files=all')).Count) { throw 'Candidate checkout changed.' }
    Get-PrivateGit $SourceRoot @('merge-base','--is-ancestor',$Policy.baseCommit,'HEAD') | Out-Null
    $ancestry = @(Get-PrivateGit $SourceRoot @('rev-list','--reverse','--topo-order','--parents',"$($Policy.baseCommit)..HEAD"))
    $delta = @(Get-PrivateGit $SourceRoot @('diff','--raw','--no-abbrev','--no-renames',$Policy.baseCommit,'HEAD'))
    Assert-PrivateDelta $Policy $delta $ancestry
    $takeoverPaths = @(Get-PrivateGit $SourceRoot @('ls-tree','-r','--name-only','HEAD','--',
        'agent/WestyDesktop/TakeoverInput.cs','agent/WestyDesktop/UserTakeoverMonitor.cs'))
    Assert-PrivateTakeoverAbsence $SourceRoot $takeoverPaths
    foreach ($kind in @('full','native')) {
        $name = if ($kind -ceq 'full') { 'private-candidate-full-source.tar' } else { 'private-candidate-source.tar' }
        $archive = Join-Path $ArchiveRoot $name
        # Review archives were produced by Windows Git with autocrlf=true. Pin
        # conversion explicitly so runner defaults cannot change their bytes.
        $gitArguments = @('-c','core.autocrlf=true','-c','core.eol=crlf','archive','--format=tar',"--output=$archive",'HEAD')
        if ($kind -ceq 'native') { $gitArguments += @('agent','tests/repo') }
        Get-PrivateGit $SourceRoot $gitArguments | Out-Null
        $expected = if ($kind -ceq 'full') { (Get-PrivateReviewedSource 'milepost').sourceArchiveSha256 } else { 'b2ff34bf26dd0b6b496323eb213bcae4c4a880cd423a918e96e6e76ea5d11aac' }
        if ((Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash.ToLowerInvariant() -cne $expected) { throw 'Canonical source archive does not match review.' }
    }
}

function Invoke-PrivateAcceptanceAdmission([string]$TrustedRoot, [string]$SourceRoot) {
    $mainHead = [string](Get-PrivateGit $TrustedRoot @('rev-parse','HEAD'))
    if ($mainHead -cne $env:GITHUB_SHA -or @(Get-PrivateGit $TrustedRoot @('status','--porcelain','--untracked-files=all')).Count) {
        throw 'Trusted main checkout is not the clean workflow commit.'
    }
    if ([string]::IsNullOrWhiteSpace($env:GH_TOKEN)) { throw 'Read-only GitHub identity is unavailable.' }
    $headers = @{Authorization = "Bearer $env:GH_TOKEN"; Accept = 'application/vnd.github+json'}
    $main = Invoke-RestMethod -Uri 'https://api.github.com/repos/Seckcey/8westit_webapp/git/ref/heads/main' -Headers $headers
    $repo = Invoke-RestMethod -Uri 'https://api.github.com/repos/Seckcey/8westit_webapp' -Headers $headers
    if ($repo.private -ne $true) { throw 'Acceptance artifacts require the private repository.' }
    $policy = Get-Content -LiteralPath (Join-Path $TrustedRoot 'agent/signing/private-acceptance-allowlist.json') -Raw | ConvertFrom-Json
    Assert-PrivateAcceptancePolicy $policy $env:PRIVATE_CANDIDATE_SHA $env:PRIVATE_MAIN_SHA $env:GITHUB_SHA `
        $main.object.sha $env:GITHUB_EVENT_NAME $env:GITHUB_REF $env:GITHUB_REPOSITORY $env:PRIVATE_CONFIRMATION
    Assert-PrivateCandidateSource $policy $SourceRoot $env:RUNNER_TEMP
    return $policy
}

if ($MyInvocation.InvocationName -ne '.') {
    if (!$MainRoot -or !$CandidateRoot) { throw 'Both pinned checkout paths are required.' }
    $null = Invoke-PrivateAcceptanceAdmission $MainRoot $CandidateRoot
    Write-Host 'Private candidate admission passed; no signing performed by this checker.'
}
